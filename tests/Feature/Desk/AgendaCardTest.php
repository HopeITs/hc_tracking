<?php

use App\Enums\ArStatus;
use App\Enums\Currency;
use App\Enums\MonthlyReportStatus;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\MonthlyReport;
use App\Models\Task;
use App\Models\TransfersTracking;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-09-16 09:00:00');
});

test('the finance agenda shows the outstanding installment once after a partial payment', function () {
    $finance = userWithRole('Financial', insertHrEmployee());
    $agreement = DonorProposal::factory()->create(['currency' => Currency::Usd]);
    $installment = FundingAgreementInstallment::factory()->for($agreement, 'agreement')->create([
        'amount' => '1000.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-09-18',
    ]);
    $transfer = TransfersTracking::factory()->for($agreement, 'donorProposal')->create([
        'installment_id' => $installment->id, 'ar_status' => ArStatus::Pending, 'payment_amount' => '250.00',
        'amount_transfered_currency' => Currency::Usd, 'scheduled_date' => '2026-09-18', 'transfer_date' => '2026-09-15',
    ]);
    $unsent = TransfersTracking::factory()->for($agreement, 'donorProposal')->create([
        'installment_id' => $installment->id, 'ar_status' => ArStatus::Pending, 'payment_amount' => '750.00',
        'amount_transfered_currency' => Currency::Usd, 'scheduled_date' => '2026-09-18', 'transfer_date' => null,
    ]);

    $events = Livewire::actingAs($finance)->test('desk.panels.coming', ['size' => 'L'])->instance()->events->keyBy('key');

    expect($events)->toHaveKeys(['installment-'.$installment->id, 'transfer-'.$transfer->id])
        ->not->toHaveKey('transfer-'.$unsent->id)
        ->and($events['installment-'.$installment->id]['title'])->toContain('750 USD');
});

test('my agenda merges my tasks and monthly report deadlines, grouped by when', function () {
    $me = userWithRole('Managers', insertHrEmployee());
    $row = placeRowFrom(['name' => 'Aleppo Wells', 'user_id' => $me->employee_id]);

    Activity::withoutRecording(function () use ($me, $row): void {
        $task = Task::factory()->create(['title' => 'Call the contractor', 'due_date' => '2026-09-16', 'created_by' => $me->id, 'status' => TaskStatus::Todo]);
        Task::factory()->create(['title' => 'Not mine at all', 'due_date' => '2026-09-17']);
        MonthlyReport::factory()->create(['report_template_id' => templateAtRow($row)->id, 'period' => '2026-09-01', 'status' => MonthlyReportStatus::Draft]);
    });

    $card = Livewire::actingAs($me)->test('desk.panels.coming', ['size' => 'L']);

    expect($card->instance()->events->pluck('kind')->all())->toBe(['task', 'monthly-report'])
        ->and($card->instance()->groupOf(CarbonImmutable::parse('2026-09-16')))->toBe('today')
        ->and($card->instance()->groupOf(CarbonImmutable::parse('2026-09-25')))->toBe('later');

    $card->assertSeeInOrder([__('desk.agenda_group.today'), 'Call the contractor'])
        ->assertDontSee('Not mine at all')
        ->set('facets', ['type' => __('desk.kind.monthly-report')])
        ->assertDontSee('Call the contractor');
});

test('a draft for a month after its center stopped is not due on my agenda', function () {
    $me = userWithRole('Managers', insertHrEmployee());
    $row = placeRowFrom(['name' => 'Aleppo Wells', 'user_id' => $me->employee_id]);

    Activity::withoutRecording(function () use ($row): void {
        MonthlyReport::factory()->create(['report_template_id' => templateAtRow($row)->id, 'period' => '2026-09-01', 'status' => MonthlyReportStatus::Draft]);
    });
    $kinds = fn (): array => Livewire::actingAs($me)->test('desk.panels.coming', ['size' => 'L'])->instance()->events->pluck('kind')->all();

    $row->centers()->update(['stopped_on' => '2026-08-31', 'stopped_reason' => 'Moved to another proposal']);
    expect($kinds())->not->toContain('monthly-report');

    $row->centers()->update(['stopped_on' => '2026-09-10']);
    expect($kinds())->toContain('monthly-report');
});

test('picking a day in the load strip narrows the list to it, and the month view never pages', function () {
    $me = userWithRole('Managers', insertHrEmployee());

    Activity::withoutRecording(function () use ($me): void {
        Task::factory()->create(['title' => 'Today thing', 'due_date' => '2026-09-16', 'created_by' => $me->id]);
        Task::factory()->create(['title' => 'Friday thing', 'due_date' => '2026-09-18', 'created_by' => $me->id]);
    });

    Livewire::actingAs($me)->test('desk.panels.coming', ['size' => 'M'])
        ->call('pickDay', '2026-09-18')
        ->assertSee('Friday thing')
        ->assertDontSee('Today thing')
        ->call('setView', 'month')
        ->assertSeeHtml('class="dk-mcal"');
});

test('the agenda offers a filter by what its tasks belong to and clears it on request', function () {
    $manager = userWithRole('Managers', insertHrEmployee());
    $alpha = placeRowFrom(['name' => 'Alpha Wells']);
    $beta = placeRowFrom(['name' => 'Beta Clinic']);
    Task::factory()->create([
        'source_type' => 'proposal_location', 'source_id' => $alpha->id, 'created_by' => $manager->id,
        'title' => 'Call Alpha contractor', 'due_date' => '2026-09-16', 'status' => TaskStatus::Todo,
    ]);
    Task::factory()->create([
        'source_type' => 'proposal_location', 'source_id' => $beta->id, 'created_by' => $manager->id,
        'title' => 'Call Beta contractor', 'due_date' => '2026-09-17', 'status' => TaskStatus::Todo,
    ]);

    Livewire::actingAs($manager)->test('desk.panels.coming', ['size' => 'L'])
        ->assertSeeHtml('data-panel-filter')
        ->assertSee('Call Alpha contractor')
        ->assertSee('Call Beta contractor')
        ->call('applyFilters', ['facets.source' => $alpha->label()])
        ->assertSee('Call Alpha contractor')
        ->assertDontSee('Call Beta contractor')
        ->call('clearFilters')
        ->assertSee('Call Beta contractor');
});
