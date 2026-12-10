<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Proposals;

use App\Actions\Locations\SaveLocationDetails;
use App\Actions\Locations\StopLocation;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The small forms of the Centers section on proposals/show (spec 2026-12-09
 * §6.3). A center has no page of its own, so these are action dialogs:
 *
 * - **Edit** changes the joined date (of the row, or of each HR center), the
 *   working days, the sectors and the split of the beneficiaries by men,
 *   women, boys and girls (`SaveLocationDetails`).
 * - **Stop** stops one HR center, or a row with none, from a date with a
 *   reason; **Run again** clears that date (`StopLocation`).
 * - **Unblock** lifts the block a declined responsible put on a center, for
 *   the top level only (`Assignment::unblock`).
 *
 * Every row is read through this proposal (`centerRow()`), so an id of
 * another proposal's center is a 404. The actions authorize on the row.
 * Used by a page that provides proposalId and forgetReadings().
 */
trait ManagesProposalCenters
{
    public bool $showCenterEdit = false;

    #[Locked]
    public ?int $editingCenterId = null;

    public string $joinedOn = '';

    /** @var array<int|string, string> HR center id => joined date */
    public array $centerJoinedOn = [];

    /** @var list<string> ISO weekdays, as strings from the checkboxes */
    public array $workingDays = [];

    /** @var list<string> */
    public array $sectorIds = [];

    /**
     * The split of the center's beneficiaries, keyed by SaveLocationDetails'
     * form keys (`targetMen` …); an empty string is no figure.
     *
     * @var array<string, string>
     */
    public array $centerSplit = [];

    public bool $showCenterStop = false;

    #[Locked]
    public ?int $stoppingRowId = null;

    #[Locked]
    public ?int $stoppingHrCenterId = null;

    /** 'stop' asks for a date and a reason; 'restart' clears them. */
    #[Locked]
    public string $stopMode = 'stop';

    public string $stopOn = '';

    public string $stopReason = '';

    public bool $showCenterUnblock = false;

    #[Locked]
    public ?int $unblockingCenterId = null;

    public string $unblockNote = '';

    public function openCenterEdit(int $rowId): void
    {
        $row = $this->centerRow($rowId);
        Gate::authorize('update', $row);

        $this->resetValidation();
        $this->editingCenterId = $row->id;
        $this->joinedOn = $row->joined_on?->toDateString() ?? '';
        $this->centerJoinedOn = $row->centers->mapWithKeys(fn (ProposalLocationCenter $center): array => [$center->center_id => $center->joined_on?->toDateString() ?? ''])->all();
        $this->workingDays = array_map('strval', $row->working_days ?? []);
        $this->sectorIds = array_values($row->sectors()->ordered()->pluck('sectors.id')->map(fn (mixed $id): string => (string) $id)->all());
        $this->centerSplit = array_map(fn (string $column): string => (string) ($row->getAttribute($column) ?? ''), SaveLocationDetails::SplitColumns);
        $this->showCenterEdit = true;
    }

    public function closeCenterEdit(): void
    {
        $this->showCenterEdit = false;
        $this->editingCenterId = null;
        $this->joinedOn = '';
        $this->centerJoinedOn = [];
        $this->workingDays = [];
        $this->sectorIds = [];
        $this->centerSplit = [];
        $this->resetValidation();
    }

    public function saveCenterEdit(): void
    {
        abort_if($this->editingCenterId === null, 404);

        $row = $this->centerRow($this->editingCenterId);
        $this->resetValidation();

        try {
            $this->saveCenterDetails($row);
        } catch (ValidationException $exception) {
            // The split is read under its own property, so its errors land under its fields.
            $errors = [];

            foreach ($exception->errors() as $key => $messages) {
                $errors[array_key_exists($key, SaveLocationDetails::SplitColumns) ? 'centerSplit.'.$key : $key] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        $this->closeCenterEdit();
        $this->forgetReadings();

        Flux::toast(variant: 'success', text: __('centers.edit.saved'));
    }

    /**
     * Send the Edit dialog to SaveLocationDetails.
     */
    private function saveCenterDetails(ProposalLocation $row): void
    {
        app(SaveLocationDetails::class)->handle($row, [
            ...($row->centers->isEmpty() ? ['joinedOn' => $this->joinedOn === '' ? null : $this->joinedOn] : []),
            'centerJoinedOn' => array_map(fn (string $date): ?string => $date === '' ? null : $date, $this->centerJoinedOn),
            'workingDays' => array_values($this->workingDays),
            'sectorIds' => array_values($this->sectorIds),
            ...array_map(
                fn (string $key): ?string => ($this->centerSplit[$key] ?? '') === '' ? null : (string) $this->centerSplit[$key],
                array_combine(array_keys(SaveLocationDetails::SplitColumns), array_keys(SaveLocationDetails::SplitColumns)),
            ),
        ], $this->centerActor());
    }

    /**
     * Stop one HR center of a row, or the row itself when it has none.
     */
    public function openCenterStop(int $rowId, ?int $centerId = null): void
    {
        $this->openStopDialog($rowId, $centerId, 'stop');
        $this->stopOn = CarbonImmutable::today()->toDateString();
    }

    /**
     * Run a stopped HR center, or row, again.
     */
    public function openCenterRestart(int $rowId, ?int $centerId = null): void
    {
        $this->openStopDialog($rowId, $centerId, 'restart');
    }

    public function closeCenterStop(): void
    {
        $this->showCenterStop = false;
        $this->stoppingRowId = null;
        $this->stoppingHrCenterId = null;
        $this->stopMode = 'stop';
        $this->stopOn = '';
        $this->stopReason = '';
        $this->resetValidation();
    }

    public function saveCenterStop(): void
    {
        abort_if($this->stoppingRowId === null, 404);

        $row = $this->centerRow($this->stoppingRowId);
        $restart = $this->stopMode === 'restart';

        if (! $restart) {
            $this->validate([
                'stopOn' => ['required', 'date_format:Y-m-d'],
                'stopReason' => ['required', 'string', 'max:500'],
            ], [
                'stopReason.required' => __('centers.stop.reason_required'),
            ]);
        }

        app(StopLocation::class)->handle(
            $row,
            $this->stoppingHrCenterId,
            $restart ? null : CarbonImmutable::parse($this->stopOn)->startOfDay(),
            $restart ? null : $this->stopReason,
        );

        $this->closeCenterStop();
        $this->forgetReadings();

        Flux::toast(variant: 'success', text: $restart ? __('centers.stop.restarted') : __('centers.stop.saved'));
    }

    public function openCenterUnblock(int $rowId): void
    {
        $assignment = $this->centerRow($rowId)->currentOwnerAssignment();
        abort_if($assignment === null, 404);
        Gate::authorize('unblock', $assignment);

        $this->resetValidation();
        $this->unblockingCenterId = $rowId;
        $this->unblockNote = '';
        $this->showCenterUnblock = true;
    }

    public function closeCenterUnblock(): void
    {
        $this->showCenterUnblock = false;
        $this->unblockingCenterId = null;
        $this->unblockNote = '';
        $this->resetValidation();
    }

    /**
     * Lift the block (note optional). Authorized again here: the dialog may
     * have been open for a while.
     */
    public function unblockCenter(): void
    {
        abort_if($this->unblockingCenterId === null, 404);

        $assignment = $this->centerRow($this->unblockingCenterId)->currentOwnerAssignment();
        abort_if($assignment === null, 404);
        Gate::authorize('unblock', $assignment);

        $validated = $this->validate(['unblockNote' => ['nullable', 'string', 'max:1000']]);
        $assignment->unblock($this->centerActor(), $validated['unblockNote']);

        $this->closeCenterUnblock();
        $this->forgetReadings();

        Flux::toast(variant: 'success', text: __('centers.unblock.done'));
    }

    /**
     * The name a dialog shows for the center it works on: the card's name,
     * and the HR center's when one line is stopped.
     */
    public function centerDialogName(?int $rowId, ?int $hrCenterId = null): string
    {
        // The dialogs' titles are drawn while they are closed too: read nothing then.
        if ($rowId === null) {
            return '';
        }

        $card = collect($this->centerCards)->firstWhere('id', $rowId);

        if ($card === null) {
            return '';
        }

        $line = $hrCenterId === null ? null : collect($card['lines'])->firstWhere('centerId', $hrCenterId);

        return $line === null ? $card['name'] : $line['name'];
    }

    private function openStopDialog(int $rowId, ?int $centerId, string $mode): void
    {
        $row = $this->centerRow($rowId);
        Gate::authorize('stop', $row);
        abort_if($centerId !== null && ! in_array($centerId, $row->centerIds(), true), 404);
        abort_unless($row->proposal->status->isApprovedByDonor(), 403);

        $this->resetValidation();
        $this->stoppingRowId = $row->id;
        $this->stoppingHrCenterId = $centerId;
        $this->stopMode = $mode;
        $this->stopOn = '';
        $this->stopReason = '';
        $this->showCenterStop = true;
    }

    /**
     * A center of this proposal; any other id is a 404.
     */
    private function centerRow(int $rowId): ProposalLocation
    {
        return ProposalLocation::query()
            ->where('proposal_id', $this->proposalId)
            ->with(['proposal', 'centers', 'ownerAssignment'])
            ->findOrFail($rowId);
    }

    private function centerActor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
