<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ActivityPlanStatus;
use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Models\ActivityPlan;
use App\Models\PlanUpdate;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Notifications\Alerts\AlertLedger;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use Illuminate\Support\Facades\Cache;

/**
 * In-app notifications of the annual plan workflow (Rami, 2026-11-11: in-app
 * only). Each event names who hears it: the program manager, the MEAL
 * manager(s), the centre's responsible, its MEAL officer. A centre is
 * a location row of the plan's proposal (Y-15): its label names it and its
 * id is in the link.
 * The actor never notifies themselves. Texts live under
 * notifications.events.annual_plan.{event}.{title,body}.
 */
final class PlanNotifier
{
    /**
     * @param  list<string>  $to  program_manager | meal | center_responsible | officer
     * @param  array<string, string>  $params
     */
    public static function plan(ActivityPlan $plan, string $event, array $to, array $params = [], ?User $actor = null, bool $critical = false): void
    {
        self::send(self::recipients($plan, null, $to), $event, [
            'plan' => (string) $plan->proposal()->value('name'),
            ...$params,
        ], ['route' => 'activity-plans.show', 'parameters' => [$plan->slug]], $actor, $critical);
    }

    /**
     * @param  list<string>  $to
     * @param  array<string, string>  $params
     */
    public static function update(PlanUpdate $update, string $event, array $to, array $params = [], ?User $actor = null, bool $critical = false): void
    {
        $update->loadMissing(['plan.proposal', 'location.city', 'location.program', 'location.centers']);

        self::send(self::recipients($update->plan, $update->location, $to), $event, [
            'plan' => (string) $update->plan->proposal->name,
            'centre' => $update->location->label(),
            'month' => $update->month->translatedFormat('F Y'),
            ...$params,
        ], ['route' => 'plan-updates.show', 'parameters' => [$update->plan->slug, $update->proposal_location_id, $update->month->format('Y-m')]], $actor, $critical);
    }

    /**
     * Notify each recipient once per stage (reminders, late notices). The
     * claim is a row in notification_alert_ledger, so clearing the cache or
     * a second run on the same day never sends it again.
     *
     * @param  list<string>  $to
     * @param  array<string, string>  $params
     */
    public static function once(string $stage, ActivityPlan $plan, ProposalLocation $location, string $month, string $event, array $to, array $params): int
    {
        $ledger = app(AlertLedger::class);
        $users = array_values(array_filter(
            self::recipients($plan, $location, $to),
            fn (User $user): bool => $ledger->claim('annual_plan_notice', 'activity_plan', $plan->id, $stage, $user->id),
        ));

        self::send($users, $event, [
            'plan' => (string) $plan->proposal()->value('name'),
            'centre' => $location->label(),
            ...$params,
        ], ['route' => 'plan-updates.show', 'parameters' => [$plan->slug, $location->id, $month]], null, $event === 'annual_plan.update_late');

        return count($users);
    }

    /**
     * @param  list<string>  $to
     * @return list<User>
     */
    public static function recipients(ActivityPlan $plan, ?ProposalLocation $location, array $to): array
    {
        $employeeIds = [];
        $users = collect();

        if (in_array('program_manager', $to, true)) {
            $employeeIds[] = Program::query()->whereKey($plan->program_id)->value('manager_id');
        }

        if (in_array('meal', $to, true)) {
            $employeeIds[] = MealCoverage::mealManagerEmployeeId();
            $users = $users->merge(User::permission('annual-plans.review')->get());
        }

        $centres = $location !== null ? [$location] : ActivityPlanScope::locations($plan);

        foreach ($centres as $centre) {
            if (in_array('center_responsible', $to, true)) {
                $employeeIds[] = $centre->responsible_employee_id;
            }

            if (in_array('officer', $to, true)) {
                $employeeIds = [...$employeeIds, ...MealCoverage::responsibleForLocation($centre)];
            }
        }

        $employeeIds = array_values(array_unique(array_filter(array_map(fn ($id): ?int => $id === null ? null : (int) $id, $employeeIds))));

        if ($employeeIds !== []) {
            $users = $users->merge(User::query()->whereIn('employee_id', $employeeIds)->get());
        }

        return array_values($users->unique('id')->all());
    }

    /**
     * Tell every MEAL reviewer that the plan waits for them, once per user
     * and submission. Run on submit and daily: whoever becomes MEAL manager
     * after the plan was sent still hears of it (Rami, 2026-11-12).
     */
    public static function notifyReviewers(ActivityPlan $plan, ?User $actor = null): int
    {
        $sent = 0;
        $actor ??= $plan->submitted_by === null ? null : User::query()->find($plan->submitted_by);
        $stamp = $plan->submitted_at?->timestamp ?? 0;

        foreach (self::recipients($plan, null, ['meal']) as $user) {
            if ($user->id === $actor?->id || ! Cache::add("plan-review-waiting:{$plan->id}:{$stamp}:{$user->id}", true, now()->addDays(120))) {
                continue;
            }

            self::send([$user], 'annual_plan.plan_submitted', ['plan' => (string) $plan->proposal()->value('name')], ['route' => 'activity-plans.show', 'parameters' => [$plan->slug]], $actor, false);
            $sent++;
        }

        return $sent;
    }

    /**
     * notifyReviewers for every plan with MEAL.
     */
    public static function notifyAllReviewers(): int
    {
        return ActivityPlan::query()->where('status', ActivityPlanStatus::InReview->value)->get()
            ->sum(fn (ActivityPlan $plan): int => self::notifyReviewers($plan));
    }

    /**
     * @param  list<User>  $users
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $link
     */
    private static function send(array $users, string $event, array $params, array $link, ?User $actor, bool $critical): void
    {
        foreach ($users as $user) {
            if ($actor !== null && $user->id === $actor->id) {
                continue;
            }

            rescue(fn () => $user->notify(new AppNotification(new NotificationPayload(
                kind: NotificationKind::Action,
                module: 'annual-plans',
                priority: $critical ? NotificationPriority::Critical : NotificationPriority::Info,
                key: 'notifications.events.'.$event,
                params: array_filter([...$params, 'actor' => $actor?->name], fn (?string $value): bool => $value !== null),
                subjectType: null,
                subjectId: null,
                actorId: $actor?->id,
                link: $link,
            ))), report: false);
        }
    }
}
