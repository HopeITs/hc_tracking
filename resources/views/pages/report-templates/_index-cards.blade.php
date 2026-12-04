{{--
    The template cards (user, 2026-12-04: only what matters, and the same
    clean shape whatever the data). Three fixed one-line rows: the title
    (place · program) with the status, the proposals ("No proposal yet" when
    none), and under a hairline the indicators and who fills it, with a red
    tag on the right only when something needs action (the most urgent one;
    the tooltip lists them all). Long text is cut to its line, the full text
    in the tooltip. The whole card opens the template. Expects $cards (page
    rows), $prefix (the group key, for unique wire:keys), $focus (the pressed
    status button; under "changes" a card opens the template at its talk)
    and, inside a group's box, $padded. Without it the cards line up with
    the tabs above.
--}}
<div @class(['grid gap-3 @lg:grid-cols-2 @3xl:grid-cols-3', 'p-3' => $padded ?? false])>
    @foreach ($cards as $card)
        @php
            $place = collect([$card['cityName'], $card['centerName']])->filter()->implode(' · ');
            $title = collect([$place, $card['programName']])->filter()->implode(' · ');
            $proposalNames = collect($card['proposals'])->pluck('name')->implode(', ');
            $cardHref = route('report-templates.show', $card['template']).($focus === 'changes' ? '#talk' : '');
            $isPending = $card['status'] === \App\Enums\ReportTemplateStatus::Pending;
            $openRequests = $this->canBuild ? $card['openRequests'] : 0;
            $centerMissing = $card['template']->place()->isUnset();
            $openProposal = $card['proposals'][0]['model'] ?? null;
            // A missing center is fixed on the proposal: the tag goes there for those who may edit it.
            $tagHref = $centerMissing && $openProposal !== null && auth()->user()->can('proposals.update') ? route('proposals.show', $openProposal) : null;
            // The most urgent first; the tag shows it and the tooltip lists them all.
            $alerts = array_values(array_filter([
                $centerMissing ? __('report_templates.placement_center_missing') : null,
                $card['toConfirm'] > 0 ? __('report_templates.index.to_confirm', ['count' => $card['toConfirm']]) : null,
                $openRequests > 0 ? trans_choice('template_talk.talk.open_count', $openRequests, ['count' => $openRequests]) : null,
            ]));
        @endphp
        <article
            wire:key="card-{{ $prefix }}-{{ $card['id'] }}"
            @class([
                'group/card relative flex h-full flex-col rounded-xl border bg-white shadow-card transition hover:border-secondary-light hover:shadow-card-hover focus-within:outline-2 focus-within:outline-secondary-medium dark:bg-surface-1 dark:shadow-raised',
                'border-primary' => $isPending,
                'border-secondary-soft dark:border-line' => ! $isPending,
            ])
            data-template-card="{{ $card['id'] }}"
        >
            <div class="flex flex-col gap-1 px-4 pt-3.5 pb-3">
                <div class="flex items-center justify-between gap-3">
                    <a
                        href="{{ $cardHref }}"
                        wire:navigate
                        class="min-w-0 truncate text-[15px] leading-6 font-bold text-secondary-dark after:absolute after:inset-0 dark:text-ink"
                        dir="auto"
                        title="{{ $title }}"
                        data-queue-open
                        aria-label="{{ __('report_templates.index.open', ['name' => $title]) }}"
                    >{{ $title }}</a>
                    <span @class([
                        'shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold',
                        'bg-primary text-white' => $isPending,
                        'bg-secondary-soft text-secondary-medium dark:bg-surface-2 dark:text-ink-muted' => ! $isPending,
                    ]) data-template-status="{{ $card['status']->value }}">{{ $card['status']->label() }}</span>
                </div>

                <p class="min-w-0 truncate text-sm leading-5 text-secondary-medium dark:text-ink-muted" data-test="card-proposals" title="{{ $proposalNames }}">
                    @forelse ($card['proposals'] as $proposal)
                        <span dir="auto" data-queue-proposal="{{ $proposal['id'] }}">{{ $proposal['name'] }}</span>@unless ($loop->last), @endunless
                    @empty
                        <span class="italic">{{ __('report_templates.index.no_proposal') }}</span>
                    @endforelse
                </p>
            </div>

            <div class="mt-auto flex h-11 items-center gap-3 border-t border-secondary-soft px-4 text-sm text-secondary-medium dark:border-line dark:text-ink-muted">
                <span class="min-w-0 flex-1 truncate" title="{{ $card['fillers'] }}">
                    <span class="tabular-nums">{{ trans_choice('report_templates.index.lines_count', $card['lineCount'], ['count' => $card['lineCount']]) }}</span>
                    ·
                    <span dir="auto">{{ $card['fillers'] !== '' ? $card['fillers'] : __('report_templates.index.nobody_fills') }}</span>
                </span>
                @if ($alerts !== [])
                    <{{ $tagHref !== null ? 'a' : 'span' }}
                        @if ($tagHref !== null) href="{{ $tagHref }}" wire:navigate @endif
                        @class(['relative z-10 max-w-[55%] shrink-0 truncate rounded-full bg-primary px-2.5 py-0.5 text-xs font-semibold text-white', 'hover:bg-primary/90' => $tagHref !== null])
                        title="{{ implode(' · ', $alerts) }}"
                        @if ($centerMissing) data-center-unset @endif
                        @if ($card['toConfirm'] > 0) data-to-confirm="{{ $card['toConfirm'] }}" @endif
                        @if ($openRequests > 0) data-open-requests="{{ $openRequests }}" @endif
                    >{{ $alerts[0] }}@if (count($alerts) > 1) · +{{ count($alerts) - 1 }}@endif</{{ $tagHref !== null ? 'a' : 'span' }}>
                @else
                    <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-hover/card:translate-x-0.5 rtl:-scale-x-100" aria-hidden="true" />
                @endif
            </div>
        </article>
    @endforeach
</div>
