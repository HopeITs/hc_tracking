<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\User;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\TemplateDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager chooses who fills a report template's monthly report: one
 * main person and any others beside them (Task 1.6). The list sent replaces
 * the stored one; someone left out is removed. The fillers are tracking
 * users who may write reports (reports.create and reports.update); every one of them hears about the template from then on
 * (TemplateDirectory::notifiablesOf). Nothing is notified by the save itself.
 */
final class SaveReportTemplateFillers
{
    /**
     * @param  list<int>  $otherUserIds
     *
     * @throws ValidationException when the main person is missing or a user does not exist (`mainFillerId` for the main person, `otherFillerIds` for another)
     */
    public function handle(ReportTemplate $template, int $mainUserId, array $otherUserIds): void
    {
        Gate::authorize('manage', $template);

        $otherUserIds = array_values(array_diff(array_unique(array_map(intval(...), $otherUserIds)), [$mainUserId]));
        $this->ensureUsersExist($mainUserId, $otherUserIds);

        DB::transaction(function () use ($template, $mainUserId, $otherUserIds): void {
            $locked = ReportTemplate::query()->whereKey($template->getKey())->lockForUpdate()->firstOrFail();
            $keep = [$mainUserId, ...$otherUserIds];

            $locked->fillers()->whereNotIn('user_id', $keep)->delete();

            foreach ($keep as $userId) {
                $locked->fillers()->updateOrCreate(['user_id' => $userId], ['is_main' => $userId === $mainUserId]);
            }
        });
    }

    /**
     * Give a template that has no stored fillers its place's location
     * responsible as the main filler. A system writer (no Gate): it runs when
     * the template is created, and does nothing when someone is already
     * stored or no responsible of the place has an account that may write
     * reports (MonthlyReportPreparers::FillerPermissions).
     */
    public function seedDefault(ReportTemplate $template): void
    {
        if ($template->fillers()->exists()) {
            return;
        }

        $first = TemplateDirectory::fillersOf($template)->first(fn (User $user): bool => MonthlyReportPreparers::mayFill($user));

        if ($first !== null) {
            ReportTemplateFiller::query()->create(['report_template_id' => $template->id, 'user_id' => $first->id, 'is_main' => true]);
        }
    }

    /**
     * @param  list<int>  $otherUserIds
     *
     * @throws ValidationException
     */
    private function ensureUsersExist(int $mainUserId, array $otherUserIds): void
    {
        if ($mainUserId <= 0) {
            throw ValidationException::withMessages(['mainFillerId' => __('template_talk.fillers.main_required')]);
        }

        $unknown = self::unknownUserIds([$mainUserId, ...$otherUserIds]);

        if ($unknown !== []) {
            throw ValidationException::withMessages([in_array($mainUserId, $unknown, true) ? 'mainFillerId' : 'otherFillerIds' => __('template_talk.fillers.unknown_user')]);
        }
    }

    /**
     * The ids that are not a tracking user with an active HR account who may
     * write reports, so cannot fill the report.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public static function unknownUserIds(array $userIds): array
    {
        $known = array_map(intval(...), MonthlyReportPreparers::whereMayFill(User::query())->withActiveHrAccount()->whereNotNull('employee_id')->whereKey($userIds)->pluck('id')->all());

        return array_values(array_diff($userIds, $known));
    }
}
