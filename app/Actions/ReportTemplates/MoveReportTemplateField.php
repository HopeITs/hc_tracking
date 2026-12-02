<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Move an extra field of one report template one place up or down within its
 * frequency; the group is locked in ascending id order and renumbered 1…n. A
 * move past either end changes nothing.
 */
final class MoveReportTemplateField
{
    /**
     * @param  'up'|'down'|string  $direction
     * @return bool whether the field moved
     *
     * @throws InvalidArgumentException when the direction is neither `up` nor `down`
     * @throws ModelNotFoundException<ReportTemplateField> when the field is not on this template
     */
    public function handle(ReportTemplate $template, int $fieldId, string $direction): bool
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            throw new InvalidArgumentException("Unknown direction [{$direction}].");
        }

        return DB::transaction(function () use ($template, $fieldId, $direction): bool {
            Gate::authorize('manage', $template);

            $frequency = $template->fields()->current()->whereKey($fieldId)->firstOrFail()->frequency;

            $template->fields()->current()->where('frequency', $frequency)->orderBy('id')->lockForUpdate()->pluck('id');

            /** @var list<int> $order */
            $order = array_values($template->fields()->current()->where('frequency', $frequency)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
            $index = array_search($fieldId, $order, true);

            if ($index === false) {
                throw (new ModelNotFoundException)->setModel(ReportTemplateField::class, [$fieldId]);
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if ($target < 0 || $target >= count($order)) {
                return false;
            }

            [$order[$index], $order[$target]] = [$order[$target], $order[$index]];

            foreach ($order as $position => $id) {
                ReportTemplateField::query()->whereKey($id)->where('sort_order', '!=', $position + 1)->update(['sort_order' => $position + 1]);
            }

            return true;
        });
    }
}
