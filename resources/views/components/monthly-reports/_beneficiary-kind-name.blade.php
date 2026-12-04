{{-- The name and help of one beneficiaries row kind, beside a red icon. Included by beneficiaries-table; expects $kind (BeneficiaryKind) and $muted. --}}
<span class="flex items-center gap-2 text-[15px] font-bold text-secondary-dark dark:text-ink">
    <span class="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-white" aria-hidden="true">
        <flux:icon :name="$kind->value === 'reached' ? 'user-group' : 'check-badge'" variant="micro" class="size-3.5" />
    </span>
    {{ $kind->label() }}
</span>
<span class="mt-1 block text-xs font-normal leading-snug {{ $muted }}">{{ $kind->help() }}</span>
