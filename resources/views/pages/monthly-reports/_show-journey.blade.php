{{--
    Where the report is, as four steps (two-step approval, Rami's answers
    2026-12-04): prepared, sent (or returned), approved by the MEAL officer,
    final approval by the MEAL Manager, each with who and when. The step the report waits on is
    outlined; a reached step is filled. Included by ⚡show.blade.php.
--}}
@use('App\Enums\MonthlyReportStatus')

@php
    $journeyDate = fn (?\Carbon\CarbonInterface $moment): ?string => $moment?->translatedFormat(__('formats.date'));
    $isReturned = $report->status === MonthlyReportStatus::Draft && $report->returned_at !== null;
    $officerApprover = $report->officer_approved_by === null ? null : \App\Models\User::query()->find($report->officer_approved_by);
    $journey = [
        [
            'key' => 'prepared',
            'title' => __('monthly_reports.step_prepared'),
            'sub' => $report->preparer?->name ?? __('monthly_reports.step_not_started'),
            'reached' => $report->preparer !== null || $report->status !== MonthlyReportStatus::Draft,
            'current' => $report->status === MonthlyReportStatus::Draft && ! $isReturned,
        ],
        [
            'key' => 'submitted',
            'title' => $isReturned ? __('monthly_reports.step_returned') : __('monthly_reports.step_submitted'),
            'sub' => match (true) {
                $isReturned => __('monthly_reports.step_returned_on', ['date' => $journeyDate($report->returned_at)]),
                $report->submitted_at !== null => trim(($report->submitter?->name ?? '').' · '.$journeyDate($report->submitted_at), ' ·'),
                default => __('monthly_reports.step_not_yet'),
            },
            'reached' => $report->status !== MonthlyReportStatus::Draft,
            'current' => $isReturned,
        ],
        [
            'key' => 'officer',
            'title' => __('monthly_reports.approval.step_officer'),
            'sub' => match (true) {
                $report->officer_approved_at !== null => trim(($officerApprover?->name ?? '').' · '.$journeyDate($report->officer_approved_at), ' ·'),
                $report->status === MonthlyReportStatus::Validated => __('monthly_reports.approval.step_officer_in_final'),
                $report->status === MonthlyReportStatus::Submitted => __('monthly_reports.approval.step_waiting'),
                default => __('monthly_reports.step_not_yet'),
            },
            'reached' => $report->officer_approved_at !== null || $report->status === MonthlyReportStatus::Validated,
            'current' => $report->status === MonthlyReportStatus::Submitted && $report->officer_approved_at === null,
        ],
        [
            'key' => 'validated',
            'title' => __('monthly_reports.approval.step_manager'),
            'sub' => $report->validated_at !== null
                ? trim(($report->validator?->name ?? '').' · '.$journeyDate($report->validated_at), ' ·')
                : __('monthly_reports.step_counts_once_validated'),
            'reached' => $report->status === MonthlyReportStatus::Validated,
            'current' => $report->status === MonthlyReportStatus::Validated || ($report->status === MonthlyReportStatus::Submitted && $report->officer_approved_at !== null),
        ],
    ];
@endphp

<ol class="mrp-journey" aria-label="{{ __('monthly_reports.journey_label') }}" data-journey>
    @foreach ($journey as $step)
        <li @class(['mrp-step', 'mrp-step-current' => $step['current'], 'mrp-step-reached' => $step['reached']]) data-journey-step="{{ $step['key'] }}" @if ($step['current']) aria-current="step" @endif>
            <span class="mrp-step-dot" aria-hidden="true">
                @if ($step['reached'] && ! $step['current'])
                    <flux:icon.check variant="micro" class="size-4" />
                @else
                    {{ $loop->iteration }}
                @endif
            </span>
            <span class="mrp-step-text">
                <b>{{ $step['title'] }}</b>
                <span dir="auto">{{ $step['sub'] }}</span>
            </span>
        </li>
    @endforeach
</ol>
