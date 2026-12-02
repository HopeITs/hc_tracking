@props([
    'rows',
    'values' => [],
    'editable' => false,
])

@php
    /*
     * The beneficiaries table of a monthly report: "Beneficiaries" (completed
     * the full service) and, unless the program turned it off, "People reached
     * this month"; male, female, a computed total and how many have a
     * disability. With an age split each kind lists its age groups and a
     * total row. Inputs bind to the page's `beneficiaries` array and save on
     * blur; a report that is not editable shows the saved figures as text.
     * $rows come from BeneficiaryLayout::rows(): kind, age group, position.
     */
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $input = 'w-20 rounded-lg border border-secondary-light bg-white px-2 py-1.5 text-end tabular-nums text-secondary-dark focus:border-primary focus:ring-primary dark:border-line-strong dark:bg-surface-2 dark:text-ink';
    $groups = collect($rows)->groupBy(fn (array $row): string => $row['kind']->value);
    $figure = fn (string $kind, int|string $index, string $field): int|string => $values[$kind][$index][$field] ?? '';
    $totalOf = fn (string $kind, int|string $index): int|string => ($figure($kind, $index, 'male') === '' || $figure($kind, $index, 'female') === '')
        ? '—'
        : (int) $figure($kind, $index, 'male') + (int) $figure($kind, $index, 'female');
@endphp

<div class="overflow-x-auto rounded-2xl border border-secondary-soft bg-white dark:border-line dark:bg-surface-1" data-beneficiaries-table>
    <table class="w-full min-w-[34rem] border-collapse text-sm">
        <thead>
            <tr class="border-b border-secondary-soft text-start text-xs font-bold uppercase tracking-wide {{ $muted }} dark:border-line">
                <th scope="col" class="px-4 py-3 text-start">{{ __('monthly_reports.beneficiaries_heading') }}</th>
                <th scope="col" class="px-2 py-3 text-end">{{ __('monthly_reports.beneficiaries_male') }}</th>
                <th scope="col" class="px-2 py-3 text-end">{{ __('monthly_reports.beneficiaries_female') }}</th>
                <th scope="col" class="px-2 py-3 text-end">{{ __('monthly_reports.beneficiaries_total') }}</th>
                <th scope="col" class="px-4 py-3 text-end">{{ __('monthly_reports.beneficiaries_disability') }}</th>
            </tr>
        </thead>

        @foreach ($groups as $kindValue => $kindRows)
            @php
                $kind = $kindRows->first()['kind'];
                $splits = $kindRows->first()['age_group'] !== null;
                $sum = $kindRows->sum(fn (array $row): int => (int) $figure($kindValue, $row['index'], 'male') + (int) $figure($kindValue, $row['index'], 'female'));
            @endphp
            <tbody class="border-t border-secondary-soft dark:border-line" wire:key="beneficiaries-{{ $kindValue }}" data-beneficiary-kind="{{ $kindValue }}">
                <tr>
                    <th scope="colgroup" colspan="5" class="px-4 pt-4 pb-1 text-start">
                        <span class="text-[15px] font-bold text-secondary-dark dark:text-ink">{{ $kind->label() }}</span>
                        <span class="mt-0.5 block text-xs font-normal {{ $muted }}">{{ $kind->help() }}</span>
                    </th>
                </tr>
                @foreach ($kindRows as $row)
                    @php
                        $index = $row['index'];
                    @endphp
                    <tr wire:key="beneficiaries-{{ $kindValue }}-{{ $index }}" data-beneficiary-row="{{ $kindValue }}-{{ $index }}">
                        <th scope="row" class="px-4 py-2 text-start font-semibold text-secondary-dark dark:text-ink" dir="auto">
                            @if ($splits)
                                <span class="sr-only">{{ __('monthly_reports.beneficiaries_age_group') }}</span>{{ $row['age_group'] }}
                            @else
                                <span class="sr-only">{{ $kind->label() }}</span>
                            @endif
                        </th>
                        @foreach (['male', 'female'] as $field)
                            <td class="px-2 py-2 text-end">
                                @if ($editable)
                                    <input type="number" min="0" step="1" inputmode="numeric"
                                        wire:model.blur="beneficiaries.{{ $kindValue }}.{{ $index }}.{{ $field }}"
                                        class="{{ $input }}" data-beneficiary-input
                                        aria-label="{{ __('monthly_reports.beneficiaries_'.$field) }} — {{ $kind->label() }}{{ $splits ? ' — '.$row['age_group'] : '' }}">
                                @else
                                    <span class="tabular-nums">{{ $figure($kindValue, $index, $field) === '' ? '—' : $figure($kindValue, $index, $field) }}</span>
                                @endif
                            </td>
                        @endforeach
                        <td class="px-2 py-2 text-end font-bold tabular-nums text-secondary-dark dark:text-ink" data-beneficiary-total="{{ $kindValue }}-{{ $index }}">{{ $totalOf($kindValue, $index) }}</td>
                        <td class="px-4 py-2 text-end">
                            @if ($editable)
                                <input type="number" min="0" step="1" inputmode="numeric"
                                    wire:model.blur="beneficiaries.{{ $kindValue }}.{{ $index }}.with_disability"
                                    class="{{ $input }}" data-beneficiary-input
                                    aria-label="{{ __('monthly_reports.beneficiaries_disability') }} — {{ $kind->label() }}{{ $splits ? ' — '.$row['age_group'] : '' }}">
                            @else
                                <span class="tabular-nums">{{ $figure($kindValue, $index, 'with_disability') === '' ? '—' : $figure($kindValue, $index, 'with_disability') }}</span>
                            @endif
                        </td>
                    </tr>
                    @if ($editable && ! $errors->has("beneficiaries.{$kindValue}.{$index}.male") && ! $errors->has("beneficiaries.{$kindValue}.{$index}.female") && (($figure($kindValue, $index, 'male') === '') xor ($figure($kindValue, $index, 'female') === '')))
                        <tr><td colspan="5" class="px-4 pb-1 text-xs {{ $muted }}" data-beneficiary-hint="{{ $kindValue }}-{{ $index }}">{{ __('monthly_reports.beneficiaries_enter_both') }}</td></tr>
                    @endif
                    @error("beneficiaries.{$kindValue}.{$index}.male")
                        <tr><td colspan="5" class="px-4 pb-1 text-xs font-semibold text-status-critical" role="alert">{{ $message }}</td></tr>
                    @enderror
                    @error("beneficiaries.{$kindValue}.{$index}.female")
                        <tr><td colspan="5" class="px-4 pb-1 text-xs font-semibold text-status-critical" role="alert">{{ $message }}</td></tr>
                    @enderror
                    @error("beneficiaries.{$kindValue}.{$index}.with_disability")
                        <tr><td colspan="5" class="px-4 pb-1 text-xs font-semibold text-status-critical" role="alert" data-beneficiary-error>{{ $message }}</td></tr>
                    @enderror
                @endforeach
                @if ($splits)
                    <tr class="border-t border-secondary-soft bg-secondary-soft/40 dark:border-line dark:bg-surface-2">
                        <th scope="row" class="px-4 py-2 text-start font-bold text-secondary-dark dark:text-ink">{{ __('monthly_reports.beneficiaries_all_ages') }}</th>
                        <td colspan="2"></td>
                        <td class="px-2 py-2 text-end font-bold tabular-nums text-secondary-dark dark:text-ink" data-beneficiary-sum="{{ $kindValue }}">{{ $sum }}</td>
                        <td></td>
                    </tr>
                @endif
            </tbody>
        @endforeach
    </table>
</div>
