{{--
    The dialogs of the Centers section (ManagesProposalCenters): Edit (joined
    date, working days, sectors, beneficiaries by group), Stop / Run again, and Unblock. Small action
    forms on the proposal page, never a page of the center's own. Each body
    renders only while its dialog is open. Included by _show-more.blade.php.
--}}
<x-ui.modal
    wire:model="showCenterEdit"
    size="md"
    :title="__('centers.edit.title')"
    :description="__('centers.edit.help')"
    submit="saveCenterEdit"
    close="closeCenterEdit"
    data-test="center-edit-modal"
>
    @if ($showCenterEdit)
        @php
            $editingCard = collect($this->centerCards)->firstWhere('id', $editingCenterId);
            $proposalStart = $this->proposal->periodStart()?->translatedFormat(__('formats.date')) ?? '—';
        @endphp
        <div class="grid gap-y-4">
            @if ($editingCard !== null)
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink" dir="auto" data-test="center-edit-name">{{ $editingCard['name'] }}</p>

                @if ($editingCard['lines'] === [])
                    <x-ui.form-input wire:model="joinedOn" :label="__('centers.edit.joined_on')" :help="__('centers.edit.joined_on_help', ['date' => $proposalStart])" type="date" data-test="center-joined-on" />
                @else
                    @foreach ($editingCard['lines'] as $line)
                        <x-ui.form-input wire:model="centerJoinedOn.{{ $line['centerId'] }}" wire:key="center-joined-{{ $line['centerId'] }}" :label="__('centers.edit.joined_on_center', ['center' => $line['name']])" :help="__('centers.edit.joined_on_help', ['date' => $proposalStart])" type="date" data-test="center-joined-on-{{ $line['centerId'] }}" />
                    @endforeach
                @endif
            @endif

            <x-ui.form-field :label="__('centers.edit.working_days')" for="center-working-days" :help="__('centers.edit.working_days_help')" :error="$errors->first('workingDays') ?: $errors->first('workingDays.*')">
                <div id="center-working-days" class="flex flex-wrap gap-2" data-test="center-working-days">
                    @foreach ([6, 7, 1, 2, 3, 4, 5] as $weekday)
                        <label class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border border-secondary-soft px-3 text-sm text-secondary-dark dark:border-line dark:text-ink" wire:key="center-day-{{ $weekday }}">
                            <input type="checkbox" wire:model="workingDays" value="{{ $weekday }}" class="accent-primary" />
                            {{ \Carbon\CarbonImmutable::create(2026, 1, 4)->addDays($weekday)->translatedFormat('l') }}
                        </label>
                    @endforeach
                </div>
            </x-ui.form-field>

            <x-centers.sector-picker wire:model="sectorIds" :required="false" />

            <x-ui.form-field :label="__('centers.crud.split')" for="center-split" :help="__('centers.crud.split_help')">
                <div id="center-split" class="grid grid-cols-2 gap-3 sm:grid-cols-4" data-test="center-split">
                    @foreach (['targetMen' => 'men', 'targetWomen' => 'women', 'targetBoys' => 'boys', 'targetGirls' => 'girls'] as $splitKey => $splitLabel)
                        <x-ui.form-input wire:model="centerSplit.{{ $splitKey }}" wire:key="center-split-{{ $splitKey }}" :label="__('executive_summary.'.$splitLabel)" type="number" min="0" step="1" inputmode="numeric" data-test="center-split-{{ $splitLabel }}" />
                    @endforeach
                </div>
            </x-ui.form-field>
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="saveCenterEdit" data-test="center-edit-save">{{ __('centers.edit.save') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal
    wire:model="showCenterStop"
    size="md"
    :title="$stopMode === 'restart' ? __('centers.stop.restart_title', ['name' => $this->centerDialogName($stoppingRowId, $stoppingHrCenterId)]) : __('centers.stop.title', ['name' => $this->centerDialogName($stoppingRowId, $stoppingHrCenterId)])"
    :description="$stopMode === 'restart' ? __('centers.stop.restart_help') : __('centers.stop.help')"
    submit="saveCenterStop"
    close="closeCenterStop"
    :required-note="$stopMode !== 'restart'"
    data-test="center-stop-modal"
>
    @if ($showCenterStop)
        <div class="grid gap-y-4">
            @if ($stopMode !== 'restart')
                <x-ui.form-input wire:model="stopOn" :label="__('centers.stop.on')" type="date" required data-test="center-stop-on" />
                <x-ui.form-textarea wire:model="stopReason" :label="__('centers.stop.reason')" rows="3" maxlength="500" required data-test="center-stop-reason" />
            @endif
            @error('stopCenterId')
                <p class="text-sm text-status-critical" role="alert">{{ $message }}</p>
            @enderror
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="saveCenterStop" data-test="center-stop-save">{{ $stopMode === 'restart' ? __('centers.stop.restart') : __('centers.stop.save') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal
    wire:model="showCenterUnblock"
    size="md"
    :title="__('centers.unblock.title')"
    :description="__('centers.unblock.help')"
    submit="unblockCenter"
    close="closeCenterUnblock"
    data-test="center-unblock-modal"
>
    @if ($showCenterUnblock)
        <div class="grid gap-y-4">
            <p class="text-sm font-semibold text-secondary-dark dark:text-ink" dir="auto">{{ $this->centerDialogName($unblockingCenterId) }}</p>
            <x-ui.form-textarea wire:model="unblockNote" :label="__('centers.unblock.note')" rows="3" data-test="center-unblock-note" />
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="unblockCenter" data-test="center-unblock-save">{{ __('centers.unblock.button') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>
