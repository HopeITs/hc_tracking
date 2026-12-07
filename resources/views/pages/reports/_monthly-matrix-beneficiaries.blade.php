{{--
    Beneficiaries and people reached of the Monthly Matrix (Task 3.1): the
    two totals of the validated reports in the window, then one line per
    group (a place in the center view, a proposal in the donor view), all
    read through ReportExtraction (BuildsMonthlyMatrix::beneficiaryGroups).
    Included by ⚡monthly-matrix.blade.php.
--}}
@php
    $beneficiaries = $this->beneficiaryGroups;
    $tiles = [
        ['key' => 'completed', 'label' => __('reports.matrix.beneficiaries_total'), 'hint' => __('reports.matrix.beneficiaries_total_hint')],
        ['key' => 'reached', 'label' => __('reports.matrix.people_reached_total'), 'hint' => __('reports.matrix.people_reached_total_hint')],
    ];
    $figure = fn (int $value): string => number_format($value);
@endphp

<section class="mm-benef" aria-label="{{ __('reports.matrix.beneficiaries_heading') }}" data-matrix-beneficiaries>
    <div class="mm-stats">
        @foreach ($tiles as $tile)
            @php
                $totals = $beneficiaries['overall'][$tile['key']];
            @endphp
            <div class="mm-stat mm-stat-static" data-test="matrix-beneficiaries-{{ $tile['key'] }}">
                <span class="mm-stat-label">{{ $tile['label'] }}</span>
                <span class="mm-stat-figure"><b class="dk-num">{{ $figure($totals['total']) }}</b></span>
                <span class="mm-stat-hint">
                    {{ __('reports.matrix.sex.male') }} <span class="dk-num">{{ $figure($totals['male']) }}</span>
                    · {{ __('reports.matrix.sex.female') }} <span class="dk-num">{{ $figure($totals['female']) }}</span>
                    · {{ __('reports.matrix.beneficiaries_pwd') }} <span class="dk-num">{{ $figure($totals['with_disability']) }}</span>
                </span>
                <span class="mm-stat-hint">{{ $tile['hint'] }}</span>
            </div>
        @endforeach
    </div>

    @if ($beneficiaries['groups'] !== [])
        <details class="mm-benef-groups">
            <summary>{{ __('reports.matrix.beneficiaries_heading') }}</summary>
            <div class="mm-benef-scroll">
                <table class="mm-benef-table">
                    <thead>
                        <tr>
                            <th scope="col" rowspan="2">{{ __('reports.matrix.beneficiaries_group') }}</th>
                            @foreach ($tiles as $tile)
                                <th scope="colgroup" colspan="4">{{ $tile['label'] }}</th>
                            @endforeach
                        </tr>
                        <tr>
                            @foreach ($tiles as $tile)
                                <th scope="col">{{ __('reports.matrix.sex.male') }}</th>
                                <th scope="col">{{ __('reports.matrix.sex.female') }}</th>
                                <th scope="col">{{ __('reports.matrix.sex.total') }}</th>
                                <th scope="col">{{ __('reports.matrix.beneficiaries_pwd') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($beneficiaries['groups'] as $group)
                            <tr wire:key="{{ $group['key'] }}" data-matrix-beneficiaries-group>
                                <th scope="row">{{ $group['label'] }}</th>
                                @foreach ($tiles as $tile)
                                    <td class="dk-num">{{ $figure($group[$tile['key']]['male']) }}</td>
                                    <td class="dk-num">{{ $figure($group[$tile['key']]['female']) }}</td>
                                    <td class="dk-num">{{ $figure($group[$tile['key']]['total']) }}</td>
                                    <td class="dk-num">{{ $figure($group[$tile['key']]['with_disability']) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</section>
