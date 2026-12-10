{{--
    "Centers" section of proposals/show (spec 2026-12-09 §6.3): one card per
    center (city · program), its HR centers as lines inside the card, each
    with its own dates and its own Stop. A center with no HR center carries
    its dates and Stop on the card. One state word with its icon, never
    colour alone. Counts open the place that already holds that work: tasks
    fold open in the card, files go to Documents, targets to the logical
    framework, reports to Reports and risks to the register (filtered to the
    center). Running centers first, waiting next, stopped and ended last,
    greyed. Reads ReadsProposalCenters::centerCards(); the dialogs live in
    _sec-centers-modals. Included by _show-more.blade.php.
--}}
@use('App\Enums\LocationState')
@use('App\Enums\TaskStatus')
@php
    $cards = $this->centerCards;
    $dateText = fn (?\Carbon\CarbonInterface $date): string => $date?->translatedFormat(__('formats.date')) ?? '—';
    $addCenter = collect($this->headActions)->first(fn (array $action): bool => in_array($action['key'], ['edit', 'change-request'], true) && ! $action['disabled']);
    $canOpenRisks = $this->canOpenRiskRegister;
    $today = today();
    $taskStatusClass = [
        TaskStatus::Done->value => 'pp-st-done',
        TaskStatus::InProgress->value => 'pp-st-progress',
        TaskStatus::UnderReview->value => 'pp-st-review',
        TaskStatus::Todo->value => '',
    ];
@endphp

<div class="pp-plan" data-centers>
    @if ($addCenter !== null || $this->canFillCenters)
        <div class="pp-row-acts">
            @if ($addCenter !== null)
                <button type="button" class="pp-btn pp-btn-sm" wire:click="{{ $addCenter['call'] }}" data-test="centers-add">
                    <flux:icon.plus variant="micro" class="size-4" aria-hidden="true" />{{ __('centers.section.add_center') }}
                </button>
            @endif
            @if ($this->canFillCenters)
                <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterFill" data-test="add-centers">
                    <flux:icon.building-office-2 variant="micro" class="size-4" aria-hidden="true" />{{ __('proposals.add_centers') }}
                </button>
            @endif
        </div>
    @endif

    @if ($cards === [])
        <div class="pp-empty" data-test="centers-empty">{{ __('centers.section.none') }}</div>
    @endif

    @foreach ($cards as $card)
        @php
            $state = $card['state'];
            $isDone = in_array($state, [LocationState::Stopped, LocationState::Ended], true);
            $pillClass = match (true) {
                $state === LocationState::Running => 'pp-pill-ink',
                $state === LocationState::Declined => 'pp-pill-solid',
                in_array($state, LocationState::waiting(), true) => 'pp-pill-red',
                default => '',
            };
        @endphp
        <article
            id="center-{{ $card['id'] }}"
            @class(['pp-sub flex flex-col gap-3 p-3', 'opacity-70' => $isDone])
            wire:key="center-card-{{ $card['id'] }}"
            data-center-card="{{ $card['id'] }}"
            data-center-state="{{ $state->value }}"
        >
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <b class="pp-grow" dir="auto" data-center-name>{{ $card['name'] }}</b>
                <span class="pp-pill {{ $pillClass }}" data-center-state-word>
                    <flux:icon :name="$state->icon()" variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                    {{ $state->label() }}
                </span>
            </div>

            <div class="flex flex-col gap-1">
                <span class="pp-small" data-center-responsible>
                    {{ __('centers.card.responsible') }}:
                    @if ($card['responsible'] === null)
                        {{ __('centers.card.no_responsible') }}
                    @else
                        <span dir="auto">{{ $card['responsible'] }}</span> · {{ __('centers.card.'.$card['answer']) }}
                    @endif
                </span>
                <span class="pp-small" data-center-facts>
                    @if ($card['beneficiaries'] === null)
                        {{ __('centers.card.no_beneficiaries') }}
                    @else
                        <span class="tabular-nums">{{ trans_choice('centers.card.beneficiaries', $card['beneficiaries'], ['count' => number_format($card['beneficiaries'])]) }}</span>
                        @if ($card['split'] !== null)
                            <span class="tabular-nums">({{ __('centers.card.beneficiary_split', $card['split']) }})</span>
                        @endif
                    @endif
                    · {{ $card['week'] }}
                    · <span dir="auto">{{ $card['sectors'] === [] ? __('centers.card.no_sectors') : implode(__('sectors.list_separator'), $card['sectors']) }}</span>
                </span>
                @if ($state === LocationState::Declined)
                    <span class="pp-small" data-center-blocked>{{ __('centers.unblock.hint') }}</span>
                @endif
            </div>

            @if ($card['lines'] !== [])
                <div class="flex flex-col" data-center-lines>
                    @foreach ($card['lines'] as $line)
                        <div class="pp-lrow" wire:key="center-{{ $card['id'] }}-line-{{ $line['centerId'] }}" data-center-line="{{ $line['centerId'] }}" @if ($line['stopped']) data-line-stopped @endif>
                            <span class="pp-lrow-s">
                                <b dir="auto">{{ $line['name'] }}</b>
                                <span class="pp-small">
                                    @if ($line['joinedOn'] !== null)
                                        {{ __('centers.card.joined', ['date' => $dateText($line['joinedOn'])]) }}
                                    @endif
                                    @if ($line['stoppedOn'] !== null)
                                        @if ($line['joinedOn'] !== null) · @endif
                                        {{ __($line['stopped'] ? 'centers.card.stopped' : 'centers.card.stops', ['date' => $dateText($line['stoppedOn'])]) }}
                                        @if ($line['reason'] !== null)
                                            · <span dir="auto">“{{ $line['reason'] }}”</span>
                                        @endif
                                    @endif
                                    @if ($line['inactive'])
                                        <x-centers.center-inactive-badge :inactive="true" class="ms-1" />
                                    @endif
                                </span>
                            </span>
                            <span class="pp-lrow-r">
                                @if ($card['canStop'])
                                    @if ($line['stoppedOn'] === null)
                                        <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterStop({{ $card['id'] }}, {{ $line['centerId'] }})" aria-label="{{ __('centers.stop.button_name', ['name' => $line['name']]) }}" data-test="stop-center-{{ $card['id'] }}-{{ $line['centerId'] }}">{{ __('centers.stop.button') }}</button>
                                    @else
                                        <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterRestart({{ $card['id'] }}, {{ $line['centerId'] }})" aria-label="{{ __('centers.stop.restart_name', ['name' => $line['name']]) }}" data-test="restart-center-{{ $card['id'] }}-{{ $line['centerId'] }}">{{ __('centers.stop.restart') }}</button>
                                    @endif
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="pp-lrow" data-center-row-dates>
                    <span class="pp-lrow-s">
                        <b>{{ $card['fieldWork'] ? __('centers.card.field_work') : __('centers.card.center_not_set') }}</b>
                        <span class="pp-small">
                            @if ($card['joinedOn'] !== null)
                                {{ __('centers.card.joined', ['date' => $dateText($card['joinedOn'])]) }}
                            @endif
                            @if ($card['stoppedOn'] !== null)
                                @if ($card['joinedOn'] !== null) · @endif
                                {{ __($card['stopped'] ? 'centers.card.stopped' : 'centers.card.stops', ['date' => $dateText($card['stoppedOn'])]) }}
                                @if ($card['reason'] !== null)
                                    · <span dir="auto">“{{ $card['reason'] }}”</span>
                                @endif
                            @endif
                        </span>
                    </span>
                    <span class="pp-lrow-r">
                        @if ($card['canStop'])
                            @if ($card['stoppedOn'] === null)
                                <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterStop({{ $card['id'] }})" aria-label="{{ __('centers.stop.button_name', ['name' => $card['name']]) }}" data-test="stop-center-{{ $card['id'] }}">{{ __('centers.stop.button') }}</button>
                            @else
                                <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterRestart({{ $card['id'] }})" aria-label="{{ __('centers.stop.restart_name', ['name' => $card['name']]) }}" data-test="restart-center-{{ $card['id'] }}">{{ __('centers.stop.restart') }}</button>
                            @endif
                        @endif
                    </span>
                </div>
            @endif

            <div class="pp-figs" data-center-counts>
                <span data-center-count="files">
                    <button type="button" class="pp-link" wire:click="openCenterFiles({{ $card['id'] }})" aria-label="{{ __('centers.card.open_files', ['name' => $card['name']]) }}">{{ __('centers.card.files') }} <b>{{ $card['files'] }}</b></button>
                </span>
                <span data-center-count="risks">
                    @if ($canOpenRisks)
                        <a class="pp-link" href="{{ route('risks.index', ['location' => $card['id']]) }}" wire:navigate aria-label="{{ __('centers.card.open_risks', ['name' => $card['name']]) }}">{{ __('centers.card.risks') }} <b>{{ $card['risks'] }}</b></a>
                    @else
                        {{ __('centers.card.risks') }} <b>{{ $card['risks'] }}</b>
                    @endif
                </span>
                <span data-center-count="targets">
                    <button type="button" class="pp-link" wire:click="showMe('logframe')" aria-label="{{ __('centers.card.open_targets', ['name' => $card['name']]) }}">{{ __('centers.card.targets') }} <b>{{ $card['targets'] }}</b></button>
                </span>
                <span data-center-count="reports">
                    <button type="button" class="pp-link" wire:click="openSection('reports')" aria-label="{{ __('centers.card.open_reports', ['name' => $card['name']]) }}">{{ __('centers.card.reports') }} <b>{{ $card['reports'] }}</b></button>
                </span>
            </div>

            <details class="pp-sub" wire:ignore.self data-center-tasks="{{ $card['id'] }}">
                <summary>
                    <span class="pp-grow">{{ __('centers.card.tasks') }}</span>
                    <span class="pp-small tabular-nums" data-center-count="tasks">{{ __('centers.card.tasks_open', ['open' => $card['openTasks'], 'total' => $card['tasks']->count()]) }}</span>
                    <svg class="pp-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <div class="pp-sub-b">
                    @forelse ($card['tasks'] as $task)
                        @include('pages.proposals._sec-task-row', [
                            'task' => $task,
                            'taskStatusClass' => $taskStatusClass,
                            'today' => $today,
                            'editable' => false,
                        ])
                    @empty
                        <span class="pp-small">{{ __('centers.card.no_tasks') }}</span>
                    @endforelse
                </div>
            </details>

            @if ($card['canEdit'] || $card['canUnblock'])
                <div class="pp-row-acts">
                    @if ($card['canEdit'])
                        <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterEdit({{ $card['id'] }})" aria-label="{{ __('centers.edit.button_name', ['name' => $card['name']]) }}" data-test="edit-center-{{ $card['id'] }}">
                            <flux:icon.pencil-square variant="micro" class="size-4" aria-hidden="true" />{{ __('centers.edit.button') }}
                        </button>
                    @endif
                    @if ($card['canUnblock'])
                        <button type="button" class="pp-btn pp-btn-sm" wire:click="openCenterUnblock({{ $card['id'] }})" aria-label="{{ __('centers.unblock.button_name', ['name' => $card['name']]) }}" data-test="unblock-center-{{ $card['id'] }}">{{ __('centers.unblock.button') }}</button>
                    @endif
                </div>
            @endif
        </article>
    @endforeach
</div>
