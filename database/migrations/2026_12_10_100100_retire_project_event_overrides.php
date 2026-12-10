<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog keys retired by the project removal cleanup: nothing raises
     * them any more (a center is a place inside its proposal, and Y-14 made
     * a place's MEAL officer `meal_coverage.place_assigned`).
     *
     * @var list<string>
     */
    private const array RetiredEvents = ['proposal.project_linked', 'proposal.project_unlinked', 'meal_coverage.project_assigned'];

    /**
     * Drops the retired keys from the admin's per-event overrides
     * (`notification_settings`, key `event_overrides`), so no setting is
     * kept for an event the notification settings page no longer lists.
     * History is untouched: activities and notifications that carry these
     * events keep their lang labels.
     *
     * Self-contained (no application class) and safe to re-run.
     */
    public function up(): void
    {
        if (! Schema::hasTable('notification_settings')) {
            return;
        }

        $stored = DB::table('notification_settings')->where('key', 'event_overrides')->value('value');
        $overrides = $stored === null ? null : json_decode((string) $stored, true);

        if (! is_array($overrides) || array_intersect(self::RetiredEvents, array_keys($overrides)) === []) {
            return;
        }

        $kept = array_diff_key($overrides, array_flip(self::RetiredEvents));

        DB::table('notification_settings')->where('key', 'event_overrides')->update([
            'value' => json_encode($kept === [] ? new stdClass : $kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);
    }

    /**
     * Nothing to put back: an override of an event nothing raises changed
     * nothing, and saving the notification settings page already dropped
     * any key the catalog does not list.
     */
    public function down(): void
    {
        //
    }
};
