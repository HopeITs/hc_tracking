<?php

declare(strict_types=1);

namespace App\Actions\Locations;

use App\Actions\Proposals\RequestProposalChange;
use App\Actions\Proposals\SaveProposal;
use App\Enums\ProposalKind;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Support\Locations\CenterSaveOutcome;
use App\Support\ProposalLocationRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Create or change one center of a proposal from the Centers page (spec
 * 2026-12-09 §3.3). A center is a `proposal_locations` row, so this never
 * writes a row itself: it lays the one row over the proposal's current set
 * and hands the whole set to the proposal form's own path.
 *
 * - **Before the donor's approval** the set goes to `SaveProposal::handle()`
 *   as `locations`, under the proposal's lock, so every rule of the form
 *   holds (one row per city and program, HR centers of the row's city, no
 *   center on field work, a row with targets or work is never dropped), the
 *   responsible is asked to accept, and the change is recorded once on the
 *   proposal. The beneficiaries and their split are then written on the
 *   saved row, as the form writes them (no activity before approval).
 * - **Once the donor approved** the same set goes to
 *   `RequestProposalChange` with the reason, and nothing changes until the
 *   PR Manager approves it. A request carries the place and an existing
 *   center's total beneficiaries only, so a new center's numbers are
 *   refused there. The split by men, women, boys and girls of an existing
 *   center is no part of a request: it is written at once through
 *   `SaveLocationDetails`, for whoever may `update` the row, and refused
 *   for anyone else. A split-only change raises no request.
 *
 * Changing the city or program of a row gives it a new id, exactly as on the
 * form (rows are matched by city and program), so it is refused for a row
 * that carries anything (refuseMovingACarriedRow()). Errors come back on the
 * page's own keys: `city_id`, `program_id`, `center_ids`,
 * `responsible_employee_id`, `target_*`, `reason`, and `center` for what
 * concerns the set as a whole.
 */
final class SaveCenter
{
    private const SplitColumns = ['target_men', 'target_women', 'target_boys', 'target_girls'];

    /**
     * @param  array{proposal_id:int, city_id:int, program_id:int|null, city_wide:bool, center_ids:list<int>, responsible_employee_id:int|null, is_new:bool, target_beneficiaries:int|null, target_men:int|null, target_women:int|null, target_boys:int|null, target_girls:int|null, reason?:string|null}  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(?ProposalLocation $row, array $data, User $actor): CenterSaveOutcome
    {
        $proposal = Proposal::query()->findOrFail((int) ($data['proposal_id'] ?? 0));

        self::refuseForeignRow($row, $proposal);
        self::authorizeRowsOf($actor, $proposal);

        $this->validateNumbers($data);

        if ($proposal->status->isApprovedByDonor()) {
            return $this->request($proposal, $row, $data, $actor);
        }

        $saved = DB::transaction(function () use ($proposal, $row, $data, $actor): ProposalLocation {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status->isApprovedByDonor()) {
                throw ValidationException::withMessages(['center' => __('proposals.change_request_required')]);
            }

            self::authorizeRowsOf($actor, $locked);

            $current = $row === null ? null : self::rowOf($locked, (int) $row->getKey());

            if ($current !== null) {
                $this->refuseMovingACarriedRow($current, $data);
            }

            [$rows, $index] = $this->setWith($locked, $current?->id, $this->place($data));

            try {
                app(SaveProposal::class)->handle($locked, [...self::detailsOf($locked), 'locations' => $rows], $actor);
            } catch (ValidationException $exception) {
                throw self::onTheCenter($exception, $index);
            }

            $saved = ProposalLocation::query()
                ->where('proposal_id', $locked->id)
                ->where('city_id', (int) $data['city_id'])
                ->when(
                    $data['program_id'] ?? null,
                    fn ($query, mixed $programId) => $query->where('program_id', (int) $programId),
                    fn ($query) => $query->whereNull('program_id'),
                )
                ->firstOrFail();

            $this->writeNumbers($saved, $data);

            return $saved;
        });

        return new CenterSaveOutcome($saved->fresh() ?? $saved, null);
    }

    /**
     * Whether the actor may add a center to the proposal: whoever may change
     * its rows on the proposal form today (who sees it and may edit its
     * details), or, once the donor approved, whoever may ask for a change.
     * A payroll proposal has no place.
     */
    public static function canCreateOn(User $actor, Proposal $proposal): bool
    {
        return self::mayEditRowsOf($actor, $proposal);
    }

    /**
     * Whether the actor may change the center: the same people, on its
     * proposal.
     */
    public static function canChange(User $actor, ProposalLocation $row): bool
    {
        $proposal = $row->proposal_id === null ? null : Proposal::query()->find($row->proposal_id);

        return $proposal !== null && self::mayEditRowsOf($actor, $proposal);
    }

    /**
     * The proposal form's gates for its location rows: `view` and
     * `editDetails` before the donor's approval, `requestChange` after it.
     *
     * @internal shared with DeleteCenter
     */
    /**
     * Refuse anyone who may not change this proposal's rows, through the gate:
     * the same rule as mayEditRowsOf(), raised as an authorization failure.
     *
     * @throws AuthorizationException
     */
    public static function authorizeRowsOf(User $actor, Proposal $proposal): void
    {
        if ($proposal->kind === ProposalKind::Payroll) {
            throw new AuthorizationException;
        }

        if ($proposal->status->isApprovedByDonor()) {
            Gate::forUser($actor)->authorize('requestChange', $proposal);

            return;
        }

        Gate::forUser($actor)->authorize('view', $proposal);
        Gate::forUser($actor)->authorize('editDetails', $proposal);
    }

    public static function mayEditRowsOf(User $actor, Proposal $proposal): bool
    {
        if ($proposal->kind === ProposalKind::Payroll) {
            return false;
        }

        $gate = Gate::forUser($actor);

        if ($proposal->status->isApprovedByDonor()) {
            return $gate->allows('requestChange', $proposal);
        }

        return $gate->allows('view', $proposal) && $gate->allows('editDetails', $proposal);
    }

    /**
     * BOLA: a row is only ever changed through its own proposal.
     *
     * @internal shared with DeleteCenter
     *
     * @throws ModelNotFoundException
     */
    public static function refuseForeignRow(?ProposalLocation $row, Proposal $proposal): void
    {
        if ($row !== null && (int) $row->proposal_id !== (int) $proposal->getKey()) {
            throw (new ModelNotFoundException)->setModel(ProposalLocation::class, [$row->getKey()]);
        }
    }

    /**
     * The row read again through the locked proposal.
     *
     * @internal shared with DeleteCenter
     *
     * @throws ModelNotFoundException
     */
    public static function rowOf(Proposal $locked, int $rowId): ProposalLocation
    {
        return ProposalLocation::query()->where('proposal_id', $locked->id)->whereKey($rowId)->firstOrFail();
    }

    /**
     * The proposal's own form fields as stored, so SaveProposal writes them
     * back unchanged. The money, the concept note and the partners are left
     * out, which SaveProposal reads as "leave them alone".
     *
     * @internal shared with DeleteCenter
     *
     * @return array{name: string, donorId: int, plannedDateBegin: string|null, plannedDateEnd: string|null, notes: string|null}
     */
    public static function detailsOf(Proposal $proposal): array
    {
        return [
            'name' => (string) $proposal->name,
            'donorId' => (int) $proposal->donor_id,
            'plannedDateBegin' => $proposal->planned_date_begin?->toDateString(),
            'plannedDateEnd' => $proposal->planned_date_end?->toDateString(),
            'notes' => $proposal->notes,
        ];
    }

    /**
     * The proposal's rows in the shape the form sends them, keyed by row id,
     * in the form's order.
     *
     * @internal shared with DeleteCenter
     *
     * @return array<int, array{city_id: int, program_id: int|null, responsible_employee_id: int|null, center_ids: list<int>, city_wide: bool, is_new: bool}>
     */
    public static function rowsOf(Proposal $proposal): array
    {
        $rows = [];

        /** @var ProposalLocation $row */
        foreach ($proposal->locations()->with('centers')->orderBy('sort')->orderBy('id')->get() as $row) {
            $rows[$row->id] = [
                'city_id' => (int) $row->city_id,
                'program_id' => $row->program_id,
                'responsible_employee_id' => $row->responsible_employee_id,
                'center_ids' => $row->centerIds(),
                'city_wide' => (bool) $row->city_wide,
                'is_new' => (bool) $row->is_new,
            ];
        }

        return $rows;
    }

    /**
     * Move the form's errors onto the center's own fields: those of the
     * center's row (`locations.{index}.city_id` → `city_id`), a duplicate
     * place found on another row → `city_id`, anything else about the set
     * → `center`, the beneficiaries → `target_beneficiaries`.
     *
     * @internal shared with DeleteCenter
     */
    public static function onTheCenter(ValidationException $exception, ?int $index): ValidationException
    {
        $messages = [];
        $duplicate = __('proposals.location_city_duplicate');

        foreach ($exception->errors() as $key => $list) {
            if (preg_match('/^locations\.(\d+)\.(\w+)$/', $key, $matches) === 1) {
                $target = match (true) {
                    $index !== null && (int) $matches[1] === $index => $matches[2],
                    in_array($duplicate, $list, true) => 'city_id',
                    default => 'center',
                };
            } elseif ($key === 'locations' || str_starts_with($key, 'locations.')) {
                $target = 'center';
            } elseif ($key === 'beneficiaries' || str_starts_with($key, 'beneficiaries.')) {
                $target = 'target_beneficiaries';
            } else {
                $target = $key;
            }

            $messages[$target] = array_values(array_unique([...($messages[$target] ?? []), ...$list]));
        }

        return ValidationException::withMessages($messages);
    }

    /**
     * Ask for the change on an approved proposal (Y-09): the whole set with
     * this row laid over it and, for an existing center, its beneficiaries.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function request(Proposal $proposal, ?ProposalLocation $row, array $data, User $actor): CenterSaveOutcome
    {
        // RequestProposalChange asks on behalf of the signed-in user.
        if (Auth::id() !== $actor->id) {
            throw new AuthorizationException;
        }

        // One transaction under the proposal's lock: the set is read where the
        // request is written, and a split that fails takes the request back
        // with it. RequestProposalChange and SaveLocationDetails nest as
        // savepoints; the proposal's lock is already held, the row's comes
        // after it, and their events wait for this commit.
        [$requestId, $current] = DB::transaction(function () use ($proposal, $row, $data, $actor): array {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $current = $row === null ? null : self::rowOf($locked, (int) $row->getKey());
            $split = $current === null ? [] : $this->splitChanges($current, $data);
            $this->refuseNumbersOutsideRequest($current, $data, $split, $actor);

            if ($current !== null) {
                $this->refuseMovingACarriedRow($current, $data);
            }

            [$rows, $index] = $this->setWith($locked, $current?->id, $this->place($data));
            $requestId = null;

            // A split-only change needs no request; anything else (or nothing at all) asks for one.
            if ($current === null || $split === [] || $this->asksMoreThanTheSplit($current, $rows[$index], $data)) {
                $payload = ['locations' => $rows];

                if ($current !== null) {
                    $payload['beneficiaries'] = [$current->id => $this->count($data['target_beneficiaries'] ?? null)];
                }

                try {
                    $requestId = app(RequestProposalChange::class)->handle($locked, $payload, (string) ($data['reason'] ?? ''))->id;
                } catch (ValidationException $exception) {
                    throw self::onTheCenter($exception, $index);
                }
            }

            if ($current !== null && $split !== []) {
                try {
                    app(SaveLocationDetails::class)->handle($current, $split, $actor);
                } catch (ValidationException $exception) {
                    $messages = [];

                    foreach ($exception->errors() as $key => $list) {
                        $messages[SaveLocationDetails::SplitColumns[$key] ?? $key] = $list;
                    }

                    throw ValidationException::withMessages($messages);
                }
            }

            return [$requestId, $current];
        });

        return $requestId !== null
            ? new CenterSaveOutcome(null, $requestId)
            : new CenterSaveOutcome($current?->fresh(), null);
    }

    /**
     * Changing a row's city or program replaces it with a new id (rows are
     * matched by city and program), which would leave its work behind. So
     * only a row that carries nothing moves: no targets, risks, schedule,
     * report template, tasks or files (ProposalLocationRows::rowInUseReason()),
     * no sectors, working days, joined or stop date, and no HR center with a
     * date of its own. Anything else is stopped and added again.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException under `city_id` or `program_id`
     */
    private function refuseMovingACarriedRow(ProposalLocation $row, array $data): void
    {
        $id = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $cityChanged = $id($data['city_id'] ?? null) !== (int) $row->city_id;
        $programChanged = $id($data['program_id'] ?? null) !== $row->program_id;

        if (! $cityChanged && ! $programChanged) {
            return;
        }

        $carries = $row->joined_on !== null
            || $row->stopped_on !== null
            || ! empty($row->working_days)
            || $row->sectors()->exists()
            || $row->centers()->where(fn ($query) => $query->whereNotNull('joined_on')->orWhereNotNull('stopped_on'))->exists()
            || ProposalLocationRows::rowInUseReason($row) !== null;

        if ($carries) {
            throw ValidationException::withMessages([$cityChanged ? 'city_id' : 'program_id' => __('centers.crud.move_refused')]);
        }
    }

    /**
     * The split figures the data changes on the row, keyed by
     * SaveLocationDetails' form keys.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int|null>
     */
    private function splitChanges(ProposalLocation $row, array $data): array
    {
        $changes = [];

        foreach (SaveLocationDetails::SplitColumns as $key => $column) {
            $stored = $row->getAttribute($column);
            $sent = $this->count($data[$column] ?? null);

            if ($sent !== ($stored === null ? null : (int) $stored)) {
                $changes[$key] = $sent;
            }
        }

        return $changes;
    }

    /**
     * Whether the data changes the center's place or its total, which only a
     * change request may do once the donor approved.
     *
     * @param  array{city_id: mixed, program_id: mixed, responsible_employee_id: mixed, center_ids: list<mixed>, city_wide: bool, is_new: bool}  $place
     * @param  array<string, mixed>  $data
     */
    private function asksMoreThanTheSplit(ProposalLocation $row, array $place, array $data): bool
    {
        $id = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $centerIds = array_values(array_unique(array_map(intval(...), $place['center_ids'])));
        sort($centerIds);

        $stored = $row->target_beneficiaries === null ? null : (int) $row->target_beneficiaries;

        return $id($place['city_id']) !== (int) $row->city_id
            || $id($place['program_id']) !== $row->program_id
            || $id($place['responsible_employee_id']) !== $row->responsible_employee_id
            || $centerIds !== $row->centerIds()
            || $place['city_wide'] !== (bool) $row->city_wide
            || $place['is_new'] !== (bool) $row->is_new
            || $this->count($data['target_beneficiaries'] ?? null) !== $stored;
    }

    /**
     * A change request carries no new center's numbers (the row has no id to
     * key them by yet). The split of an existing center is no part of a
     * request: it is written through SaveLocationDetails, by whoever may
     * update the center (lead decision 2026-12-10).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int|null>  $split
     *
     * @throws ValidationException
     */
    private function refuseNumbersOutsideRequest(?ProposalLocation $current, array $data, array $split, User $actor): void
    {
        $errors = [];

        if ($current === null) {
            foreach (['target_beneficiaries', ...self::SplitColumns] as $column) {
                if ($this->count($data[$column] ?? null) !== null) {
                    $errors[$column] = __('centers.crud.new_center_beneficiaries_later');
                }
            }
        } elseif ($split !== [] && ! Gate::forUser($actor)->allows('update', $current)) {
            foreach (array_keys($split) as $key) {
                $errors[SaveLocationDetails::SplitColumns[$key]] = __('centers.crud.split_after_approval');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The set the form would send: the stored rows with this one replaced in
     * place, or added at the end. Returns the rows and this row's index.
     *
     * @param  array{city_id: mixed, program_id: mixed, responsible_employee_id: mixed, center_ids: list<mixed>, city_wide: bool, is_new: bool}  $place
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function setWith(Proposal $proposal, ?int $rowId, array $place): array
    {
        $rows = self::rowsOf($proposal);

        if ($rowId === null) {
            $rows = [...array_values($rows), $place];

            return [$rows, count($rows) - 1];
        }

        $index = array_search($rowId, array_keys($rows), true);
        $rows = array_values(array_replace($rows, [$rowId => $place]));

        return [$rows, (int) $index];
    }

    /**
     * The center's place as one row of the form's `locations`. The centers
     * are sent as given, so a field-work row with centers is refused by the
     * form's rule rather than silently emptied.
     *
     * @param  array<string, mixed>  $data
     * @return array{city_id: mixed, program_id: mixed, responsible_employee_id: mixed, center_ids: list<mixed>, city_wide: bool, is_new: bool}
     */
    private function place(array $data): array
    {
        $programId = $data['program_id'] ?? null;

        return [
            'city_id' => $data['city_id'] ?? null,
            'program_id' => $programId,
            'responsible_employee_id' => $data['responsible_employee_id'] ?? null,
            'center_ids' => array_values(is_array($data['center_ids'] ?? null) ? $data['center_ids'] : []),
            'city_wide' => (bool) ($data['city_wide'] ?? false),
            // As the form: "new" only describes a place still waiting for its program.
            'is_new' => (bool) ($data['is_new'] ?? false) && blank($programId),
        ];
    }

    /**
     * The beneficiaries follow the form's rule (at least 1); the split is
     * a whole number of 0 or more.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function validateNumbers(array $data): void
    {
        $split = ['nullable', 'integer', 'min:0', 'max:4294967295'];
        $messages = [];

        foreach (self::SplitColumns as $column) {
            $messages[$column.'.*'] = __('centers.crud.split_invalid');
        }

        Validator::make($data, [
            'target_beneficiaries' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            ...array_fill_keys(self::SplitColumns, $split),
        ], [
            'target_beneficiaries.*' => __('proposals.enter_at_least_one_beneficiary'),
            ...$messages,
        ])->validate();
    }

    /**
     * Write the numbers on the saved row by query, as SaveProposal writes
     * the beneficiaries: nothing is recorded before the donor's approval.
     *
     * @param  array<string, mixed>  $data
     */
    private function writeNumbers(ProposalLocation $row, array $data): void
    {
        $values = [];

        foreach (['target_beneficiaries', ...self::SplitColumns] as $column) {
            $sent = $this->count($data[$column] ?? null);
            $stored = $row->getAttribute($column);

            if ($sent !== ($stored === null ? null : (int) $stored)) {
                $values[$column] = $sent;
            }
        }

        if ($values !== []) {
            ProposalLocation::query()->whereKey($row->getKey())->update($values);
        }
    }

    private function count(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
