{{-- Add or edit one installment, and confirm deleting one. Logic: ManagesInstallmentRows. --}}
@php
    $editingInstallment = $editingInstallmentId !== null ? $this->agreementInstallments->firstWhere('id', $editingInstallmentId) : null;
    $editingTransferCount = $editingInstallment?->transfers->count() ?? 0;
@endphp

<x-ui.modal
    wire:model="showInstallmentModal"
    size="md"
    :title="$editingInstallment !== null ? __('funding_agreements.edit_installment_number', ['number' => $editingInstallment->sequence]) : __('funding_agreements.add_installment')"
    submit="saveInstallment"
    close="closeInstallmentModal"
    required-note
>
    @if ($showInstallmentModal)
        <div class="grid grid-cols-2 gap-x-4 gap-y-4" data-installment-form>
            <x-ui.form-input wire:model="installmentDate" :label="__('funding_agreements.installment_date')" type="date" required autofocus />
            <x-ui.form-input wire:model="installmentAmount" :label="__('funding_agreements.installment_amount_in', ['currency' => $agreement->currency->value])" type="number" step="0.01" min="0.01" inputmode="decimal" required />

            @if ($editingTransferCount > 0)
                <p class="col-span-2 flex items-start gap-2 rounded-lg border border-status-warn/40 bg-status-warn/10 p-3 text-sm text-secondary-dark dark:text-ink" role="status" data-installment-paid>
                    <flux:icon.exclamation-triangle variant="micro" class="mt-0.5 size-4 shrink-0 text-status-warn" />
                    {{ trans_choice('funding_agreements.installment_has_count_transfers', $editingTransferCount, ['count' => $editingTransferCount]) }}
                </p>
            @endif
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" data-test="save-installment-button">
            {{ $editingInstallment !== null ? __('common.save_changes') : __('funding_agreements.add_installment') }}
        </x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.confirm-modal
    permanent
    wire:model="showInstallmentDeleteModal"
    close="closeInstallmentDeleteModal"
    :title="__('funding_agreements.delete_this_installment', ['number' => $this->deletingInstallmentNumber() ?? ''])"
    :message="__('funding_agreements.the_installment_is_removed')"
    confirm="deleteInstallment"
    :confirm-label="__('funding_agreements.delete_installment_number', ['number' => $this->deletingInstallmentNumber() ?? ''])"
    confirm-test="confirm-delete-installment"
/>
