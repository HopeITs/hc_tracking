{{-- The sticky bar of ⚡show.blade.php: save state and the one main action of this viewer (Submit, the MEAL officer's approval, or the final approval) with why it is blocked. --}}
@php
    $submitBlocker = $this->submitBlocker;
    $validateBlocked = $this->pendingMealLines > 0;
    $saveTargets = 'figures,activityEntries,answers,beneficiaries,fieldValues,riskHappened,updatesRisks,saveFile,deleteFile';
    // The inputs saved when left (wire:model.live.blur): "Unsaved changes" while one is being typed in.
    $typedTargets = 'figures,activityEntries,answers,beneficiaries,fieldValues';
    // No MEAL officer is a hard stop only the MEAL Manager can lift: said in red. A month not over yet is only a wait.
    $blockerIsError = $submitBlocker !== null && $submitBlocker === __('monthly_reports.approval.no_officer');
    // A helper who fills but may not press Send is told who does (Task 2.5).
    $sendNoteName = $abilities['update'] && ! $abilities['submit'] ? app(\App\Support\MonthlyReportPreparers::class)->mainFiller($report->template)?->name : null;
@endphp

@if ($abilities['submit'] || $abilities['validate'] || $abilities['approveAsOfficer'] || $sendNoteName !== null)
    <div class="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 border-t border-secondary-soft bg-white/95 py-3 backdrop-blur dark:border-line dark:bg-surface-0/95">
        {{-- The save state only means something to someone who can change the page: the preparer, or a validator with MEAL lines to fill. A validator reading a locked report saw "Saved" for work they never did. --}}
        @if ($abilities['submit'] || $isEditable)
            <p class="flex items-center gap-1.5 text-sm text-secondary-medium dark:text-ink-muted" aria-live="polite" data-save-state>
                <span wire:loading wire:target="{{ $saveTargets }}">{{ __('monthly_reports.saving') }}</span>
                <span wire:dirty wire:target="{{ $typedTargets }}">
                    <span wire:loading.remove wire:target="{{ $saveTargets }}">{{ __('monthly_reports.unsaved_changes') }}</span>
                </span>
                <span wire:dirty.remove wire:target="{{ $typedTargets }}">
                    <span wire:loading.remove wire:target="{{ $saveTargets }}">
                        {{-- A refused Submit/approval ("workflow") shows its reason in its dialog, not on a field, so it is not "highlighted". --}}
                        {{ array_diff($errors->keys(), ['workflow']) !== [] ? __('monthly_reports.save_needs_attention') : __('monthly_reports.saved') }}
                    </span>
                </span>
            </p>
        @else
            <span aria-hidden="true"></span>
        @endif

        <div class="flex flex-wrap items-center justify-end gap-3">
            @if ($sendNoteName !== null)
                <p class="flex items-center gap-1.5 text-sm text-secondary-medium dark:text-ink-muted" data-send-note>
                    <flux:icon.lock-closed variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                    {{ __('monthly_reports.only_main_filler_sends', ['name' => $sendNoteName]) }}
                </p>
            @endif

            @if ($abilities['submit'])
                @if ($submitBlocker !== null)
                    <p @class(['flex items-center gap-1.5 text-sm', 'font-semibold text-status-critical' => $blockerIsError, 'text-secondary-medium dark:text-ink-muted' => ! $blockerIsError]) data-submit-blocked>
                        <flux:icon.lock-closed variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                        {{ $submitBlocker }}
                    </p>
                @endif
                <span data-monthly-report-submit>
                    <x-ui.button
                        tone="primary"
                        icon="paper-airplane"
                        class="rtl:[&_svg]:-scale-x-100"
                        wire:click="openSubmitModal"
                        wire:loading.attr="disabled"
                        wire:target="{{ $saveTargets }},openSubmitModal"
                        :disabled="$submitBlocker !== null"
                        data-test="submit-button"
                    >{{ __('monthly_reports.submit') }}</x-ui.button>
                </span>
            @endif

            @if ($abilities['approveAsOfficer'])
                @if ($validateBlocked)
                    <p class="flex items-center gap-1.5 text-sm text-secondary-medium dark:text-ink-muted" data-validate-blocked>
                        <flux:icon.lock-closed variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                        {{ __('monthly_reports.meal_lines_pending') }}
                    </p>
                @endif
                <span data-monthly-report-officer-approve>
                    <x-ui.button
                        tone="primary"
                        icon="check"
                        wire:click="openOfficerApproveModal"
                        wire:loading.attr="disabled"
                        wire:target="{{ $saveTargets }},openOfficerApproveModal"
                        :disabled="$validateBlocked"
                        data-test="officer-approve-button"
                    >{{ __('monthly_reports.approval.officer_approve') }}</x-ui.button>
                </span>
            @endif

            @if ($abilities['validate'])
                @if ($validateBlocked && $report->officer_approved_at === null)
                    <p class="flex items-center gap-1.5 text-sm text-secondary-medium dark:text-ink-muted" data-validate-blocked>
                        <flux:icon.lock-closed variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                        {{ __('monthly_reports.meal_lines_pending') }}
                    </p>
                @endif
                <span data-monthly-report-validate>
                    <x-ui.button
                        tone="primary"
                        icon="check-badge"
                        wire:click="openValidateModal"
                        wire:loading.attr="disabled"
                        wire:target="{{ $saveTargets }},openValidateModal"
                        :disabled="$validateBlocked && $report->officer_approved_at === null"
                        data-test="validate-button"
                    >{{ $report->officer_approved_at !== null ? __('monthly_reports.approval.final_approve') : __('monthly_reports.validate') }}</x-ui.button>
                </span>
            @endif
        </div>
    </div>
@endif
