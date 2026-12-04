{{-- The workflow strip of ⚡show.blade.php: the MEAL Manager's return note while the report is back with the officer, then the secondary actions this viewer may take now (return to the center or to the officer, the program manager's Seen…). Submit and Validate live in _show-actionbar; the reopen requests sit in _show-aside. --}}
@use('App\Enums\MonthlyReportStatus')
@use('App\Enums\ReopenRequestStatus')

@php
    $hasPendingRequest = $report->reopenRequests->contains('status', ReopenRequestStatus::Pending);
    $showsActions = $abilities['return'] || $abilities['returnToOfficer'] || $abilities['update']
        || ($abilities['requestReopen'] && ! $hasPendingRequest) || $this->decidableRequest !== null
        || ($abilities['markSeen'] && $report->seen_by_meal_at === null) || $abilities['markSeenAsProgramManager'] || $abilities['delete'];
    // The MEAL Manager's last return note, shown while the report is back with the officer (two-step approval).
    $managerNote = $report->status === MonthlyReportStatus::Submitted && $report->officer_approved_at === null && $report->manager_returned_at !== null
        ? $report->manager_return_reason
        : null;
@endphp

@if ($managerNote !== null && ($abilities['fillMealLines'] || $abilities['return'] || $abilities['approveAsOfficer']))
    <div class="flex items-start gap-3 rounded-xl border-2 border-primary bg-white p-3.5 dark:bg-surface-1" role="status" data-manager-return-note>
        <flux:icon.arrow-uturn-left class="mt-0.5 size-5 shrink-0 text-primary rtl:-scale-x-100" aria-hidden="true" />
        <div class="min-w-0">
            <p class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('monthly_reports.approval.returned_to_you', ['date' => $report->manager_returned_at->translatedFormat(__('formats.date'))]) }}</p>
            <p class="mt-1 text-sm text-secondary-dark dark:text-ink" dir="auto">{{ $managerNote }}</p>
            <p class="mt-1 text-xs text-secondary-medium dark:text-ink-muted">{{ __('monthly_reports.approval.returned_to_you_help') }}</p>
        </div>
    </div>
@endif

@if ($showsActions)
    <div class="mrp-actions flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2">
            @if ($abilities['return'])
                <x-ui.button icon="arrow-uturn-left" class="rtl:[&_svg]:-scale-x-100" wire:click="openReturnModal" data-test="return-button">{{ __('monthly_reports.approval.return_to_center') }}</x-ui.button>
            @endif

            @if ($abilities['returnToOfficer'])
                <x-ui.button icon="arrow-uturn-left" class="rtl:[&_svg]:-scale-x-100" wire:click="openReturnToOfficerModal" data-test="return-to-officer-button">{{ __('monthly_reports.approval.return_to_officer') }}</x-ui.button>
            @endif

            @if ($abilities['markSeenAsProgramManager'])
                <x-ui.button icon="eye" wire:click="markSeenAsProgramManager" wire:loading.attr="disabled" wire:target="markSeenAsProgramManager" data-test="pm-seen-button">{{ __('monthly_reports.approval.pm_seen') }}</x-ui.button>
            @endif

            @if ($abilities['requestReopen'] && ! $hasPendingRequest)
                <x-ui.button icon="lock-open" wire:click="openReopenModal" data-test="reopen-button">{{ __('monthly_reports.request_reopen') }}</x-ui.button>
            @endif

            @if ($this->decidableRequest !== null)
                <x-ui.button tone="primary" icon="scale" wire:click="openDecisionModal({{ $this->decidableRequest->id }})" data-test="decide-button">{{ __('monthly_reports.decide_reopen') }}</x-ui.button>
            @endif

            @if ($abilities['markSeen'] && $report->seen_by_meal_at === null)
                <x-ui.button icon="eye" wire:click="markSeen" wire:loading.attr="disabled" wire:target="markSeen" data-test="mark-seen-button">{{ __('monthly_reports.mark_seen') }}</x-ui.button>
            @endif

            @if ($abilities['update'])
                <x-ui.button icon="arrow-path" wire:click="refreshLines" wire:loading.attr="disabled" wire:target="refreshLines" data-test="refresh-lines-button">{{ __('monthly_reports.refresh_lines') }}</x-ui.button>
            @endif

            @if ($abilities['delete'])
                <x-ui.button tone="ghost" icon="trash" class="ms-auto" wire:click="openDeleteModal" data-test="delete-button">{{ __('monthly_reports.delete_draft') }}</x-ui.button>
            @endif
        </div>

        @error('workflow')
            <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    </div>
@endif
