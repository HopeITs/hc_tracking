{{-- The "Supporting files" section on ⚡show.blade.php: files attached once for the whole report. At least one is needed, and one of each kind the template marks required; optional kinds are offered, and each kind shows the MEAL Manager's note. The preparers attach and delete while the report is a draft; afterwards it is read only. --}}
@php
    $supporting = $this->supportingFiles;
    $filesEditable = $this->report->status === \App\Enums\MonthlyReportStatus::Draft && $this->abilities['update'];
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
    $secondaryButton = 'inline-flex min-h-9 w-fit items-center gap-1 rounded-lg border border-secondary-light px-3 py-1.5 text-sm font-semibold text-secondary-dark hover:bg-secondary-soft focus-visible:outline-2 focus-visible:outline-secondary-medium dark:border-line-strong dark:text-ink dark:hover:bg-white/[0.06]';
@endphp

@if ($filesEditable || $supporting['kinds'] !== [] || $supporting['hasFile'])
    <section aria-labelledby="monthly-report-supporting-files-heading" class="flex flex-col gap-3" data-supporting-files>
        <div class="mrp-section-head">
            <h2 id="monthly-report-supporting-files-heading">{{ __('monthly_reports.supporting_files_heading') }}</h2>
            @if ($filesEditable)
                <p>{{ __('monthly_reports.supporting_files_help') }}</p>
            @endif
        </div>

        <div class="mrp-card flex flex-col gap-4">
            @foreach ($supporting['kinds'] as $kind)
                <div class="flex flex-col gap-2 border-b border-secondary-soft pb-4 last:border-b-0 last:pb-0 dark:border-line" data-supporting-kind="{{ $kind['id'] }}" wire:key="supporting-kind-{{ $kind['id'] }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-[15px] font-bold" dir="auto">{{ $kind['name'] }}</span>
                        <span class="rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" data-supporting-kind-need="{{ $kind['required'] ? 'required' : 'optional' }}">{{ $kind['required'] ? __('report_templates.files.required') : __('report_templates.files.optional') }}</span>
                        @if ($kind['done'])
                            <span class="inline-flex items-center gap-1 text-xs font-semibold text-secondary-dark dark:text-ink" data-supporting-kind-done>
                                <flux:icon.check-circle variant="micro" class="size-3.5" aria-hidden="true" />{{ __('monthly_reports.supporting_files_attached') }}
                            </span>
                        @elseif ($kind['missing'] && $this->report->status === \App\Enums\MonthlyReportStatus::Draft)
                            <span class="inline-flex items-center gap-1 text-xs font-semibold text-status-critical" data-supporting-kind-missing>
                                <flux:icon.exclamation-triangle variant="micro" class="size-3.5" aria-hidden="true" />{{ __('monthly_reports.supporting_files_missing') }}
                            </span>
                        @endif
                    </div>
                    @if (filled($kind['instruction']))
                        <p class="text-sm {{ $mutedText }}" dir="auto" data-supporting-kind-instruction>{{ $kind['instruction'] }}</p>
                    @endif

                    @foreach ($kind['files'] as $file)
                        @include('pages.monthly-reports._show-supporting-file', ['file' => $file])
                    @endforeach

                    @if ($filesEditable)
                        <button type="button" wire:click="openReportFileModal({{ $kind['id'] }})" class="{{ $secondaryButton }}" data-test="attach-supporting-kind">
                            <flux:icon.arrow-up-tray variant="micro" class="size-3.5" aria-hidden="true" />
                            {{ __('monthly_reports.supporting_files_attach_kind', ['type' => $kind['name']]) }}
                        </button>
                    @endif
                </div>
            @endforeach

            @if ($supporting['others'] !== [])
                <div class="flex flex-col gap-2" data-supporting-others>
                    @if ($supporting['kinds'] !== [])
                        <span class="text-sm font-bold {{ $mutedText }}">{{ __('monthly_reports.supporting_files_other') }}</span>
                    @endif
                    @foreach ($supporting['others'] as $file)
                        @include('pages.monthly-reports._show-supporting-file', ['file' => $file])
                    @endforeach
                </div>
            @elseif ($supporting['kinds'] === [] && ! $supporting['hasFile'])
                <p class="text-sm {{ $mutedText }}" data-supporting-empty>{{ __('monthly_reports.supporting_files_empty') }}</p>
            @endif

            @if ($filesEditable)
                <button type="button" wire:click="openReportFileModal" class="{{ $secondaryButton }}" data-test="attach-supporting-other">
                    <flux:icon.plus variant="micro" class="size-3.5" aria-hidden="true" />
                    {{ __('monthly_reports.supporting_files_another') }}
                </button>
            @endif
        </div>
    </section>
@endif
