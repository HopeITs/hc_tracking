{{--
    The read-only face of a library template: the monthly report it gives the
    center, in the order the report shows it (indicators, beneficiaries table,
    questions, extra fields, supporting files). A rail on the start side jumps
    to each section and switches between a normal and a quarter-end month,
    which adds the every-3-months questions and fields. Nothing typed here is
    saved. Included by ⚡show.blade.php while $editing is off.
--}}
@use('App\Enums\IndicatorCollector')
@use('App\Enums\IndicatorMeasure')
@use('App\Enums\NarrativeQuestionFrequency')
@use('App\Enums\QuestionResponder')
@use('App\Support\Reporting\BeneficiaryLayout')

@php
    $isQuarter = $previewMonth === 'quarter';
    $questions = $this->previewQuestions;
    $fields = $template->fields->filter(fn ($field): bool => $isQuarter || $field->frequency === NarrativeQuestionFrequency::Monthly);
    $fileTypes = $template->requiredFileTypes;
    $card = 'flex flex-col gap-2 scroll-mt-4 rounded-2xl border border-panel-border bg-white p-5 shadow-card dark:border-line dark:bg-surface-1 dark:shadow-raised';
    $heading = 'flex items-baseline gap-2 text-[17px] font-bold text-secondary-dark dark:text-ink';
    $count = 'text-[13px] font-semibold text-secondary-medium dark:text-ink-muted';
    $help = 'text-[13px] text-secondary-medium dark:text-ink-muted';
    $fake = 'flex min-h-10 items-center rounded-lg border border-secondary-light bg-secondary-soft/40 px-3 text-sm text-secondary-medium dark:border-line-strong dark:bg-surface-2 dark:text-ink-muted';
    $sections = [
        ['id' => 'pt-preview-indicators', 'label' => __('program_templates.show.indicators'), 'count' => $template->indicators->count()],
        ['id' => 'pt-preview-beneficiaries', 'label' => __('report_templates.settings.beneficiaries'), 'count' => null],
        ['id' => 'pt-preview-questions', 'label' => __('program_templates.show.questions'), 'count' => $questions->count()],
        ['id' => 'pt-preview-fields', 'label' => __('extra_fields.library.heading'), 'count' => $fields->count()],
        ['id' => 'pt-preview-files', 'label' => __('program_templates.show.supporting_files'), 'count' => null],
    ];
@endphp

<div class="grid items-start gap-5 lg:grid-cols-[15rem_minmax(0,1fr)]" data-test="program-template-preview">
    <nav class="flex flex-col gap-1 rounded-2xl border border-panel-border bg-white p-2.5 shadow-card lg:sticky lg:top-4 dark:border-line dark:bg-surface-1" aria-label="{{ __('program_templates.show.sections_label') }}">
        <div class="flex flex-wrap gap-1 lg:flex-col">
            @foreach ($sections as $section)
                <a href="#{{ $section['id'] }}" class="flex min-h-10 items-center justify-between gap-2 rounded-xl px-3 text-sm font-semibold text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-surface-2">
                    <span>{{ $section['label'] }}</span>
                    @if ($section['count'] !== null)
                        <span class="text-xs tabular-nums {{ $count }}">{{ $section['count'] }}</span>
                    @endif
                </a>
            @endforeach
        </div>

        <div class="mt-1 flex flex-col gap-2 border-t border-panel-border px-2 pt-3 pb-1 dark:border-line">
            <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.preview_note') }}</p>
            <div class="grid w-full max-w-xs grid-cols-2 overflow-hidden rounded-xl border border-panel-border dark:border-line" role="group" aria-label="{{ __('program_templates.show.preview_month') }}">
                @foreach (['normal' => __('program_templates.show.month_normal'), 'quarter' => __('program_templates.show.month_quarter')] as $monthKey => $monthLabel)
                    <button
                        type="button"
                        wire:click="showPreviewMonth('{{ $monthKey }}')"
                        aria-pressed="{{ $previewMonth === $monthKey ? 'true' : 'false' }}"
                        data-test="preview-month-{{ $monthKey }}"
                        @class([
                            'min-h-10 min-w-0 cursor-pointer px-1.5 text-center text-xs leading-tight font-semibold focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary',
                            'bg-secondary-dark text-white dark:bg-ink dark:text-surface-0' => $previewMonth === $monthKey,
                            'text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-surface-2' => $previewMonth !== $monthKey,
                        ])
                    >{{ $monthLabel }}</button>
                @endforeach
            </div>
        </div>
    </nav>

    <div class="flex min-w-0 flex-col gap-4">
        <section class="{{ $card }} border-t-4 border-t-primary dark:border-t-brand" data-test="preview-header">
            <p class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.preview_eyebrow') }}</p>
            <h2 class="text-xl font-bold text-secondary-dark dark:text-ink" dir="auto">{{ __('program_templates.show.preview_place') }} · {{ $template->program->name }}</h2>
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.preview_filled_by') }}</p>
        </section>

        <section id="pt-preview-indicators" class="{{ $card }}" data-test="preview-indicators">
            <h2 class="{{ $heading }}">{{ __('program_templates.show.indicators') }} <span class="{{ $count }}">{{ $template->indicators->count() }}</span></h2>
            @forelse ($template->indicators as $indicator)
                @php
                    $indicatorName = app()->getLocale() === 'ar' || blank($indicator->name_en) ? $indicator->name_ar : $indicator->name_en;
                    $collector = IndicatorCollector::tryFrom((string) $indicator->pivot->entered_by);
                @endphp
                <div wire:key="preview-indicator-{{ $indicator->id }}" @class(['grid gap-x-4 gap-y-1 py-3 sm:grid-cols-[minmax(0,1fr)_9rem] sm:items-center', 'border-t border-panel-border dark:border-line' => ! $loop->first]) data-preview-indicator="{{ $indicator->id }}">
                    <div class="min-w-0">
                        <p class="text-[15px] leading-snug font-semibold break-words text-secondary-dark dark:text-ink" dir="auto">
                            <span class="me-1.5 font-mono text-xs font-semibold text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $indicator->code }}</span>{{ $indicatorName }}
                        </p>
                        @if ($collector !== null)
                            <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.entered_by_who', ['who' => $collector->label()]) }}</p>
                        @endif
                    </div>
                    <span class="{{ $fake }}" aria-hidden="true">{{ $indicator->measure === IndicatorMeasure::Percentage ? '%' : '' }}</span>
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.no_indicators') }}</p>
            @endforelse
        </section>

        <section id="pt-preview-beneficiaries" class="{{ $card }}" data-test="preview-beneficiaries">
            <h2 class="{{ $heading }}">{{ __('report_templates.settings.beneficiaries') }}</h2>
            <x-monthly-reports.beneficiaries-table :rows="BeneficiaryLayout::rows(BeneficiaryLayout::forTemplate($template))" />
        </section>

        <section id="pt-preview-questions" class="{{ $card }}" data-test="preview-questions">
            <h2 class="{{ $heading }}">{{ __('program_templates.show.questions') }} <span class="{{ $count }}">{{ $questions->count() }}</span></h2>
            @if ($template->questions->contains(fn ($question): bool => $question->frequency === NarrativeQuestionFrequency::QuarterEnd))
                <p class="{{ $help }}" data-test="preview-quarter-note">{{ $isQuarter ? __('program_templates.show.quarter_shown') : __('program_templates.show.quarter_hidden') }}</p>
            @endif
            @forelse ($questions as $question)
                <div wire:key="preview-question-{{ $question->id }}" @class(['flex flex-col gap-2 py-3', 'border-t border-panel-border dark:border-line' => ! $loop->first]) data-preview-question="{{ $question->id }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-[15px] font-semibold text-secondary-dark dark:text-ink" dir="auto">{{ $question->localizedText() }}</span>
                        @if ($question->frequency === NarrativeQuestionFrequency::QuarterEnd)
                            <span class="rounded-full bg-secondary-soft px-2 py-0.5 text-xs font-semibold text-status-critical dark:bg-surface-2">{{ __('program_templates.show.every_three_months') }}</span>
                        @endif
                        @if ($question->answered_by !== QuestionResponder::Center)
                            <span class="rounded-full bg-secondary-soft px-2 py-0.5 text-xs font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ __('program_templates.show.answered_by_who', ['who' => $question->answered_by->label()]) }}</span>
                        @endif
                    </div>
                    <span class="min-h-18 rounded-lg border border-secondary-light bg-secondary-soft/40 dark:border-line-strong dark:bg-surface-2" aria-hidden="true"></span>
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.no_questions') }}</p>
            @endforelse
        </section>

        <section id="pt-preview-fields" class="{{ $card }}" data-test="preview-fields">
            <h2 class="{{ $heading }}">{{ __('extra_fields.library.heading') }} <span class="{{ $count }}">{{ $fields->count() }}</span></h2>
            <div class="flex flex-col gap-3">
                @forelse ($fields as $field)
                    @include('pages.report-templates._show-preview-field', ['field' => $field])
                @empty
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.settings.preview_no_fields') }}</p>
                @endforelse
            </div>
        </section>

        <section id="pt-preview-files" class="{{ $card }}" data-test="preview-files">
            <h2 class="{{ $heading }}">{{ __('program_templates.show.supporting_files') }}</h2>
            <p class="{{ $help }}">{{ $fileTypes->isEmpty() ? __('program_templates.show.files_any') : __('program_templates.show.files_kinds') }}</p>
            @if ($fileTypes->isNotEmpty())
                <div class="flex flex-wrap gap-2">
                    @foreach ($fileTypes as $fileType)
                        <span wire:key="preview-file-type-{{ $fileType->id }}" class="inline-flex items-center gap-1.5 rounded-full bg-secondary-soft px-2.5 py-1 text-xs font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" dir="auto">
                            <flux:icon.paper-clip variant="micro" class="size-3.5 text-primary dark:text-brand-text" aria-hidden="true" />{{ $fileType->localizedName() }}
                        </span>
                    @endforeach
                </div>
            @endif
            <div class="rounded-xl border-[1.5px] border-dashed border-secondary-light px-4 py-5 text-center text-sm text-secondary-medium dark:border-line-strong dark:text-ink-muted" aria-hidden="true">
                <flux:icon.arrow-up-tray variant="micro" class="mx-auto mb-1 size-4" />
                {{ __('report_templates.files.preview_help') }}
            </div>
        </section>
    </div>
</div>
