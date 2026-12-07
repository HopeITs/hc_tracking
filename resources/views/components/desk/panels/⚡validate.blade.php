<?php

use App\Enums\MonthlyReportStatus;
use App\Livewire\Concerns\Desk\IsDeskPanel;
use App\Models\MonthlyReport;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * To validate: submitted monthly reports the viewer may validate
 * (MonthlyReport::validatableBy), oldest submission first.
 */
new class extends Component {
    use IsDeskPanel;

    /**
     * @return Collection<int, MonthlyReport>
     */
    #[Computed]
    public function rows(): Collection
    {
        return $this->visible(MonthlyReport::query(), 'reports')
            ->validatableBy(auth()->user())
            ->where('status', MonthlyReportStatus::Submitted)
            ->with(['template', 'preparer:id,hr_user_id'])
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get();
    }
};
?>

@php
    $rows = $this->rows;
    // A report names its template's place (Y-18).
    $places = app(\App\Support\MonthlyReportNames::class)->placesFor($rows->pluck('template'));
    $pg = $this->paginate($rows, self::PerPage);
    /* In full: the Report Tracker's "My reporting duties" view, whose Check group is this queue. */
    $registerUrl = auth()->user()->can('reports.view') ? route('active-reports.index', ['kind' => 'duties']) : null;
@endphp

<x-desk.panel :empty="$rows->isEmpty()" :facets="$pg['facets']" id="validate" :register-url="$registerUrl" :size="$size" :cols="$gridCols" :height="$gridRows" :index="$index" :total="$total" :count="$rows->count()">
    @if ($pg['total'] > 0)
        <ul class="dk-rv" {{ $this->fitAttributes($pg) }}>
            @foreach ($pg['slice'] as $report)
                @php
                    $waited = $report->submitted_at === null ? 0 : (int) $report->submitted_at->startOfDay()->diffInDays(\Carbon\CarbonImmutable::today());
                @endphp
                <li wire:key="v-{{ $report->id }}">
                    <span class="dk-rv-n" title="{{ $places[$report->report_template_id] ?? '' }}">{{ $places[$report->report_template_id] ?? '—' }}</span>
                    <span class="dk-pill dk-act dk-rv-s">{{ $report->period->translatedFormat('M Y') }}</span>
                    <span @class(['dk-rv-m dk-is', 'dk-bad' => $waited > 7])>@if ($report->preparer !== null){{ $report->preparer->name }} · @endif{{ $report->submitted_at === null ? '—' : __('desk.sent_on', ['date' => \App\Support\Desk\RelativeDay::for($report->submitted_at)]) }}@if ($waited > 7) · {{ __('desk.review_waiting_long') }}@endif</span>
                    <a href="{{ route('monthly-reports.show', $report) }}" wire:navigate class="dk-btn dk-sm dk-primary dk-rv-a">{{ __('desk.validate') }}</a>
                </li>
            @endforeach
        </ul>
    @else
        <p class="dk-pempty">{{ __('desk.panel.validate.empty') }}</p>
    @endif

    <x-slot:foot>
        <x-desk.pager :pg="$pg" />
    </x-slot:foot>
</x-desk.panel>
