{{-- The narrative questions of the month on ⚡show.blade.php (contracts §13.1 item 3, D-43a); answers save on blur and are optional on submit. A draft asks the template's live questions, a quarter-end one once per proposal whose quarter ends this month (Q14); the center's questions are written by the preparer, the MEAL section by the governorate MEAL officer once the report is submitted. A submitted or validated report lists the answers it kept, with the question text stored at answer time (D-41). --}}
@php
    $isDraft = $this->report->status === \App\Enums\MonthlyReportStatus::Draft;
    $blocks = $this->narrativeBlocks;
    $anyEditable = collect($blocks)->contains(fn (array $block): bool => $block['editable']);
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
@endphp

<section aria-labelledby="monthly-report-answers-heading" class="flex flex-col gap-3" data-monthly-report-answers>
    <div>
        <h2 id="monthly-report-answers-heading" class="mrp-h2">{{ __('monthly_reports.questions_this_month') }}@if (! $isDraft && $blocks !== []) <span class="mrp-count">{{ count($blocks) }}</span>@endif <span class="text-xs font-normal {{ $mutedText }}">{{ __('monthly_reports.optional') }}</span></h2>
        @if ($anyEditable)
            <p class="type-meta {{ $mutedText }}">{{ __('monthly_reports.answers_help') }}</p>
        @endif
    </div>

    @if ($blocks === [] && ! $isDraft)
        @include('pages.monthly-reports._show-empty-line', ['key' => 'answers', 'icon' => 'chat-bubble-left-right', 'heading' => __('monthly_reports.no_stored_answers'), 'body' => null])
    @elseif ($blocks === [])
        @include('pages.monthly-reports._show-empty-line', ['key' => 'answers', 'icon' => 'chat-bubble-left-right', 'heading' => __('monthly_reports.no_questions'), 'body' => __('monthly_reports.no_questions_body')])
    @else
        <ol class="mrp-qa-list" role="list">
            @foreach ($blocks as $block)
                <li class="mrp-qa" wire:key="narrative-{{ $block['id'] }}" @if ($block['responder'] === \App\Enums\QuestionResponder::Meal) data-meal-question @endif>
                    <div class="mrp-qa-head">
                        @if ($block['editable'])
                            <label for="answer-{{ $block['key'] }}" class="mrp-qa-question" dir="auto">{{ $block['text'] }}</label>
                        @else
                            <p class="mrp-qa-question" dir="auto">{{ $block['text'] }}</p>
                        @endif
                        @if ($block['quarter_end'])
                            <span class="mrp-pill mrp-pill-none">{{ __('monthly_reports.quarter_end_question') }}</span>
                        @endif
                        @if ($block['proposal'] !== null)
                            <span class="mrp-pill mrp-pill-none" dir="auto">{{ $block['proposal'] }}</span>
                        @endif
                        @if ($block['responder'] === \App\Enums\QuestionResponder::Meal)
                            <span class="mrp-pill mrp-pill-none">{{ __('monthly_reports.meal_section') }}</span>
                        @endif
                    </div>

                    @if ($block['editable'])
                        <textarea
                            id="answer-{{ $block['key'] }}"
                            rows="2"
                            dir="auto"
                            wire:model.live.blur="answers.{{ $block['key'] }}"
                            class="field-sizing-content min-h-16 w-full max-w-3xl rounded-md border border-secondary-light bg-white px-2 py-1.5 text-sm text-secondary-dark outline-none focus:border-secondary-medium focus:ring-2 focus:ring-secondary-light dark:border-field-line dark:bg-surface-2 dark:text-ink dark:focus:border-ink-muted"
                        ></textarea>
                        @error('answers.'.$block['key'])
                            <p class="text-xs text-status-critical">{{ $message }}</p>
                        @enderror
                    @elseif (filled($block['answer']))
                        <p class="mrp-qa-answer" dir="auto" x-data="{ full: false }" x-on:click="full = ! full" x-bind:class="{ 'mrp-clamp-3': ! full }">{{ $block['answer'] }}</p>
                    @elseif ($block['responder'] === \App\Enums\QuestionResponder::Meal && $isDraft)
                        <p class="text-sm {{ $mutedText }}">{{ $this->mealOfficerName === null ? __('monthly_reports.meal_written_unnamed') : __('monthly_reports.meal_written_by', ['name' => $this->mealOfficerName]) }}</p>
                    @else
                        <p class="text-sm {{ $mutedText }}">{{ __('monthly_reports.no_answer') }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</section>
