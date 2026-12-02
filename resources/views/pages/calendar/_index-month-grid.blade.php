{{--
    The month grid of calendar/index: weekday headers and one cell per day
    with that day's chips. Included by ⚡index.blade.php, whose top PHP block
    defines $calendar, $today, $focusedType, $focusedGroupKeys,
    $allGroupKeys, $typeRingClasses, $typeDotClasses, $proposalTone and
    $projectTone.
--}}
                <div class="grid grid-cols-7 border-b border-secondary-soft bg-secondary-soft/40 text-center text-xs font-semibold uppercase tracking-wide text-secondary-medium dark:border-line dark:bg-surface-2 dark:text-ink-muted">
                    @foreach ($calendar['weeks'][0] as $weekdayHeader)
                        <div class="py-2">{{ $weekdayHeader->translatedFormat(__('formats.weekday_short')) }}</div>
                    @endforeach
                </div>

                <div class="grid grid-cols-7">
                    @foreach ($calendar['weeks'] as $week)
                        @foreach ($week as $day)
                            @php
                                $isCurrentMonth = $day->month === $calendar['month']->month;
                                $isToday = $day->isSameDay($today);
                                $dayFocusedCount = $focusedType === null ? 0 : collect($focusedGroupKeys[$focusedType])->sum(fn (string $key) => $calendar[$key]->get($day->toDateString(), new \Illuminate\Support\Collection)->count());
                                $dayItemCount = collect($allGroupKeys)->sum(fn (string $key) => $calendar[$key]->get($day->toDateString(), new \Illuminate\Support\Collection)->count());
                            @endphp
                            <div
                                wire:key="calendar-day-{{ $day->toDateString() }}"
                                @if ($canAdd)
                                x-on:click="menuOpen = true; menuX = $event.clientX; menuY = $event.clientY; menuDate = '{{ $day->toDateString() }}'"
                                x-on:contextmenu.prevent="menuOpen = true; menuX = $event.clientX; menuY = $event.clientY; menuDate = '{{ $day->toDateString() }}'"
                                @endif
                                @class([
                                    'flex min-h-28 flex-col gap-1 border-b border-e border-secondary-soft p-1.5 text-start last:border-e-0 [&:nth-child(7n)]:border-e-0 dark:border-line transition-opacity',
                                    'cursor-pointer hover:bg-secondary-soft/40 dark:hover:bg-surface-2' => $canAdd,
                                    'opacity-40' => ! $isCurrentMonth,
                                    'opacity-50' => $focusedType !== null && $dayFocusedCount === 0,
                                    'ring-2 ring-inset '.$typeRingClasses[$focusedType ?? 'task'] => $focusedType !== null && $dayFocusedCount > 0,
                                ])
                                data-test="calendar-day-{{ $day->toDateString() }}"
                            >
                                @php
                                    $dayNumberClasses = [
                                        'inline-flex size-6 items-center justify-center rounded-full text-xs font-semibold tabular-nums',
                                        'bg-primary dark:bg-ink dark:text-surface-0 text-white' => $isToday,
                                        'text-secondary-dark dark:text-ink' => ! $isToday,
                                    ];
                                @endphp
                                @if ($canAdd)
                                    {{-- The day number opens the add menu from the keyboard too; a mouse click anywhere in the cell still does. --}}
                                    <button
                                        type="button"
                                        x-on:click.stop="const box = $el.getBoundingClientRect(); menuOpen = true; menuX = box.left; menuY = box.bottom; menuDate = '{{ $day->toDateString() }}'"
                                        aria-label="{{ __('calendar.add_on_day', ['date' => $day->translatedFormat(__('formats.date'))]) }}"
                                        @class(array_merge($dayNumberClasses, ['cursor-pointer focus-visible:outline-2 focus-visible:outline-primary']))
                                        data-test="calendar-day-add-{{ $day->toDateString() }}"
                                    >{{ $day->day }}</button>
                                @else
                                    <span @class($dayNumberClasses)>{{ $day->day }}</span>
                                @endif

                                @if ($dayItemCount > 0)
                                    {{-- Phone cells are too narrow for chip names: a count opens the day list instead. --}}
                                    <button type="button" wire:click.stop="openDayDetail('{{ $day->toDateString() }}')" class="flex min-h-9 w-full cursor-pointer items-center justify-center rounded bg-secondary-soft px-1 text-[11px] leading-tight font-semibold text-secondary-dark sm:hidden dark:bg-surface-2 dark:text-ink" data-test="calendar-day-count-{{ $day->toDateString() }}">
                                        {{ trans_choice('calendar.items_short', $dayItemCount, ['count' => $dayItemCount]) }}
                                    </button>
                                @endif

                                <div
                                    class="flex min-h-4 flex-1 flex-col gap-1 max-sm:[&>*]:hidden sm:[&>*:nth-child(n+4)]:hidden"
                                    x-data="taskDropList('my-calendar', (wire, id) => wire.rescheduleTask(id, '{{ $day->toDateString() }}'))"
                                    @if ($dayItemCount > 0)
                                        wire:click.stop="openDayDetail('{{ $day->toDateString() }}')"
                                        role="button"
                                        tabindex="0"
                                        data-test="calendar-day-content-{{ $day->toDateString() }}"
                                    @endif
                                >
                                    @include('pages.calendar._item-chips', ['day' => $day, 'calendar' => $calendar, 'taskTone' => $this->taskTone(...), 'reportTone' => $this->reportTone(...), 'monthlyReportTone' => $this->monthlyReportTone(...), 'isMonthlyReportLate' => $this->isMonthlyReportLate(...), 'monthlyReportPlace' => $this->monthlyReportPlace(...), 'proposalTone' => $proposalTone, 'transferTone' => $this->transferTone(...), 'donorFollowUpTone' => $this->donorFollowUpTone(...), 'donorReportTone' => $this->donorReportTone(...), 'projectTone' => $projectTone, 'projectEndTone' => $this->projectEndTone(...), 'isLate' => $this->isLate(...), 'typeDotClasses' => $typeDotClasses])
                                </div>

                                @if ($dayItemCount > 3)
                                    {{-- A busy day shows its first three chips; the rest are one click away in the day list. --}}
                                    <button type="button" wire:click.stop="openDayDetail('{{ $day->toDateString() }}')" class="hidden w-fit cursor-pointer rounded px-1 text-[10px] font-semibold text-secondary-medium hover:bg-secondary-soft sm:block dark:text-ink-muted dark:hover:bg-surface-2" data-test="calendar-day-more-{{ $day->toDateString() }}">
                                        {{ trans_choice('calendar.more_items', $dayItemCount - 3, ['count' => $dayItemCount - 3]) }}
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                </div>
