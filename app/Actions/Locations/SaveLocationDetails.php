<?php

declare(strict_types=1);

namespace App\Actions\Locations;

use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\User;
use App\Support\Locations\LocationPeriodGrowth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Change what a center of a proposal is on its own (spec 2026-12-09 §6.3):
 * the day it joined, its working week, its sectors and the split of its
 * beneficiaries by men, women, boys and girls. Nothing else.
 *
 * - **Joined on** sits on the row when it has no HR center (`joinedOn`), or
 *   on each HR center (`centerJoinedOn`, keyed by HR center id). Empty means
 *   the proposal's start. A date must fall inside the proposal and before the
 *   center's own stop date.
 * - **Working days** are ISO weekdays (1 = Monday … 7 = Sunday), the ones
 *   `WorkingCalendar::forDays()` reads; none means the organisation's week.
 * - **Sectors** go through `SyncLocationSectors`, their one writer.
 * - **The split** (`targetMen`, `targetWomen`, `targetBoys`, `targetGirls`)
 *   is a whole number of 0 or more each, or empty; a key left out stays as
 *   it is. It stays editable after the donor's approval, as on the old
 *   project page (lead decision 2026-12-10).
 *
 * Not here: the city, the program, the HR centers, the responsible and the
 * total beneficiaries, which are decided on the proposal form (`SaveProposal`)
 * or, once approved, by a change request,
 * and the stop date, which is `StopLocation`'s. A row is never created here.
 * A dates change is recorded as `location.period_changed` with ids only; an
 * earlier joined date raises `LocationPeriodChanged` (LocationPeriodGrowth).
 */
final class SaveLocationDetails
{
    /**
     * The split's form keys and the columns they write.
     */
    public const SplitColumns = [
        'targetMen' => 'target_men',
        'targetWomen' => 'target_women',
        'targetBoys' => 'target_boys',
        'targetGirls' => 'target_girls',
    ];

    /**
     * @param  array<string, mixed>  $data  keyed by the form's property names
     *
     * @throws ValidationException
     */
    public function handle(ProposalLocation $row, array $data, User $actor): ProposalLocation
    {
        Gate::authorize('update', $row);

        $saved = DB::transaction(function () use ($row, $data): ProposalLocation {
            $locked = ProposalLocation::query()
                ->with(['proposal', 'centers', 'ownerAssignment'])
                ->whereKey($row->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('update', $locked);

            $validated = $this->validate($data, $locked);

            // Inside the transaction and before the other writes: a refused
            // sector rolls the dates, working days and split back with it.
            if (array_key_exists('sectorIds', $data) && is_array($data['sectorIds'])) {
                app(SyncLocationSectors::class)->handle($locked, array_values($data['sectorIds']));
            }

            $changed = [];
            $before = LocationPeriodGrowth::of($locked);

            if (array_key_exists('joinedOn', $validated) && $locked->centers->isEmpty()) {
                $joinedOn = $this->date($validated['joinedOn']);

                if ($joinedOn?->toDateString() !== $locked->joined_on?->toDateString()) {
                    $changed[] = null;
                    $locked->joined_on = $joinedOn;
                }
            }

            foreach ($locked->centers as $center) {
                if (! array_key_exists((string) $center->center_id, $validated['centerJoinedOn'] ?? [])) {
                    continue;
                }

                $joinedOn = $this->date($validated['centerJoinedOn'][(string) $center->center_id]);

                if ($joinedOn?->toDateString() !== $center->joined_on?->toDateString()) {
                    $changed[] = $center->center_id;
                    $locked->centers()->where('center_id', $center->center_id)->update(['joined_on' => $joinedOn?->toDateString()]);
                }
            }

            if (array_key_exists('scheduleWeekend', $validated) && $validated['scheduleWeekend'] !== null) {
                $locked->schedule_weekend = $validated['scheduleWeekend'];
            }

            if (array_key_exists('workingDays', $validated)) {
                $days = array_values(array_unique(array_map(intval(...), $validated['workingDays'] ?? [])));
                sort($days);
                $locked->working_days = $days === [] ? null : $days;
            }

            foreach (self::SplitColumns as $key => $column) {
                if (array_key_exists($key, $validated)) {
                    $locked->setAttribute($column, $validated[$key] === null || $validated[$key] === '' ? null : (int) $validated[$key]);
                }
            }

            if ($locked->isDirty()) {
                $locked->save();
            }

            if ($changed !== []) {
                $locked->recordActivity('location.period_changed', properties: ['center_ids' => array_values(array_filter($changed))]);
                LocationPeriodGrowth::announce($locked, $before);
            }

            return $locked;
        });

        $row->unsetRelation('centers');
        $row->refresh();

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(array $data, ProposalLocation $row): array
    {
        $validated = Validator::make($data, [
            'joinedOn' => ['nullable', 'date_format:Y-m-d'],
            'centerJoinedOn' => ['nullable', 'array'],
            'centerJoinedOn.*' => ['nullable', 'date_format:Y-m-d'],
            'scheduleWeekend' => ['nullable', 'string', 'in:sat-sun,fri-sat,fri-only,none'],
            'workingDays' => ['nullable', 'array'],
            'workingDays.*' => ['integer', 'between:1,7'],
            // Reported with the other fields; SyncLocationSectors checks it
            // again, and which sectors are usable, under the row's lock.
            'sectorIds' => ['nullable', 'array'],
            ...array_fill_keys(array_keys(self::SplitColumns), ['nullable', 'integer', 'min:0', 'max:4294967295']),
        ], [
            'sectorIds.array' => __('sectors.unavailable'),
            ...array_combine(
                array_map(fn (string $key): string => $key.'.*', array_keys(self::SplitColumns)),
                array_fill(0, count(self::SplitColumns), __('centers.crud.split_invalid')),
            ),
        ])->validate();

        $start = $row->proposal?->periodStart();
        $end = $row->proposal?->periodEnd();
        $errors = [];

        $check = function (string $key, mixed $value, ?CarbonImmutable $stoppedOn) use ($start, $end, &$errors): void {
            $date = $this->date($value);

            if ($date === null) {
                return;
            }

            if (($start !== null && $date->lt($start)) || ($end !== null && $date->gt($end))) {
                $errors[$key] = __('centers.edit.joined_outside', [
                    'start' => $start?->translatedFormat(__('formats.date')) ?? '—',
                    'end' => $end?->translatedFormat(__('formats.date')) ?? '—',
                ]);
            } elseif ($stoppedOn !== null && $date->gt($stoppedOn)) {
                $errors[$key] = __('centers.edit.joined_after_stop', ['date' => $stoppedOn->translatedFormat(__('formats.date'))]);
            }
        };

        if (array_key_exists('joinedOn', $validated) && $row->centers->isEmpty()) {
            $check('joinedOn', $validated['joinedOn'], $row->stopped_on);
        }

        foreach ($validated['centerJoinedOn'] ?? [] as $centerId => $value) {
            $center = $row->centers->first(fn (ProposalLocationCenter $one): bool => $one->center_id === (int) $centerId);

            if ($center === null) {
                $errors['centerJoinedOn.'.$centerId] = __('centers.stop.unknown_center');

                continue;
            }

            $check('centerJoinedOn.'.$centerId, $value, $center->stopped_on);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $validated;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? (CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: null) : null;
    }
}
