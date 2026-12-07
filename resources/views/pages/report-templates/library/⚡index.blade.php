<?php

use App\Livewire\Concerns\ManagesNarrativeBank;
use App\Models\NarrativeQuestion;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Support\DefaultProgramTemplates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The report templates library (Report Template Builder, Task 1.8): the
| program templates of every program as one searchable card grid, and the
| narrative question bank. Seen by the roles holding report-templates.library;
| changed by the MEAL Manager alone. A new template is made by duplicating one
| from its own page, never from here. The bank tab reuses the
| NarrativeQuestions list, dialogs and actions (ManagesNarrativeBank).
*/
new #[Layout('layouts::desk'), Title('titles.library')] class extends Component {
    use ManagesNarrativeBank;

    /** templates | bank */
    #[Url(except: 'templates')]
    public string $tab = 'templates';

    /** The templates tab's search; the bank keeps its own $search. */
    #[Url(as: 'q', except: '')]
    public string $templateSearch = '';

    /** A program id, or '' for every program. */
    #[Url(except: '')]
    public string $program = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', ProgramTemplate::class);

        $this->tab = $this->tab === 'bank' ? 'bank' : 'templates';

        if (Gate::allows('manage', ProgramTemplate::class)) {
            DefaultProgramTemplates::ensure();
        }
    }

    /**
     * Only the MEAL Manager edits the bank here, even though every MEAL
     * officer holds narrative-questions.manage on the old page.
     */
    protected function authorizeBankEditing(): void
    {
        Gate::authorize('manage', ProgramTemplate::class);
    }

    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('manage', ProgramTemplate::class);
    }

    /**
     * Whether the bank tab shows the editing controls.
     */
    #[Computed]
    public function canEditBank(): bool
    {
        return $this->canManage && Gate::allows('create', NarrativeQuestion::class);
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab === 'bank' ? 'bank' : 'templates';
    }

    /**
     * Every program template with its program and counts.
     *
     * @return Collection<int, ProgramTemplate>
     */
    #[Computed]
    public function programTemplates(): Collection
    {
        return ProgramTemplate::query()
            ->with('program')
            ->withCount(['indicators', 'questions', 'reportTemplates'])
            ->get();
    }

    /**
     * The programs that have a template, in name order, for the filter.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function programOptions(): array
    {
        return $this->programTemplates
            ->map(fn (ProgramTemplate $template): ?Program => $template->program)
            ->filter()
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->mapWithKeys(fn (Program $program): array => [$program->id => $program->name])
            ->all();
    }

    /**
     * The templates left by the search and the program filter, by program
     * name then template name.
     *
     * @return \Illuminate\Support\Collection<int, ProgramTemplate>
     */
    #[Computed]
    public function visibleTemplates(): \Illuminate\Support\Collection
    {
        $needle = Str::lower(trim($this->templateSearch));

        return $this->programTemplates->toBase()
            ->when($this->program !== '', fn ($templates) => $templates->where('program_id', (int) $this->program))
            ->when($needle !== '', fn ($templates) => $templates->filter(
                fn (ProgramTemplate $template): bool => Str::contains(Str::lower($template->name.' '.($template->program?->name ?? '')), $needle),
            ))
            ->sort(fn (ProgramTemplate $a, ProgramTemplate $b): int => strnatcasecmp($a->program?->name ?? '', $b->program?->name ?? '') ?: strnatcasecmp($a->name, $b->name))
            ->values();
    }
};
?>

@php
    $onBank = $tab === 'bank';
    $tabs = [
        'templates' => __('program_templates.library.tab_templates'),
        'bank' => __('program_templates.library.tab_bank'),
    ];
@endphp

<x-desk.register class="@container/directory" heading-id="library-heading" :title="__('program_templates.library.title')" data-test="library-page">
    @if ($onBank && $this->canEditBank)
        <x-slot:actions>
            <x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-narrative-question">
                {{ __('narrative_questions.add_question') }}
            </x-ui.button>
        </x-slot:actions>
    @endif

    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('program_templates.library.tabs_label') }}" data-test="library-tabs">
        @foreach ($tabs as $key => $label)
            <button
                type="button"
                wire:click="showTab('{{ $key }}')"
                wire:key="library-tab-{{ $key }}"
                aria-pressed="{{ $tab === $key ? 'true' : 'false' }}"
                data-test="library-tab-{{ $key }}"
                @class([
                    'min-h-11 cursor-pointer rounded-xl border px-4 py-2 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium',
                    'border-primary bg-primary text-white dark:border-brand dark:bg-brand' => $tab === $key,
                    'border-secondary-soft bg-white text-secondary-dark hover:border-secondary-light dark:border-line dark:bg-surface-1 dark:text-ink' => $tab !== $key,
                ])
            >{{ $label }}</button>
        @endforeach
    </div>

    @if ($onBank)
        @include('pages.report-templates.library._index-bank')
    @else
        @include('pages.report-templates.library._index-templates')
    @endif
</x-desk.register>
