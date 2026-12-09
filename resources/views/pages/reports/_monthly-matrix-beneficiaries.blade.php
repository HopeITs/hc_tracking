{{--
    Beneficiaries and people reached of the Monthly Matrix (Task 3.1): the
    two totals of the validated reports in the window, then one line per
    group (a place in the center view, a proposal in the donor view) and one
    per age group, all read through ReportExtraction
    (BuildsMonthlyMatrix::beneficiaryGroups). The programs' settings decide
    the shape: People reached only where some report counts it, age groups
    only where every report splits by the same ones (otherwise a note says
    why only totals show). Included by ⚡monthly-matrix.blade.php.
--}}
@php
    $beneficiaries = $this->beneficiaryGroups;
    $layout = $beneficiaries['layout'];
    $tiles = array_values(array_filter([
        ['key' => 'completed', 'label' => __('reports.matrix.beneficiaries_total'), 'hint' => __('reports.matrix.beneficiaries_total_hint')],
        $layout['people_reached'] ? ['key' => 'reached', 'label' => __('reports.matrix.people_reached_total'), 'hint' => $layout['reached_partial'] ? __('reports.matrix.people_reached_partial') : __('reports.matrix.people_reached_total_hint')] : null,
    ]));
    $tables = array_filter([
        'groups' => $beneficiaries['groups'] === [] ? null : [__('reports.matrix.beneficiaries_heading'), __('reports.matrix.beneficiaries_group'), $beneficiaries['groups']],
        'ages' => $beneficiaries['ages'] === [] ? null : [__('reports.matrix.beneficiaries_by_age'), __('reports.matrix.beneficiaries_age_group'), $beneficiaries['ages']],
    ]);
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

    @if ($layout['ages_mixed'])
        <p class="mm-stat-hint" data-matrix-beneficiaries-ages-mixed>{{ __('reports.matrix.beneficiaries_ages_mixed') }}</p>
    @endif

    @foreach ($tables as $tableKey => [$tableTitle, $rowHeading, $tableRows])
        <details class="mm-benef-groups" wire:key="benef-{{ $tableKey }}" data-matrix-beneficiaries-table="{{ $tableKey }}">
            <summary>{{ $tableTitle }}</summary>
            <div class="mm-benef-scroll">
                <table class="mm-benef-table">
                    <thead>
                        <tr>
                            <th scope="col" rowspan="2">{{ $rowHeading }}</th>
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
                        @foreach ($tableRows as $group)
                            <tr wire:key="{{ $group['key'] }}" @if ($tableKey === 'groups') data-matrix-beneficiaries-group @else data-matrix-beneficiaries-age @endif>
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
    @endforeach
</section>
