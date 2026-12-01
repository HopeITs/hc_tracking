        @php
            $isGrouped = $this->group !== '';
            $previousGroup = null;
        @endphp

        {{-- Five columns fit in sm; xl (92rem) was the width thirteen needed, and it
             forced a sideways scroll that put the edit button past the edge. --}}
        <x-funding.register size="sm" :caption="__('finance_tables.transfers_caption')">
            <x-slot:head>
                <x-funding.register.th sort="donor" :active="$sortKey" :dir="$sortDirection">{{ __('finance_tables.donor_agreement') }}</x-funding.register.th>
                <x-funding.tranche-head compact :conversions="$this->hasConversions" sortable :active="$sortKey" :dir="$sortDirection" />
            </x-slot:head>

            @foreach ($this->rows as $transfer)
                @php
                    $rowAgreement = $transfer->donorProposal;
                    $groupKey = $isGrouped ? $this->groupKeyOf($transfer) : null;
                @endphp

                @if ($isGrouped && $groupKey !== $previousGroup)
                    <x-funding.tranche-group
                        :label="$this->groupLabelOf($transfer)"
                        :group="$groupKey"
                        :lines="$this->groupTotals->get($groupKey, [])"
                        :lead="1"
                        compact
                        :conversions="$this->hasConversions"
                    />
                    @php
                        $previousGroup = $groupKey;
                    @endphp
                @endif

                <x-funding.tranche-row :transfer="$transfer" compact :conversions="$this->hasConversions">
                    <x-slot:lead>
                        <td data-label="{{ __('finance_tables.donor_agreement') }}" data-wide>
                            @can('donors.view')
                                <a href="{{ route('donors.show', $rowAgreement->donor) }}" wire:navigate class="font-semibold underline-offset-2 hover:underline">{{ $rowAgreement->donor->name }}</a>
                            @else
                                <span class="font-semibold">{{ $rowAgreement->donor->name }}</span>
                            @endcan
                            @if ($rowAgreement->proposal->mainPartner !== null)
                                <span class="block text-xs text-secondary-medium dark:text-ink-muted" dir="auto" data-main-partner-line>{{ __('proposals.via_main_partner', ['name' => $rowAgreement->proposal->mainPartner->name]) }}</span>
                            @endif
                            <span class="sub">
                                @can('proposals.view')
                                    <a href="{{ route('proposals.show', $rowAgreement->proposal) }}" wire:navigate class="underline-offset-2 hover:underline">{{ $rowAgreement->proposal->name }}</a>
                                @else
                                    {{ $rowAgreement->proposal->name }}
                                @endcan
                                ·
                                @can('funding-agreements.view')
                                    <a href="{{ route('funding-agreements.show', $rowAgreement) }}" wire:navigate class="underline-offset-2 hover:underline" data-agreement-link>{{ filled($rowAgreement->external_project_number) ? $rowAgreement->external_project_number : __('proposals.view_agreement') }}</a>
                                @else
                                    {{ $rowAgreement->external_project_number ?? __('common.no_external_project_number') }}
                                @endcan
                            </span>
                        </td>
                    </x-slot:lead>

                    <x-slot:actions>
                        <td>
                            @can('transfers.update')
                                {{-- Deleting a tranche happens inside its edit form. --}}
                                <span class="flex items-center justify-end">
                                    {{--
                                        A plain button, not x-ui.button: the Flux one carried ~1,100
                                        bytes of utility classes and a component render on every row.
                                        .register-action does the same job, 44px on a phone included.
                                        The label names the tranche, so a screen reader does not hear
                                        the same "Edit transfer" on every row.
                                    --}}
                                    <button
                                        type="button"
                                        class="register-action"
                                        wire:click="openEditModal({{ $transfer->id }})"
                                        aria-label="{{ __('common.edit_name', ['name' => $rowAgreement->donor->name.' · '.$transfer->scheduled_date?->translatedFormat(__('formats.date'))]) }}"
                                        data-test="edit-transfer-{{ $transfer->id }}"
                                    >
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125"/></svg>
                                    </button>
                                </span>
                            @endcan
                        </td>
                    </x-slot:actions>
                </x-funding.tranche-row>
            @endforeach
        </x-funding.register>

        <x-funding.pager :paginator="$this->rows" :per-page="(string) $this->registerPerPage()" :sizes="$this->registerPageSizes()" scroll-to="#transfer-ladder-heading" />
