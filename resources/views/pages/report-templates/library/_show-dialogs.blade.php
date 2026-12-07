{{--
    The MEAL Manager's dialogs on a library template: confirm Duplicate,
    confirm Delete, and the sticky bar that applies unapplied changes to new
    report templates only or to the running ones too. Included by
    ⚡show.blade.php.
--}}
@if ($canManage)
    <x-ui.confirm-modal
        wire:model="showDuplicateModal"
        tone="neutral"
        icon="document-duplicate"
        close="closeDuplicateModal"
        :title="__('program_templates.show.duplicate_title')"
        :message="$showDuplicateModal ? __('program_templates.show.duplicate_body', ['name' => __('program_templates.copy_name', ['name' => $template->name])]) : null"
        confirm="duplicate"
        :confirm-label="__('program_templates.show.duplicate')"
        confirm-test="confirm-duplicate-program-template"
    />

    <x-ui.confirm-modal
        permanent
        wire:model="showDeleteModal"
        close="closeDeleteModal"
        :title="__('program_templates.show.delete_title')"
        :message="$showDeleteModal ? __('program_templates.show.delete_body', ['name' => $template->name]) : null"
        confirm="deleteTemplate"
        :confirm-label="__('program_templates.show.delete_confirm')"
        confirm-test="confirm-delete-program-template"
    />

    @if ($template->has_unapplied_changes)
        <div class="fixed inset-x-0 bottom-0 z-30 border-t border-panel-border bg-white px-4 py-3 shadow-raised dark:bg-surface-1" role="region" aria-label="{{ __('program_templates.show.apply_label') }}" data-test="apply-bar">
            <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-3">
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('program_templates.show.apply_label') }}</p>
                <x-ui.button wire:click="apply(false)" data-test="apply-new-only">{{ __('program_templates.show.apply_new_only') }}</x-ui.button>
                <x-ui.button tone="primary" wire:click="apply(true)" data-test="apply-running">{{ __('program_templates.show.apply_running', ['count' => $this->runningCount]) }}</x-ui.button>
                <p class="type-meta basis-full text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.running_note') }}</p>
            </div>
        </div>
    @endif
@endif
