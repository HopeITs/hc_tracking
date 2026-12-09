<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Support\Reporting\BeneficiaryLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager switches, for one report template, the "People reached
 * this month" row and the split by age group, and picks the age groups: any
 * of the standard ones plus groups of his own (Rami's notes, 2026-12-04).
 * Groups equal to the standard list are stored as null (the default). Drafts
 * follow the template until their first beneficiaries save; saved layouts
 * never change (see BeneficiaryLayout).
 */
final class SaveReportTemplateBeneficiarySettings
{
    /** The longest age group label, e.g. "15–19 years". */
    public const int MaxGroupLength = 20;

    /**
     * @param  list<string>|null  $ageGroups  null keeps the stored groups
     * @return bool whether anything changed
     *
     * @throws ValidationException when the split is on with no group, or a group is too long
     */
    public function handle(ReportTemplate $template, bool $tracksPeopleReached, bool $splitsByAge, ?array $ageGroups = null): bool
    {
        Gate::authorize('manage', $template);

        $groups = $ageGroups === null ? null : self::cleanGroups($ageGroups);

        if ($splitsByAge && $groups === []) {
            throw ValidationException::withMessages(['ageGroups' => __('report_templates.age_groups.pick_one')]);
        }

        return DB::transaction(function () use ($template, $tracksPeopleReached, $splitsByAge, $groups): bool {
            $locked = ReportTemplate::query()->lockForUpdate()->findOrFail($template->id);

            $locked->forceFill(['tracks_people_reached' => $tracksPeopleReached, 'splits_by_age' => $splitsByAge]);

            if ($groups !== null) {
                $locked->forceFill(['age_groups' => $groups === BeneficiaryLayout::DEFAULT_AGE_GROUPS ? null : $groups]);
            }

            if (! $locked->isDirty(['tracks_people_reached', 'splits_by_age', 'age_groups'])) {
                return false;
            }

            $locked->save();
            $template->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Trimmed, without blanks or repeats, the standard groups first in their
     * own order and the MEAL Manager's own after them as typed.
     *
     * @param  list<string>  $groups
     * @return list<string>
     *
     * @throws ValidationException when a group is longer than MaxGroupLength
     */
    public static function cleanGroups(array $groups): array
    {
        $typed = array_values(array_unique(array_filter(array_map(fn (mixed $group): string => self::normaliseGroup((string) $group), $groups), fn (string $group): bool => $group !== '')));

        foreach ($typed as $group) {
            if (mb_strlen($group) > self::MaxGroupLength) {
                throw ValidationException::withMessages(['ageGroups' => __('report_templates.age_groups.too_long', ['max' => self::MaxGroupLength])]);
            }
        }

        $standard = array_values(array_intersect(BeneficiaryLayout::DEFAULT_AGE_GROUPS, $typed));

        return [...$standard, ...array_values(array_diff($typed, BeneficiaryLayout::DEFAULT_AGE_GROUPS))];
    }

    /**
     * One age group as stored: trimmed, with any hyphen or dash (-, ‐, ‑, ‒,
     * —) written as the en dash of the standard groups and no spaces around
     * it, so "0-5" and "0 – 5" are the standard "0–5".
     */
    public static function normaliseGroup(string $group): string
    {
        return trim((string) preg_replace('/\s*[-‐‑‒–—]\s*/u', '–', trim($group)));
    }
}
