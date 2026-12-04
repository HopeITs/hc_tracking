{{--
    The Edit / Save / Cancel bar of a builder card on the template page
    (EditsTemplateSections). Read mode shows Edit; edit mode shows Save
    changes and Cancel, or Done for the Extra fields card, whose own form
    saves each field. Only the MEAL Manager sees it. Expects $section,
    $sectionTitle, $canManageTemplate and $editingTemplateSection.
--}}
@if ($canManageTemplate)
    <div class="flex shrink-0 flex-wrap items-center gap-2" data-test="template-section-actions-{{ $section }}">
        @if ($editingTemplateSection !== $section)
            <x-ui.button tone="secondary" size="sm" icon="pencil-square" type="button" class="min-h-11 md:min-h-9" wire:click="editTemplateSection('{{ $section }}')" wire:target="editTemplateSection" wire:loading.attr="disabled" :aria-label="__('report_templates.save.edit_section', ['section' => $sectionTitle])" data-test="template-edit-{{ $section }}">
                {{ __('report_templates.save.edit') }}
            </x-ui.button>
        @elseif ($section === 'fields')
            <x-ui.button tone="secondary" size="sm" icon="check" type="button" class="min-h-11 md:min-h-9" wire:click="cancelTemplateSection" data-test="template-done-{{ $section }}">
                {{ __('report_templates.save.done') }}
            </x-ui.button>
        @else
            <x-ui.button tone="ghost" size="sm" type="button" class="min-h-11 md:min-h-9" wire:click="cancelTemplateSection" data-test="template-cancel-{{ $section }}">
                {{ __('report_templates.save.cancel') }}
            </x-ui.button>
            <x-ui.button tone="primary" size="sm" icon="check" type="button" class="min-h-11 md:min-h-9" wire:click="askSaveTemplateSection" wire:target="askSaveTemplateSection" wire:loading.attr="disabled" data-test="template-save-{{ $section }}">
                {{ __('report_templates.save.save') }}
            </x-ui.button>
        @endif
    </div>
@endif
