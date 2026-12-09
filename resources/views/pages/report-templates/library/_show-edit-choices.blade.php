{{--
    The editor's wide column on a library template: the indicators (ticked ones
    first, a search over the library, who enters each) and the bank questions
    (every month, then every 3 months). Each tick saves at once. Included by
    ⚡show.blade.php while $editing is on.
--}}
@use('App\Enums\IndicatorCollector')
@use('App\Enums\NarrativeQuestionFrequency')

@php
    $chosenIndicators = $template->indicators->keyBy('id');
    $chosenQuestions = $template->questions->keyBy('id');
    $indicatorGroups = [
        'in' => $this->filteredIndicatorOptions->filter(fn ($indicator): bool => $chosenIndicators->has($indicator->id)),
        'out' => $this->filteredIndicatorOptions->reject(fn ($indicator): bool => $chosenIndicators->has($indicator->id)),
    ];
    $questionGroups = $this->questionOptions->groupBy(fn ($question): string => $question->frequency->value);
    $groupHeading = 'px-4 pt-4 pb-1 text-xs font-bold text-secondary-medium dark:text-ink-muted';
@endphp

<x-ui.panel :title="__('program_templates.show.indicators')" :count="$chosenIndicators->count()" data-test="program-template-indicators">
    <div class="flex flex-col gap-3 px-4 pt-3">
        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.indicators_help') }}</p>
        @if ($this->indicatorOptions->isNotEmpty())
            <div class="dk-reg-bar">
                <x-desk.register-search :label="__('program_templates.show.search_indicators')" :placeholder="__('program_templates.show.search_indicators')" wire:model.live.debounce.300ms="indicatorSearch" data-test="indicator-search" />
            </div>
        @endif
    </div>

    @if ($this->indicatorOptions->isEmpty())
        <p class="px-4 py-4 text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.indicators_empty') }}</p>
    @elseif ($this->filteredIndicatorOptions->isEmpty())
        <p class="px-4 py-4 text-sm text-secondary-medium dark:text-ink-muted" data-test="indicator-no-match">{{ __('program_templates.show.no_indicator_match') }}</p>
    @else
        @foreach ($indicatorGroups as $groupKey => $indicators)
            @continue($indicators->isEmpty())
            <p class="{{ $groupHeading }}">{{ $groupKey === 'in' ? __('program_templates.show.in_template') : __('program_templates.show.not_in_template') }}</p>
            <ul class="divide-y divide-secondary-soft dark:divide-line">
                @foreach ($indicators as $indicator)
                    @php
                        $isChosen = $groupKey === 'in';
                        $enteredBy = $isChosen ? $chosenIndicators->get($indicator->id)->pivot->entered_by : $indicator->collected_by->value;
                        $indicatorName = app()->getLocale() === 'ar' || blank($indicator->name_en) ? $indicator->name_ar : $indicator->name_en;
                    @endphp
                    <li wire:key="pt-indicator-{{ $indicator->id }}-{{ $checkboxRevision }}" class="flex flex-wrap items-center gap-3 px-4 py-3" data-library-indicator="{{ $indicator->id }}">
                        <input
                            type="checkbox"
                            id="pt-indicator-{{ $indicator->id }}"
                            class="size-5 shrink-0 accent-primary"
                            @checked($isChosen)
                            wire:click="toggleIndicator({{ $indicator->id }})"
                            aria-label="{{ __('program_templates.show.tick', ['name' => $indicatorName]) }}"
                            data-test="toggle-indicator"
                        >
                        <label for="pt-indicator-{{ $indicator->id }}" class="min-w-48 flex-1 text-[15px] leading-snug break-words" dir="auto">
                            <span class="font-mono text-xs text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $indicator->code }}</span>
                            {{ $indicatorName }}
                        </label>
                        @if ($isChosen)
                            <div class="flex items-center gap-2 text-sm">
                                <span class="text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.entered_by') }}</span>
                                <select
                                    class="min-h-10 rounded-lg border border-secondary-light bg-white px-2 text-sm dark:border-line-strong dark:bg-surface-2"
                                    wire:change="setEnteredBy({{ $indicator->id }}, $event.target.value)"
                                    aria-label="{{ __('program_templates.show.entered_by') }}"
                                    data-test="entered-by"
                                >
                                    @foreach (IndicatorCollector::cases() as $collector)
                                        <option value="{{ $collector->value }}" @selected($enteredBy === $collector->value)>{{ $collector->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endforeach
    @endif
</x-ui.panel>

<x-ui.panel :title="__('program_templates.show.questions')" :count="$chosenQuestions->count()" data-test="program-template-questions">
    <p class="px-4 pt-3 type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.questions_help') }}</p>
    @if ($this->questionOptions->isEmpty())
        <p class="px-4 py-4 text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.questions_empty') }}</p>
    @else
        @foreach (NarrativeQuestionFrequency::cases() as $frequency)
            @continue(! $questionGroups->has($frequency->value))
            <p class="{{ $groupHeading }}">{{ $frequency === NarrativeQuestionFrequency::QuarterEnd ? __('program_templates.show.every_three_months') : $frequency->label() }}</p>
            <ul class="divide-y divide-secondary-soft dark:divide-line">
                @foreach ($questionGroups->get($frequency->value) as $question)
                    <li wire:key="pt-question-{{ $question->id }}-{{ $checkboxRevision }}" class="flex items-start gap-3 px-4 py-3" data-bank-question="{{ $question->id }}">
                        <input
                            type="checkbox"
                            id="pt-question-{{ $question->id }}"
                            class="mt-0.5 size-5 shrink-0 accent-primary"
                            @checked($chosenQuestions->has($question->id))
                            wire:click="toggleQuestion({{ $question->id }})"
                            aria-label="{{ __('program_templates.show.tick', ['name' => \Illuminate\Support\Str::limit($question->localizedText(), 80)]) }}"
                            data-test="toggle-question"
                        >
                        <label for="pt-question-{{ $question->id }}" class="min-w-0 flex-1 text-[15px] leading-snug break-words" dir="auto">{{ $question->localizedText() }}</label>
                    </li>
                @endforeach
            </ul>
        @endforeach
    @endif
</x-ui.panel>
