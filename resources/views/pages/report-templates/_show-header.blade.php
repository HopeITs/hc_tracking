{{-- The template page header: back link, breadcrumb, the place as the title, the template's status, and the banners. Expects $template and $canManageTemplate. --}}
<x-ui.detail-header
    :back="\App\Support\BackUrl::for(route('report-templates.index'))"
    :breadcrumbs="[['label' => __('titles.report_templates'), 'url' => route('report-templates.index')], ['label' => $this->placeTitle]]"
    :title="$this->placeTitle"
    data-report-template-place
>
    <x-slot:badge>
        <span @class([
            'inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-semibold',
            'bg-secondary-soft text-status-critical dark:bg-surface-2' => $template->status === \App\Enums\ReportTemplateStatus::Pending,
            'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink' => $template->status !== \App\Enums\ReportTemplateStatus::Pending,
        ]) data-test="template-status" data-template-status="{{ $template->status->value }}">{{ $template->status->label() }}</span>
    </x-slot:badge>
</x-ui.detail-header>

@unless ($canManageTemplate)
    <p class="flex items-start gap-2 rounded-xl border border-secondary-soft bg-secondary-soft px-4 py-3 text-sm text-secondary-dark dark:border-line dark:bg-surface-2 dark:text-ink" data-test="template-read-only">
        <flux:icon name="lock-closed" variant="micro" class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
        <span>{{ __('report_templates.show.read_only') }}</span>
    </p>
@endunless

@if ($template->status === \App\Enums\ReportTemplateStatus::Pending)
    <p role="status" class="flex items-start gap-2 rounded-xl bg-primary px-4 py-3 text-sm font-semibold text-white" data-test="template-pending-banner">
        <flux:icon name="exclamation-circle" variant="mini" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <span>{{ $canManageTemplate ? __('report_templates.show.pending_banner_manager') : __('report_templates.show.pending_banner') }}</span>
    </p>
@endif
