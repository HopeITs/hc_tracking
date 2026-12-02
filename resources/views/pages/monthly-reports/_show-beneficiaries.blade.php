{{-- The beneficiaries table on ⚡show.blade.php: "Beneficiaries" and "People reached this month" by sex, optionally by age group. The preparers fill it while the report is a draft; afterwards it is read only, and a report sent before the table existed (nothing saved) shows no table at all. Every row must be filled before submitting. --}}
@php
    $isDraftReport = $this->report->status === \App\Enums\MonthlyReportStatus::Draft;
    $beneficiariesEditable = $isDraftReport && $this->abilities['update'];
    $hasSavedBeneficiaries = collect($beneficiaries)->flatten()->contains(fn (mixed $figure): bool => $figure !== '' && $figure !== null);
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
@endphp

@if ($isDraftReport || $hasSavedBeneficiaries)
    <section aria-labelledby="monthly-report-beneficiaries-heading" class="flex flex-col gap-3" data-monthly-report-beneficiaries>
        <h2 id="monthly-report-beneficiaries-heading" class="mrp-h2">{{ __('monthly_reports.beneficiaries_heading') }}</h2>

        @if ($beneficiariesEditable)
            <p class="rounded-xl border-s-4 border-primary bg-secondary-soft/40 px-4 py-3 text-sm {{ $mutedText }} dark:bg-surface-2" data-beneficiaries-example>{{ __('monthly_reports.beneficiaries_example') }}</p>
        @endif

        <x-monthly-reports.beneficiaries-table :rows="$this->beneficiaryRows()" :values="$beneficiaries" :editable="$beneficiariesEditable" />
    </section>
@endif
