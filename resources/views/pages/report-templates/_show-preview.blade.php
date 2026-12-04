{{--
    The "Preview a month" tab: what the center would see in one month's report,
    read only. Expects $template. After the questions come the beneficiaries
    table, the extra fields and the supporting files (Task 2.7).
--}}
@php
    $preview = $this->monthPreview;
    $facts = $this->templateFacts;
@endphp

<section class="flex flex-col gap-4" data-test="template-preview" aria-labelledby="template-tab-preview">
    @if ($preview === null)
        <p class="rounded-xl border border-panel-border bg-white p-4 text-sm text-secondary-medium dark:bg-surface-1 dark:text-ink-muted">{{ __('report_templates.tabs.preview_no_window') }}</p>
    @else
        <div class="flex flex-wrap items-end gap-4">
            <label class="flex flex-col gap-1 text-sm font-semibold text-secondary-dark dark:text-ink">
                <span>{{ __('report_templates.tabs.preview_month') }}</span>
                <select wire:model.live="previewMonth" class="min-h-11 rounded-lg border border-secondary-light bg-white px-3 text-sm dark:border-line-strong dark:bg-surface-2 dark:text-ink" data-test="preview-month">
                    @foreach ($this->previewMonthOptions as $option)
                        <option value="{{ $option['key'] }}" @selected($option['key'] === $preview['month']->format('Y-m'))>{{ $option['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tabs.preview_hint') }}</p>
        </div>

        <div class="flex flex-col gap-1 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-header">
            <h2 class="text-lg font-bold text-secondary-dark dark:text-ink" dir="auto">{{ $facts['location'] ?? '' }}</h2>
            <p class="text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ collect([$facts['program'], $facts['governorate']])->filter()->implode(' · ') }}</p>
            <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ $preview['month']->translatedFormat('F Y') }} · {{ __('report_templates.tabs.preview_due', ['date' => $preview['due']->translatedFormat(__('formats.date'))]) }}</p>
        </div>

        <div class="flex flex-col gap-2 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-lines">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.preview_lines') }}</h3>
            @forelse ($preview['lines'] as $line)
                <div class="flex flex-col gap-1" wire:key="preview-line-{{ $line['id'] }}">
                    <span class="text-sm font-semibold" dir="auto">{{ $line['name'] }}</span>
                    <input type="text" disabled class="max-w-xs rounded-lg border border-secondary-light bg-secondary-soft/40 px-3 py-2 text-sm dark:border-line-strong dark:bg-surface-2" aria-label="{{ $line['name'] }}">
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tabs.preview_no_lines') }}</p>
            @endforelse

            @if ($preview['pending'] !== [])
                <div class="mt-2 rounded-lg bg-secondary-soft px-3 py-2 text-sm text-secondary-dark dark:bg-surface-2 dark:text-ink" data-test="preview-pending-note">
                    <p class="font-semibold">{{ __('report_templates.tabs.preview_pending_note') }}</p>
                    <ul class="mt-1 list-disc ps-5">
                        @foreach ($preview['pending'] as $line)
                            <li dir="auto" wire:key="preview-pending-{{ $line['id'] }}">{{ $line['name'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <div class="flex flex-col gap-3 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-monthly">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.preview_monthly') }}</h3>
            @forelse ($preview['monthly'] as $text)
                <div class="flex flex-col gap-1">
                    <span class="text-sm font-semibold" dir="auto">{{ $text }}</span>
                    <textarea rows="2" class="rounded-lg border border-secondary-light bg-white px-3 py-2 text-sm dark:border-line-strong dark:bg-surface-2" placeholder="{{ __('report_templates.tabs.preview_answer') }}" aria-label="{{ $text }}"></textarea>
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tabs.preview_no_questions') }}</p>
            @endforelse
        </div>

        @foreach ($preview['quarters'] as $quarter)
            <div class="flex flex-col gap-3 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" wire:key="preview-quarter-{{ $quarter['proposal']->id }}" data-test="preview-quarter">
                <h3 class="text-base font-bold text-secondary-dark dark:text-ink" dir="auto">{{ __('report_templates.tabs.preview_quarter', ['proposal' => $quarter['proposal']->name]) }}</h3>
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tabs.preview_quarter_count', ['number' => $quarter['number'], 'start' => $quarter['start']]) }}</p>
                @forelse ($quarter['questions'] as $text)
                    <div class="flex flex-col gap-1">
                        <span class="text-sm font-semibold" dir="auto">{{ $text }}</span>
                        <textarea rows="2" class="rounded-lg border border-secondary-light bg-white px-3 py-2 text-sm dark:border-line-strong dark:bg-surface-2" placeholder="{{ __('report_templates.tabs.preview_answer') }}" aria-label="{{ $text }}"></textarea>
                    </div>
                @empty
                    @if ($quarter['fields'] === [])
                        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tabs.preview_no_questions') }}</p>
                    @endif
                @endforelse

                @foreach ($quarter['fields'] as $field)
                    @include('pages.report-templates._show-preview-field', ['field' => $field])
                @endforeach
            </div>
        @endforeach

        <div class="flex flex-col gap-3 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-beneficiaries">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.settings.beneficiaries') }}</h3>
            <x-monthly-reports.beneficiaries-table :rows="$preview['beneficiaries']" />
        </div>

        <div class="flex flex-col gap-3 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-fields">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('extra_fields.library.heading') }}</h3>
            @forelse ($preview['fields'] as $field)
                @include('pages.report-templates._show-preview-field', ['field' => $field])
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.settings.preview_no_fields') }}</p>
            @endforelse
        </div>

        <div class="flex flex-col gap-2 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="preview-files">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('program_templates.show.supporting_files') }}</h3>
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.files.preview_help') }}</p>
            @forelse ($preview['files'] as $file)
                <div class="flex flex-col gap-1.5 rounded-xl border border-panel-border p-3 dark:border-line" wire:key="preview-file-{{ $loop->index }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:icon.paper-clip variant="micro" class="size-4 shrink-0 text-primary" aria-hidden="true" />
                        <span class="text-sm font-bold text-secondary-dark dark:text-ink" dir="auto">{{ $file['name'] }}</span>
                        <span class="rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $file['required'] ? __('report_templates.files.required') : __('report_templates.files.optional') }}</span>
                    </div>
                    @if (filled($file['instruction']))
                        <p class="text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ $file['instruction'] }}</p>
                    @endif
                    <span class="inline-flex min-h-9 w-fit items-center gap-1 rounded-lg border border-dashed border-secondary-light px-3 py-1.5 text-sm font-semibold text-secondary-medium dark:border-line-strong dark:text-ink-muted" aria-disabled="true">
                        <flux:icon.arrow-up-tray variant="micro" class="size-3.5" aria-hidden="true" />
                        {{ __('monthly_reports.supporting_files_attach_kind', ['type' => $file['name']]) }}
                    </span>
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_empty') }}</p>
            @endforelse
        </div>
    @endif
</section>
