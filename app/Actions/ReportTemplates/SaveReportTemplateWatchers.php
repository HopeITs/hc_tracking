<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager chooses who reads a report template and its reports
 * without filling or reviewing them ("Reads only"), and who may also write in
 * its comments ("Comments only") (Rami's notes, 2026-12-04). The lists sent
 * replace the stored ones; someone in both comments. They hear about every
 * change to the template from then on (TemplateDirectory::notifiablesOf).
 * Nothing is notified by the save itself.
 */
final class SaveReportTemplateWatchers
{
    /**
     * @param  list<int>  $readerUserIds
     * @param  list<int>  $commenterUserIds
     * @return bool whether anything changed
     *
     * @throws ValidationException when a user has no active account
     */
    public function handle(ReportTemplate $template, array $readerUserIds, array $commenterUserIds): bool
    {
        Gate::authorize('manage', $template);

        $commenters = array_values(array_unique(array_filter(array_map(intval(...), $commenterUserIds), fn (int $id): bool => $id > 0)));
        $readers = array_values(array_diff(array_unique(array_filter(array_map(intval(...), $readerUserIds), fn (int $id): bool => $id > 0)), $commenters));
        $wanted = array_replace(array_fill_keys($readers, false), array_fill_keys($commenters, true));

        if ($wanted !== [] && User::query()->withActiveHrAccount()->whereKey(array_keys($wanted))->count() !== count($wanted)) {
            throw ValidationException::withMessages(['watchers' => __('template_talk.fillers.unknown_user')]);
        }

        return DB::transaction(function () use ($template, $wanted): bool {
            $locked = ReportTemplate::query()->whereKey($template->getKey())->lockForUpdate()->firstOrFail();
            $stored = $locked->watchers()->pluck('can_comment', 'user_id')->map(fn (mixed $value): bool => (bool) $value)->all();

            if ($stored == $wanted) {
                return false;
            }

            $locked->watchers()->whereNotIn('user_id', array_keys($wanted))->delete();

            foreach ($wanted as $userId => $canComment) {
                $locked->watchers()->updateOrCreate(['user_id' => $userId], ['can_comment' => $canComment]);
            }

            return true;
        });
    }
}
