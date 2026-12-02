{{--
    The "Program templates" tab of the Library: cards grouped by program, each
    opening its own page. Included by ⚡index.blade.php, which holds the "New
    program template" dialog state. The MEAL Manager makes new ones; everyone
    else with the library reads.
--}}
@if ($this->groupedTemplates->isEmpty())
    <x-ui.empty-state icon="document-text" :heading="__('program_templates.library.empty_heading')" :body="$this->canManage ? __('program_templates.library.empty_body') : __('program_templates.library.empty_viewer')" data-test="library-empty" />
@else
    <div class="grid gap-6" data-test="library-templates">
        @foreach ($this->groupedTemplates as $group)
            <section wire:key="library-program-{{ $group['program']->id }}" aria-labelledby="library-program-{{ $group['program']->id }}-heading" data-library-program="{{ $group['program']->id }}">
                <div class="mb-2 flex flex-wrap items-baseline gap-x-3">
                    <h2 id="library-program-{{ $group['program']->id }}-heading" class="text-base font-semibold" dir="auto">{{ $group['program']->name }}</h2>
                    <span class="type-meta tabular-nums text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $group['templates']->count() }}</span>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($group['templates'] as $template)
                        <a
                            href="{{ route('report-templates.library.show', $template) }}"
                            wire:navigate
                            wire:key="library-template-{{ $template->id }}"
                            aria-label="{{ __('program_templates.library.open', ['name' => $template->name]) }}"
                            class="flex flex-col gap-2 rounded-panel border border-panel-border bg-white p-4 shadow-card transition-colors hover:border-secondary-light focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium dark:bg-surface-1"
                            data-test="library-template-card"
                        >
                            <p class="text-[15px] font-semibold leading-snug break-words text-secondary-dark dark:text-ink" dir="auto">{{ $template->name }}</p>
                            <p class="type-meta text-secondary-medium dark:text-ink-muted">
                                {{ trans_choice('program_templates.library.indicators_count', $template->indicators_count) }}
                                &middot; {{ trans_choice('program_templates.library.questions_count', $template->questions_count) }}
                            </p>
                            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ trans_choice('program_templates.library.running_count', $template->report_templates_count) }}</p>
                            @if ($template->has_unapplied_changes)
                                <span class="inline-flex w-fit items-center gap-1.5 rounded-full bg-secondary-soft px-2 py-0.5 text-xs font-semibold text-primary dark:bg-surface-2 dark:text-brand-text" data-test="library-unapplied-badge">
                                    <span aria-hidden="true" class="size-2 rounded-full bg-primary dark:bg-brand"></span>{{ __('program_templates.library.unapplied') }}
                                </span>
                            @endif
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
@endif

@if ($this->canManage)
    <x-ui.modal
        wire:model="showNewModal"
        size="sm"
        :title="__('program_templates.library.new')"
        submit="createTemplate"
        close="closeNewModal"
        required-note
    >
        @if ($showNewModal)
            <div class="grid gap-y-3">
                <x-ui.form-select wire:model="newProgramId" :label="__('program_templates.library.program')" :placeholder="__('program_templates.choose_program')" required>
                    @foreach ($this->programOptions as $programOption)
                        <option value="{{ $programOption->id }}">{{ $programOption->name }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-input wire:model="newName" :label="__('program_templates.library.name')" required maxlength="150" data-test="new-program-template-name" />
            </div>
        @endif

        <x-slot:actions>
            <x-ui.button type="submit" tone="primary" data-test="create-program-template-button">
                {{ __('program_templates.library.create') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.modal>
@endif
