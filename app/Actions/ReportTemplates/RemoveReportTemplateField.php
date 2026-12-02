<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The MEAL Manager removes an extra field from one report template. A field of
 * the template's own on a pending template with no values goes. Every other
 * field (copied from a program template, so the next apply must not bring it
 * back, or on a confirmed template, or holding values) keeps the row
 * with `removed_from` set to the first of this month: drafts stop asking it,
 * and every value already stored (and every submitted report) is kept.
 */
final class RemoveReportTemplateField
{
    /**
     * @throws ModelNotFoundException<ReportTemplateField> when the field is not on this template
     */
    public function handle(ReportTemplate $template, int $fieldId): void
    {
        DB::transaction(function () use ($template, $fieldId): void {
            Gate::authorize('manage', $template);

            $field = $template->fields()->current()->whereKey($fieldId)->lockForUpdate()->firstOrFail();

            if ($field->source_field_id !== null || $template->isConfirmed() || $field->values()->exists()) {
                $field->forceFill(['removed_from' => now()->startOfMonth()->toDateString()])->save();

                return;
            }

            $field->delete();
        });
    }
}
