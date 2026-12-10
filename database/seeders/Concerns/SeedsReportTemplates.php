<?php

namespace Database\Seeders\Concerns;

use App\Enums\ReportTemplateStatus;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use Carbon\CarbonImmutable;

/**
 * Hands seeders the report template a place's monthly reports hang on
 * (contracts §13, Y-03): the template at the row's place that its proposal
 * already joins, else a new one at that place, joined by the row's proposal.
 * The place is a location row (Y-18). A confirmation is also recorded on the
 * row (`template_confirmed_at`), as ConfirmReportTemplate does: it is one of
 * the facts a center's state is read from (spec 2026-12-09 §6.2). MEAL only
 * confirms a center its responsible accepted, so the acceptance is written
 * first (SeedsPlaceFacts::acknowledgeResponsible()). Run it under
 * Activity::withoutRecording, as every seeder does.
 */
trait SeedsReportTemplates
{
    use SeedsPlaceFacts;

    /**
     * The row's template, confirmed by $confirmedBy (on $confirmedAt, or now)
     * when one is given and it is not confirmed yet; the row's responsible
     * then counts as having accepted it and the row its template as confirmed.
     */
    protected function reportTemplateFor(ProposalLocation $row, ?int $confirmedBy = null, ?CarbonImmutable $confirmedAt = null): ReportTemplate
    {
        $place = $row->loadMissing('centers')->place();

        $template = ReportTemplate::query()
            ->where('city_id', $place->cityId)
            ->where('program_id', $place->programId)
            ->where('center_id', $place->centerId)
            ->where('city_wide', $place->cityWide)
            ->whereHas('proposals', fn ($query) => $query->whereKey($row->proposal_id))
            ->orderBy('id')
            ->first();

        if ($template === null) {
            $template = new ReportTemplate;
            $template->forceFill([
                'city_id' => $place->cityId,
                'program_id' => $place->programId,
                'center_id' => $place->centerId,
                'city_wide' => $place->cityWide,
            ])->save();

            $template->proposals()->attach($row->proposal_id, ['joined_at' => now()]);
        }

        if ($confirmedBy !== null && ! $template->isConfirmed()) {
            $template->forceFill([
                'status' => ReportTemplateStatus::Confirmed,
                'confirmed_at' => $confirmedAt ?? now(),
                'confirmed_by' => $confirmedBy,
            ])->save();
        }

        if ($confirmedBy !== null) {
            $this->acknowledgeResponsible($row, $confirmedAt);
            $row->markTemplateConfirmed();
        }

        return $template;
    }
}
