<?php

use App\Livewire\Concerns\BuildsPortfolioGantt;
use App\Livewire\Concerns\FundingAgreements\ManagesDonorReports;
use App\Livewire\Concerns\FundingAgreements\ManagesInstallmentRows;
use App\Livewire\Concerns\FundingAgreements\ReadsAgreementAttention;
use App\Livewire\Concerns\FundingAgreements\ReadsAgreementConnections;
use App\Livewire\Concerns\FundingAgreements\ReadsAgreementMoney;
use App\Livewire\Concerns\ManagesAgreementForm;
use App\Livewire\Concerns\ManagesTransferForm;
use App\Livewire\Concerns\SwitchesFundingView;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\TransfersTracking;
use App\Support\CsvExport;
use App\Support\Tranches;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts::desk'), Title('titles.funding_agreement')] class extends Component {
    use BuildsPortfolioGantt;
    use ManagesAgreementForm;
    use SwitchesFundingView;
    use ManagesDonorReports;
    use ManagesInstallmentRows;
    use ReadsAgreementAttention;
    use ReadsAgreementConnections;
    use ReadsAgreementMoney;
    use WithFileUploads;
    use WithPagination {
        setPage as private setPaginatorPage;
    }
    use ManagesTransferForm {
        saveTransfer as private saveTransferForAgreement;
    }

    #[Locked]
    public int $agreementId;

    /** How the installments table is ordered: date (default), amount or added. */
    #[Url(as: 'sort', except: 'date')]
    public string $installmentSort = 'date';

    /** The installments table's page, kept in the URL. */
    #[Url(as: 'installments', except: 1)]
    public int $installmentsPage = 1;

    /** The transfers table's page, kept in the URL. */
    #[Url(as: 'transfers', except: 1)]
    public int $transfersPage = 1;

    /**
     * The tables' page links call setPage(n, pageName): each table writes its
     * own URL-bound page, so a refresh or a shared link opens the same pages.
     */
    public function setPage(mixed $page, string $pageName = 'page'): void
    {
        match ($pageName) {
            'installments' => $this->installmentsPage = max(1, (int) $page),
            'transfers' => $this->transfersPage = max(1, (int) $page),
            default => $this->setPaginatorPage($page, $pageName),
        };

        unset($this->installmentPage, $this->transferPage);
    }

    public function mount(DonorProposal $donorProposal): void
    {
        $this->agreementId = $donorProposal->id;
    }

    /**
     * The agreement on one Gantt: the proposal that won it, the delivery it
     * funds, and every tranche and donor report it owes.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function ganttPayload(): array
    {
        return $this->agreementGanttPayload($this->agreement);
    }

    #[Computed]
    public function agreement(): DonorProposal
    {
        return DonorProposal::query()
            ->select(['id', 'donor_id', 'proposal_id', 'budget', 'currency', 'external_project_number', 'created_at', 'updated_at'])
            ->with([
                'donor:id,name,type,contact_person,email,phone,country,last_contacted_on,next_step,next_step_due_on',
                'proposal:id,name,internal_project_number,status,main_partner_id,planned_date_begin,planned_date_end,actual_date_begin,actual_date_end,extended_date_end',
                'proposal.mainPartner:id,slug,name',
                'installments:id,funding_agreement_id,sequence,amount,currency,scheduled_date,created_at',
                'installments.transfers:id,installment_id,payment_amount,amount_transfered_currency,ar_status,transfer_date',
            ])
            ->findOrFail($this->agreementId);
    }

    /** @return Collection<int, TransfersTracking> */
    #[Computed]
    public function transfers(): Collection
    {
        return TransfersTracking::query()
            ->select([
                'id', 'donor_proposal_id', 'account_id', 'payment_amount', 'amount_transfered_currency',
                'scheduled_date', 'transfer_date', 'fees', 'fees_currency', 'amount_received',
                'exchange_rate', 'net_amount_received', 'amount_received_currency', 'receive_date', 'ar_status', 'installment_id',
            ])
            ->where('donor_proposal_id', $this->agreementId)
            // account_id is nullable: a tranche may be scheduled before an
            // account is assigned.
            ->with(['account:id,account_name,is_active', 'installment:id,sequence,scheduled_date'])
            ->orderByRaw('scheduled_date is null, scheduled_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * The agreement's installments, each with the transfers that pay it.
     *
     * @return Collection<int, FundingAgreementInstallment>
     */
    #[Computed]
    public function agreementInstallments(): Collection
    {
        return $this->agreement->installments;
    }

    /**
     * The installments in the order the table asks for. Ties fall back to
     * the schedule order so the rows never shuffle between renders.
     *
     * @return Collection<int, FundingAgreementInstallment>
     */
    #[Computed]
    public function sortedInstallments(): Collection
    {
        $sort = in_array($this->installmentSort, ['date', 'amount', 'added'], true) ? $this->installmentSort : 'date';

        return $this->agreementInstallments->sortBy(match ($sort) {
            'amount' => [['amount', 'desc'], ['sequence', 'asc']],
            'added' => [['created_at', 'asc'], ['sequence', 'asc']],
            default => [['scheduled_date', 'asc'], ['sequence', 'asc']],
        })->values();
    }

    /**
     * The schedule in figures: what is planned, what is not planned yet, what
     * is late and what comes next. Amounts are in the agreement's currency.
     *
     * @return array{scheduled: float, unscheduled: float, overScheduled: float, late: list<FundingAgreementInstallment>, lateLeft: float, next: FundingAgreementInstallment|null, counts: array<string, int>}
     */
    #[Computed]
    public function schedule(): array
    {
        $budget = round((float) $this->agreement->budget, 2);
        $scheduled = $this->agreement->scheduledInInstallments();
        $counts = ['paid' => 0, 'partly_paid' => 0, 'late' => 0, 'waiting' => 0];
        $late = [];
        $lateLeft = 0.0;

        foreach ($this->agreementInstallments->sortBy('scheduled_date') as $installment) {
            $status = $installment->status();
            $counts[$status]++;

            if ($status === 'late') {
                $late[] = $installment;
                if ($installment->currency === $this->agreement->currency) {
                    $lateLeft += $installment->remainingAmount();
                }
            }
        }

        return [
            'scheduled' => $scheduled,
            'unscheduled' => $this->agreement->unscheduledInInstallments(),
            'overScheduled' => max(0.0, round($scheduled - $budget, 2)),
            'late' => $late,
            'lateLeft' => round($lateLeft, 2),
            'next' => $this->agreementInstallments
                ->reject(fn (FundingAgreementInstallment $installment): bool => in_array($installment->status(), ['paid', 'late'], true))
                ->sortBy([['scheduled_date', 'asc'], ['sequence', 'asc']])
                ->first(),
            'counts' => $counts,
        ];
    }

    /** Rows per page in the installments and transfers tables. */
    public const INSTALLMENTS_PER_PAGE = 5;

    /**
     * The sorted installments, five a page (page name "installments").
     *
     * @return LengthAwarePaginator<int, FundingAgreementInstallment>
     */
    #[Computed]
    public function installmentPage(): LengthAwarePaginator
    {
        $rows = $this->sortedInstallments;
        $lastPage = max(1, (int) ceil($rows->count() / self::INSTALLMENTS_PER_PAGE));
        $page = min(max(1, $this->installmentsPage), $lastPage);

        return new LengthAwarePaginator(
            $rows->forPage($page, self::INSTALLMENTS_PER_PAGE)->values(),
            $rows->count(),
            self::INSTALLMENTS_PER_PAGE,
            $page,
            ['pageName' => 'installments'],
        );
    }

    /**
     * The transfers in schedule order, five a page (page name "transfers").
     *
     * @return LengthAwarePaginator<int, TransfersTracking>
     */
    #[Computed]
    public function transferPage(): LengthAwarePaginator
    {
        $rows = $this->transfers;
        $lastPage = max(1, (int) ceil($rows->count() / self::INSTALLMENTS_PER_PAGE));
        $page = min(max(1, $this->transfersPage), $lastPage);

        return new LengthAwarePaginator(
            $rows->forPage($page, self::INSTALLMENTS_PER_PAGE)->values(),
            $rows->count(),
            self::INSTALLMENTS_PER_PAGE,
            $page,
            ['pageName' => 'transfers'],
        );
    }

    public function sortInstallmentsBy(string $sort): void
    {
        $this->installmentsPage = 1;
        $this->installmentSort = in_array($sort, ['date', 'amount', 'added'], true) ? $sort : 'date';
        unset($this->sortedInstallments, $this->installmentPage);
    }

    /**
     * Every transfer of this agreement as a CSV file, in schedule order.
     */
    public function exportTranchesCsv(): StreamedResponse
    {
        Gate::authorize('funding-agreements.view');

        $agreement = $this->agreement;

        $rows = $this->transfers->map(fn (TransfersTracking $transfer): array => Tranches::csvRow(
            $transfer,
            $agreement->donor->name,
            $agreement->proposal->name,
            $agreement->external_project_number,
            $transfer->account?->account_name,
        ));

        return CsvExport::download('agreement-transfers-'.CarbonImmutable::today()->toDateString().'.csv', Tranches::csvHeadings(), $rows);
    }

    /**
     * Pinned to this agreement's proposal, so an edit cannot move the
     * agreement onto another grant.
     */
    protected function agreementProposalScope(): ?int
    {
        return $this->agreement->proposal_id;
    }

    /**
     * Tranches recorded or edited here belong to this agreement only.
     *
     * @return Builder<DonorProposal>
     */
    protected function scopedAgreements(): Builder
    {
        return DonorProposal::query()->whereKey($this->agreementId);
    }

    /**
     * Every tranche saved here belongs to this agreement, whatever agreement
     * id the payload carries.
     */
    public function saveTransfer(): void
    {
        $this->transferAgreementId = (string) $this->agreementId;

        $this->saveTransferForAgreement();
    }

    protected function agreementSaved(DonorProposal $agreement, bool $isCreate): void
    {
        $this->forgetReadings();
    }

    protected function transferSaved(TransfersTracking $transfer, bool $isCreate): void
    {
        $this->forgetReadings();
    }

    /**
     * This page shows one agreement, so once it is gone there is nothing left
     * to show: go back to the agreement directory.
     */
    protected function agreementDeleted(int $agreementId): void
    {
        $this->redirectRoute('funding-agreements.index', navigate: true);
    }

    protected function transferDeleted(int $transferId): void
    {
        $this->forgetReadings();
    }

    /**
     * Drop every memoised reading so the next render recomputes from the
     * database. Everything on this page derives from the agreement and its
     * tranches, so a write anywhere clears them all.
     */
    private function forgetReadings(): void
    {
        unset(
            $this->agreement, $this->transfers, $this->agreementInstallments, $this->sortedInstallments, $this->installmentPage, $this->transferPage, $this->schedule, $this->money, $this->journeys, $this->arcs,
            $this->term, $this->attention, $this->projects, $this->relatedAgreements, $this->accounts, $this->paperwork, $this->reports, $this->reportResponsibles,
        );
    }
};
?>

@php
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
    $inkText = 'text-secondary-dark dark:text-ink';

    // One family for every card-header control: a pill, 32px tall, 13px semibold text, 14px icons.
    $cardControl = 'inline-flex h-8 items-center gap-1.5 rounded-full px-3 text-[13px] font-semibold leading-none whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary touch-manipulation [&>svg]:size-3.5';
    $cardAction = $cardControl.' border border-secondary-light/80 bg-white text-secondary-dark hover:border-secondary-medium hover:bg-secondary-soft/60 dark:border-ink-line dark:bg-transparent dark:text-ink dark:hover:bg-white/5';
    $cardActionPrimary = $cardControl.' border border-primary bg-primary text-white hover:bg-primary/90 dark:border-brand dark:bg-brand dark:hover:bg-brand-hover';
    $cardSwitch = 'inline-flex h-8 items-center gap-0.5 rounded-full border border-secondary-light/80 bg-white p-[3px] dark:border-ink-line dark:bg-transparent';
    $cardSwitchOption = 'inline-flex h-full items-center rounded-full px-2.5 text-[13px] font-semibold leading-none transition-colors focus-visible:outline-2 focus-visible:outline-primary';
    $hairline = 'border-secondary-soft dark:border-line';
    $amount = fn (float $value): string => number_format($value, 2);
    $agreement = $this->agreement;
    $donor = $agreement->donor;
    $proposal = $agreement->proposal;
    $currency = $agreement->currency->value;
    $money = $this->money;
    $schedule = $this->schedule;
@endphp

<section class="agreement-page @container/detail flex w-full flex-1 flex-col gap-8 text-secondary-dark dark:text-ink">
    <x-ui.detail-header
        :back="\App\Support\BackUrl::for(route('funding-agreements.index'))"
        :breadcrumbs="[
            ['label' => __('common.funding_agreements'), 'url' => route('funding-agreements.index')],
            ['label' => $donor->name],
        ]"
        :title="$proposal->name"
        :unread="app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'donor_proposal', $this->agreementId)"
        title-class="text-balance"
        back-in-crumbs
        class="border-b border-secondary-light/60 pb-6 dark:border-ink-line"
        data-agreement-header
    >
        <x-slot:badge>
            @php
                $statusIsBad = $proposal->status->tone() === \App\Enums\StatusTone::Critical;
            @endphp
            {{-- A quiet status chip: white, grey border, a dot. Only a bad state turns red (red and greys only). --}}
            <span @class([
                'inline-flex h-8 items-center gap-2 rounded-full border bg-white px-3 text-sm font-semibold whitespace-nowrap shadow-xs dark:bg-transparent',
                'border-primary/40 text-primary dark:border-status-critical/50 dark:text-status-critical' => $statusIsBad,
                'border-secondary-light/80 text-secondary-dark dark:border-ink-line dark:text-ink' => ! $statusIsBad,
            ]) data-agreement-status="{{ $proposal->status->value }}">
                <span @class(['size-2 rounded-full', 'bg-primary dark:bg-status-critical' => $statusIsBad, 'bg-secondary-dark dark:bg-ink' => ! $statusIsBad]) aria-hidden="true"></span>
                {{ $proposal->status->label() }}
            </span>
        </x-slot:badge>

        <x-slot:meta>
            @php
                $chipClass = 'inline-flex min-h-8 items-center gap-1.5 rounded-full border border-secondary-light/70 bg-white px-3 py-1 dark:border-ink-line dark:bg-transparent';
                $numbers = array_filter([
                    'internal' => $proposal->internal_project_number,
                    'external' => $agreement->external_project_number,
                ], fn ($number) => filled($number));
            @endphp
            @can('donors.view')
                <a href="{{ route('donors.show', $donor) }}" wire:navigate class="{{ $chipClass }} font-semibold {{ $inkText }} hover:border-primary hover:text-primary" data-donor-link>
                    <span class="font-normal text-secondary-medium dark:text-ink-muted">{{ __('funding_agreements.donor') }}</span>{{ $donor->name }}<flux:icon.arrow-up-right variant="micro" class="rtl:-scale-x-100" />
                </a>
            @else
                <span class="{{ $chipClass }} font-semibold {{ $inkText }}">
                    <span class="font-normal text-secondary-medium dark:text-ink-muted">{{ __('funding_agreements.donor') }}</span>{{ $donor->name }}
                </span>
            @endcan
            @foreach ($numbers as $kind => $number)
                <span class="{{ $chipClass }}" x-data="{ copied: false }" data-number-chip="{{ $kind }}">
                    <x-ui.project-number :number="$number" :kind="$kind" label class="{{ $inkText }}" />
                    <button type="button"
                        class="-me-1 inline-flex size-6 items-center justify-center rounded-full text-secondary-medium hover:bg-secondary-light/40 hover:text-primary dark:text-ink-muted"
                        x-on:click="navigator.clipboard.writeText(@js($number)); copied = true; setTimeout(() => copied = false, 1500)"
                        :title="copied ? @js(__('common.copied')) : @js(__('common.copy_number'))"
                        aria-label="{{ __('common.copy_number') }}">
                        <flux:icon.check x-show="copied" x-cloak variant="micro" class="text-primary" />
                        <flux:icon.clipboard-document x-show="! copied" variant="micro" />
                    </button>
                </span>
            @endforeach
            @if ($proposal->mainPartner !== null)
                <span class="{{ $chipClass }}">
                    <x-proposals.partner-note :partner="$proposal->mainPartner" for="agreement" class="font-semibold {{ $inkText }}" />
                </span>
            @endif
            @if ($agreement->updated_at !== null)
                <span class="ms-1">{{ __('common.updated_date', ['date' => $agreement->updated_at->translatedFormat(__('formats.date'))]) }}</span>
            @endif
            @can('proposals.view')
                <a href="{{ route('proposals.show', $proposal) }}" wire:navigate class="inline-flex items-center gap-1 font-semibold text-primary underline-offset-4 hover:underline dark:text-ink" data-proposal-link>{{ __('funding_agreements.open_proposal') }}<flux:icon.arrow-up-right variant="micro" class="rtl:-scale-x-100" /></a>
            @endcan
        </x-slot:meta>

        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2 @3xl/detail:shrink-0 @3xl/detail:flex-nowrap">
                @can('funding-agreements.update')
                    <x-ui.button tone="secondary" icon="pencil-square" class="h-10! rounded-full! px-4! text-sm! font-semibold! shadow-xs touch-manipulation hover:border-secondary-medium!" wire:click="openAgreementEdit({{ $agreement->id }})" data-test="edit-agreement">{{ __('funding_agreements.edit_agreement') }}</x-ui.button>
                @endcan
                @can('transfers.create')
                    <x-ui.button tone="primary" icon="plus" class="h-10! rounded-full! px-4! text-sm! font-semibold! shadow-xs touch-manipulation" wire:click="openTransferCreate({{ $agreement->id }})" data-test="record-transfer">{{ __('transfers.record_transfer') }}</x-ui.button>
                @endcan
            </div>
        </x-slot:actions>
    </x-ui.detail-header>

    @include('pages.funding-agreements._show-summary')

    @include('pages.funding-agreements._show-attention')

    @include('pages.funding-agreements._show-installments')

    @include('pages.funding-agreements._show-transfers')

    <x-funding.agreement-modal
        :open="$showAgreementModal"
        :editing="$editingAgreementId !== null"
        :warning="$showAgreementModal ? $this->agreementStatusWarning : null"
        :delete-blocker="$showAgreementModal ? $this->agreementDeleteBlocker : null"
        :locked-currency="$showAgreementModal && $this->agreementCurrencyLocked ? $agreementCurrency : null"
        :confirming-delete="$confirmingAgreementDelete"
        :donor-name="$showAgreementModal ? $this->agreementDonorName : null"
        :proposal-info="$showAgreementModal ? $this->agreementProposalInfo : null"
        :currency-code="$agreementCurrency"
        :locked-proposal-name="$proposal->name"
    />

    @include('pages.funding-agreements._show-report-modal')

    @include('pages.funding-agreements._show-installment-modal')

    <x-donor-reports.submit-modal :open="$showSubmitModal" :needs-file="$submissionNeedsFile" :file-count="$submissionFileCount" />

    <x-ui.confirm-modal
        permanent
        wire:model="showReportDeleteModal"
        close="closeReportDeleteModal"
        :title="__('funding_agreements.delete_this_report')"
        :message="__('funding_agreements.the_report_is_removed_from_this_agreement')"
        confirm="deleteReport"
        :confirm-label="__('funding_agreements.delete_report')"
        confirm-test="confirm-delete-report"
    />

    <x-funding.transfer-modal
        :open="$showTransferModal"
        :editing="$editingTransferId !== null"
        :agreement-options="$showTransferModal ? $this->agreementOptions : []"
        :account-options="$showTransferModal ? $this->accountOptions : []"
        :installment-options="$showTransferModal ? $this->installmentOptions : []"
        :every-installment-paid="$showTransferModal && $this->everyInstallmentPaid"
        :agreement-chosen="$transferAgreementId !== ''"
        :confirming-delete="$confirmingTransferDelete"
    />
</section>
