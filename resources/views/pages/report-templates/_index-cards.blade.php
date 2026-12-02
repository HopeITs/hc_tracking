{{-- The template cards. Expects $cards (page rows), $prefix (the group key, for unique wire:keys) and $focus (the pressed status button; under "changes" a card opens the template at its talk). --}}
<div class="grid gap-3 p-3 @lg:grid-cols-2 @3xl:grid-cols-3">
    @foreach ($cards as $card)
        @php
            $title = collect([$card['cityName'], $card['centerName']])->filter()->implode(' · ');
            $subtitle = collect([$card['programName']])->filter()->implode(' · ');
            $openProposal = $card['proposals'][0]['model'] ?? null;
            $cardHref = route('report-templates.show', $card['template']).($focus === 'changes' ? '#talk' : '');
        @endphp
        <article
            wire:key="card-{{ $prefix }}-{{ $card['id'] }}"
            class="relative flex flex-col gap-3 rounded-xl border border-secondary-soft bg-white p-4 shadow-card transition-all hover:-translate-y-0.5 hover:shadow-card-hover focus-within:outline-2 focus-within:outline-secondary-medium dark:border-transparent dark:bg-surface-1 dark:shadow-raised"
            data-template-card="{{ $card['id'] }}"
        >
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <a
                        href="{{ $cardHref }}"
                        wire:navigate
                        class="block font-semibold text-secondary-dark after:absolute after:inset-0 dark:text-ink"
                        dir="auto"
                        data-queue-open
                        aria-label="{{ __('report_templates.index.open', ['name' => $title !== '' ? $title : $card['programName']]) }}"
                    >{{ $title !== '' ? $title : $card['programName'] }}</a>
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted" dir="auto">{{ $subtitle }}</span>
                </div>
                <span @class([
                    'inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                    'bg-secondary-soft text-status-critical dark:bg-surface-2' => $card['status'] === \App\Enums\ReportTemplateStatus::Pending,
                    'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink' => $card['status'] !== \App\Enums\ReportTemplateStatus::Pending,
                ]) data-template-status="{{ $card['status']->value }}">{{ $card['status']->label() }}</span>
            </div>

            @if ($card['template']->place()->isUnset())
                <p class="relative z-10 text-xs text-secondary-medium dark:text-ink-muted" data-center-unset>
                    @if ($openProposal !== null && auth()->user()->can('proposals.update'))
                        <a href="{{ route('proposals.show', $openProposal) }}" wire:navigate class="underline">{{ __('report_templates.placement_center_missing') }}</a>
                    @else
                        {{ __('report_templates.placement_center_missing') }}
                    @endif
                </p>
            @endif

            <div class="flex flex-wrap gap-1.5" data-test="card-proposals">
                @foreach ($card['proposals'] as $proposal)
                    <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 text-xs text-secondary-dark dark:bg-surface-2 dark:text-ink" data-queue-proposal="{{ $proposal['id'] }}">
                        <span dir="auto">{{ $proposal['name'] }}</span>
                        @if ($proposal['number'] !== null)
                            <x-ui.project-number :number="$proposal['number']" class="text-secondary-medium dark:text-ink-muted" />
                        @endif
                    </span>
                @endforeach
            </div>

            <p class="text-xs text-secondary-medium dark:text-ink-muted">
                <span class="font-semibold">{{ trans_choice('report_templates.index.lines_count', $card['lineCount'], ['count' => $card['lineCount']]) }}</span>
                · {{ __('report_templates.index.fills_it') }}:
                <span dir="auto">{{ $card['fillers'] !== '' ? $card['fillers'] : __('report_templates.index.nobody_fills') }}</span>
            </p>

            @if ($this->canBuild && $card['openRequests'] > 0)
                <p class="text-sm font-semibold text-status-critical" data-open-requests="{{ $card['openRequests'] }}">{{ trans_choice('template_talk.talk.open_count', $card['openRequests'], ['count' => $card['openRequests']]) }}</p>
            @endif

            @if ($card['toConfirm'] > 0)
                <p class="mt-auto text-sm font-semibold text-status-critical" data-to-confirm="{{ $card['toConfirm'] }}">{{ __('report_templates.index.to_confirm', ['count' => $card['toConfirm']]) }} <span class="inline-block rtl:-scale-x-100" aria-hidden="true">→</span></p>
            @endif
        </article>
    @endforeach
</div>
