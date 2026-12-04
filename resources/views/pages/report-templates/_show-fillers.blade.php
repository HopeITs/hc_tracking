{{--
    The "People" fold of the template page (Task 1.6, widened by Rami's notes
    of 2026-12-04): four kinds of person, each a small card that says what
    that kind does. Fills it (main person + others), Reviews it (the place's
    MEAL officer, else the governorate's), Reads only and Comments only.
    Everyone reads the names; the MEAL Manager presses Edit to change them
    and saves through the confirm dialog (EditsTemplateSections). Expects
    $template and $canManageTemplate.
--}}
@php
    $storedFillers = $template->fillers()->orderByDesc('is_main')->orderBy('id')->with('user')->get();
    $storedWatchers = $template->watchers()->orderBy('id')->with('user')->get();
    $reviewer = $this->templateReviewer;
    $isEditingPeople = $canManageTemplate && $editingTemplateSection === 'fillers';
    $peopleCount = $storedFillers->count() + $storedWatchers->count() + ($reviewer['name'] !== null ? 1 : 0);
    $kindCard = 'flex min-w-0 flex-col gap-2 rounded-xl border border-panel-border bg-white p-3 dark:border-line dark:bg-surface-1';
    $kindTitle = 'flex items-center gap-2 text-sm font-bold text-secondary-dark dark:text-ink';
    $kindHelp = 'text-xs text-secondary-medium dark:text-ink-muted';
    $chip = 'inline-flex max-w-full items-center gap-1.5 rounded-full bg-secondary-soft px-2.5 py-1 text-sm font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink';
    $mainTag = 'rounded-full bg-primary px-1.5 py-px text-[10px] font-bold uppercase text-white';
    $readers = $storedWatchers->where('can_comment', false);
    $commenters = $storedWatchers->where('can_comment', true);
    $kinds = [
        ['key' => 'reads', 'icon' => 'eye', 'list' => 'readerIds', 'add' => 'add_reader', 'stored' => $readers],
        ['key' => 'comments', 'icon' => 'chat-bubble-left-ellipsis', 'list' => 'commenterIds', 'add' => 'add_commenter', 'stored' => $commenters],
    ];
@endphp

<details id="fillers" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="fillers" data-test="template-fillers">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('template_talk.people.title') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $peopleCount }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border bg-secondary-soft/30 p-4 dark:bg-surface-0">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <p class="min-w-0 flex-1 text-sm text-secondary-medium dark:text-ink-muted">{{ __('template_talk.people.help') }}</p>
            @include('pages.report-templates._show-section-actions', ['section' => 'fillers', 'sectionTitle' => __('template_talk.people.title')])
        </div>

        <div @class(['grid gap-3 md:grid-cols-2', 'rounded-xl ring-2 ring-primary ring-offset-2 ring-offset-white dark:ring-offset-surface-1' => $isEditingPeople]) @if ($isEditingPeople) data-test="template-fillers-form" @endif>
            {{-- Fills it --}}
            <section class="{{ $kindCard }}" data-person-kind="fills">
                <h3 class="{{ $kindTitle }}"><flux:icon.pencil-square variant="micro" class="size-4 text-primary" aria-hidden="true" />{{ __('template_talk.people.fills') }}</h3>
                <p class="{{ $kindHelp }}">{{ __('template_talk.people.fills_help') }}</p>

                @if ($isEditingPeople)
                    <x-ui.form-select wire:model="mainFillerId" :label="__('template_talk.fillers.main_label')" :placeholder="__('template_talk.fillers.main_choose')" required data-test="template-main-filler">
                        @foreach ($this->fillerOptions as $option)
                            <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                        @endforeach
                    </x-ui.form-select>

                    @foreach ($otherFillerIds as $index => $otherId)
                        <div class="flex items-end gap-2" wire:key="other-filler-{{ $index }}" data-test="template-other-filler">
                            <x-ui.form-select wire:model="otherFillerIds.{{ $index }}" :label="__('template_talk.fillers.other_label')" :placeholder="__('template_talk.fillers.main_choose')" class="flex-1">
                                @foreach ($this->fillerOptions as $option)
                                    <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                                @endforeach
                            </x-ui.form-select>
                            <x-ui.button tone="ghost" size="sm" icon="x-mark" type="button" class="min-h-11 md:min-h-9" wire:click="removeFillerRow({{ $index }})" :aria-label="__('template_talk.fillers.remove')" data-test="template-remove-filler" />
                        </div>
                    @endforeach

                    <x-ui.button tone="ghost" size="sm" icon="plus" type="button" class="min-h-11 self-start md:min-h-9" wire:click="addFillerRow" data-test="template-add-filler">{{ __('template_talk.fillers.add') }}</x-ui.button>
                @elseif ($storedFillers->isEmpty())
                    <p class="text-sm italic text-secondary-medium dark:text-ink-muted">{{ __('template_talk.fillers.main_none') }}</p>
                @else
                    <ul class="flex flex-wrap gap-1.5" data-test="template-filler-list">
                        @foreach ($storedFillers as $filler)
                            <li class="{{ $chip }}" dir="auto">
                                <span class="truncate">{{ $filler->user->name }}</span>
                                @if ($filler->is_main)
                                    <span class="{{ $mainTag }}">{{ __('template_talk.fillers.main_tag') }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            {{-- Reviews it --}}
            <section class="{{ $kindCard }}" data-person-kind="reviews">
                <h3 class="{{ $kindTitle }}"><flux:icon.check-badge variant="micro" class="size-4 text-primary" aria-hidden="true" />{{ __('template_talk.people.reviews') }}</h3>
                <p class="{{ $kindHelp }}">{{ __('template_talk.people.reviews_help') }}</p>

                @if ($isEditingPeople)
                    @if ($template->place()->isUnset())
                        <p class="text-sm text-secondary-dark dark:text-ink" data-test="template-reviewer-unset">{{ __('template_talk.people.reviewer_place_unset') }}</p>
                    @else
                        <x-ui.form-select wire:model="reviewerUserId" :label="__('template_talk.people.reviewer_label')" data-test="template-reviewer">
                            <option value="">{{ __('template_talk.people.reviewer_from_governorate') }}</option>
                            @foreach ($this->reviewerOptions as $option)
                                <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                            @endforeach
                        </x-ui.form-select>
                    @endif
                @elseif ($reviewer['name'] === null)
                    <p class="text-sm font-semibold text-status-critical" data-test="template-reviewer-none">{{ __('template_talk.people.reviewer_none') }}</p>
                @else
                    <div class="flex flex-col items-start gap-1" data-test="template-reviewer-name">
                        <span class="{{ $chip }}" dir="auto"><span class="truncate">{{ $reviewer['name'] }}</span></span>
                        <span class="{{ $kindHelp }}">{{ __('template_talk.people.reviewer_source_'.$reviewer['source']) }}</span>
                    </div>
                @endif
                @error('reviewerUserId')
                    <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
                @enderror
            </section>

            {{-- Reads only / Comments only --}}
            @foreach ($kinds as $kind)
                <section class="{{ $kindCard }}" data-person-kind="{{ $kind['key'] }}" wire:key="person-kind-{{ $kind['key'] }}">
                    <h3 class="{{ $kindTitle }}"><flux:icon :name="$kind['icon']" variant="micro" class="size-4 text-primary" aria-hidden="true" />{{ __('template_talk.people.'.$kind['key']) }}</h3>
                    <p class="{{ $kindHelp }}">{{ __('template_talk.people.'.$kind['key'].'_help') }}</p>

                    @if ($isEditingPeople)
                        @foreach ($this->{$kind['list']} as $index => $personId)
                            <div class="flex items-end gap-2" wire:key="{{ $kind['key'] }}-person-{{ $index }}" data-test="template-{{ $kind['key'] }}-person">
                                <x-ui.form-select wire:model="{{ $kind['list'] }}.{{ $index }}" :label="__('template_talk.people.person_label')" :placeholder="__('template_talk.fillers.main_choose')" class="flex-1">
                                    @foreach ($this->watcherOptions as $option)
                                        <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                                    @endforeach
                                </x-ui.form-select>
                                <x-ui.button tone="ghost" size="sm" icon="x-mark" type="button" class="min-h-11 md:min-h-9" wire:click="removePersonRow('{{ $kind['key'] }}', {{ $index }})" :aria-label="__('template_talk.fillers.remove')" />
                            </div>
                        @endforeach
                        <x-ui.button tone="ghost" size="sm" icon="plus" type="button" class="min-h-11 self-start md:min-h-9" wire:click="addPersonRow('{{ $kind['key'] }}')" data-test="template-add-{{ $kind['key'] }}">{{ __('template_talk.people.'.$kind['add']) }}</x-ui.button>
                    @elseif ($kind['stored']->isEmpty())
                        <p class="text-sm italic text-secondary-medium dark:text-ink-muted">{{ __('template_talk.people.nobody') }}</p>
                    @else
                        <ul class="flex flex-wrap gap-1.5" data-test="template-{{ $kind['key'] }}-list">
                            @foreach ($kind['stored'] as $watcher)
                                <li class="{{ $chip }}" dir="auto"><span class="truncate">{{ $watcher->user->name }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endforeach
        </div>

        @error('watchers')
            <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    </div>
</details>
