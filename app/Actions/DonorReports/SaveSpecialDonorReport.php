<?php

declare(strict_types=1);

namespace App\Actions\DonorReports;

use App\Enums\DonorReportType;
use App\Enums\ReportAudience;
use App\Enums\ReportingPeriod;
use App\Models\DonorReport;
use App\Models\HrEmployee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Save a special donor report (2026-12-09) as one frozen report for every
 * ticked proposal, tracked like any donor report.
 *
 * - `donor_proposal_id` is the first ticked proposal's agreement (all share
 *   one donor); the pivot lists every agreement in tick order.
 * - A new `series` per save, so it is never a version of a regular report.
 * - Stored as narrative, custom period; a responsible person is required.
 * - Eligibility is checked again under the agreement lock.
 */
final class SaveSpecialDonorReport
{
    public function __construct(private readonly ComposeSpecialDonorReport $composer) {}

    /**
     * @param  array<string, mixed>  $input  programId, proposalIds, fromMonth, toMonth, settings, title, audience, dueOn, responsibleEmployeeId, notes
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): DonorReport
    {
        Gate::forUser($actor)->authorize('reports.aggregate');

        $data = $this->validated($input);
        $compose = fn (): array => $this->composer->handle($actor, (int) $data['programId'], $data['proposalIds'], $data['fromMonth'], $data['toMonth'], $data['settings'] ?? []);
        $snapshot = $compose();

        if (collect($snapshot['proposals'])->contains(fn (array $block): bool => ($block['centers_chosen'] ?? 1) === 0)) {
            throw ValidationException::withMessages(['hiddenCenters' => __('donor_reports.special.no_centers')]);
        }

        $leadAgreementId = (int) $snapshot['proposals'][0]['header']['agreement_id'];
        $agreementIds = array_values(array_map(fn (array $block): int => (int) $block['header']['agreement_id'], $snapshot['proposals']));
        $start = CarbonImmutable::parse($snapshot['period']['start']);
        $end = CarbonImmutable::parse($snapshot['period']['end']);

        return DB::transaction(function () use ($data, $snapshot, $compose, $leadAgreementId, $agreementIds, $start, $end): DonorReport {
            $report = SaveDonorReportSnapshot::insertNextVersion($leadAgreementId, [
                'program_id' => (int) $data['programId'],
                'series' => (string) Str::uuid(),
                'title' => filled($data['title'] ?? null) ? trim((string) $data['title']) : __('donor_reports.special.default_title', [
                    'donor' => $snapshot['proposals'][0]['header']['donor_name'],
                    'period' => $start->translatedFormat('M Y').' – '.$end->translatedFormat('M Y'),
                ]),
                'type' => DonorReportType::Narrative,
                'audience' => ReportAudience::from($data['audience']),
                'period_type' => ReportingPeriod::Custom,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'due_on' => $data['dueOn'],
                'snapshot' => $snapshot,
                'responsible_employee_id' => (int) $data['responsibleEmployeeId'],
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
            ], fn () => $compose());

            self::attachAgreements($report, $agreementIds);

            return $report->fresh();
        });
    }

    /**
     * @param  list<int>  $agreementIds  in tick order, the lead first
     */
    public static function attachAgreements(DonorReport $report, array $agreementIds): void
    {
        $rows = [];

        foreach (array_values(array_unique($agreementIds)) as $sort => $agreementId) {
            $rows[$agreementId] = ['sort' => $sort];
        }

        $report->agreements()->attach($rows);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $input): array
    {
        return Validator::make($input, [
            'programId' => ['required', 'integer'],
            'proposalIds' => ['present', 'array'],
            'proposalIds.*' => ['integer'],
            'fromMonth' => ['required', 'date_format:Y-m'],
            'toMonth' => ['required', 'date_format:Y-m'],
            'settings' => ['nullable', 'array'],
            'title' => ['nullable', 'string', 'max:255'],
            'audience' => ['required', Rule::enum(ReportAudience::class)],
            'dueOn' => ['required', 'date'],
            'responsibleEmployeeId' => ['required', 'integer', Rule::exists(HrEmployee::class, 'id')->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'responsibleEmployeeId.required' => __('donor_reports.special.responsible_required'),
            'responsibleEmployeeId.exists' => __('donor_reports.responsible_inactive'),
        ])->validate();
    }
}
