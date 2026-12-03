{{--
    The four wizard steps as circles on one line, spread edge to edge: done
    steps are red-outlined with a check and show what was picked (up to two
    lines); hovering one lights it up with a pencil, and a click goes back to
    it. The current step is solid red; upcoming ones show a short hint. A free
    place skips step 3, so it shows as done ("New report") but cannot be
    reopened. Phones get one "Step 2 of 4" line with a progress bar.
--}}
@php
    $picked = [
        'proposal' => $this->proposal?->name,
        'place' => $this->placeEntry['label'] ?? null,
        'way' => match (true) {
            $this->placeIsFree => __('report_template_wizard.picked.new'),
            $this->way === 'create' => __('report_template_wizard.picked.create'),
            $this->isJoining => __('report_template_wizard.picked.join', ['names' => $this->joinableTemplates->firstWhere('id', (int) $this->way)?->proposals->pluck('name')->implode(' · ') ?? '']),
            default => null,
        },
        'indicators' => null,
    ];
@endphp

<nav aria-label="{{ __('report_template_wizard.title') }}" data-test="wizard-stepper">
    <div class="flex flex-col gap-2 sm:hidden">
        <p class="text-sm font-semibold text-secondary-dark dark:text-ink">
            <span class="tabular-nums text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.step_of', ['current' => $step, 'total' => count($steps)]) }}</span>
            · {{ __('report_template_wizard.steps.'.$steps[$step - 1]) }}
        </p>
        <div class="h-1 overflow-hidden rounded-full bg-secondary-soft dark:bg-line">
            <div class="h-full rounded-full bg-primary dark:bg-brand" style="width: {{ $step / count($steps) * 100 }}%"></div>
        </div>
    </div>

    <ol class="hidden grid-cols-[repeat(3,minmax(0,1fr))_minmax(0,auto)] sm:grid">
        @foreach ($steps as $index => $name)
            @php
                $number = $index + 1;
                $isCurrent = $number === $step;
                $isDone = $number < $step;
                $canReopen = $isDone && ! ($name === 'way' && $this->placeIsFree);
                $detail = $isDone ? $picked[$name] : __('report_template_wizard.hints.'.$name);
            @endphp
            <li class="relative min-w-0" data-wizard-step="{{ $number }}" @if ($isCurrent) aria-current="step" @endif>
                @unless ($loop->last)
                    <span @class([
                        'absolute top-[1.375rem] h-0.5 -translate-y-1/2 start-12 end-1 rounded-full',
                        'bg-primary dark:bg-brand' => $isDone,
                        'bg-secondary-soft dark:bg-line' => ! $isDone,
                    ]) aria-hidden="true"></span>
                @endunless

                <button
                    type="button"
                    @if ($canReopen) wire:click="goToStep({{ $number }})" @else disabled @endif
                    @class([
                        'group flex min-w-0 max-w-full flex-col items-start gap-2 rounded-lg p-1.5 text-start transition',
                        'w-[calc(100%-3.5rem)] cursor-pointer hover:bg-secondary-soft/60 focus-visible:bg-secondary-soft/60 focus-visible:outline-none dark:hover:bg-surface-2 dark:focus-visible:bg-surface-2' => $canReopen,
                        'w-[calc(100%-3.5rem)] cursor-default' => ! $canReopen && ! $loop->last,
                        'cursor-default' => ! $canReopen && $loop->last,
                    ])
                    @if ($canReopen) title="{{ __('report_template_wizard.change') }}: {{ __('report_template_wizard.steps.'.$name) }}" @endif
                >
                    <span @class([
                        'relative flex size-8 shrink-0 items-center justify-center rounded-full text-sm leading-none font-bold tabular-nums transition',
                        'bg-primary text-white dark:bg-brand' => $isCurrent,
                        'border-2 border-primary bg-white text-primary group-hover:bg-primary group-hover:text-white dark:border-brand dark:bg-surface-1 dark:text-brand-text dark:group-hover:bg-brand dark:group-hover:text-white' => $isDone,
                        'border-2 border-secondary-soft bg-white text-secondary-medium dark:border-line dark:bg-surface-1 dark:text-ink-muted' => ! $isCurrent && ! $isDone,
                    ])>
                        @if ($isDone)
                            <flux:icon.check variant="micro" class="size-4" />
                        @else
                            {{-- Somar Sans digits sit about 1px high in their line box; this centres the ink. --}}
                            <span class="translate-y-px">{{ $number }}</span>
                        @endif
                    </span>

                    <span class="flex w-full min-w-0 flex-col">
                        <span class="flex min-w-0 items-center gap-1.5">
                            <span @class([
                                'truncate text-sm',
                                'font-bold text-secondary-dark dark:text-ink' => $isCurrent,
                                'font-semibold text-secondary-dark dark:text-ink' => $isDone,
                                'font-semibold text-secondary-medium dark:text-ink-muted' => ! $isCurrent && ! $isDone,
                            ])>{{ __('report_template_wizard.steps.'.$name) }}</span>
                            @if ($canReopen)
                                <flux:icon.pencil-square variant="micro" class="size-3.5 shrink-0 text-primary opacity-0 transition group-hover:opacity-100 group-focus-visible:opacity-100 dark:text-brand-text" />
                                <span class="sr-only">{{ __('report_template_wizard.change') }}</span>
                            @endif
                        </span>

                        @if (filled($detail))
                            <span class="line-clamp-2 break-words text-xs text-secondary-medium dark:text-ink-muted" dir="auto" title="{{ $detail }}" data-test="wizard-step-detail-{{ $number }}">{{ $detail }}</span>
                        @endif
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
</nav>
