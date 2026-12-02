<?php

use App\Actions\ProgramTemplates\SaveProgramTemplate;
use App\Livewire\Concerns\ManagesNarrativeBank;
use App\Models\NarrativeQuestion;
use App\Models\Program;
use App\Models\ProgramTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The Library (Report Template Builder, Task 1.8): the program templates of
| every program and the narrative question bank. Seen by the roles holding
| report-templates.library; changed by the MEAL Manager alone. The bank tab
| reuses the NarrativeQuestions list, dialogs and actions (ManagesNarrativeBank).
*/
new #[Layout('layouts::desk'), Title('titles.library')] class extends Component {
    use ManagesNarrativeBank;

    /** templates | bank */
    #[Url(except: 'templates')]
    public string $tab = 'templates';

    public bool $showNewModal = false;

    public string $newProgramId = '';

    public string $newName = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', ProgramTemplate::class);

        $this->tab = $this->tab === 'bank' ? 'bank' : 'templates';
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
     * The program templates, programs in name order, each template with its counts.
     *
     * @return Collection<int, ProgramTemplate>
     */
    #[Computed]
    public function programTemplates(): Collection
    {
        return ProgramTemplate::query()
            ->withCount(['indicators', 'questions', 'reportTemplates'])
            ->orderBy('name')
            ->get();
    }

    /**
     * Program templates grouped by program, in program name order.
     *
     * @return \Illuminate\Support\Collection<int, array{program: Program, templates: Collection<int, ProgramTemplate>}>
     */
    #[Computed]
    public function groupedTemplates(): \Illuminate\Support\Collection
    {
        $programs = Program::query()->whereKey($this->programTemplates->pluck('program_id')->unique()->all())->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return $programs->map(fn (Program $program): array => [
            'program' => $program,
            'templates' => $this->programTemplates->where('program_id', $program->id)->values(),
        ])->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Program>
     */
    #[Computed]
    public function programOptions(): \Illuminate\Support\Collection
    {
        return Program::query()->active()->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function openNewModal(): void
    {
        Gate::authorize('manage', ProgramTemplate::class);

        $this->resetValidation();
        $this->newProgramId = '';
        $this->newName = '';
        $this->showNewModal = true;
    }

    public function closeNewModal(): void
    {
        $this->showNewModal = false;
    }

    public function createTemplate(): void
    {
        try {
            $template = app(SaveProgramTemplate::class)->handle(null, ['name' => $this->newName, 'program_id' => $this->newProgramId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [match ($key) {
                    'program_id' => 'newProgramId',
                    default => 'newName',
                } => $messages])->all(),
            );
        }

        $this->showNewModal = false;

        $this->redirectRoute('report-templates.library.show', $template, navigate: true);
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
    <x-slot:actions>
        @if (! $onBank && $this->canManage)
            <x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openNewModal" data-test="new-program-template">
                {{ __('program_templates.library.new') }}
            </x-ui.button>
        @elseif ($onBank && $this->canEditBank)
            <x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-narrative-question">
                {{ __('narrative_questions.add_question') }}
            </x-ui.button>
        @endif
    </x-slot:actions>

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
