<?php

use App\Livewire\Concerns\ManagesNarrativeBank;
use App\Models\NarrativeQuestion;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The org-wide narrative question bank (contracts.md 12.4, D-43). Only MEAL
 * (narrative-questions.manage) opens it: there is no view permission. The
 * list, search, dialogs and every write live in ManagesNarrativeBank, shared
 * with the Question bank tab of the Library (report-templates/library); this
 * page is no longer routed (admin/narrative-questions redirects there) but
 * stays the bank's component for its tests and direct callers.
 */
new #[Layout('layouts::desk'), Title('titles.narrative_questions')] class extends Component {
    use ManagesNarrativeBank;

    public function mount(): void
    {
        Gate::authorize('viewAny', NarrativeQuestion::class);
    }
};
?>

@php
    $focusCounts = $this->focusCounts;
    $groups = $this->groups;
    $visibleCount = collect($groups)->sum(fn (array $group): int => $group['questions']->count());
    $bankIsEmpty = $this->questions->isEmpty();
    $filtersAreActive = trim($search) !== '' || $focus !== '';
@endphp

<x-desk.register class="@container/directory" heading-id="narrative-questions-heading" :title="__('titles.narrative_questions')" :count="$this->questions->count()" data-tour="narrative-questions-page">
    <x-slot:actions>
        <x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-narrative-question" data-tour="narrative-questions-create" data-quick-create>
            {{ __('narrative_questions.add_question') }}
        </x-ui.button>
    </x-slot:actions>
    <x-slot:search>
        <x-desk.register-search :label="__('narrative_questions.search')" :placeholder="__('narrative_questions.search_placeholder')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <p class="sr-only" aria-live="polite" aria-atomic="true">{{ $announcement }}</p>

    @if ($bankIsEmpty)
        <x-ui.empty-state icon="chat-bubble-bottom-center-text" :heading="__('narrative_questions.empty_heading')" :body="__('narrative_questions.empty_body')">
            <x-slot:action>
                <x-ui.button tone="primary" icon="plus" wire:click="openCreateModal" data-test="empty-create-narrative-question">{{ __('narrative_questions.add_question') }}</x-ui.button>
            </x-slot:action>
        </x-ui.empty-state>
    @else
        @include('pages.admin._narrative-questions-focus-bar')

        @if ($visibleCount === 0)
            <x-ui.empty-state icon="funnel" :heading="__('narrative_questions.no_match')" :body="__('common.change_the_search_or_filters_and_try_again')">
                <x-slot:action>
                    <x-ui.button size="sm" wire:click="clearFilters" data-test="empty-reset-filters">{{ __('common.reset_filters') }}</x-ui.button>
                </x-slot:action>
            </x-ui.empty-state>
        @else
            @include('pages.admin._narrative-questions-list')
        @endif
    @endif

    @include('pages.admin._narrative-questions-modal')

    @include('pages.admin._narrative-questions-confirm-modals')
</x-desk.register>
