{{-- The "History" tab: the template's recorded activity, newest first. Expects $template. --}}
<section class="flex flex-col gap-3" data-test="template-history" aria-labelledby="template-tab-history">
    <h2 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.history_title') }}</h2>
    <livewire:activity.timeline :subjects="['report_template' => [$template->id]]" :key="'report-template-activity-'.$template->id" />
</section>
