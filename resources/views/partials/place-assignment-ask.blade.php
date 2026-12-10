{{--
    The centers of this page's proposals that wait for the signed-in person to
    accept being their responsible (RespondsToPlaceAssignments). Until they
    accept, the center waits for them and its monthly reports cannot start.
    Decline asks for a reason in a small dialog on this page.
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
                @if ($item['assignment'] !== null)
                    <x-ui.button size="sm" tone="ghost" wire:click="openPlaceDecline({{ $item['row']->id }})" data-test="decline-place-{{ $item['row']->id }}">{{ __('places.assignment.decline') }}</x-ui.button>
                @endif
            </div>
        @endforeach
    </div>
@endif

<x-ui.modal
    wire:model="showPlaceDecline"
    size="md"
    :title="__('centers.decline.title')"
    :description="__('centers.decline.help')"
    submit="declinePlaceAssignment"
    close="closePlaceDecline"
    required-note
    data-test="place-decline-modal"
>
    @if ($showPlaceDecline)
        @php
            $decliningItem = $this->myPlaceAssignments->first(fn (array $item): bool => $item['row']->id === $decliningPlaceId);
        @endphp
        <div class="grid gap-y-4">
            @if ($decliningItem !== null)
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink" dir="auto" data-test="place-decline-name">{{ $decliningItem['label'] }}</p>
            @endif
            <x-ui.form-textarea wire:model="placeDeclineNote" :label="__('centers.decline.reason')" rows="3" required autofocus data-test="place-decline-reason" />
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="declinePlaceAssignment" data-test="place-decline-save">{{ __('centers.decline.save') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>
