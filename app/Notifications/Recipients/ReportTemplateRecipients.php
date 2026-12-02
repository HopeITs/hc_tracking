<?php

declare(strict_types=1);

namespace App\Notifications\Recipients;

use App\Models\Activity;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Notifications\EmployeeRecipients;
use App\Support\Reporting\TemplateDirectory;
use App\Support\Slots;

/**
 * Report templates (contracts §15.2, T33): found by place, never through a
 * project. For `report_template.confirmed` and `report_template.lines_added`
 * the direct recipients are the Q7 list (TemplateDirectory::notifiablesOf():
 * center manager, fillers, program manager, governorate MEAL officer, public
 * relations, MEAL Manager); MEAL + General Management still come through the
 * catalog's oversight for those two. The five Builder events (changed,
 * program_template_applied and the three talk events) reach only this list:
 * no oversight and no program-manager cascade (includesProgramManager()). `report_template.pending` is listener driven:
 * PrefillReportTemplates passes the responsible officer and the MEAL Manager
 * slot itself. The three talk events (Task 1.6) go to one side each: a change
 * request and a comment to the MEAL Manager (a comment also to the program
 * manager), a decision to the person who asked.
 */
final class ReportTemplateRecipients extends ModuleRecipients
{
    /**
     * Events whose recipients are only this class's own list.
     *
     * @var list<string>
     */
    private const array OwnListEvents = [
        'report_template.changed',
        'report_template.program_template_applied',
        'report_template.change_requested',
        'report_template.change_decided',
        'report_template.commented',
    ];

    public function directUserIds(Activity $activity): array
    {
        if ($activity->subject_type !== 'report_template') {
            return [];
        }

        $template = ReportTemplate::query()->find($activity->subject_id);

        if ($template === null) {
            return [];
        }

        return match ($activity->event) {
            'report_template.change_requested' => $this->mealManagerUserIds(),
            'report_template.change_decided' => $this->idsFromProperty($activity, 'requester_id'),
            'report_template.commented' => $this->commentRecipients($template, $activity),
            default => array_values(TemplateDirectory::notifiablesOf($template)->modelKeys()),
        };
    }

    /**
     * The five Report Template Builder events go to their own list only
     * (Q7): notifiablesOf() and commentRecipients() already name the program
     * manager where they should hear of it, and a change request or decision
     * reaches one side only.
     */
    public function includesProgramManager(Activity $activity): bool
    {
        return ! in_array($activity->event, self::OwnListEvents, true);
    }

    public function directEmployeeIds(Activity $activity): array
    {
        return $this->idsFromProperty($activity, 'employee_ids');
    }

    /**
     * The MEAL Manager and the program manager, never the one who wrote.
     *
     * @return list<int>
     */
    private function commentRecipients(ReportTemplate $template, Activity $activity): array
    {
        $managerId = Program::query()->whereKey($template->program_id)->value('manager_id');
        $programManagers = $managerId === null ? [] : array_values(app(EmployeeRecipients::class)->usersFor([(int) $managerId]));

        return array_values(array_diff($this->uniqueIds([...$this->mealManagerUserIds(), ...$programManagers]), [(int) $activity->actor_id]));
    }

    /**
     * The user behind the MEAL Manager slot, when there is one.
     *
     * @return list<int>
     */
    private function mealManagerUserIds(): array
    {
        $employeeId = Slots::holderOf('meal_manager');

        return $employeeId === null ? [] : array_values(app(EmployeeRecipients::class)->usersFor([$employeeId]));
    }
}
