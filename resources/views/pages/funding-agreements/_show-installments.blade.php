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
                <div class="flex items-center gap-1 rounded-lg bg-secondary-soft p-1 dark:bg-surface-2" role="group" aria-label="{{ __('funding_agreements.sort_installments') }}" data-installment-sort>
                    @foreach ($sortOptions as $sortKey => $sortLabel)
                        <button type="button" wire:click="sortInstallmentsBy('{{ $sortKey }}')" aria-pressed="{{ $this->installmentSort === $sortKey ? 'true' : 'false' }}"
                            @class([
                                'min-h-8 rounded-md px-3 text-xs font-semibold transition-colors',
                                'bg-white text-secondary-dark shadow-card dark:bg-surface-1 dark:text-ink' => $this->installmentSort === $sortKey,
                                $mutedText.' hover:text-secondary-dark dark:hover:text-ink' => $this->installmentSort !== $sortKey,
                            ]) data-sort-option="{{ $sortKey }}">{{ $sortLabel }}</button>
                    @endforeach
                </div>
            @endif
            @can('funding-agreements.update')
                <x-ui.button size="sm" icon="calendar-days" class="min-h-10 touch-manipulation" wire:click="openAgreementEdit({{ $agreement->id }})" data-test="edit-installments">
                    {{ $installmentRows->isEmpty() ? __('funding_agreements.add_installments') : __('funding_agreements.edit_installments') }}
                </x-ui.button>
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
                <x-funding.register.th>#</x-funding.register.th>
                <x-funding.register.th>{{ __('funding_agreements.installment_date') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.installment_amount') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.paid_so_far') }}</x-funding.register.th>
                <x-funding.register.th>{{ __('common.state') }}</x-funding.register.th>
                <x-funding.register.th numeric>{{ __('funding_agreements.transfers') }}</x-funding.register.th>
                <x-funding.register.th>{{ __('funding_agreements.date_added') }}</x-funding.register.th>
                <th scope="col"><span class="sr-only">{{ __('common.actions') }}</span></th>
            </x-slot:head>

            @foreach ($installmentRows as $installment)
                @php
                    $installmentStatus = $installment->status();
                    $installmentPaid = $installment->paidAmount();
                    $installmentDays = (int) \Carbon\CarbonImmutable::today()->diffInDays($installment->scheduled_date, false);
                @endphp
                <tr wire:key="installment-{{ $installment->id }}" data-installment="{{ $installment->id }}" data-installment-status="{{ $installmentStatus }}">
                    <td data-label="#"><span class="font-semibold tabular-nums">{{ $installment->sequence }}</span></td>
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
                    <td>
                        @if ($installmentStatus !== 'paid')
                            @can('transfers.create')
                                <span class="flex justify-end">
                                    <x-ui.button size="sm" icon="banknotes" class="min-h-9 touch-manipulation whitespace-nowrap" wire:click="openTransferCreate({{ $agreement->id }}, {{ $installment->id }})" data-test="record-transfer-for-{{ $installment->id }}"
                                        :aria-label="__('funding_agreements.record_transfer_for_installment', ['number' => $installment->sequence])">{{ __('funding_agreements.record_transfer_short') }}</x-ui.button>
                                </span>
                            @endcan
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-funding.register>
    @endif
</x-ui.panel>
