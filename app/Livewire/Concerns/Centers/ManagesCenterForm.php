<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Centers;

use App\Actions\Locations\DeleteCenter;
use App\Actions\Locations\SaveCenter;
use App\Actions\Locations\StopLocation;
use App\Models\HrCenter;
use App\Models\HrCity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Add, change, delete, stop and run again a center from the Centers
 * register. The
 * writes go through the proposal form's own path (`SaveCenter`,
 * `DeleteCenter`), so on a proposal the donor approved a change becomes a
 * change request and a center is stopped (`StopLocation`), never deleted.
 * Run again clears a stop date the way the proposal page's Centers section
 * does (`StopLocation` with no date), one HR center at a time.
 *
 * Every row is read through `visibleCenters()`, so an id the viewer may not
 * see is a 404 (BOLA). The joined date, sectors and working week stay on the
 * center's card on its proposal, which the edit dialog links to.
 *
 * Errors from the actions come back on the form's fields
 * (`centerForm.<key>`); what concerns the whole set lands on `centerForm.center`.
 *
 * Used by pages/centers/⚡index, next to ReadsCenters.
 *
 * @property-read bool $canAddCenters  #[Computed] canAddCenters(), from ReadsCenters
 * @property-read Collection<int, Proposal> $creatableProposals  #[Computed] creatableProposals(), from ReadsCenters
 * @property-read Proposal|null $centerFormProposal  #[Computed] centerFormProposal()
 */
trait ManagesCenterForm
{
    /** The form's keys, as SaveCenter reads them. */
    private const array CenterFormKeys = [
        'proposal_id', 'city_id', 'program_id', 'city_wide', 'center_ids', 'responsible_employee_id', 'is_new',
        'target_beneficiaries', 'target_men', 'target_women', 'target_boys', 'target_girls', 'reason',
    ];

    public bool $showCenterModal = false;

    #[Locked]
    public ?int $editingCenterId = null;

    /**
     * @var array{proposal_id: string, city_id: string, program_id: string, city_wide: bool, center_ids: list<string>, responsible_employee_id: string, is_new: bool, target_beneficiaries: string, target_men: string, target_women: string, target_boys: string, target_girls: string, reason: string}
     */
    public array $centerForm = [
        'proposal_id' => '',
        'city_id' => '',
        'program_id' => '',
        'city_wide' => false,
        'center_ids' => [],
        'responsible_employee_id' => '',
        'is_new' => false,
        'target_beneficiaries' => '',
        'target_men' => '',
        'target_women' => '',
        'target_boys' => '',
        'target_girls' => '',
        'reason' => '',
    ];

    public bool $showCenterDelete = false;

    #[Locked]
    public ?int $deletingCenterId = null;

    public bool $showCenterStop = false;

    #[Locked]
    public ?int $stoppingCenterId = null;

    /** 'stop' asks for a date and a reason; 'restart' clears them. */
    #[Locked]
    public string $stopMode = 'stop';

    /** The HR center being stopped or run again, for a center that runs from HR centers. */
    public string $stopHrCenterId = '';

    public string $stopOn = '';

    public string $stopReason = '';

    public function openCreateCenter(): void
    {
        abort_unless($this->canAddCenters, 403);

        $this->resetCenterForm();
        $this->showCenterModal = true;
    }

    public function openEditCenter(int $rowId): void
    {
        $row = $this->visibleCenter($rowId);
        abort_unless(SaveCenter::canChange($this->centersViewer(), $row), 403);

        $this->resetCenterForm();
        $this->editingCenterId = $row->id;
        $this->centerForm = [
            'proposal_id' => (string) $row->proposal_id,
            'city_id' => (string) $row->city_id,
            'program_id' => $row->program_id === null ? '' : (string) $row->program_id,
            'city_wide' => (bool) $row->city_wide,
            'center_ids' => array_map('strval', $row->centerIds()),
            'responsible_employee_id' => $row->responsible_employee_id === null ? '' : (string) $row->responsible_employee_id,
            'is_new' => (bool) $row->is_new,
            'target_beneficiaries' => self::numberText($row->target_beneficiaries),
            'target_men' => self::numberText($row->target_men),
            'target_women' => self::numberText($row->target_women),
            'target_boys' => self::numberText($row->target_boys),
            'target_girls' => self::numberText($row->target_girls),
            'reason' => '',
        ];
        $this->showCenterModal = true;
    }

    public function closeCenterModal(): void
    {
        $this->showCenterModal = false;
        $this->resetCenterForm();
    }

    public function saveCenter(): void
    {
        $user = $this->centersViewer();
        $row = $this->editingCenterId === null ? null : $this->visibleCenter($this->editingCenterId);

        if ($row !== null) {
            // The proposal of a center never changes here.
            $this->centerForm['proposal_id'] = (string) $row->proposal_id;
        }

        $this->resetValidation();
        $this->validateCenterForm();

        try {
            $outcome = app(SaveCenter::class)->handle($row, $this->centerPayload($row), $user);
        } catch (ValidationException $exception) {
            throw self::onTheForm($exception, 'centerForm.', 'center');
        }

        $this->showCenterModal = false;
        $this->resetCenterForm();
        $this->forgetCenterReadings();

        Flux::toast(variant: 'success', text: $outcome->wasRequested() ? __('centers.page.toast.requested') : __('centers.page.toast.saved'));
    }

    public function confirmDeleteCenter(int $rowId): void
    {
        $row = $this->visibleCenter($rowId);
        abort_unless(DeleteCenter::canDelete($this->centersViewer(), $row), 403);

        $this->deletingCenterId = $row->id;
        $this->showCenterDelete = true;
    }

    public function cancelDeleteCenter(): void
    {
        $this->showCenterDelete = false;
        $this->deletingCenterId = null;
    }

    /**
     * Delete the center. A refusal (work already on it, the last place of
     * its proposal) closes the dialog and says why.
     */
    public function deleteCenter(): void
    {
        if ($this->deletingCenterId === null) {
            return;
        }

        $row = $this->visibleCenter($this->deletingCenterId);
        abort_unless(DeleteCenter::canDelete($this->centersViewer(), $row), 403);

        $this->cancelDeleteCenter();

        try {
            app(DeleteCenter::class)->handle($row, $this->centersViewer());
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->forgetCenterReadings();

        Flux::toast(variant: 'success', text: __('centers.page.toast.deleted'));
    }

    /**
     * Stop a center of a proposal the donor approved, from a date with a
     * reason: one HR center at a time for a center that runs from them.
     */
    public function openStopCenter(int $rowId): void
    {
        $row = $this->visibleCenter($rowId);
        Gate::authorize('stop', $row);
        abort_unless($row->proposal?->status->isApprovedByDonor() === true, 403);

        $this->resetValidation();
        $this->stoppingCenterId = $row->id;
        $this->stopMode = 'stop';
        $this->stopHrCenterId = (string) ($this->stoppableHrCenters($row)[0]['id'] ?? '');
        $this->stopOn = CarbonImmutable::today()->toDateString();
        $this->stopReason = '';
        $this->showCenterStop = true;
    }

    /**
     * Run a stopped center again: its stop date and reason are cleared, for
     * one HR center at a time when it runs from them. Same rules as Stop.
     * The dialog shows no date, so every error lands on the center choice.
     */
    public function openRestartCenter(int $rowId): void
    {
        $row = $this->visibleCenter($rowId);
        Gate::authorize('stop', $row);
        abort_unless($row->proposal?->status->isApprovedByDonor() === true, 403);

        $this->resetValidation();
        $this->stoppingCenterId = $row->id;
        $this->stopMode = 'restart';
        $this->stopHrCenterId = (string) ($this->restartableHrCenters($row)[0]['id'] ?? '');
        $this->stopOn = '';
        $this->stopReason = '';
        $this->showCenterStop = true;
    }

    public function closeStopCenter(): void
    {
        $this->showCenterStop = false;
        $this->stoppingCenterId = null;
        $this->stopMode = 'stop';
        $this->stopHrCenterId = '';
        $this->stopOn = '';
        $this->stopReason = '';
        $this->resetValidation();
    }

    public function saveStopCenter(): void
    {
        abort_if($this->stoppingCenterId === null, 404);

        $row = $this->visibleCenter($this->stoppingCenterId);
        $runsFromCenters = $row->centers->isNotEmpty();
        $restart = $this->stopMode === 'restart';

        $this->validate($restart ? [
            'stopHrCenterId' => $runsFromCenters ? ['required', 'integer'] : ['nullable'],
        ] : [
            'stopHrCenterId' => $runsFromCenters ? ['required', 'integer'] : ['nullable'],
            'stopOn' => ['required', 'date_format:Y-m-d'],
            'stopReason' => ['required', 'string', 'max:500'],
        ], [
            'stopHrCenterId.required' => __($restart ? 'centers.page.stop.which_restart_required' : 'centers.page.stop.which_required'),
            'stopReason.required' => __('centers.stop.reason_required'),
        ]);

        try {
            app(StopLocation::class)->handle(
                $row,
                $runsFromCenters ? (int) $this->stopHrCenterId : null,
                $restart ? null : CarbonImmutable::parse($this->stopOn)->startOfDay(),
                $restart ? null : $this->stopReason,
            );
        } catch (ValidationException $exception) {
            throw $restart
                ? self::onTheForm($exception, '', 'stopHrCenterId', ['stopCenterId' => 'stopHrCenterId', 'stopOn' => 'stopHrCenterId'])
                : self::onTheForm($exception, '', 'stopReason', ['stopCenterId' => 'stopHrCenterId']);
        }

        $this->closeStopCenter();
        $this->forgetCenterReadings();

        Flux::toast(variant: 'success', text: __($restart ? 'centers.stop.restarted' : 'centers.stop.saved'));
    }

    /**
     * The proposal the dialog is filling a center for, to know whether the
     * change goes straight in or becomes a change request: the edited
     * center's own, or one of `creatableProposals` when adding.
     */
    #[Computed]
    public function centerFormProposal(): ?Proposal
    {
        if ($this->editingCenterId !== null) {
            return $this->visibleCenter($this->editingCenterId)->proposal;
        }

        $proposalId = $this->centerForm['proposal_id'];

        // Only a proposal the dialog offers: an id sent from the browser is never read on its own.
        return ctype_digit($proposalId) ? $this->creatableProposals->firstWhere('id', (int) $proposalId) : null;
    }

    /**
     * Active HR cities for the city select.
     *
     * @return Collection<int, HrCity>
     */
    #[Computed]
    public function centerCityOptions(): Collection
    {
        return HrCity::query()->where('is_active', true)->select(['id', 'name_en', 'name_ar'])->orderBy(HrCity::nameColumn())->orderBy('id')->get();
    }

    /**
     * Programs for the program select.
     *
     * @return Collection<int, Program>
     */
    #[Computed]
    public function centerProgramOptions(): Collection
    {
        return Program::options();
    }

    /**
     * The HR centers of the chosen city: the active ones, plus a closed one
     * the center already holds, so the form reads true (D-66).
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function centerHrOptions(): array
    {
        $cityId = $this->centerForm['city_id'];

        if (! ctype_digit($cityId)) {
            return [];
        }

        $options = [];

        foreach (HrCenter::options() as $center) {
            if ((int) $center->city_id === (int) $cityId) {
                $options[] = ['id' => (int) $center->id, 'name' => $center->name];
            }
        }

        foreach ($this->centerForm['center_ids'] as $centerId) {
            $held = HrCenter::remembered((int) $centerId);

            if ($held !== null && (int) $held->city_id === (int) $cityId && ! in_array((int) $centerId, array_column($options, 'id'), true)) {
                $options[] = ['id' => (int) $centerId, 'name' => $held->name.' · '.__('centers.badge.inactive')];
            }
        }

        return $options;
    }

    /**
     * The center the stop dialog works on, and its HR centers still running.
     *
     * @return array{row: ProposalLocation, centers: list<array{id: int, name: string}>}|null
     */
    #[Computed]
    public function stoppingCenter(): ?array
    {
        if ($this->stoppingCenterId === null) {
            return null;
        }

        $row = $this->visibleCenter($this->stoppingCenterId);

        return ['row' => $row, 'centers' => $this->stopMode === 'restart' ? $this->restartableHrCenters($row) : $this->stoppableHrCenters($row)];
    }

    /**
     * Keep the form coherent: a new city drops the HR centers of the old
     * one, field work holds none, a new place waits for its program, and a
     * chosen program proposes its manager as the responsible.
     */
    public function updatedCenterForm(mixed $value, string $key): void
    {
        if ($key === 'city_id') {
            $allowed = array_map('strval', array_column($this->centerHrOptions(), 'id'));
            $this->centerForm['center_ids'] = array_values(array_intersect($this->centerForm['center_ids'], $allowed));
        }

        if ($key === 'city_wide' && $this->centerForm['city_wide']) {
            $this->centerForm['center_ids'] = [];
        }

        if ($key === 'is_new' && $this->centerForm['is_new']) {
            $this->centerForm['program_id'] = '';
        }

        if ($key === 'program_id' && ctype_digit($this->centerForm['program_id']) && $this->centerForm['responsible_employee_id'] === '') {
            $managerId = Program::query()->whereKey((int) $this->centerForm['program_id'])->value('manager_id');

            if (is_numeric($managerId)) {
                $this->centerForm['responsible_employee_id'] = (string) $managerId;
            }
        }

        if ($key === 'proposal_id') {
            unset($this->centerFormProposal);
        }
    }

    /**
     * The form as SaveCenter reads it. On a proposal the donor approved a
     * new center carries no numbers yet and the split stays as stored: a
     * change request carries neither.
     *
     * @return array{proposal_id: int, city_id: int, program_id: int|null, city_wide: bool, center_ids: list<int>, responsible_employee_id: int|null, is_new: bool, target_beneficiaries: int|null, target_men: int|null, target_women: int|null, target_boys: int|null, target_girls: int|null, reason: string|null}
     */
    private function centerPayload(?ProposalLocation $row): array
    {
        $form = $this->centerForm;
        $number = fn (string $value): ?int => trim($value) === '' ? null : (int) $value;
        $id = fn (string $value): ?int => ctype_digit($value) ? (int) $value : null;

        if ($this->centerFormProposal?->status->isApprovedByDonor() === true) {
            $form['target_beneficiaries'] = $row === null ? '' : $form['target_beneficiaries'];

            foreach (['target_men', 'target_women', 'target_boys', 'target_girls'] as $column) {
                $form[$column] = self::numberText($row?->getAttribute($column) === null ? null : (int) $row->getAttribute($column));
            }
        }

        return [
            'proposal_id' => (int) $form['proposal_id'],
            'city_id' => (int) $form['city_id'],
            'program_id' => $form['is_new'] ? null : $id($form['program_id']),
            'city_wide' => (bool) $form['city_wide'],
            'center_ids' => $form['city_wide'] ? [] : array_map('intval', $form['center_ids']),
            'responsible_employee_id' => $id($form['responsible_employee_id']),
            'is_new' => (bool) $form['is_new'],
            'target_beneficiaries' => $number($form['target_beneficiaries']),
            'target_men' => $number($form['target_men']),
            'target_women' => $number($form['target_women']),
            'target_boys' => $number($form['target_boys']),
            'target_girls' => $number($form['target_girls']),
            'reason' => trim($form['reason']) === '' ? null : trim($form['reason']),
        ];
    }

    /**
     * What the page checks itself before the action: a proposal and a city
     * are chosen, the numbers are whole, and a change to a proposal the
     * donor approved says why.
     */
    private function validateCenterForm(): void
    {
        $approved = $this->centerFormProposal?->status->isApprovedByDonor() === true;
        $number = ['nullable', 'integer', 'min:0'];

        $this->validate([
            'centerForm.proposal_id' => $this->editingCenterId === null
                ? ['required', 'integer', Rule::in($this->creatableProposals->modelKeys())]
                : ['required', 'integer'],
            'centerForm.city_id' => ['required', 'integer'],
            'centerForm.target_beneficiaries' => ['nullable', 'integer', 'min:1'],
            'centerForm.target_men' => $number,
            'centerForm.target_women' => $number,
            'centerForm.target_boys' => $number,
            'centerForm.target_girls' => $number,
            'centerForm.reason' => $approved ? ['required', 'string', 'max:2000'] : ['nullable', 'string', 'max:2000'],
        ], [
            'centerForm.proposal_id.required' => __('centers.page.form.proposal_required'),
            'centerForm.proposal_id.in' => __('centers.page.form.proposal_required'),
            'centerForm.city_id.required' => __('proposals.location_choose_the_city'),
            'centerForm.target_beneficiaries.*' => __('proposals.enter_at_least_one_beneficiary'),
            'centerForm.reason.required' => __('centers.page.form.reason_required'),
        ]);
    }

    /**
     * An action's errors on this page's fields: each key gets the prefix
     * (`center_ids.0` reads as `centerForm.center_ids`), and a key the
     * page has no field for lands on `$fallback`.
     *
     * @param  array<string, string>  $renamed
     */
    private static function onTheForm(ValidationException $exception, string $prefix, string $fallback, array $renamed = []): ValidationException
    {
        $known = $prefix === 'centerForm.' ? [...self::CenterFormKeys, 'center'] : ['stopHrCenterId', 'stopOn', 'stopReason'];
        $messages = [];

        foreach ($exception->errors() as $key => $list) {
            $field = $renamed[$key] ?? explode('.', (string) $key)[0];
            $target = in_array($field, $known, true) ? $prefix.$field : ($prefix === '' ? $fallback : $prefix.$fallback);
            $messages[$target] = array_values(array_unique([...($messages[$target] ?? []), ...$list]));
        }

        return ValidationException::withMessages($messages);
    }

    /**
     * The HR centers of a row that have not stopped, by name.
     *
     * @return list<array{id: int, name: string}>
     */
    private function stoppableHrCenters(ProposalLocation $row): array
    {
        $today = CarbonImmutable::today();

        return array_values($row->centers
            ->reject(fn (ProposalLocationCenter $center): bool => $center->hasStopped($today))
            ->map(fn (ProposalLocationCenter $center): array => [
                'id' => (int) $center->center_id,
                'name' => HrCenter::remembered((int) $center->center_id)->name ?? '#'.$center->center_id,
            ])
            ->all());
    }

    /**
     * The HR centers of a row that carry a stop date (passed or still
     * ahead), by name: the ones Run again can clear.
     *
     * @return list<array{id: int, name: string}>
     */
    private function restartableHrCenters(ProposalLocation $row): array
    {
        return array_values($row->centers
            ->filter(fn (ProposalLocationCenter $center): bool => $center->stopped_on !== null)
            ->map(fn (ProposalLocationCenter $center): array => [
                'id' => (int) $center->center_id,
                'name' => HrCenter::remembered((int) $center->center_id)->name ?? '#'.$center->center_id,
            ])
            ->all());
    }

    /**
     * A center the viewer may see; any other id is a 404.
     */
    private function visibleCenter(int $rowId): ProposalLocation
    {
        return $this->visibleCenters()
            ->with(['proposal', 'program', 'city', 'centers', 'ownerAssignment'])
            ->findOrFail($rowId);
    }

    private function resetCenterForm(): void
    {
        $this->resetValidation();
        $this->editingCenterId = null;
        $this->centerForm = [
            'proposal_id' => '',
            'city_id' => '',
            'program_id' => '',
            'city_wide' => false,
            'center_ids' => [],
            'responsible_employee_id' => '',
            'is_new' => false,
            'target_beneficiaries' => '',
            'target_men' => '',
            'target_women' => '',
            'target_boys' => '',
            'target_girls' => '',
            'reason' => '',
        ];
        unset($this->centerFormProposal);
    }

    /**
     * Drop every reading a write may have changed.
     */
    private function forgetCenterReadings(): void
    {
        unset($this->centerCards, $this->centerTotal, $this->centerFigures, $this->centerFilterOptions, $this->creatableProposals, $this->canAddCenters);
    }

    private static function numberText(?int $value): string
    {
        return $value === null ? '' : (string) $value;
    }

    abstract private function centersViewer(): User;

    /**
     * @return Builder<ProposalLocation>
     */
    abstract protected function visibleCenters(): Builder;
}
