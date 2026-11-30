{{-- The agreement at a glance: four figures, how much has arrived, what comes next and the proposal term. --}}
@php
    $receivedShare = $money['budget'] > 0 ? min(100, max(0, $money['landed'] / $money['budget'] * 100)) : 0;
    $next = $schedule['next'];
    $lateCount = count($schedule['late']);
    $figures = [
        ['key' => 'budget', 'label' => __('finance_tables.budget'), 'value' => $money['budget'], 'note' => null, 'alarm' => false],
        [
            'key' => 'scheduled',
            'label' => __('funding_agreements.scheduled_in_installments'),
            'value' => $schedule['scheduled'],
            'note' => $schedule['unscheduled'] > 0
                ? __('funding_agreements.amount_not_scheduled', ['amount' => $amount($schedule['unscheduled'])])
                : ($schedule['overScheduled'] > 0 ? __('funding_agreements.amount_over_budget', ['amount' => $amount($schedule['overScheduled'])]) : __('funding_agreements.fully_scheduled')),
            'alarm' => $schedule['overScheduled'] > 0,
        ],
        ['key' => 'received', 'label' => __('finance_tables.received_net'), 'value' => $money['landed'], 'note' => __('funding_agreements.percent_received', ['percent' => $money['percentLabel']]), 'alarm' => false],
        ['key' => 'remaining', 'label' => __('funding_agreements.remaining'), 'value' => $money['stillToCome'], 'note' => $lateCount > 0 ? trans_choice('funding_agreements.count_installments_late', $lateCount, ['count' => $lateCount]) : null, 'alarm' => $lateCount > 0],
    ];
@endphp

<x-ui.panel as="section" aria-labelledby="agreement-summary-heading" data-agreement-summary>
    <h2 id="agreement-summary-heading" class="sr-only">{{ __('funding_agreements.summary') }}</h2>

    <dl class="grid grid-cols-2 @3xl/detail:grid-cols-4">
        @foreach ($figures as $figure)
            <div @class([
                'min-w-0 p-5',
                'border-s border-panel-border' => ! $loop->first && $loop->index !== 2,
                '@3xl/detail:border-s @3xl/detail:border-panel-border' => $loop->index === 2,
                'border-t border-panel-border @3xl/detail:border-t-0' => $loop->index >= 2,
            ]) data-summary-figure="{{ $figure['key'] }}">
                <dt class="type-label {{ $mutedText }}">{{ $figure['label'] }}</dt>
                <dd class="mt-2 flex flex-wrap items-baseline gap-x-1.5">
                    <span class="text-2xl font-bold tabular-nums tracking-tight {{ $inkText }}">{{ $amount($figure['value']) }}</span>
                    <span class="text-xs font-semibold {{ $mutedText }}">{{ $currency }}</span>
                </dd>
                @if ($figure['note'] !== null)
                    <p @class(['mt-1 text-xs', 'font-semibold text-status-critical' => $figure['alarm'], $mutedText => ! $figure['alarm']])>{{ $figure['note'] }}</p>
                @endif
            </div>
        @endforeach
    </dl>

    {{-- How much of the budget has arrived. --}}
    <div class="border-t border-panel-border px-5 py-4">
        <div class="flex items-baseline justify-between gap-3 text-xs {{ $mutedText }}">
            <span>{{ __('funding_agreements.received_of_budget') }}</span>
            <span class="font-semibold tabular-nums {{ $inkText }}">{{ $money['percentLabel'] }}%</span>
        </div>
        <div class="mt-2 h-2 overflow-hidden rounded-full bg-secondary-soft dark:bg-surface-2" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) floor($receivedShare) }}" aria-label="{{ __('funding_agreements.received_of_budget') }}">
            <div class="h-full rounded-full bg-secondary-dark dark:bg-ink" style="width: {{ $receivedShare }}%"></div>
        </div>
        {{-- Money in another currency is never added to these figures; say so rather than hide it. --}}
        @if ($money['foreignCount'] > 0 || $money['foreignLandings'] !== [])
            <ul class="mt-2 grid gap-0.5 text-xs {{ $mutedText }}" data-summary-notes>
                @if ($money['foreignCount'] > 0)
                    <li>{{ trans_choice('funding_agreements.count_tranches_sent_in_another_currency', $money['foreignCount'], ['count' => $money['foreignCount']]) }}</li>
                @endif
                @foreach ($money['foreignLandings'] as $foreignCode => $foreignTotal)
                    <li>{{ __('funding_agreements.also_landed_in', ['amount' => $amount($foreignTotal), 'currency' => $foreignCode]) }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="grid border-t border-panel-border @3xl/detail:grid-cols-2">
        {{-- What comes next, or what is already late. --}}
        <div class="min-w-0 p-5" data-next-installment>
            @if ($lateCount > 0)
                @php
                    $firstLate = $schedule['late'][0];
                @endphp
                <p class="type-label text-status-critical">{{ __('funding_agreements.late_installments') }}</p>
                <p class="mt-2 text-sm font-semibold {{ $inkText }}">
                    {{ trans_choice('funding_agreements.late_installments_line', $lateCount, ['count' => $lateCount, 'amount' => $amount($schedule['lateLeft']), 'currency' => $currency]) }}
                </p>
                <p class="mt-1 text-xs {{ $mutedText }}">{{ __('funding_agreements.oldest_late_since', ['number' => $firstLate->sequence, 'date' => $firstLate->scheduled_date->translatedFormat(__('formats.date'))]) }}</p>
            @elseif ($next !== null)
                @php
                    $daysToNext = (int) \Carbon\CarbonImmutable::today()->diffInDays($next->scheduled_date, false);
                @endphp
                <p class="type-label {{ $mutedText }}">{{ __('funding_agreements.next_installment') }}</p>
                <p class="mt-2 text-sm font-semibold {{ $inkText }}">
                    {{ __('funding_agreements.next_installment_line', ['number' => $next->sequence, 'amount' => $amount($next->remainingAmount()), 'currency' => $next->currency->value, 'date' => $next->scheduled_date->translatedFormat(__('formats.date'))]) }}
                </p>
                <p class="mt-1 text-xs {{ $mutedText }}">{{ trans_choice('funding_agreements.due_in_days', $daysToNext, ['count' => $daysToNext]) }}</p>
            @elseif ($this->agreementInstallments->isNotEmpty())
                <p class="type-label {{ $mutedText }}">{{ __('funding_agreements.next_installment') }}</p>
                <p class="mt-2 text-sm font-semibold {{ $inkText }}">{{ __('funding_agreements.every_installment_paid') }}</p>
            @else
                <p class="type-label {{ $mutedText }}">{{ __('funding_agreements.next_installment') }}</p>
                <p class="mt-2 text-sm {{ $mutedText }}">{{ __('funding_agreements.no_installments_scheduled_yet') }}</p>
            @endif
        </div>

        {{-- The proposal term the installments are planned inside. --}}
        <div class="min-w-0 border-t border-panel-border p-5 @3xl/detail:border-s @3xl/detail:border-t-0" data-proposal-term>
            <p class="type-label {{ $mutedText }}">{{ __('funding_agreements.proposal_period') }}</p>
            @if ($term['begin'] !== null && $term['end'] !== null)
                <p class="mt-2 text-sm font-semibold tabular-nums {{ $inkText }}">
                    {{ $term['begin']->translatedFormat(__('formats.date')) }} – {{ $term['end']->translatedFormat(__('formats.date')) }}
                </p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-secondary-soft dark:bg-surface-2" aria-hidden="true">
                    <div class="h-full rounded-full bg-secondary-light dark:bg-ink-muted" style="width: {{ min(100, max(0, $term['percent'])) }}%"></div>
                </div>
                <p class="mt-1 text-xs {{ $mutedText }}">{{ __('funding_agreements.term_day_of_days', ['day' => max(0, min($term['day'], $term['days'])), 'days' => $term['days']]) }}</p>
            @else
                <p class="mt-2 text-sm {{ $mutedText }}">{{ __('funding_agreements.proposal_period_not_set') }}</p>
            @endif
        </div>
    </div>
</x-ui.panel>
