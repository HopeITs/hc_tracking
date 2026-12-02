{{-- The tab bar of the template page: Build | Preview a month | Calendar | History. Toggle buttons (aria-pressed), as on the Library. Expects $activeTab. --}}
<div role="group" aria-label="{{ __('report_templates.tabs.label') }}" class="flex flex-wrap gap-1 border-b border-panel-border" data-test="template-tabs">
    @foreach (['build', 'preview', 'calendar', 'history'] as $tabKey)
        <button
            type="button"
            wire:click="setTemplateTab('{{ $tabKey }}')"
            wire:key="template-tab-{{ $tabKey }}"
            id="template-tab-{{ $tabKey }}"
            aria-pressed="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
            data-test="template-tab-{{ $tabKey }}"
            @class([
                '-mb-px min-h-11 cursor-pointer border-b-2 px-4 py-2 text-sm font-semibold focus-visible:outline-2 focus-visible:outline-primary',
                'border-primary text-primary dark:border-brand dark:text-brand-text' => $activeTab === $tabKey,
                'border-transparent text-secondary-medium hover:text-secondary-dark dark:text-ink-muted dark:hover:text-ink' => $activeTab !== $tabKey,
            ])
        >{{ __('report_templates.tabs.'.$tabKey) }}</button>
    @endforeach
</div>
