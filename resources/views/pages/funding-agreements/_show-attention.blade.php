{{-- What needs chasing on this agreement, most urgent first: collapsed by default, three at a time. --}}
@if ($this->attention !== [])
    @php
        $attentionCount = count($this->attention);
        $criticalCount = collect($this->attention)->where('critical', true)->count();
    @endphp
    <x-ui.panel as="section" aria-labelledby="attention-heading" data-attention x-data="{ open: false, shown: 3 }">
        <button type="button" class="flex w-full min-h-14 items-center justify-between gap-3 px-5 py-3 text-start" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="attention-list" data-attention-toggle>
            <span class="flex min-w-0 items-center gap-2.5">
                <span @class(['size-2.5 shrink-0 rounded-full', 'bg-primary dark:bg-status-critical' => $criticalCount > 0, 'bg-secondary-light' => $criticalCount === 0]) aria-hidden="true"></span>
                <span id="attention-heading" class="font-bold {{ $inkText }}">{{ trans_choice('funding_agreements.count_things_need_attention', $attentionCount, ['count' => $attentionCount]) }}</span>
                @if ($criticalCount > 0)
                    <span class="text-xs font-semibold text-status-critical">{{ trans_choice('funding_agreements.count_urgent', $criticalCount, ['count' => $criticalCount]) }}</span>
                @endif
            </span>
            <flux:icon.chevron-down variant="micro" class="size-4 shrink-0 transition-transform {{ $mutedText }}" x-bind:class="open && 'rotate-180'" />
        </button>

        <div id="attention-list" x-show="open" x-cloak class="border-t border-panel-border px-5 py-4">
            <ul class="flex flex-col gap-2.5">
                @foreach ($this->attention as $item)
                    <li class="flex items-start gap-2.5 text-sm" wire:key="attention-{{ $item['key'] }}" data-attention-item="{{ $item['key'] }}" x-show="{{ $loop->index }} < shown">
                        <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-primary dark:bg-status-critical' => $item['critical'], 'border-2 border-secondary-light' => ! $item['critical']]) aria-hidden="true"></span>
                        <span @class(['min-w-0', 'font-semibold text-status-critical' => $item['critical'], $inkText => ! $item['critical']])>{{ $item['text'] }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($attentionCount > 3)
                <div class="mt-3 flex flex-wrap gap-3">
                    <button type="button" class="min-h-9 text-xs font-semibold underline underline-offset-4 {{ $inkText }}" x-show="shown < {{ $attentionCount }}" x-on:click="shown += 3" data-attention-more>
                        {{ __('funding_agreements.show_3_more') }}
                    </button>
                    <button type="button" class="min-h-9 text-xs font-semibold underline underline-offset-4 {{ $mutedText }}" x-show="shown > 3" x-on:click="shown = 3">
                        {{ __('funding_agreements.show_fewer') }}
                    </button>
                </div>
            @endif
        </div>
    </x-ui.panel>
@endif
