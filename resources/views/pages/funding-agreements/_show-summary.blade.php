{{-- The agreement at a glance: four figures, plus a note when money arrived in another currency. --}}
@php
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

    {{-- Money in another currency is never added to these figures; say so rather than hide it. --}}
    @if ($money['foreignCount'] > 0 || $money['foreignLandings'] !== [])
        <div class="border-t border-panel-border px-5 py-3">
            <ul class="grid gap-0.5 text-xs {{ $mutedText }}" data-summary-notes>
                @if ($money['foreignCount'] > 0)
                    <li>{{ trans_choice('funding_agreements.count_tranches_sent_in_another_currency', $money['foreignCount'], ['count' => $money['foreignCount']]) }}</li>
                @endif
                @foreach ($money['foreignLandings'] as $foreignCode => $foreignTotal)
                    <li>{{ __('funding_agreements.also_landed_in', ['amount' => $amount($foreignTotal), 'currency' => $foreignCode]) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-ui.panel>
