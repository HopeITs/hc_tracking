{{--
    The "Beneficiaries reached" fold of the template page (Task 2.7): the
    table the center fills each month, shown read only as the center will see
    it. The MEAL Manager switches the "People reached this month" row and the
    split by age group for this template; the age groups themselves belong to
    the program template and are only named here. Everyone else reads the same
    facts as words. Expects $template and $canManageTemplate.
--}}
@php
    $layout = \App\Support\Reporting\BeneficiaryLayout::forTemplate($template);
    $ageGroups = $this->templateAgeGroups();
@endphp

<details id="beneficiaries" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" open wire:ignore.self data-section="beneficiaries">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.settings.beneficiaries') }}</span>
    </summary>

    <div class="flex flex-col gap-3 border-t border-panel-border px-4 py-4">
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.settings.beneficiaries_help') }}</p>

        @if ($canManageTemplate)
            <label class="flex min-h-11 items-center gap-3 text-[15px]">
                <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->tracks_people_reached) wire:click="toggleTemplatePeopleReached" data-test="toggle-template-people-reached">
                {{ __('program_templates.show.tracks_people_reached') }}
            </label>
            <label class="flex min-h-11 items-center gap-3 text-[15px]">
                <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->splits_by_age) wire:click="toggleTemplateSplitsByAge" data-test="toggle-template-splits-by-age">
                {{ __('program_templates.show.splits_by_age') }}
            </label>
        @else
            <ul class="flex flex-col gap-1 text-[15px] text-secondary-dark dark:text-ink" data-test="template-beneficiaries-facts">
                <li>{{ __('program_templates.show.tracks_people_reached') }}: {{ $template->tracks_people_reached ? __('extra_fields.report.yes') : __('extra_fields.report.no') }}</li>
                <li>{{ __('program_templates.show.splits_by_age') }}: {{ $template->splits_by_age ? __('extra_fields.report.yes') : __('extra_fields.report.no') }}</li>
            </ul>
        @endif

        @if ($template->splits_by_age)
            <p class="text-sm text-secondary-dark dark:text-ink" data-test="template-age-groups">
                <span dir="auto">{{ implode(' · ', $ageGroups['groups']) }}</span>
                <span class="block text-secondary-medium dark:text-ink-muted">
                    {{ $ageGroups['isDefault'] || $ageGroups['programTemplate'] === null ? __('report_templates.settings.age_groups_default') : __('report_templates.settings.age_groups_from', ['name' => $ageGroups['programTemplate']]) }}
                </span>
            </p>
        @endif

        <x-monthly-reports.beneficiaries-table :rows="\App\Support\Reporting\BeneficiaryLayout::rows($layout)" />
    </div>
</details>
