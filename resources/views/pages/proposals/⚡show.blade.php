<?php

use App\Livewire\Concerns\BuildsProposalPlanGantt;
use App\Livewire\Concerns\ChecksFinanceVisibility;
use App\Livewire\Concerns\ManagesAgreementForm;
use App\Livewire\Concerns\ManagesTransferForm;
use App\Livewire\Concerns\PreviewsFiles;
use App\Livewire\Concerns\RespondsToPlaceAssignments;
use App\Livewire\Concerns\Proposals\BuildsProposalHead;
use App\Livewire\Concerns\Proposals\DecidesProposalChange;
use App\Livewire\Concerns\Proposals\EditsProposalCard;
use App\Livewire\Concerns\Proposals\FillsProposalCenters;
use App\Livewire\Concerns\Proposals\FoldsProposalSections;
use App\Livewire\Concerns\Proposals\ManagesFinalReportAcceptance;
use App\Livewire\Concerns\Proposals\ManagesGrantDates;
use App\Livewire\Concerns\Proposals\ManagesProposalCenters;
use App\Livewire\Concerns\Proposals\ManagesNegotiationNotes;
use App\Livewire\Concerns\Proposals\ManagesProposalApproval;
use App\Livewire\Concerns\Proposals\ManagesProposalFiles;
use App\Livewire\Concerns\Proposals\ManagesProposalExtension;
use App\Livewire\Concerns\Proposals\ManagesProposalForm;
use App\Livewire\Concerns\Proposals\ManagesProposalHold;
use App\Livewire\Concerns\Proposals\ManagesProposalPlan;
use App\Livewire\Concerns\Proposals\ManagesProposalReviewers;
use App\Livewire\Concerns\Proposals\ManagesProposalStatus;
use App\Livewire\Concerns\Proposals\ReadsProposalAttention;
use App\Livewire\Concerns\Proposals\ReadsProposalCenters;
use App\Livewire\Concerns\Proposals\ReadsProposalDelivery;
use App\Livewire\Concerns\Proposals\ReadsProposalFunding;
use App\Livewire\Concerns\Proposals\ReadsProposalHealth;
use App\Livewire\Concerns\Proposals\RequestsProposalChange;
use App\Livewire\Concerns\SwitchesFundingView;
use App\Models\DonorProposal;
use App\Models\Media;
use App\Models\Proposal;
use App\Models\ProposalStatusNote;
use App\Models\TransfersTracking;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts::desk'), Title('titles.proposal')] class extends Component
{
    use BuildsProposalHead;
    use BuildsProposalPlanGantt;
    use ChecksFinanceVisibility;
    use DecidesProposalChange;
    use EditsProposalCard;
    use FillsProposalCenters;
    use FoldsProposalSections;
    use ManagesAgreementForm;
    use ManagesFinalReportAcceptance;
    use ManagesNegotiationNotes;
    use ManagesProposalApproval;
    use ManagesGrantDates;
    use ManagesProposalCenters;
    use ManagesProposalExtension;
    use ManagesProposalFiles;
    use ManagesProposalForm;
    use ManagesProposalHold;
    use ManagesProposalPlan;
    use ManagesProposalReviewers;
    use ManagesProposalStatus;
    use ManagesTransferForm;
    use PreviewsFiles;
    use ReadsProposalAttention;
    use ReadsProposalCenters;
    use ReadsProposalDelivery;
    use ReadsProposalFunding;
    use ReadsProposalHealth;
    use RequestsProposalChange;
    use RespondsToPlaceAssignments;
    use SwitchesFundingView;
    use WithFileUploads;

    /**
     * This proposal's places wait on their responsible to accept.
     *
     * @return list<int>
     */
    protected function placeAssignmentProposalIds(): array
    {
        return [$this->proposalId];
    }

    #[Locked]
    public int $proposalId;

    /**
     * The tabs the page once had, which old links still name. On this page
     * a tab is a folded section now (FoldsProposalSections): naming one
     * opens it; logframe and targets scroll to the framework. An old name
     * (`?tab=tasks`, `?tab=projects`) reads as its new one (LEGACY_TABS).
     */
    private const TABS = ['status', 'deadlines', 'funding', 'centers', 'logframe', 'targets', 'plan', 'reports', 'documents'];

    /**
     * The tabs a payroll proposal offered (W-32): it has no centers, logframe,
     * targets, plan, deadlines or donor reports.
     */
    private const PAYROLL_TABS = ['status', 'funding', 'documents'];

    /**
     * The old tab a link named, kept in the query string as ?ptab=. Setting
     * it opens the matching section; an unknown value from a stale bookmark
     * falls back to the first one.
     */
    #[Url(as: 'ptab', except: 'status')]
    public string $tab = 'status';

    /**
     * The activity log under the tabs is closed until asked for, so no tab
     * opens onto a long list.
     */
    public bool $showActivity = false;

    /**
     * Deep link from the "Record agreement" notification action: opens the
     * agreement form once for a proposal that may take one, then clears itself.
     */
    #[Url(as: 'record_agreement', except: false)]
    public bool $recordAgreementLink = false;

    /**
     * Deep link from the "Missing a center" list: opens the Add centers
     * editor once for a proposal that may take it, then clears itself.
     */
    #[Url(as: 'add-centers', except: false)]
    public bool $addCentersLink = false;

    public function mount(Proposal $proposal): void
    {
        $this->proposalId = $proposal->id;

        $legacyTab = request()->query('tab');

        if ($this->tab === 'status' && is_string($legacyTab) && $legacyTab !== '') {
            $this->tab = $legacyTab;
        }

        $this->updatedTab();

        if ($this->recordAgreementLink && $this->canRecordAgreement) {
            $this->openAgreementCreate();
        }

        $this->recordAgreementLink = false;

        if ($this->addCentersLink && $this->canFillCenters) {
            $this->openSections[] = 'centers';
            $this->openCenterFill();
        }

        $this->addCentersLink = false;

        $this->openExtensionFromLink();

        $this->openChangeRequestFromLink();
        $this->openGrantDatesFromLink();
    }

    /**
     * Whether the Record Agreement button applies: the viewer may record
     * agreements, a donor approved this proposal and it has none yet. Asks
     * the database for existence only, never an amount.
     */
    #[Computed]
    public function canRecordAgreement(): bool
    {
        return auth()->user()?->can('funding-agreements.create') === true
            && $this->proposal->status->isApprovedByDonor()
            && ! DonorProposal::query()->where('proposal_id', $this->proposalId)->exists();
    }

    /**
     * Naming a tab opens its folded section. Runs on browser updates only,
     * not in mount() (FoldsProposalSections reads the link there).
     */
    public function updatingTab(mixed $value = null): void
    {
        if (is_string($value)) {
            $key = array_search(self::LEGACY_TABS[$value] ?? $value, self::SECTION_TABS, true);

            if ($key !== false) {
                $this->openSection($key);
            }
        }
    }

    public function updatedTab(): void
    {
        $this->tab = self::LEGACY_TABS[$this->tab] ?? $this->tab;

        if (in_array($this->tab, ['logframe', 'targets'], true)) {
            // The framework lives in the proposal card now, and indicators & targets
            // are read in it (PR feedback 2026-11-23): an old link scrolls to it.
            $this->tab = 'status';
            $this->dispatch('pp-flash', target: 'lf');
        }

        $offered = $this->proposal->isPayroll() ? self::PAYROLL_TABS : self::TABS;

        if (! in_array($this->tab, $offered, true) || ($this->tab === 'funding' && ! $this->canViewAgreements())) {
            $this->tab = 'status';
        }
    }

    #[Computed]
    public function proposal(): Proposal
    {
        return Proposal::query()
            ->select(['id', 'name', 'internal_project_number', 'planned_date_begin', 'planned_date_end', 'actual_date_begin', 'actual_date_end', 'extended_date_end', 'extension_reason', 'status', 'kind', 'on_hold_since', 'status_remind_on', 'notes', 'concept_note', 'updated_at', 'created_at', 'donor_id', 'main_partner_id', 'final_report_accepted_on', 'final_report_accepted_by', 'requested_budget', 'requested_currency'])
            // The donor's name heads the concept-note card (W-24); a name is not money.
            ->with([
                'donor:id,name',
                'mainPartner:id,slug,name',
                'partners' => fn ($query) => $query->select(['donors.id', 'donors.slug', 'donors.name'])->orderBy('donors.name'),
            ])
            ->findOrFail($this->proposalId);
    }

    /** @return Collection<int, ProposalStatusNote> */
    #[Computed]
    public function statusNotes(): Collection
    {
        return ProposalStatusNote::query()
            ->select(['id', 'proposal_id', 'status', 'context', 'date', 'kind'])
            ->with('media')
            ->where('proposal_id', $this->proposalId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The Plan tab's read-only Gantt of this proposal's tasks and activities.
     *
     * @return array{rows: list<array<string, mixed>>, links: list<array<string, mixed>>, from: string, to: string, today: string}
     */
    #[Computed]
    public function planGanttPayload(): array
    {
        return $this->proposalPlanGanttPayload($this->proposal);
    }

    /**
     * The documents the viewer steps through: the proposal's own files, then
     * its centers' files.
     *
     * @return Collection<int, Media>
     */
    protected function previewableFiles(): Collection
    {
        return $this->documents;
    }

    /**
     * Opens nothing for an id that is not one of the listed documents.
     */
    protected function previewableFileId(int $fileId): ?int
    {
        return $this->documents->firstWhere('id', $fileId)?->id;
    }

    protected function agreementProposalScope(): ?int
    {
        return $this->proposalId;
    }

    protected function proposalFormScope(): ?int
    {
        return $this->proposalId;
    }

    protected function proposalSaved(Proposal $proposal, bool $wasCreated): void
    {
        $this->forgetReadings();
    }

    protected function transferProposalScope(): ?int
    {
        return $this->proposalId;
    }

    protected function agreementSaved(DonorProposal $agreement, bool $isCreate): void
    {
        $this->forgetReadings();
    }

    protected function transferSaved(TransfersTracking $transfer, bool $isCreate): void
    {
        $this->forgetReadings();
    }

    protected function agreementDeleted(int $agreementId): void
    {
        $this->forgetReadings();
    }

    protected function transferDeleted(int $transferId): void
    {
        $this->forgetReadings();
    }

    /**
     * Drop every memoised reading so the next render recomputes from the
     * database. Everything on this page derives from these, so a write
     * anywhere clears them all rather than guessing which ones it touched.
     */
    private function forgetReadings(): void
    {
        unset(
            $this->proposal, $this->canRecordAgreement, $this->statusNotes, $this->agreements, $this->agreementRows, $this->fundingTranches, $this->donorReports, $this->agreementMoney, $this->moneyByCurrency,
            $this->places, $this->locationRows, $this->centerCards, $this->tasks, $this->targets, $this->reports,
            $this->planTaskRows, $this->planGroups, $this->planGanttPayload, $this->planWindow,
            $this->centerFiles, $this->conceptNoteFiles, $this->documents, $this->deadlines,
            $this->proposalFiles, $this->reviewStages, $this->needAssessments, $this->approvalSubject, $this->approvalPreview, $this->approvalLocations,
            $this->canRecordFinalReportAcceptance, $this->finalReportAcceptance, $this->canDecideChange, $this->latestAmendment, $this->canPlanTasks,
            $this->canFillCenters, $this->centerFillRows, $this->centerFillCentersByCity,
            $this->sections, $this->headActions, $this->attentionItems, $this->hiddenAttentionKeys, $this->cardDates, $this->donorChoices,
            $this->pendingChangeRequestId, $this->changeRequestHistory, $this->changeRequestHistoryLines, $this->decidingChangeRequest, $this->decidingChangeLines, $this->changeReviewSlot,
        );

        $this->attentionFrameworkMemo = null;
    }
};
?>

@php
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
    $inkText = 'text-secondary-dark dark:text-ink';
    $hairline = 'border-secondary-soft dark:border-line';
    $amount = fn (float $value): string => number_format($value, 2);
@endphp

<section class="dossier @container/detail pp-page flex w-full flex-col text-secondary-dark dark:text-ink" x-on:pp-flash.window="const target = $event.detail.target; requestAnimationFrame(() => { const el = document.getElementById(target); if (el) { if (el.tagName === 'DETAILS') { el.open = true } el.scrollIntoView({ behavior: 'smooth', block: 'start' }); el.classList.remove('pp-flash'); void el.offsetWidth; el.classList.add('pp-flash') } })">
    @include('pages.proposals._show-head')

    @if ($this->pendingChangeRequestId !== null)
        {{-- Y-09: a change request is waiting; nothing changes until the PR Manager decides. --}}
        <div class="mt-7 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-status-warn bg-status-warn-soft px-4 py-3 text-sm" role="status" data-test="change-pending-notice">
            <p class="flex min-w-0 flex-1 items-start gap-2 font-semibold text-status-warn">
                <flux:icon.clock variant="micro" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>{{ __('proposals.change.pending_notice') }}</span>
            </p>
            <x-ui.button size="sm" icon="document-magnifying-glass" class="min-h-10 touch-manipulation" wire:click="openChangeRequestModal" data-test="change-pending-open">{{ __('proposals.change.open_button') }}</x-ui.button>
        </div>
    @endif

    <div class="mt-6">
        @include('partials.place-assignment-ask')
    </div>

    @include('pages.proposals._show-attention')

    @include('pages.proposals._show-card')

    @include('pages.proposals._show-more')

    @include('pages.proposals._show-modals')
</section>
