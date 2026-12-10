{{--
    The dialogs of the Centers register (ManagesCenterForm): Add / Edit a
    center, Delete it (before the donor's approval), Stop it or Run it again
    (after). On a
    proposal the donor approved, a change is sent as a change request with its
    reason. Small action forms; a center never gets a page of its own. Each
    body renders only while its dialog is open. Included by ⚡index.blade.php.
--}}
<x-ui.modal
    wire:model="showCenterModal"
    size="xl"
    :title="$editingCenterId === null ? __('centers.section.add_center') : __('centers.edit.title')"
    submit="saveCenter"
    close="closeCenterModal"
    required-note
    data-test="center-form-modal"
>
    @if ($showCenterModal)
        @php
            $formProposal = $this->centerFormProposal;
            $isApproved = $formProposal?->status->isApprovedByDonor() === true;
            $isEditing = $editingCenterId !== null;
            $cardUrl = $isEditing ? \App\Models\ProposalLocation::urlFor((int) $centerForm['proposal_id'], (int) $editingCenterId) : null;
            $hrCenters = $this->centerHrOptions;
            $isCityWide = (bool) $centerForm['city_wide'];
            $mutedText = 'text-secondary-medium dark:text-ink-muted';
        @endphp

        @error('centerForm.center')
            <p class="rounded-lg border border-primary/40 px-3 py-2 text-sm text-status-critical" role="alert" data-test="center-form-error">{{ $message }}</p>
        @enderror

        <x-ui.form-section :title="__('centers.page.form.section_where')" :fields="['centerForm.proposal_id', 'centerForm.city_id', 'centerForm.program_id', 'centerForm.center_ids', 'centerForm.city_wide', 'centerForm.is_new']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                @if ($isEditing)
                    <div class="grid gap-1 @2xl/modal:col-span-2" data-test="center-form-proposal-locked">
                        <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('common.proposal') }}</p>
                        <p class="text-sm {{ $mutedText }}" dir="auto">{{ $formProposal?->name }}</p>
                    </div>
                @else
                    @php
                        $creatable = $this->creatableProposals;
                    @endphp
                    <x-ui.form-select wire:model.live="centerForm.proposal_id" :label="__('common.proposal')" :placeholder="__('centers.page.form.select_proposal')" :help="$creatable->isEmpty() ? __('centers.page.form.no_proposal') : __('centers.page.form.proposal_help')" required class="@2xl/modal:col-span-2" data-test="center-form-proposal">
                        @foreach ($creatable as $creatableProposal)
                            <option value="{{ $creatableProposal->id }}">{{ $creatableProposal->name }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif

                <x-ui.form-select wire:model.live="centerForm.city_id" :label="__('proposals.location_city')" :placeholder="__('proposals.location_select_city')" required data-test="center-form-city">
                    @foreach ($this->centerCityOptions as $cityOption)
                        <option value="{{ $cityOption->id }}">{{ $cityOption->name }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-select wire:model.live="centerForm.program_id" :label="__('proposals.location_program')" :placeholder="__('proposals.location_select_program')" :disabled="(bool) $centerForm['is_new']" :help="$centerForm['is_new'] ? __('centers.page.form.new_place_help') : null" data-test="center-form-program">
                    @foreach ($this->centerProgramOptions as $programOption)
                        <option value="{{ $programOption->id }}">{{ $programOption->name }}</option>
                    @endforeach
                </x-ui.form-select>

                <div class="grid gap-y-3 @2xl/modal:col-span-2" wire:key="center-form-hr-{{ $centerForm['city_id'] }}-{{ $isCityWide ? 'field' : 'centers' }}">
                    <x-ui.form-multiselect
                        wire:model="centerForm.center_ids"
                        :label="__('proposals.location_centers')"
                        :placeholder="$isCityWide ? __('proposals.location_field_work') : __('proposals.location_select_centers')"
                        :help="$isCityWide ? __('proposals.location_city_wide_help') : ($centerForm['city_id'] === '' ? __('proposals.location_choose_city_first') : ($hrCenters === [] ? __('proposals.location_no_centers_in_city') : __('proposals.location_centers_help')))"
                        :disabled="$isCityWide || $hrCenters === []"
                        data-test="center-form-hr-centers"
                    >
                        @foreach ($hrCenters as $hrCenter)
                            <option value="{{ $hrCenter['id'] }}">{{ $hrCenter['name'] }}</option>
                        @endforeach
                    </x-ui.form-multiselect>

                    <label class="flex min-h-10 items-center gap-2 text-sm text-secondary-dark dark:text-ink" data-test="center-form-city-wide">
                        <input type="checkbox" wire:model.live="centerForm.city_wide" class="size-4 shrink-0 accent-primary dark:accent-brand" @checked($isCityWide) />
                        <span>{{ __('proposals.location_city_wide_label') }}</span>
                    </label>

                    <label class="flex min-h-10 items-center gap-2 text-sm text-secondary-dark dark:text-ink" data-test="center-form-is-new">
                        <input type="checkbox" wire:model.live="centerForm.is_new" class="size-4 shrink-0 accent-primary dark:accent-brand" @checked($centerForm['is_new']) />
                        <span>{{ __('centers.page.form.is_new') }}</span>
                    </label>
                </div>
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('centers.page.form.section_who')" :fields="['centerForm.responsible_employee_id', 'centerForm.target_beneficiaries', 'centerForm.target_men', 'centerForm.target_women', 'centerForm.target_boys', 'centerForm.target_girls']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                <x-ui.form-select wire:model="centerForm.responsible_employee_id" :label="__('proposals.location_responsible')" :placeholder="__('proposals.location_select_responsible')" :help="__('proposals.location_responsible_help')" employees class="@2xl/modal:col-span-2" data-test="center-form-responsible" />

                @if ($isApproved && ! $isEditing)
                    <p class="text-sm {{ $mutedText }} @2xl/modal:col-span-2" data-test="center-form-numbers-later">{{ __('centers.page.form.numbers_after_request') }}</p>
                @else
                    <x-ui.form-input wire:model="centerForm.target_beneficiaries" :label="__('proposals.target_beneficiaries')" type="number" min="1" step="1" inputmode="numeric" dir="ltr" class="@2xl/modal:col-span-2" data-test="center-form-beneficiaries" />

                    @if ($isApproved)
                        <p class="text-sm {{ $mutedText }} @2xl/modal:col-span-2">{{ __('centers.page.form.split_locked') }}</p>
                    @else
                        @foreach (['target_men' => 'men', 'target_women' => 'women', 'target_boys' => 'boys', 'target_girls' => 'girls'] as $splitField => $splitLabel)
                            <x-ui.form-input wire:model="centerForm.{{ $splitField }}" :label="__('centers.page.form.'.$splitLabel)" type="number" min="0" step="1" inputmode="numeric" dir="ltr" data-test="center-form-{{ $splitLabel }}" />
                        @endforeach
                    @endif
                @endif
            </div>
        </x-ui.form-section>

        @if ($isApproved)
            <x-ui.form-section :title="__('centers.page.form.section_request')" :fields="['centerForm.reason']">
                <div class="grid gap-y-3">
                    <p class="flex items-start gap-2 text-sm {{ $mutedText }}" data-test="center-form-request-note">
                        <flux:icon.information-circle variant="micro" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>{{ __('centers.page.form.request_note') }}</span>
                    </p>
                    <x-ui.form-textarea wire:model="centerForm.reason" :label="__('centers.page.form.reason')" rows="3" dir="auto" required data-test="center-form-reason" />
                </div>
            </x-ui.form-section>
        @endif

        @if ($cardUrl !== null)
            <p class="text-sm {{ $mutedText }}" data-test="center-form-card-link">
                {{ __('centers.page.form.more_on_card') }}
                <a href="{{ $cardUrl }}" wire:navigate class="font-semibold underline decoration-secondary-light underline-offset-2 hover:text-primary dark:hover:text-brand-text">{{ __('centers.page.form.open_card') }}</a>
            </p>
        @endif
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="saveCenter" data-test="center-form-save">
            {{ $showCenterModal && $this->centerFormProposal?->status->isApprovedByDonor() === true ? __('centers.page.form.send_request') : __('centers.edit.save') }}
        </x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.confirm-modal
    permanent
    wire:model="showCenterDelete"
    close="cancelDeleteCenter"
    :title="__('centers.page.delete.title')"
    :message="__('centers.page.delete.message')"
    confirm="deleteCenter"
    :confirm-label="__('centers.page.delete.confirm')"
    confirm-test="confirm-delete-center"
/>

@php
    $restarting = $stopMode === 'restart';
    $stoppingName = $showCenterStop ? ($this->stoppingCenter['row']?->label() ?? '') : '';
@endphp
<x-ui.modal
    wire:model="showCenterStop"
    size="md"
    :title="__($restarting ? 'centers.stop.restart_title' : 'centers.stop.title', ['name' => $stoppingName])"
    :description="__($restarting ? 'centers.stop.restart_help' : 'centers.stop.help')"
    submit="saveStopCenter"
    close="closeStopCenter"
    :required-note="! $restarting || ($showCenterStop && $this->stoppingCenter !== null && $this->stoppingCenter['row']->centers->isNotEmpty())"
    data-test="center-stop-modal"
>
    @if ($showCenterStop && $this->stoppingCenter !== null)
        <div class="grid gap-y-4">
            @if ($this->stoppingCenter['row']->centers->isNotEmpty())
                <x-ui.form-select wire:model="stopHrCenterId" :label="__($restarting ? 'centers.page.stop.which_restart' : 'centers.page.stop.which')" :placeholder="__('centers.page.stop.which_placeholder')" required data-test="center-stop-which">
                    @foreach ($this->stoppingCenter['centers'] as $stoppable)
                        <option value="{{ $stoppable['id'] }}">{{ $stoppable['name'] }}</option>
                    @endforeach
                </x-ui.form-select>
            @elseif ($restarting)
                @error('stopHrCenterId')
                    <p class="text-sm text-status-critical" role="alert">{{ $message }}</p>
                @enderror
            @endif
            @if (! $restarting)
                <x-ui.form-input wire:model="stopOn" :label="__('centers.stop.on')" type="date" required data-test="center-stop-on" />
                <x-ui.form-textarea wire:model="stopReason" :label="__('centers.stop.reason')" rows="3" maxlength="500" required data-test="center-stop-reason" />
            @endif
        </div>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="saveStopCenter" data-test="center-stop-save">{{ __($restarting ? 'centers.stop.restart' : 'centers.stop.save') }}</x-ui.button>
    </x-slot:actions>
</x-ui.modal>
