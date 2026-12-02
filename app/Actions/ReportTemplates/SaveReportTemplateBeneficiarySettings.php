<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The MEAL Manager switches, for one report template, the "People reached
 * this month" row and the split by age group. The age groups themselves stay
 * those of the program template. Drafts follow the template until their first
 * beneficiaries save; saved layouts never change (see BeneficiaryLayout).
 */
final class SaveReportTemplateBeneficiarySettings
{
    /**
     * @return bool whether anything changed
     */
    public function handle(ReportTemplate $template, bool $tracksPeopleReached, bool $splitsByAge): bool
    {
        Gate::authorize('manage', $template);

        return DB::transaction(function () use ($template, $tracksPeopleReached, $splitsByAge): bool {
            $locked = ReportTemplate::query()->lockForUpdate()->findOrFail($template->id);

            $locked->forceFill(['tracks_people_reached' => $tracksPeopleReached, 'splits_by_age' => $splitsByAge]);

            if (! $locked->isDirty(['tracks_people_reached', 'splits_by_age'])) {
                return false;
            }

            $locked->save();
            $template->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
