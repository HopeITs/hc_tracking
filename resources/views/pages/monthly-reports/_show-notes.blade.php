{{--
    The program manager's part of an approved report (two-step approval,
    Rami's answers 2026-12-04): whether he saw it, his notes, and the note
    form for him. Notes change nothing in the report; the MEAL officer, the
    MEAL Manager and the center are told. Included by ⚡show.blade.php.
--}}
@use('App\Enums\MonthlyReportStatus')

@php
    $reportNotes = $report->status === MonthlyReportStatus::Validated ? $report->notes()->with('author')->get() : collect();
    $pmSeenBy = $report->program_manager_seen_by === null ? null : \App\Models\User::query()->find($report->program_manager_seen_by);
@endphp

@if ($report->status === MonthlyReportStatus::Validated && ($reportNotes->isNotEmpty() || $abilities['addNote'] || $report->program_manager_seen_at !== null))
    <section class="mrp-card flex flex-col gap-3" aria-labelledby="monthly-report-notes-heading" data-program-manager-notes>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="monthly-report-notes-heading" class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('monthly_reports.approval.notes_heading') }}</h2>
            @if ($report->program_manager_seen_at !== null)
                <span class="inline-flex items-center gap-1.5 rounded-full bg-secondary-soft px-2.5 py-1 text-xs font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" data-pm-seen>
                    <flux:icon.eye variant="micro" class="size-3.5" aria-hidden="true" />
                    {{ __('monthly_reports.approval.pm_seen_on', ['name' => $pmSeenBy?->name ?? '', 'date' => $report->program_manager_seen_at->translatedFormat(__('formats.date'))]) }}
                </span>
            @endif
        </div>

        @forelse ($reportNotes as $note)
            <article class="flex flex-col gap-1 border-s-2 border-primary ps-3" wire:key="report-note-{{ $note->id }}" data-report-note="{{ $note->id }}">
                <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ $note->author?->name }} · {{ $note->created_at?->translatedFormat(__('formats.date')) }}</p>
                <p class="text-sm whitespace-pre-line text-secondary-dark dark:text-ink" dir="auto">{{ $note->body }}</p>
            </article>
        @empty
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('monthly_reports.approval.notes_empty') }}</p>
        @endforelse

        @if ($abilities['addNote'])
            <form wire:submit="addNote" class="flex flex-col gap-2" data-test="report-note-form">
                <x-ui.form-textarea :label="__('monthly_reports.approval.note_label')" wire:model="noteBody" rows="3" maxlength="2000" :help="__('monthly_reports.approval.note_help')" />
                @error('noteBody')
                    <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
                @enderror
                <x-ui.button type="submit" tone="primary" size="sm" icon="chat-bubble-left" class="self-start" wire:target="addNote" wire:loading.attr="disabled" data-test="add-note-button">{{ __('monthly_reports.approval.note_add') }}</x-ui.button>
            </form>
        @endif
    </section>
@endif
