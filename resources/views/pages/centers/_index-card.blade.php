{{--
    One center on the Centers register: where it is, its proposal, one state
    word with its icon (never colour alone), the responsible and their
    answer, its dates and beneficiaries. The eye opens its card on its
    proposal (a center has no page of its own). Stopped and ended centers
    are greyed; a center with a stop date offers Run again. Reads a card of
    ReadsCenters::centerCards().
--}}
@use('App\Enums\LocationState')
@php
    $state = $card['state'];
    $isDone = in_array($state, [LocationState::Stopped, LocationState::Ended], true);
    $needsAction = in_array($state, [...LocationState::waiting(), LocationState::Declined], true);
    $dateText = fn (\Carbon\CarbonInterface $date): string => $date->translatedFormat(__('formats.date'));
@endphp

<article
    @class(['flex flex-col gap-2.5 rounded-lg border border-secondary-soft p-3.5 dark:border-line', 'opacity-70' => $isDone])
    wire:key="center-{{ $card['id'] }}"
    data-center-row="{{ $card['id'] }}"
    data-center-state="{{ $state->value }}"
>
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="type-heading text-secondary-dark dark:text-ink" dir="auto" data-center-name>{{ $card['name'] }}</p>
            <p class="truncate text-xs text-secondary-medium dark:text-ink-muted" dir="auto" data-center-proposal>{{ $card['proposal'] }}</p>
        </div>
        <div class="flex shrink-0 items-center gap-1.5">
            <x-ui.button tone="ghost" size="sm" icon="eye" class="size-11! touch-manipulation @sm/directory:size-9!" :href="$card['url']" wire:navigate :aria-label="__('common.view_name', ['name' => $card['name']])" data-test="center-open-{{ $card['id'] }}" />
            @if ($card['canEdit'])
                <x-ui.button tone="ghost" size="sm" icon="pencil-square" class="size-11! touch-manipulation @sm/directory:size-9!" wire:click="openEditCenter({{ $card['id'] }})" :aria-label="__('common.edit_name', ['name' => $card['name']])" data-test="center-edit-{{ $card['id'] }}" />
            @endif
            @if ($card['canStop'] && ! $card['stopped'])
                <x-ui.button tone="ghost" size="sm" icon="stop-circle" class="size-11! touch-manipulation @sm/directory:size-9!" wire:click="openStopCenter({{ $card['id'] }})" :aria-label="__('centers.stop.button_name', ['name' => $card['name']])" data-test="center-stop-{{ $card['id'] }}" />
            @endif
            @if ($card['canStop'] && $card['restartable'])
                <x-ui.button tone="ghost" size="sm" icon="arrow-path" class="size-11! touch-manipulation @sm/directory:size-9!" wire:click="openRestartCenter({{ $card['id'] }})" :aria-label="__('centers.stop.restart_name', ['name' => $card['name']])" data-test="center-restart-{{ $card['id'] }}" />
            @endif
            @if ($card['canDelete'])
                <x-ui.button tone="ghost" size="sm" icon="trash" class="size-11! touch-manipulation @sm/directory:size-9!" wire:click="confirmDeleteCenter({{ $card['id'] }})" :aria-label="__('common.delete_name', ['name' => $card['name']])" data-test="center-delete-{{ $card['id'] }}" />
            @endif
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <span
            @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'bg-secondary-dark text-white dark:bg-ink dark:text-surface-0' => $state === LocationState::Running,
                'border border-primary/40 text-primary dark:border-brand/50 dark:text-brand-text' => $needsAction,
                'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink' => $state !== LocationState::Running && ! $needsAction,
            ])
            data-center-state-word
        >
            <flux:icon :name="$state->icon()" variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
            {{ $state->label() }}
        </span>

        @if ($card['joinedOn'] !== null)
            <span class="text-xs tabular-nums text-secondary-medium dark:text-ink-muted">{{ __('centers.card.joined', ['date' => $dateText($card['joinedOn'])]) }}</span>
        @endif
        @if ($card['stoppedOn'] !== null)
            <span class="text-xs tabular-nums text-secondary-medium dark:text-ink-muted" data-center-stop>{{ __($card['stopped'] ? 'centers.card.stopped' : 'centers.card.stops', ['date' => $dateText($card['stoppedOn'])]) }}</span>
        @endif
    </div>

    <dl class="grid gap-1 text-xs text-secondary-medium dark:text-ink-muted">
        <div class="flex flex-wrap gap-x-1.5" data-center-responsible>
            <dt class="font-semibold text-secondary-dark dark:text-ink">{{ __('centers.card.responsible') }}:</dt>
            <dd dir="auto">
                @if ($card['responsible'] === null)
                    {{ __('centers.card.no_responsible') }}
                @else
                    {{ $card['responsible'] }}@if ($card['answer'] !== null) · <span @class(['font-semibold text-primary dark:text-brand-text' => $card['answer'] !== 'accepted'])>{{ __('centers.card.'.$card['answer']) }}</span>@endif
                @endif
            </dd>
        </div>
        <div class="flex flex-wrap gap-x-1.5" data-center-beneficiaries>
            <dt class="sr-only">{{ __('proposals.target_beneficiaries') }}</dt>
            <dd class="tabular-nums">
                @if ($card['beneficiaries'] === null)
                    {{ __('centers.card.no_beneficiaries') }}
                @else
                    {{ trans_choice('centers.card.beneficiaries', $card['beneficiaries'], ['count' => number_format($card['beneficiaries'])]) }}
                    @if ($card['split'] !== null)
                        ({{ __('centers.card.beneficiary_split', $card['split']) }})
                    @endif
                @endif
            </dd>
        </div>
    </dl>
</article>
