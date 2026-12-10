@props(['hostName' => null])

{{-- "Hosted by {center}" on a place that has no center in its city and is
     followed up by another HR center (D-55, W-01). Text with an icon, never
     colour alone. Pass the already resolved `host-name`; renders nothing
     without one. --}}
@if ($hostName !== null)
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-bold whitespace-nowrap text-secondary-dark dark:bg-surface-2 dark:text-ink') }} data-test="hosted-by-badge">
        <flux:icon name="building-office-2" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
        <span dir="auto">{{ __('centers.badge.hosted_by', ['center' => $hostName]) }}</span>
    </span>
@endif
