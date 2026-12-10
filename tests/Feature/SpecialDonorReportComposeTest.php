<?php

use App\Actions\DonorReports\ComposeSpecialDonorReport;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\MonthlyReportAnswer;
use App\Models\Program;
use App\Models\User;
use App\Support\SpecialDonorReports;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
| Special donor reports (2026-12-09): what the builder offers (programs with
| Active proposals, their proposals, the months) and the composed v2
| snapshot, refused on the server for anything the page would grey out.
*/

beforeEach(function () {
    $this->travelTo('2026-12-09 10:00:00');
    $this->user = userWithRole('Public Relations Manager');
    $this->meal = Activity::withoutRecording(fn (): User => User::factory()->create());
    $this->meal->givePermissionTo(['reports.aggregate', 'proposals.view']);
    $this->program = Program::factory()->create(['name_en' => 'Protection']);
    $this->donor = Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['is_internal' => false]));
});

/**
 * @param  list<int>  $ids
 * @param  array<string, mixed>  $settings
 * @return array<string, mixed>
 */
function composeSpecial(User $user, int $programId, array $ids, string $from = '2026-01', string $to = '2026-03', array $settings = []): array
{
    return app(ComposeSpecialDonorReport::class)->handle($user, $programId, $ids, $from, $to, ['parts' => ['indicators', 'narratives', 'files', 'finance'], ...$settings]);
}

test('programs list counts only Active proposals', function () {
    specialReportProposal($this->program, $this->donor);
    $approvedOnly = Program::factory()->create(['name_en' => 'Health']);
    specialReportProposal($approvedOnly, $this->donor, ['status' => ProposalStatus::Approved]);

    $programs = SpecialDonorReports::programs($this->user)->keyBy('id');

    expect($programs[$this->program->id]['active'])->toBe(1)
        ->and($programs[$approvedOnly->id]['active'])->toBe(0);
});

test('a proposal without an agreement or grant dates is listed as blocked', function () {
    $noAgreement = specialReportProposal($this->program, withAgreement: false)['proposal'];
    $ready = specialReportProposal($this->program, $this->donor)['proposal'];

    $rows = SpecialDonorReports::proposals($this->user, $this->program->id)->keyBy(fn (array $row): int => $row['proposal']->id);

    expect($rows[$noAgreement->id]['blocked'])->toBe('special.blocked.no_agreement')
        ->and($rows[$ready->id]['blocked'])->toBeNull();
});

test('the window runs from the earliest start to the last finished month', function () {
    $a = specialReportProposal($this->program, $this->donor, ['actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-06-30'])['proposal'];
    $b = specialReportProposal($this->program, $this->donor, ['actual_date_begin' => '2026-03-01', 'actual_date_end' => '2027-02-28'])['proposal'];

    expect(SpecialDonorReports::window(collect([$a, $b])))->toBe(['start' => '2026-01', 'end' => '2026-11']);
});

test('the server refuses what the page greys out', function (Closure $build, string $key, string $message) {
    [$programId, $ids, $from] = $build->call($this);

    expect(fn () => composeSpecial($this->user, $programId, $ids, $from))
        ->toThrow(fn (ValidationException $error) => expect($error->errors())->toHaveKey($key)
            ->and($error->errors()[$key][0])->toContain(Str::after(__($message, ['name' => '']), '”')));
})->with([
    'another donor' => [function () {
        $a = specialReportProposal($this->program, $this->donor)['proposal'];
        $b = specialReportProposal($this->program)['proposal'];

        return [$this->program->id, [$a->id, $b->id], '2026-01'];
    }, 'proposalIds', 'donor_reports.special.other_donor'],
    'not in the program' => [function () {
        $other = specialReportProposal(Program::factory()->create(), $this->donor)['proposal'];

        return [$this->program->id, [$other->id], '2026-01'];
    }, 'proposalIds', 'donor_reports.special.proposal_not_eligible'],
    'not Active' => [function () {
        $approved = specialReportProposal($this->program, $this->donor, ['status' => ProposalStatus::Approved])['proposal'];

        return [$this->program->id, [$approved->id], '2026-01'];
    }, 'proposalIds', 'donor_reports.special.proposal_not_eligible'],
    'before the grant' => [function () {
        $a = specialReportProposal($this->program, $this->donor)['proposal'];

        return [$this->program->id, [$a->id], '2025-12'];
    }, 'fromMonth', 'donor_reports.special.months_outside'],
    'nothing ticked' => [fn () => [$this->program->id, [], '2026-01'], 'proposalIds', 'donor_reports.special.choose_proposal'],
]);

test('the refusal names a proposal the person can see', function () {
    $approved = specialReportProposal($this->program, $this->donor, ['status' => ProposalStatus::Approved, 'name' => 'Winter kits'])['proposal'];

    expect(fn () => composeSpecial($this->user, $this->program->id, [$approved->id]))
        ->toThrow(ValidationException::class, '“Winter kits”');
});

test('an invisible proposal is refused', function () {
    $outsider = Activity::withoutRecording(fn (): User => User::factory()->create());
    $outsider->givePermissionTo(['reports.aggregate']);
    $a = specialReportProposal($this->program, $this->donor)['proposal'];

    expect(fn () => composeSpecial($outsider, $this->program->id, [$a->id]))->toThrow(ValidationException::class);
});

test('no part switched on is refused', function () {
    $a = specialReportProposal($this->program, $this->donor)['proposal'];

    expect(fn () => composeSpecial($this->user, $this->program->id, [$a->id], settings: ['parts' => []]))
        ->toThrow(ValidationException::class, __('donor_reports.special.choose_part'));
});

test('one block per proposal, on the program centers only', function () {
    $a = specialReportProposal($this->program, $this->donor);
    $b = specialReportProposal($this->program, $this->donor);
    donorReportCenter($a['proposal'], program: Program::factory()->create());

    $snapshot = composeSpecial($this->user, $this->program->id, [$a['proposal']->id, $b['proposal']->id]);

    expect($snapshot['schema_version'])->toBe(2)
        ->and($snapshot['program']['id'])->toBe($this->program->id)
        ->and(collect($snapshot['proposals'])->pluck('header.proposal_id')->all())->toBe([$a['proposal']->id, $b['proposal']->id])
        ->and(collect($snapshot['proposals'][0]['centers'])->pluck('location_id')->all())->toBe([$a['center']->id])
        ->and($snapshot['proposals'][0]['indicators'][0]['period']['value'])->toEqual(10.0)
        ->and($snapshot['proposals'][0]['available']['indicators'])->toBe(1);
});

test('a range that misses one grant keeps that block empty', function () {
    $early = specialReportProposal($this->program, $this->donor);
    $late = specialReportProposal($this->program, $this->donor, ['actual_date_begin' => '2026-06-01', 'actual_date_end' => '2026-12-31'])['proposal'];

    $snapshot = composeSpecial($this->user, $this->program->id, [$early['proposal']->id, $late->id], '2026-01', '2026-03');
    $lateBlock = $snapshot['proposals'][1];

    expect($lateBlock['period']['months'])->toBe([])
        ->and($lateBlock['outside_grant'])->toBeTrue()
        ->and($lateBlock['completeness']['has_validated_data'])->toBeFalse()
        ->and($snapshot['proposals'][0]['completeness']['has_validated_data'])->toBeTrue();
});

test('hidden indicators and centers are left out', function () {
    $a = specialReportProposal($this->program, $this->donor);
    $second = donorReportCenter($a['proposal'], program: $this->program);
    $id = $a['proposal']->id;

    $snapshot = composeSpecial($this->user, $this->program->id, [$id], settings: [
        'parts' => ['indicators', 'narratives'],
        'hidden_indicators' => [$id => [$a['target']->indicator_id]],
        'hidden_centers' => [$id => [$second->id]],
    ]);
    $block = $snapshot['proposals'][0];

    expect($block['indicators'])->toBe([])
        ->and(collect($block['centers'])->pluck('location_id')->all())->toBe([$a['center']->id])
        ->and($block)->not->toHaveKey('files')
        ->and($snapshot['settings']['hidden_centers'])->toBe([$id => [$second->id]]);
});

test('narratives of the chosen months come through', function () {
    $a = specialReportProposal($this->program, $this->donor);
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => donorReportMonth($a['center'], '2026-01')->id, 'question_text' => 'Q1', 'answer' => 'Yes']);

    $block = composeSpecial($this->user, $this->program->id, [$a['proposal']->id])['proposals'][0];

    expect($block['narratives'])->toHaveCount(1)->and($block['available']['narratives'])->toBe(1);
});

test('only indicators with a figure in the chosen months are counted and shown', function () {
    $a = specialReportProposal($this->program, $this->donor)['proposal'];

    $withFigure = composeSpecial($this->user, $this->program->id, [$a->id], '2026-01', '2026-01')['proposals'][0];
    $without = composeSpecial($this->user, $this->program->id, [$a->id], '2026-02', '2026-03')['proposals'][0];

    expect($withFigure['available']['indicators'])->toBe(1)
        ->and($withFigure['indicators'])->toHaveCount(1)
        ->and($without['available']['indicators'])->toBe(0)
        ->and($without['indicators'])->toBe([])
        ->and($without['indicator_choices'])->toBe([]);
});

test('finance only for money holders', function () {
    $a = specialReportProposal($this->program, $this->donor)['proposal'];

    expect(composeSpecial($this->meal, $this->program->id, [$a->id])['proposals'][0])->not->toHaveKey('finance')
        ->and(composeSpecial($this->user, $this->program->id, [$a->id])['proposals'][0])->toHaveKey('finance');
});
