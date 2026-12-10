@props(['location' => null, 'inactive' => null])

{{-- «Center inactive»: a place's own HR center is one HR has deactivated
     (D-66, W-02). Text with an icon, never colour alone. Pass the location
     row (read from the in-memory HR lookup, so a list costs no query per
     row) or an already resolved `inactive` flag for rows that are plain
     arrays. Renders nothing for an active center, field work or no center.
     Grey (StatusTone::Neutral): it informs, it asks for no action. --}}
@php
    $isInactive = $inactive ?? ($location?->hasInactiveCenter() ?? false);
@endphp

@if ($isInactive)
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-bold whitespace-nowrap '.\App\Enums\StatusTone::Neutral->badgeClasses()) }} data-test="center-inactive-badge">
        <flux:icon name="pause-circle" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
        {{ __('centers.badge.inactive') }}
    </span>
@endif
