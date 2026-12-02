{{--
    The "Question bank" tab of the Library. The MEAL Manager gets the full bank
    page (search, buttons, ordered lists, dialogs: the pages.admin._narrative-
    questions-* partials, driven by ManagesNarrativeBank); everyone else with
    the library reads the questions without any control. Included by
    ⚡index.blade.php.
--}}
@php
    $bankIsEmpty = $this->questions->isEmpty();
@endphp

@if ($bankIsEmpty)
    <x-ui.empty-state icon="chat-bubble-bottom-center-text" :heading="__('narrative_questions.empty_heading')" :body="__('narrative_questions.empty_body')" />
@elseif ($this->canEditBank)
    @php
        $focusCounts = $this->focusCounts;
        $groups = $this->groups;
        $visibleCount = collect($groups)->sum(fn (array $group): int => $group['questions']->count());
        $filtersAreActive = trim($search) !== '' || $focus !== '';
    @endphp

    <p class="sr-only" aria-live="polite" aria-atomic="true">{{ $announcement }}</p>

    <div class="max-w-md">
        <x-desk.register-search :label="__('narrative_questions.search')" :placeholder="__('narrative_questions.search_placeholder')" wire:model.live.debounce.300ms="search" />
    </div>

    @include('pages.admin._narrative-questions-focus-bar')

    @if ($visibleCount === 0)
        <x-ui.empty-state icon="funnel" :heading="__('narrative_questions.no_match')" :body="__('common.change_the_search_or_filters_and_try_again')">
            <x-slot:action>
                <x-ui.button size="sm" wire:click="clearFilters" data-test="empty-reset-filters">{{ __('common.reset_filters') }}</x-ui.button>
            </x-slot:action>
        </x-ui.empty-state>
    @else
        @include('pages.admin._narrative-questions-list')
    @endif

    @include('pages.admin._narrative-questions-modal')

    @include('pages.admin._narrative-questions-confirm-modals')
@else
    <p class="type-meta text-secondary-medium dark:text-ink-muted" data-test="bank-read-only">{{ __('program_templates.library.bank_read_only') }}</p>

    <div class="grid gap-6" data-test="bank-read-only-list">
        @foreach (\App\Enums\NarrativeQuestionFrequency::cases() as $frequency)
            @php
                $questions = $this->questions->where('frequency', $frequency)->values();
            @endphp
            @continue($questions->isEmpty())

            <section wire:key="bank-readonly-{{ $frequency->value }}" aria-labelledby="bank-readonly-{{ $frequency->value }}-heading">
                <h2 id="bank-readonly-{{ $frequency->value }}-heading" class="mb-2 text-base font-semibold">{{ $frequency->label() }}</h2>
                <x-ui.panel as="ol" :clip="false" class="divide-y divide-secondary-soft dark:divide-line">
                    @foreach ($questions as $question)
                        <li wire:key="bank-readonly-question-{{ $question->id }}" @class(['flex items-start gap-3 px-4 py-3', 'opacity-70' => ! $question->is_active])>
                            <span class="mt-0.5 w-8 shrink-0 text-center font-mono text-xs font-semibold tabular-nums text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $loop->iteration }}</span>
                            <p class="min-w-0 flex-1 text-[15px] leading-snug break-words" dir="auto">{{ $question->localizedText() }}</p>
                            @unless ($question->is_active)
                                <span class="type-meta shrink-0 font-semibold text-secondary-medium dark:text-ink-muted">{{ __('narrative_questions.status_off') }}</span>
                            @endunless
                        </li>
                    @endforeach
                </x-ui.panel>
            </section>
        @endforeach
    </div>
@endif
