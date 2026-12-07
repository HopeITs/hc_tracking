<?php

use App\Actions\FundingAgreements\SaveAgreementInstallments;
use App\Enums\Currency;
use App\Events\FundingAgreementRecorded;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\Proposal;
use App\Models\TransfersTracking;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * A donor-approved proposal with a fixed 2026 term and its agreement.
 *
 * @param  array<string, mixed>  $agreement
 */
function termAgreement(array $agreement = []): DonorProposal
{
    $proposal = Proposal::factory()->running()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ]);

    return DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => '3000.00', 'currency' => Currency::Usd, ...$agreement]);
}

/**
 * @return list<array{sequence: int, amount: string, currency: string, scheduled_date: string}>
 */
function schedule(int $count = 3, string $amount = '1000.00', string $currency = 'USD'): array
{
    return collect(range(1, $count))->map(fn (int $sequence): array => [
        'sequence' => $sequence,
        'amount' => $amount,
        'currency' => $currency,
        'scheduled_date' => sprintf('2026-%02d-15', $sequence * 2),
    ])->all();
}

test('Finance and the Public Relations Manager save a schedule, MEAL cannot', function () {
    $agreement = termAgreement();

    foreach (['Financial', 'Public Relations Manager'] as $role) {
        $this->actingAs(userWithRole($role));
        app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
    }

    expect($agreement->installments()->count())->toBe(2);

    $this->actingAs(userWithRole('MEAL'));

    expect(fn () => app(SaveAgreementInstallments::class)->handle($agreement, schedule(3)))->toThrow(AuthorizationException::class)
        ->and($agreement->installments()->count())->toBe(2);
});

test('three installments are stored in sequence in the agreement currency', function () {
    $agreement = termAgreement(['currency' => Currency::Eur]);
    $this->actingAs(userWithRole('Financial'));

    app(SaveAgreementInstallments::class)->handle($agreement, schedule(3, '1000.00', 'EUR'));

    $stored = $agreement->installments()->get();

    expect($stored->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($stored->pluck('amount')->all())->toBe(['1000.00', '1000.00', '1000.00'])
        ->and($stored->pluck('currency')->map->value->unique()->all())->toBe(['EUR'])
        ->and($stored->first()->scheduled_date->toDateString())->toBe('2026-02-15');
});

test('an empty schedule removes every installment no transfer pays', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    app(SaveAgreementInstallments::class)->handle($agreement, []);

    expect($agreement->installments()->count())->toBe(0);
});

test('a wrong currency and a bad amount are refused together', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));

    $rows = schedule(3);
    $rows[1]['currency'] = 'EUR';
    $rows[2]['amount'] = '0';

    try {
        app(SaveAgreementInstallments::class)->handle($agreement, $rows);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['installments.1.currency', 'installments.2.amount']);
    }

    expect(FundingAgreementInstallment::query()->count())->toBe(0);
});

test('a date outside the proposal term is saved: it is a warning, not a refusal', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));

    $rows = schedule(2);
    $rows[0]['scheduled_date'] = '2027-03-01';

    app(SaveAgreementInstallments::class)->handle($agreement, $rows);

    expect($agreement->installments()->where('sequence', 1)->sole()->scheduled_date->toDateString())->toBe('2027-03-01');
});

test('saving a schedule creates no transfers: transfers are recorded when money moves', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));

    app(SaveAgreementInstallments::class)->handle($agreement, schedule(3));

    expect($agreement->installments()->count())->toBe(3)
        ->and(TransfersTracking::query()->count())->toBe(0);
});

test('the sequence must run 1 to n', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    $rows = schedule(2);
    $rows[1]['sequence'] = 4;

    expect(fn () => app(SaveAgreementInstallments::class)->handle($agreement, $rows))->toThrow(ValidationException::class);
});

test('removing an installment no transfer pays deletes it', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(3));

    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    expect($agreement->installments()->count())->toBe(2);
});

test('removing an installment a transfer pays is refused', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(3));

    TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'installment_id' => $agreement->installments()->where('sequence', 3)->value('id'),
    ]);

    try {
        app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['installments'][0])->toBe(__('funding_agreements.installment_has_transfer_data', ['sequence' => 3]));
    }

    expect($agreement->installments()->count())->toBe(3);
});

test('removing a middle row keeps every transfer on the installment it pays', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(3));
    $stored = $agreement->installments()->orderBy('sequence')->get();

    $third = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $stored[2]->id]);

    // The second row is deleted in the form; the third moves up to position 2.
    app(SaveAgreementInstallments::class)->handle($agreement, [
        ['id' => $stored[0]->id, 'sequence' => 1, 'amount' => '1000.00', 'currency' => 'USD', 'scheduled_date' => '2026-02-15'],
        ['id' => $stored[2]->id, 'sequence' => 2, 'amount' => '1000.00', 'currency' => 'USD', 'scheduled_date' => '2026-06-15'],
    ]);

    expect($agreement->installments()->pluck('id')->sort()->values()->all())->toBe([$stored[0]->id, $stored[2]->id])
        ->and($third->fresh()->installment_id)->toBe($stored[2]->id)
        ->and($stored[2]->fresh()->sequence)->toBe(2);
});

test('an id from another agreement is refused', function () {
    $agreement = termAgreement();
    $other = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($other, schedule(1));

    expect(fn () => app(SaveAgreementInstallments::class)->handle($agreement, [
        ['id' => $other->installments()->value('id'), 'sequence' => 1, 'amount' => '1000.00', 'currency' => 'USD', 'scheduled_date' => '2026-02-15'],
    ]))->toThrow(ValidationException::class);

    expect($other->installments()->value('amount'))->toBe('1000.00');
});

test('the same installment cannot occupy two positions in a schedule', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    $storedIds = $agreement->installments()->pluck('id')->all();
    $rows = schedule(2);
    $rows[0]['id'] = $storedIds[0];
    $rows[1]['id'] = (string) $storedIds[0];

    expect(fn () => app(SaveAgreementInstallments::class)->handle($agreement, $rows))->toThrow(ValidationException::class);

    expect($agreement->installments()->pluck('id')->all())->toBe($storedIds)
        ->and($agreement->installments()->pluck('sequence')->all())->toBe([1, 2]);
});

test('editing an installment a transfer pays keeps the transfer as it was', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
    $transfer = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $agreement->installments()->where('sequence', 1)->value('id'), 'payment_amount' => '1000.00']);

    $rows = schedule(2);
    $rows[0]['amount'] = '1500.00';
    app(SaveAgreementInstallments::class)->handle($agreement, $rows);

    expect($agreement->installments()->where('sequence', 1)->value('amount'))->toBe('1500.00')
        ->and($transfer->fresh()->payment_amount)->toBe('1000.00');
});

test('choosing a proposal shows its period and budget under Parties', function () {
    $user = userWithRole('Financial');
    $proposal = Proposal::factory()->running()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31', 'actual_date_begin' => null, 'actual_date_end' => null, 'extended_date_end' => null]);

    Livewire::actingAs($user)
        ->test('pages::funding-agreements.index')
        ->call('openAgreementCreate')
        ->set('agreementProposalId', (string) $proposal->id)
        ->assertSeeHtml('data-proposal-info')
        ->assertSee(CarbonImmutable::parse('2026-01-01')->translatedFormat(__('formats.date')))
        ->assertSee(CarbonImmutable::parse('2026-12-31')->translatedFormat(__('formats.date')));
});

test('a legacy agreement with manual transfers is saved without a schedule and its rows are untouched', function () {
    $agreement = termAgreement();
    $manual = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'payment_amount' => '700.00']);

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.index')
        ->call('openAgreementEdit', $agreement->id)
        ->set('budget', '3500.00')
        ->call('saveAgreement')
        ->assertHasNoErrors();

    expect($agreement->installments()->count())->toBe(0)
        ->and(TransfersTracking::query()->sole()->is($manual))->toBeTrue()
        ->and($manual->fresh()->source)->toBe('manual')
        ->and($manual->fresh()->payment_amount)->toBe('700.00');
});

test('FundingAgreementRecorded fires once after a successful save and never for a refused one', function () {
    $fired = [];
    Event::listen(FundingAgreementRecorded::class, function (FundingAgreementRecorded $event) use (&$fired): void {
        $fired[] = $event->proposalId;
    });
    $user = userWithRole('Financial');
    $approved = Proposal::factory()->running()->create();
    $concept = Proposal::factory()->create();

    Livewire::actingAs($user)->test('pages::funding-agreements.index')
        ->call('openAgreementCreate')->set('agreementProposalId', (string) $concept->id)->set('budget', '10')->call('saveAgreement')
        ->assertHasErrors(['agreementProposalId']);

    expect($fired)->toBe([]);

    Livewire::actingAs($user)->test('pages::funding-agreements.index')
        ->call('openAgreementCreate')->set('agreementProposalId', (string) $approved->id)->set('budget', '10')->call('saveAgreement')
        ->assertHasNoErrors();

    expect($fired)->toBe([$approved->id]);
});

test('a schedule can be kept on a self-funded agreement but never produces transfers', function () {
    $internal = Donor::factory()->create(['is_internal' => true]);
    $proposal = Proposal::factory()->running()->create(['donor_id' => $internal->id, 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $agreement = DonorProposal::factory()->create(['proposal_id' => $proposal->id]);
    $this->actingAs(userWithRole('Financial'));

    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    expect($agreement->installments()->count())->toBe(2)
        ->and(TransfersTracking::query()->count())->toBe(0);
});

/**
 * The agreement page as a Livewire component, for the installment row actions.
 */
function installmentPage(DonorProposal $agreement, ?User $user = null): Testable
{
    return Livewire::actingAs($user ?? userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement]);
}

test('the agreement form no longer edits installments', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.index')
        ->call('openAgreementEdit', $agreement->id)
        ->assertDontSeeHtml('data-installments-editor')
        ->set('budget', '2500.00')
        ->call('saveAgreement')
        ->assertHasNoErrors();

    expect($agreement->installments()->count())->toBe(2)
        ->and($agreement->fresh()->budget)->toBe('2500.00');
});

test('an installment is added from the agreement page and numbered by date', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));

    installmentPage($agreement)
        ->assertSeeHtml('data-test="add-installment"')
        ->call('openInstallmentCreate')
        ->set('installmentDate', '2026-01-10')
        ->set('installmentAmount', '500')
        ->call('saveInstallment')
        ->assertHasNoErrors()
        ->assertSet('showInstallmentModal', false);

    $stored = $agreement->installments()->orderBy('sequence')->get();

    expect($stored->map(fn ($installment) => $installment->scheduled_date->toDateString())->all())->toBe(['2026-01-10', '2026-02-15', '2026-04-15'])
        ->and($stored->first()->amount)->toBe('500.00')
        ->and($stored->first()->currency->value)->toBe('USD');
});

test('editing one installment changes only that row and keeps its transfers', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
    $first = $agreement->installments()->where('sequence', 1)->sole();
    $transfer = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $first->id]);

    installmentPage($agreement)
        ->call('openInstallmentEdit', $first->id)
        ->assertSet('installmentDate', '2026-02-15')
        ->assertSeeHtml('data-installment-paid')
        ->set('installmentDate', '2026-05-01')
        ->set('installmentAmount', '1200')
        ->call('saveInstallment')
        ->assertHasNoErrors();

    $first->refresh();

    expect($first->scheduled_date->toDateString())->toBe('2026-05-01')
        ->and($first->amount)->toBe('1200.00')
        ->and($first->sequence)->toBe(2)
        ->and($transfer->fresh()->installment_id)->toBe($first->id);
});

test('an installment with a bad date or amount is refused in the form', function () {
    $agreement = termAgreement();

    installmentPage($agreement)
        ->call('openInstallmentCreate')
        ->set('installmentDate', '')
        ->set('installmentAmount', '0')
        ->call('saveInstallment')
        ->assertHasErrors(['installmentDate', 'installmentAmount']);

    expect($agreement->installments()->count())->toBe(0);
});

test('an unpaid installment is deleted after confirming, the last one too', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
    [$first, $second] = $agreement->installments()->orderBy('sequence')->get()->all();

    $page = installmentPage($agreement)
        ->call('confirmInstallmentDelete', $first->id)
        ->assertSet('showInstallmentDeleteModal', true)
        ->call('deleteInstallment');

    expect($agreement->installments()->sole()->is($second))->toBeTrue()
        ->and($second->fresh()->sequence)->toBe(1);

    $page->call('confirmInstallmentDelete', $second->id)->call('deleteInstallment');

    expect($agreement->installments()->count())->toBe(0);
});

test('an installment a transfer pays shows a disabled delete and cannot be deleted', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(2));
    $paid = $agreement->installments()->where('sequence', 1)->sole();
    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $paid->id]);

    installmentPage($agreement)
        ->assertSeeHtml('data-installment-delete-blocked="'.$paid->id.'"')
        ->assertDontSeeHtml('data-test="delete-installment-'.$paid->id.'"')
        ->call('confirmInstallmentDelete', $paid->id)
        ->call('deleteInstallment');

    expect($paid->fresh())->not->toBeNull();
});

test('a user without update rights sees no installment actions and cannot use them', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, schedule(1));
    $viewer = User::factory()->role('Managers')->create()->givePermissionTo('funding-agreements.view');

    installmentPage($agreement, $viewer)
        ->assertDontSeeHtml('data-test="add-installment"')
        ->assertDontSeeHtml('data-test="edit-installment-')
        ->call('openInstallmentCreate')
        ->assertForbidden();
});

test('the installments table shows five rows a page', function () {
    $agreement = termAgreement();
    $this->actingAs(userWithRole('Financial'));
    app(SaveAgreementInstallments::class)->handle($agreement, collect(range(1, 7))->map(fn (int $sequence): array => [
        'sequence' => $sequence, 'amount' => '100.00', 'currency' => 'USD', 'scheduled_date' => sprintf('2026-%02d-01', $sequence),
    ])->all());

    $page = installmentPage($agreement)->assertSeeHtml('data-installments-pager');

    expect($page->instance()->installmentPage->count())->toBe(5)
        ->and($page->instance()->installmentPage->total())->toBe(7);

    $page->call('setPage', 2, 'installments')->assertSet('installmentsPage', 2);

    expect($page->instance()->installmentPage->count())->toBe(2);

    $opened = Livewire::withQueryParams(['installments' => 2])
        ->actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement]);

    expect($opened->instance()->installmentPage->currentPage())->toBe(2);
});

test('the transfers table on the agreement page shows five rows a page', function () {
    $agreement = termAgreement();
    TransfersTracking::factory()->count(7)->create(['donor_proposal_id' => $agreement->id]);

    $page = installmentPage($agreement)->assertSeeHtml('data-transfers-pager');

    expect($page->instance()->transferPage->count())->toBe(5)
        ->and($page->instance()->transferPage->total())->toBe(7);

    $page->call('setPage', 2, 'transfers')->assertSet('transfersPage', 2);

    expect($page->instance()->transferPage->count())->toBe(2);

    $opened = Livewire::withQueryParams(['transfers' => 2])
        ->actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement]);

    expect($opened->instance()->transferPage->currentPage())->toBe(2);
});
