<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Actions\ReportTemplates\SaveReportTemplateBeneficiarySettings;
use App\Models\ProgramTemplate;
use App\Support\Reporting\BeneficiaryLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager sets the beneficiaries table of a program template: the
 * "People reached this month" row on or off, whether rows split by age group,
 * and the age groups (comma separated, at least two, each up to 20 characters,
 * any hyphen written as the standard en dash: SaveReportTemplateBeneficiarySettings::normaliseGroup()).
 * A real change marks the template `has_unapplied_changes`, like the other
 * edits, so the page asks who gets it.
 */
final class SaveProgramTemplateBeneficiaries
{
    /**
     * @param  string|null  $ageGroupsText  the groups as typed; null keeps the stored groups
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(ProgramTemplate $programTemplate, bool $tracksPeopleReached, bool $splitsByAge, ?string $ageGroupsText = null): bool
    {
        Gate::authorize('manage', $programTemplate);

        $groups = $ageGroupsText === null ? null : array_values(array_unique(array_map(
            SaveReportTemplateBeneficiarySettings::normaliseGroup(...),
            BeneficiaryLayout::parseGroups($ageGroupsText),
        )));

        if ($groups !== null && $groups !== [] && count($groups) < 2) {
            throw ValidationException::withMessages(['age_groups' => __('program_templates.show.age_groups_too_few')]);
        }

        if ($groups !== null && collect($groups)->contains(fn (string $group): bool => mb_strlen($group) > 20)) {
            throw ValidationException::withMessages(['age_groups' => __('program_templates.show.age_groups_too_long')]);
        }

        if ($splitsByAge && $groups === []) {
            throw ValidationException::withMessages(['age_groups' => __('program_templates.show.age_groups_too_few')]);
        }

        return DB::transaction(function () use ($programTemplate, $tracksPeopleReached, $splitsByAge, $groups): bool {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);

            $locked->forceFill([
                'tracks_people_reached' => $tracksPeopleReached,
                'splits_by_age' => $splitsByAge,
                'age_groups' => $groups === null ? $locked->age_groups : ($groups === [] ? null : $groups),
            ]);

            if (! $locked->isDirty()) {
                return false;
            }

            $locked->forceFill(['has_unapplied_changes' => true])->save();
            $programTemplate->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
