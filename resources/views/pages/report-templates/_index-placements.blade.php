{{-- "Waiting for a reporting choice": the proposals whose place already has a report. MEAL Manager only. --}}
<section class="mb-4 rounded-xl border border-secondary-soft bg-white shadow-card dark:border-transparent dark:bg-surface-1 dark:shadow-raised" data-test="placement-list">
    <h2 class="border-b border-secondary-soft px-4 py-2 text-sm font-bold text-secondary-dark dark:border-line dark:text-ink">{{ __('report_templates.index.waiting_heading') }}</h2>
    <ul class="divide-y divide-secondary-soft dark:divide-line">
        @foreach ($this->matchingPlacementRows as $row)
            <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" wire:key="placement-{{ $row['placement']->id }}" data-placement-row="{{ $row['placement']->id }}">
                <div class="min-w-0">
                    <span class="block font-semibold" dir="auto">{{ $row['name'] }}</span>
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted" dir="auto">{{ collect([$row['cityName'], $row['programName'], $row['centerName']])->filter()->implode(' · ') }}</span>
                </div>
                <x-ui.button tone="primary" size="sm" :href="route('report-templates.create', ['proposal' => $row['placement']->proposal_id, 'place' => $row['placement']->place()->key()])" wire:navigate data-placement-decide>{{ __('report_templates.placement_review') }}</x-ui.button>
            </li>
        @endforeach
    </ul>
</section>
