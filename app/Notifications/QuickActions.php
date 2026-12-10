<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\ArStatus;
use App\Enums\ProposalStatus;
use App\Enums\ReportStatus;
use App\Enums\TaskStatus;
use App\Models\Assignment;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\Scopes\TaskVisibilityScope;
use App\Models\Task;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\TaskWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;

/**
 * One-click actions offered inside a notification. Offered only to people
 * whose permissions allow them; re-checked (permission and current state)
 * when run, because the record may have moved on since. Every write goes
 * through the model, so it is recorded as an activity by the acting user.
 */
final class QuickActions
{
    public function __construct(private Inbox $inbox) {}

    /**
     * @return list<array{type: string}>
     */
    public function forSubject(?string $subjectType, ?int $subjectId, User $user): array
    {
        if ($subjectType === null || $subjectId === null) {
            return [];
        }

        $types = match ($subjectType) {
            'task' => $this->taskActions($subjectId, $user),
            'report' => $this->reportActions($subjectId, $user),
            // A center is the subject (Y-16, D-93); it is seen on its
            // proposal's page.
            'proposal_location' => [
                ...$this->assignmentActions('proposal_location', $subjectId, $user),
                ...($this->ownerHasLeft($subjectId, $user) ? ['location.reassign'] : []),
            ],
            'proposal' => array_values(array_filter([
                $this->canRecordAgreementFor($subjectId, $user) ? 'agreement.record' : null,
                $this->canExtend($subjectId, $user) ? 'proposal.request_extension' : null,
            ])),
            'transfer' => $user->can('transfers.update') && TransfersTracking::query()->whereKey($subjectId)->toBase()->value('ar_status') === ArStatus::Pending->value
                ? ['transfer.mark_received'] : [],
            default => [],
        };

        return array_map(fn (string $type): array => ['type' => $type], $types);
    }

    /**
     * Acknowledge / reject, offered to the person an assignment on the record
     * is still waiting on.
     *
     * @return list<string>
     */
    /**
     * Opens the center, on its proposal's page, so its responsible can be
     * changed. Nothing is reassigned here: D-62 asks a person to choose, it
     * does not choose for them.
     *
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runReassign(User $user, int $locationId): array
    {
        if (! $this->ownerHasLeft($locationId, $user)) {
            return $this->result(false, 'already_done');
        }

        $url = app(SubjectLinks::class)->routeFor('proposal_location', $locationId);

        return $url === null
            ? $this->result(false, 'missing')
            : ['ok' => true, 'message' => 'notifications.quick.opening_record', 'redirect' => $url];
    }

    /**
     * Whether a center is still named after somebody who has left HR, so
     * the people who may change it are offered the way to reassign it
     * (D-62, W-35). HR is only read; nothing about its status is stored.
     */
    private function ownerHasLeft(int $locationId, User $user): bool
    {
        $row = ProposalLocation::query()->with('ownerAssignment')->find($locationId, ['id', 'proposal_id', 'program_id', 'responsible_employee_id']);
        $ownerId = $row?->responsible_employee_id;

        if ($row === null || $ownerId === null) {
            return false;
        }

        // Whoever may change the center (ProposalLocationPolicy::update), or
        // the proposal form where the responsible is picked: the Public
        // Relations Manager is who the alert tells and holds
        // `proposals.update`, so the center's own rights alone would send
        // them a notification they could not act on. The action only opens
        // the page; the form re-checks before anything is saved.
        if (! Gate::forUser($user)->allows('update', $row) && ! $user->can('proposals.update')) {
            return false;
        }

        try {
            return HrEmployee::query()->whereKey((int) $ownerId)->where('is_active', false)->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function assignmentActions(string $subjectType, int $subjectId, User $user): array
    {
        $assignment = Assignment::pendingFor($user, $subjectType, $subjectId);

        return $assignment !== null && Gate::forUser($user)->allows('respond', $assignment)
            ? ['assignment.acknowledge', 'assignment.reject']
            : [];
    }

    /**
     * The pending assignment a notification's subject stands for: the
     * center's own (Y-18 re-pointed every older ask).
     */
    private function pendingOwnerAssignment(User $user, string $subjectType, int $subjectId): ?Assignment
    {
        return Assignment::pendingFor($user, $subjectType, $subjectId);
    }

    /**
     * The workflow step offered on a report, by the same rules as the report
     * page (ReportPolicy): its author submits a draft, a second person
     * approves a reviewed report.
     *
     * @return list<string>
     */
    private function reportActions(int $reportId, User $user): array
    {
        $report = Report::query()->find($reportId);

        return match (true) {
            $report === null => [],
            Gate::forUser($user)->allows('submit', $report) => ['report.mark_reviewed'],
            Gate::forUser($user)->allows('approve', $report) => ['report.approve'],
            default => [],
        };
    }

    /**
     * The status moves offered on a task: only to someone who can see it and
     * may move it (see TaskPolicy::updateStatus), and Mark done only to the
     * person who approves it (see TaskWorkflow). Loaded without the viewer's
     * scope because this is built for the recipient, not the signed-in user.
     *
     * @return list<string>
     */
    private function taskActions(int $taskId, User $user): array
    {
        $task = Task::query()->withoutGlobalScope(TaskVisibilityScope::class)->with('taskAssignees:id,task_id,employee_id')->find($taskId);

        if ($task === null || ! Gate::forUser($user)->allows('view', $task) || ! Gate::forUser($user)->allows('updateStatus', $task)) {
            return [];
        }

        $markDone = TaskWorkflow::approves($user, $task) ? ['task.mark_done'] : [];

        return match ($task->status) {
            TaskStatus::Todo => ['task.start', ...$markDone],
            TaskStatus::InProgress, TaskStatus::UnderReview => $markDone,
            TaskStatus::Done => [],
        };
    }

    /**
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    public function run(User $user, UserNotification $notification, string $type): array
    {
        if (! in_array($type, array_column($notification->data['actions'] ?? [], 'type'), true)) {
            return $this->result(false, 'unavailable');
        }

        $id = (int) $notification->subject_id;

        return match ($type) {
            'task.start', 'task.mark_done' => $this->runTask($user, $id, $type),
            'report.mark_reviewed', 'report.approve' => $this->runReport($user, $id, $type),
            'transfer.mark_received' => $user->can('transfers.update')
                ? ['ok' => true, 'message' => 'notifications.quick.opening', 'redirect' => route('transfers.index', ['edit' => $id])]
                : $this->result(false, 'forbidden'),
            'assignment.acknowledge', 'assignment.reject' => $this->runAssignment($user, $notification, $type),
            'agreement.record' => $this->runRecordAgreement($user, $id),
            'location.reassign' => $this->runReassign($user, $id),
            'proposal.request_extension' => $this->runRequestExtension($user, $id),
            'alert.snooze' => $this->snooze($user, $notification),
            default => $this->result(false, 'unavailable'),
        };
    }

    /**
     * Recording an agreement is offered on a proposal a donor approved that
     * has none yet, to the people who may record one.
     */
    private function canRecordAgreementFor(int $proposalId, User $user): bool
    {
        if (! $user->can('funding-agreements.create')) {
            return false;
        }

        $proposal = Proposal::query()->withCount('donorProposals')->find($proposalId, ['id', 'status']);

        return $proposal !== null && $proposal->status->isApprovedByDonor() && $proposal->donor_proposals_count === 0;
    }

    /**
     * Asking for an extension is offered on an active proposal to the people
     * who may change it (D-60, W-33). It only opens W-08's modal; that modal
     * and ExtendProposal re-check everything on save.
     */
    private function canExtend(int $proposalId, User $user): bool
    {
        if (! $user->can('proposals.update')) {
            return false;
        }

        return Proposal::query()->whereKey($proposalId)->toBase()->value('status') === ProposalStatus::Active->value;
    }

    /**
     * Opens the proposal page with W-08's extension modal ready.
     *
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runRequestExtension(User $user, int $proposalId): array
    {
        if (! $this->canExtend($proposalId, $user)) {
            return $this->result(false, 'forbidden');
        }

        $url = app(SubjectLinks::class)->routeFor('proposal', $proposalId);

        return $url === null
            ? $this->result(false, 'missing')
            : ['ok' => true, 'message' => 'notifications.quick.opening_extension', 'redirect' => self::withQuery($url, 'extend=1')];
    }

    /**
     * Opens the proposal page with the agreement form ready: the form itself
     * re-checks permission and state on save.
     *
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runRecordAgreement(User $user, int $proposalId): array
    {
        if (! $user->can('funding-agreements.create')) {
            return $this->result(false, 'forbidden');
        }

        if (! $this->canRecordAgreementFor($proposalId, $user)) {
            return $this->result(false, 'already_done');
        }

        $url = app(SubjectLinks::class)->routeFor('proposal', $proposalId);

        return $url === null
            ? $this->result(false, 'missing')
            : ['ok' => true, 'message' => 'notifications.quick.opening_record', 'redirect' => self::withQuery($url, 'record_agreement=1')];
    }

    /**
     * Acknowledging is one click; rejecting needs a reason, so it opens the
     * record where the reason is written.
     *
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runAssignment(User $user, UserNotification $notification, string $type): array
    {
        $assignment = $this->pendingOwnerAssignment($user, (string) $notification->subject_type, (int) $notification->subject_id);

        if ($assignment === null) {
            return $this->result(false, 'already_done');
        }

        if (! Gate::forUser($user)->allows('respond', $assignment)) {
            return $this->result(false, 'forbidden');
        }

        if ($type === 'assignment.reject') {
            $subjectType = (string) $notification->subject_type;
            $subjectId = (int) $notification->subject_id;
            $url = app(SubjectLinks::class)->routeFor($subjectType, $subjectId);
            // The anchor never reaches the server, so a center's decline form
            // is named in the query too (`?respond=reject&center=12#center-12`).
            $query = $subjectType === 'proposal_location' ? 'respond=reject&center='.$subjectId : 'respond=reject';

            return $url === null
                ? $this->result(false, 'missing')
                : ['ok' => true, 'message' => 'notifications.quick.opening_record', 'redirect' => self::withQuery($url, $query)];
        }

        $assignment->acknowledge($user);

        return $this->result(true, 'done');
    }

    /**
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runTask(User $user, int $id, string $type): array
    {
        $task = Task::query()->find($id);

        if ($task === null) {
            return $this->result(false, 'missing');
        }

        if (! Gate::forUser($user)->allows('updateStatus', $task)) {
            return $this->result(false, 'forbidden');
        }

        if ($type === 'task.start' && $task->status !== TaskStatus::Todo) {
            return $this->result(false, 'already_started');
        }

        if ($type === 'task.mark_done' && $task->status === TaskStatus::Done) {
            return $this->result(false, 'already_done');
        }

        $to = $type === 'task.start' ? TaskStatus::InProgress : TaskStatus::Done;
        $refusal = TaskWorkflow::refusal($user, $task, $to);

        if ($refusal !== null) {
            return ['ok' => false, 'message' => $refusal, 'redirect' => null];
        }

        $from = $task->status;
        $approves = TaskWorkflow::approves($user, $task);
        $task->status = $to;

        if ($to === TaskStatus::InProgress) {
            $task->start_date ??= CarbonImmutable::today();
        } else {
            $task->completed_date ??= CarbonImmutable::today();
            $task->progress_percentage = 100;
        }

        $task->save();

        TaskWorkflow::announce($user, $task, $from, $approves, null);

        return $this->result(true, 'done');
    }

    /**
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function runReport(User $user, int $id, string $type): array
    {
        $report = Report::query()->find($id);

        if ($report === null) {
            return $this->result(false, 'missing');
        }

        if ($type === 'report.mark_reviewed') {
            if ($report->status !== ReportStatus::Draft) {
                return $this->result(false, 'already_done');
            }

            if (! Gate::forUser($user)->allows('submit', $report)) {
                return $this->result(false, 'forbidden');
            }

            $report->fill(['status' => ReportStatus::Reviewed, 'submit_date' => now()->toDateString()])->save();
        } else {
            if ($report->status !== ReportStatus::Reviewed) {
                return $this->result(false, 'already_done');
            }

            if (! Gate::forUser($user)->allows('approve', $report)) {
                return $this->result(false, 'forbidden');
            }

            $report->fill(['status' => ReportStatus::Approved])->save();
        }

        return $this->result(true, 'done');
    }

    /**
     * @return array{ok: bool, message: string, redirect: string|null}
     */
    private function snooze(User $user, UserNotification $notification): array
    {
        $this->inbox->snooze($user, $notification->id, 'tomorrow');

        return $this->result(true, 'snoozed');
    }

    /**
     * A page link with a query added before its anchor, so a center's card
     * (`…/proposals/{slug}#center-{id}`) still opens with it in view:
     * `?respond=reject&center=12#center-12`.
     */
    private static function withQuery(string $url, string $query): string
    {
        [$page, $anchor] = str_contains($url, '#') ? explode('#', $url, 2) : [$url, null];

        return $page.(str_contains($page, '?') ? '&' : '?').$query.($anchor === null ? '' : '#'.$anchor);
    }

    /**
     * @return array{ok: bool, message: string, redirect: null}
     */
    private function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => 'notifications.quick.'.$message, 'redirect' => null];
    }
}
