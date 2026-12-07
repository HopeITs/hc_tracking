{{--
    The places of this page's proposals that wait for the signed-in person to
    accept being their responsible (RespondsToPlaceAssignments). Until they
    accept, the place stays a draft and its monthly reports cannot start.
--}}
@if ($this->myPlaceAssignments->isNotEmpty())
    <div class="flex flex-col gap-2 rounded-xl border-2 border-primary bg-white px-4 py-3 dark:bg-surface-1" role="status" data-test="place-assignment-ask">
        <p class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('places.assignment.heading') }}</p>
        @foreach ($this->myPlaceAssignments as $item)
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2" wire:key="place-ask-{{ $item['row']->id }}">
                <span class="min-w-0 flex-1 text-sm text-secondary-dark dark:text-ink" dir="auto">
                    {{ $item['assigner'] === null ? __('places.assignment.ask_plain', ['place' => $item['label']]) : __('places.assignment.ask', ['place' => $item['label'], 'assigner' => $item['assigner']]) }}
                </span>
                <x-ui.button size="sm" tone="primary" icon="check" wire:click="acceptPlaceAssignment({{ $item['row']->id }})" wire:loading.attr="disabled" wire:target="acceptPlaceAssignment" data-test="accept-place-{{ $item['row']->id }}">{{ __('places.assignment.accept') }}</x-ui.button>
                @if ($item['declineUrl'] !== null && $item['assignment'] !== null)
                    <x-ui.button size="sm" tone="ghost" :href="$item['declineUrl']" wire:navigate data-test="decline-place-{{ $item['row']->id }}">{{ __('places.assignment.decline') }}</x-ui.button>
                @endif
            </div>
        @endforeach
    </div>
@endif
