{{--
    "Record report" (user, 2026-12-04): choose the program, the month and the
    report template, then the month's monthly report opens to be filled
    (PicksMonthlyReportToFill). Only the templates the user fills are offered.
--}}
<x-ui.modal
    wire:model="showFillModal"
    size="md"
    :title="__('reports.fill.title')"
    :description="__('reports.fill.description')"
    submit="openReportToFill"
    close="closeFillModal"
    required-note
>
    @if ($showFillModal)
        @if ($this->fillProgramOptions === [])
            <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="fill-report-none">{{ __('reports.fill.none') }}</p>
        @else
            <div class="flex flex-col gap-4" data-test="fill-report-form">
                <x-ui.form-select wire:model.live="fillProgram" :label="__('reports.fill.program')" :placeholder="__('common.select')" required data-test="fill-report-program">
                    @foreach ($this->fillProgramOptions as $programId => $programName)
                        <option value="{{ $programId }}">{{ $programName }}</option>
                    @endforeach
                </x-ui.form-select>
                @error('fillProgram')
                    <p class="text-sm text-status-critical" role="alert">{{ $message }}</p>
                @enderror

                <x-ui.form-select wire:model="fillMonth" :label="__('reports.fill.month')" :placeholder="__('common.select')" required :disabled="$fillProgram === ''" data-test="fill-report-month">
                    @foreach ($this->fillMonthOptions as $monthKey => $monthLabel)
                        <option value="{{ $monthKey }}">{{ $monthLabel }}</option>
                    @endforeach
                </x-ui.form-select>
                @if ($fillProgram !== '' && $this->fillMonthOptions === [])
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('reports.fill.no_months') }}</p>
                @endif
                @error('fillMonth')
                    <p class="text-sm text-status-critical" role="alert" data-test="fill-report-month-error">{{ $message }}</p>
                @enderror

                <x-ui.form-select wire:model="fillTemplate" :label="__('reports.fill.template')" :placeholder="__('common.select')" required :disabled="$fillProgram === ''" data-test="fill-report-template">
                    @foreach ($this->fillTemplateOptions as $templateId => $templateLabel)
                        <option value="{{ $templateId }}">{{ $templateLabel }}</option>
                    @endforeach
                </x-ui.form-select>
                @error('fillTemplate')
                    <p class="text-sm text-status-critical" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @endif
    @endif

    <x-slot:actions>
        @if ($this->fillProgramOptions !== [])
            <x-ui.button type="submit" tone="primary" icon="arrow-right" wire:loading.attr="disabled" wire:target="openReportToFill" data-test="fill-report-open">
                {{ __('reports.fill.open') }}
            </x-ui.button>
        @endif
    </x-slot:actions>
</x-ui.modal>
