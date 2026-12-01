{{-- The schedule the financial manager set: every installment, what is paid toward it and where it stands. --}}
@php
    $installmentRows = $this->sortedInstallments;
    $sortOptions = [
        'date' => __('funding_agreements.sort_by_date'),
        'amount' => __('funding_agreements.sort_by_amount'),
        'added' => __('funding_agreements.sort_by_added'),
    ];
    $statusClass = [
        'paid' => $inkText,
        'partly_paid' => $inkText,
        'late' => 'text-status-critical',
        'waiting' => $mutedText,
    ];
    $statusDot = [
        'paid' => 'bg-secondary-dark dark:bg-ink',
        'partly_paid' => 'border-2 border-secondary-dark dark:border-ink',
        'late' => 'bg-primary dark:bg-status-critical',
        'waiting' => 'border-2 border-secondary-light',
    ];
@endphp

<x-ui.panel as="section" :clip="false" aria-labelledby="installments-heading" data-installments>
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-panel-border px-5 py-4">
        <div class="flex min-w-0 items-center gap-2">
            <h2 id="installments-heading" class="text-lg font-bold tracking-tight {{ $inkText }}">{{ __('funding_agreements.scheduled_installments') }}</h2>
            <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $installmentRows->count() }}</span>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($installmentRows->count() > 1)
                <div class="{{ $cardSwitch }}" role="group" aria-label="{{ __('funding_agreements.sort_installments') }}" data-installment-sort>
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button type="button" wire:click="sortInstallmentsBy('{{ $sortKey }}')" aria-pressed="{{ $this->installmentSort === $sortKey ? 'true' : 'false' }}"
                            @class([
                                $cardSwitchOption,
                                'bg-secondary-dark text-white dark:bg-ink dark:text-surface-0' => $this->installmentSort === $sortKey,
                                $mutedText.' hover:text-secondary-dark dark:hover:text-ink' => $this->installmentSort !== $sortKey,
                            ]) data-sort-option="{{ $sortKey }}">{{ $sortLabel }}</button>
                    @endforeach
                </div>
            @endif
            @can('funding-agreements.update')
                <button type="button" class="{{ $cardActionPrimary }}" wire:click="openInstallmentCreate" data-test="add-installment">
                    <flux:icon.plus variant="micro" />{{ __('funding_agreements.add_installment') }}
                </button>
            @endcan
        </div>
    </div>

    @if ($installmentRows->isEmpty())
        <div class="p-5">
            <x-ui.empty-state icon="calendar-days" :heading="__('funding_agreements.no_installments_scheduled_yet')" :body="__('funding_agreements.installments_empty_body')" />
        </div>
    @else
        <x-funding.register size="md" class="p-2" :caption="__('funding_agreements.scheduled_installments')">
            <x-slot:head>
                <x-funding.register.th class="w-14 min-w-0! text-start!">#</x-funding.register.th>
                <x-funding.register.th>{{ __('funding_agreements.installment_date') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.installment_amount') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.paid_so_far') }}</x-funding.register.th>
                <x-funding.register.th>{{ __('common.state') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.transfers') }}</x-funding.register.th>
                <x-funding.register.th>{{ __('funding_agreements.date_added') }}</x-funding.register.th>
                <th scope="col" class="w-32"><span class="sr-only">{{ __('common.actions') }}</span></th>
            </x-slot:head>

            @foreach ($this->installmentPage as $installment)
                @php
                    $installmentStatus = $installment->status();
                    $installmentPaid = $installment->paidAmount();
                    $installmentDays = (int) \Carbon\CarbonImmutable::today()->diffInDays($installment->scheduled_date, false);
                @endphp
                <tr wire:key="installment-{{ $installment->id }}" data-installment="{{ $installment->id }}" data-installment-status="{{ $installmentStatus }}">
                    <td data-label="#" class="min-w-0! text-start!"><span class="font-semibold tabular-nums">{{ $installment->sequence }}</span></td>
                    <td class="date" data-label="{{ __('funding_agreements.installment_date') }}">
                        {{ $installment->scheduled_date->translatedFormat(__('formats.date')) }}
                        @if ($installmentStatus === 'late')
                            <span class="sub text-status-critical">{{ trans_choice('funding_agreements.count_days_overdue', -$installmentDays, ['count' => -$installmentDays]) }}</span>
                        @elseif ($installmentStatus !== 'paid' && $installmentDays >= 0 && $installmentDays <= 30)
                            <span class="sub">{{ trans_choice('funding_agreements.due_in_days', $installmentDays, ['count' => $installmentDays]) }}</span>
                        @endif
                    </td>
                    <td class="num" data-label="{{ __('funding_agreements.installment_amount') }}"><span class="font-semibold">{{ $amount((float) $installment->amount) }}</span> <span class="{{ $mutedText }}">{{ $installment->currency->value }}</span></td>
                    <td class="num" data-label="{{ __('funding_agreements.paid_so_far') }}">{{ $installmentPaid > 0 ? $amount($installmentPaid) : '—' }}</td>
                    <td data-label="{{ __('common.state') }}">
                        <span class="inline-flex items-center gap-1.5 text-xs font-semibold {{ $statusClass[$installmentStatus] }}">
                            <span class="size-2 shrink-0 rounded-full {{ $statusDot[$installmentStatus] }}" aria-hidden="true"></span>
                            {{ __('funding_agreements.installment_status_'.$installmentStatus) }}
                        </span>
                    </td>
                    <td class="num" data-label="{{ __('funding_agreements.transfers') }}">{{ $installment->transfers->count() }}</td>
                    <td class="date" data-label="{{ __('funding_agreements.date_added') }}">{{ $installment->created_at?->translatedFormat(__('formats.date')) ?? '—' }}</td>
                    <td class="w-32 whitespace-nowrap">
                        @php
                            $installmentTransferCount = $installment->transfers->count();
                            $iconButton = 'inline-flex size-7 items-center justify-center rounded-md text-secondary-medium transition-colors hover:bg-secondary-soft hover:text-secondary-dark focus-visible:outline-2 focus-visible:outline-primary touch-manipulation dark:text-ink-muted dark:hover:bg-surface-2 dark:hover:text-ink';
                            $canEditSchedule = auth()->user()->can('funding-agreements.update');
                            $canRecordTransfer = $installmentStatus !== 'paid' && auth()->user()->can('transfers.create');
                        @endphp
                        {{-- Three fixed slots (edit · transfer · delete): one outline icon set, one size, the same column in every row. --}}
                        <span class="ms-auto grid w-max grid-flow-col grid-cols-[repeat(3,1.75rem)] items-center gap-2" data-installment-actions>
                            @if ($canEditSchedule)
                                <button type="button" class="{{ $iconButton }}" wire:click="openInstallmentEdit({{ $installment->id }})"
                                    aria-label="{{ __('funding_agreements.edit_installment_number', ['number' => $installment->sequence]) }}" title="{{ __('funding_agreements.edit_installment_number', ['number' => $installment->sequence]) }}" data-test="edit-installment-{{ $installment->id }}">
                                    <flux:icon.pencil-square variant="outline" class="size-[18px]" />
                                </button>
                            @else
                                <span aria-hidden="true"></span>
                            @endif

                            @if ($canRecordTransfer)
                                <button type="button" class="{{ $iconButton }}" wire:click="openTransferCreate({{ $agreement->id }}, {{ $installment->id }})"
                                    aria-label="{{ __('funding_agreements.record_transfer_for_installment', ['number' => $installment->sequence]) }}" title="{{ __('funding_agreements.record_transfer_for_installment', ['number' => $installment->sequence]) }}" data-test="record-transfer-for-{{ $installment->id }}">
                                    <flux:icon.banknotes variant="outline" class="size-[18px]" />
                                </button>
                            @else
                                <span aria-hidden="true"></span>
                            @endif

                            @if (! $canEditSchedule)
                                <span aria-hidden="true"></span>
                            @elseif ($installmentTransferCount > 0)
                                {{-- A transfer pays it, so it stays: the same icon, faded, with the reason on hover. --}}
                                <span class="inline-flex size-7 cursor-not-allowed items-center justify-center text-secondary-light dark:text-ink-faint" title="{{ __('funding_agreements.installment_cannot_be_removed') }}" data-installment-delete-blocked="{{ $installment->id }}">
                                    <flux:icon.trash variant="outline" class="size-[18px]" />
                                    <span class="sr-only">{{ __('funding_agreements.installment_cannot_be_removed') }}</span>
                                </span>
                            @else
                                <button type="button" class="{{ $iconButton }} hover:text-primary! dark:hover:text-status-critical!" wire:click="confirmInstallmentDelete({{ $installment->id }})"
                                    aria-label="{{ __('funding_agreements.delete_installment_number', ['number' => $installment->sequence]) }}" title="{{ __('funding_agreements.delete_installment_number', ['number' => $installment->sequence]) }}" data-test="delete-installment-{{ $installment->id }}">
                                    <flux:icon.trash variant="outline" class="size-[18px]" />
                                </button>
                            @endif
                        </span>
                    </td>
                </tr>
            @endforeach
        </x-funding.register>

        @if ($this->installmentPage->hasPages())
            <div class="px-5 pb-4" data-installments-pager>
                <flux:pagination :paginator="$this->installmentPage" scroll-to="#installments-heading" class="border-t-0! pt-0! text-secondary-medium! dark:text-ink-muted!" />
            </div>
        @endif
    @endif
</x-ui.panel>
