@props(['breadcrumbs' => [], 'title', 'subtitle' => null, 'titleClass' => null, 'unread' => false, 'back' => null, 'backInCrumbs' => false])

{{--
    backInCrumbs: fold the back link into the breadcrumb (an arrow before the
    first crumb, which links to $back) so the page has one way back, not two.
    $badge (slot): a status shown beside the title.
--}}

<header data-detail-header {{ $attributes->class('flex flex-col gap-3') }}>
    @if ($back !== null && ! ($backInCrumbs && $breadcrumbs !== []))
        <div>
            <a class="dk-back" href="{{ $back }}" wire:navigate data-detail-back><x-desk.icon name="back" class="dk-flip" />{{ __('common.back') }}</a>
        </div>
    @endif

    @if ($breadcrumbs !== [] && $backInCrumbs)
        {{-- One way back: the first crumb is a pill button (arrow + where it goes), the rest is quiet path text. --}}
        <nav aria-label="{{ __('ui.breadcrumb') }}" class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-sm" data-detail-crumb-back>
            @foreach ($breadcrumbs as $index => $crumb)
                @if ($index === 0)
                    @php
                        // The pill names where it goes, so it goes there: the page's own back URL only when it
                        // is that same page (it then keeps the list's filters), never another page like Home.
                        $crumbUrl = $crumb['url'] ?? null;
                        $samePage = $back !== null && $crumbUrl !== null
                            && parse_url($back, PHP_URL_PATH) === parse_url($crumbUrl, PHP_URL_PATH);
                        $pillUrl = $samePage ? $back : ($crumbUrl ?? $back ?? '#');
                    @endphp
                    <a href="{{ $pillUrl }}" wire:navigate data-detail-back
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-full border border-secondary-light/70 bg-white ps-2.5 pe-3.5 font-semibold text-secondary-dark shadow-xs transition hover:border-primary hover:text-primary dark:border-ink-line dark:bg-transparent dark:text-ink">
                        <flux:icon.arrow-left variant="micro" class="rtl:-scale-x-100" />{{ $crumb['label'] }}
                    </a>
                @else
                    <flux:icon.chevron-right variant="micro" class="shrink-0 text-secondary-medium/70 rtl:-scale-x-100 dark:text-ink-faint" aria-hidden="true" />
                    @if (isset($crumb['url']) && ! $loop->last)
                        <a href="{{ $crumb['url'] }}" wire:navigate class="font-medium text-secondary-dark underline-offset-4 hover:underline dark:text-ink">{{ $crumb['label'] }}</a>
                    @else
                        <span class="truncate text-secondary-medium dark:text-ink-muted" @if ($loop->last) aria-current="page" @endif>{{ $crumb['label'] }}</span>
                    @endif
                @endif
            @endforeach
        </nav>
    @elseif ($breadcrumbs !== [])
        <nav aria-label="{{ __('ui.breadcrumb') }}" class="dk-crumb mt-0!">
            @foreach ($breadcrumbs as $index => $crumb)
                @if ($index > 0)
                    <span aria-hidden="true">›</span>
                @endif

                @if (isset($crumb['url']))
                    <a href="{{ $crumb['url'] }}" wire:navigate>{{ $crumb['label'] }}</a>
                @else
                    <span @if ($loop->last) aria-current="page" @endif>{{ $crumb['label'] }}</span>
                @endif
            @endforeach
        </nav>
    @endif

    {{-- The title keeps at least 28rem and takes the rest; actions that do not fit beside it wrap under it, at the end. --}}
    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
        <div class="min-w-0 sm:flex-[1_1_28rem]">
            <div class="flex min-w-0 items-center gap-2">
                <flux:heading size="lg" class="page-title! {{ $titleClass }}">{{ $title }}</flux:heading>
                @isset($badge)
                    <span class="shrink-0" data-detail-badge>{{ $badge }}</span>
                @endisset
                @if ($unread)
                    <span class="size-2.5 shrink-0 rounded-full bg-primary dark:bg-ink" data-unread-dot title="{{ __('notifications.has_unread') }}"><span class="sr-only">{{ __('notifications.has_unread') }}</span></span>
                @endif
            </div>
            @if ($subtitle !== null)
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ $subtitle }}</p>
            @endif
            @isset($meta)
                <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-secondary-medium dark:text-ink-muted">{{ $meta }}</div>
            @endisset
        </div>
        @isset($actions)
            {{-- Actions sit at the end, also when a narrow screen drops them under the title. --}}
            <div data-detail-header-actions class="flex min-w-0 flex-wrap items-center justify-end gap-2 sm:ms-auto [&>.flex]:justify-end">{{ $actions }}</div>
        @endisset
    </div>

    @isset($summary)
        <div>{{ $summary }}</div>
    @endisset
</header>
