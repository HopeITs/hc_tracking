{{--
    The "Beneficiaries reached" fold of the template page (Task 2.7,
    redesigned with Rami's notes of 2026-12-04): two option tiles that say
    what each adds to the table the center fills ("People reached this month"
    row, split by age group), the age groups, and the table itself below as
    the center will see it. Read mode shows each option as On / Off. The
    MEAL Manager presses Edit to switch the options, tick the standard age
    groups and add his own; the table follows at once, and Save goes through
    the confirm dialog (EditsTemplateSections). Expects $template and
    $canManageTemplate.
--}}
@php
    $isEditingBeneficiaries = $canManageTemplate && $editingTemplateSection === 'beneficiaries';
    $ageGroups = $this->templateAgeGroups();
    $tracksPeopleReached = $isEditingBeneficiaries ? $draftTracksPeopleReached : $template->tracks_people_reached;
    $splitsByAge = $isEditingBeneficiaries ? $draftSplitsByAge : $template->splits_by_age;
    $shownTemplate = $template->replicate()->forceFill(['tracks_people_reached' => $tracksPeopleReached, 'splits_by_age' => $splitsByAge]);
    if ($isEditingBeneficiaries) {
        $shownTemplate->forceFill(['age_groups' => $draftAgeGroups === [] ? ['—'] : \App\Actions\ReportTemplates\SaveReportTemplateBeneficiarySettings::cleanGroups($draftAgeGroups)]);
    }
    $shownLayout = \App\Support\Reporting\BeneficiaryLayout::forTemplate($shownTemplate);
    $standardGroups = \App\Support\Reporting\BeneficiaryLayout::DEFAULT_AGE_GROUPS;
    $ownGroups = array_values(array_diff($draftAgeGroups, $standardGroups));
    $options = [
        ['key' => 'people-reached', 'model' => 'draftTracksPeopleReached', 'on' => $tracksPeopleReached, 'icon' => 'user-group', 'title' => __('program_templates.show.tracks_people_reached'), 'adds' => __('report_templates.beneficiaries.people_reached_adds')],
        ['key' => 'splits-by-age', 'model' => 'draftSplitsByAge', 'on' => $splitsByAge, 'icon' => 'squares-2x2', 'title' => __('program_templates.show.splits_by_age'), 'adds' => __('report_templates.beneficiaries.splits_by_age_adds')],
    ];
    $tile = 'flex min-w-0 flex-1 items-start gap-3 rounded-xl border-2 p-3 transition';
    $state = fn (bool $on): string => $on
        ? 'rounded-full bg-primary px-2 py-0.5 text-[11px] font-bold text-white'
        : 'rounded-full border border-secondary-light px-2 py-0.5 text-[11px] font-semibold text-secondary-medium dark:border-line-strong dark:text-ink-muted';
    $groupPill = 'relative cursor-pointer select-none rounded-full border px-3 py-1.5 text-sm font-semibold tabular-nums transition border-secondary-light text-secondary-dark has-[:checked]:border-primary has-[:checked]:bg-primary has-[:checked]:text-white dark:border-line-strong dark:text-ink';
    $groupChip = 'inline-flex items-center gap-1 rounded-full bg-secondary-soft px-3 py-1 text-sm font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink';
@endphp

<details id="beneficiaries" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="beneficiaries">
    <summary class="flex min-h-12 cursor-pointer list-none flex-wrap items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.settings.beneficiaries') }}</span>
        <span class="text-xs text-secondary-medium dark:text-ink-muted">{{ trans_choice('report_templates.beneficiaries.summary', count(\App\Support\Reporting\BeneficiaryLayout::rows(\App\Support\Reporting\BeneficiaryLayout::forTemplate($template)))) }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border px-4 py-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <p class="min-w-0 flex-1 text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.beneficiaries.help') }}</p>
            @include('pages.report-templates._show-section-actions', ['section' => 'beneficiaries', 'sectionTitle' => __('report_templates.settings.beneficiaries')])
        </div>

        <div class="flex flex-col gap-3 sm:flex-row" @if ($isEditingBeneficiaries) data-test="template-beneficiaries-form" @else data-test="template-beneficiaries-facts" @endif>
            @foreach ($options as $option)
                @if ($isEditingBeneficiaries)
                    <label class="{{ $tile }} cursor-pointer border-secondary-soft has-[:checked]:border-primary dark:border-line dark:has-[:checked]:border-primary" wire:key="beneficiary-option-{{ $option['key'] }}">
                        <input type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" wire:model.live="{{ $option['model'] }}" data-test="toggle-template-{{ $option['key'] }}">
                        <span class="flex min-w-0 flex-col gap-1">
                            <span class="flex items-center gap-2 text-[15px] font-bold text-secondary-dark dark:text-ink"><flux:icon :name="$option['icon']" variant="micro" class="size-4 text-primary" aria-hidden="true" />{{ $option['title'] }}</span>
                            <span class="text-sm text-secondary-medium dark:text-ink-muted">{{ $option['adds'] }}</span>
                        </span>
                    </label>
                @else
                    <div @class([$tile, 'border-primary' => $option['on'], 'border-secondary-soft dark:border-line' => ! $option['on']]) wire:key="beneficiary-option-{{ $option['key'] }}" data-beneficiary-option="{{ $option['key'] }}">
                        <flux:icon :name="$option['icon']" variant="micro" class="mt-0.5 size-5 shrink-0 text-primary" aria-hidden="true" />
                        <span class="flex min-w-0 flex-1 flex-col gap-1">
                            <span class="flex flex-wrap items-center gap-2 text-[15px] font-bold text-secondary-dark dark:text-ink">
                                {{ $option['title'] }}
                                <span class="{{ $state($option['on']) }}">{{ $option['on'] ? __('extra_fields.report.yes') : __('extra_fields.report.no') }}</span>
                            </span>
                            <span class="text-sm text-secondary-medium dark:text-ink-muted">{{ $option['adds'] }}</span>
                        </span>
                    </div>
                @endif
            @endforeach
        </div>

        @if ($splitsByAge)
            <section class="flex flex-col gap-2 rounded-xl border border-panel-border p-3 dark:border-line" data-test="template-age-groups">
                <h3 class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.age_groups.title') }}</h3>

                @if ($isEditingBeneficiaries)
                    <p class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.age_groups.standard') }}</p>
                    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('report_templates.age_groups.standard') }}">
                        @foreach ($standardGroups as $group)
                            <label class="{{ $groupPill }}" wire:key="age-group-{{ $loop->index }}" dir="ltr">
                                <input type="checkbox" class="sr-only" value="{{ $group }}" wire:model.live="draftAgeGroups" data-test="age-group-standard">{{ $group }}
                            </label>
                        @endforeach
                    </div>

                    <p class="type-label mt-2 text-secondary-medium dark:text-ink-muted">{{ __('report_templates.age_groups.own') }}</p>
                    @if ($ownGroups !== [])
                        <div class="flex flex-wrap gap-2">
                            @foreach ($ownGroups as $group)
                                <span class="{{ $groupChip }}" wire:key="own-age-group-{{ $loop->index }}" dir="ltr" data-test="age-group-own">
                                    {{ $group }}
                                    <button type="button" class="rounded-full p-0.5 hover:bg-secondary-light/60 dark:hover:bg-surface-3" wire:click="removeAgeGroup(@js($group))" aria-label="{{ __('report_templates.age_groups.remove', ['group' => $group]) }}">
                                        <flux:icon.x-mark variant="micro" class="size-3.5" aria-hidden="true" />
                                    </button>
                                </span>
                            @endforeach
                        </div>
                    @endif
                    <form wire:submit="addAgeGroup" class="flex flex-wrap items-end gap-2">
                        <x-ui.form-input wire:model="newAgeGroup" :label="__('report_templates.age_groups.add_placeholder')" maxlength="20" dir="ltr" class="w-40" data-test="new-age-group" />
                        <x-ui.button type="submit" tone="secondary" size="sm" icon="plus" class="min-h-11" wire:target="addAgeGroup">{{ __('report_templates.age_groups.add') }}</x-ui.button>
                    </form>
                    <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.age_groups.own_help') }}</p>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($ageGroups['groups'] as $group)
                            <span class="{{ $groupChip }}" dir="ltr">{{ $group }}</span>
                        @endforeach
                    </div>
                    <p class="text-xs text-secondary-medium dark:text-ink-muted">
                        {{ $ageGroups['isDefault'] || $ageGroups['programTemplate'] === null ? __('report_templates.settings.age_groups_default') : __('report_templates.settings.age_groups_from', ['name' => $ageGroups['programTemplate']]) }}
                    </p>
                @endif

                @error('ageGroups')
                    <p class="text-sm font-semibold text-status-critical" role="alert" data-test="age-groups-error">{{ $message }}</p>
                @enderror
            </section>
        @endif

        <div class="flex flex-col gap-2">
            <p class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.beneficiaries.table_title') }}</p>
            <x-monthly-reports.beneficiaries-table :rows="\App\Support\Reporting\BeneficiaryLayout::rows($shownLayout)" />
        </div>
    </div>
</details>
