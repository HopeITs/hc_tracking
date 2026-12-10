<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Event keys that do more than swap their prefix, old => new.
     *
     * @var array<string, string>
     */
    private const array RenamedEvents = ['project.closed' => 'location.stopped'];

    /**
     * Notification lines that are not an event key, old => new.
     *
     * @var array<string, string>
     */
    private const array RenamedLines = [
        'notifications.alerts.project_started' => 'notifications.alerts.location_started',
        'notifications.alerts.project_ended' => 'notifications.alerts.location_ended',
        'notifications.alerts.responsible_inactive.project' => 'notifications.alerts.responsible_inactive.location',
    ];

    /**
     * The monthly digest's count lines, old => new.
     *
     * @var array<string, string>
     */
    private const array RenamedDigestLines = ['projects_started' => 'centers_started', 'projects_ended' => 'centers_ended'];

    /**
     * Project removal (spec 2026-12-09 §6.1, "Event keys"): a center's events
     * are `location.*` now, its notification module is `locations`, and
     * `project.closed` became `location.stopped`. Rewrites what is stored
     * under the old names so history keeps its labels and settings keep
     * applying:
     *  - `activities.event` and `activities.module`;
     *  - `notifications.module` and, inside `notifications.data`, the line
     *    key, the quick action `project.reassign`, the oversight digest's
     *    event counts and the monthly digest's count lines;
     *  - `notification_mutes.module` (a person's muted modules);
     *  - the admin's per-event overrides (`notification_settings`, key
     *    `event_overrides`).
     *
     * `notifications.search_text` keeps the sentence as it was rendered: it
     * is only what inbox search matches, and rendering needs the app.
     *
     * Self-contained (no application class) and safe to re-run: every step
     * only touches what still carries an old name. `down()` puts the old
     * names back.
     */
    public function up(): void
    {
        $this->rewrite(forward: true);
    }

    public function down(): void
    {
        $this->rewrite(forward: false);
    }

    private function rewrite(bool $forward): void
    {
        $counts = [
            'activity events' => $this->renameActivityEvents($forward),
            'activity modules' => $this->renameColumn('activities', 'module', $forward),
            'notification modules' => $this->renameColumn('notifications', 'module', $forward),
            'notification contents' => $this->rewriteNotificationData($forward),
            'muted modules' => $this->renameMutes($forward),
            'event overrides' => $this->renameOverrides($forward),
        ];

        $this->report($counts, $forward);
    }

    /**
     * One update per distinct stored event, so no SQL string function is
     * needed.
     */
    private function renameActivityEvents(bool $forward): int
    {
        if (! Schema::hasTable('activities')) {
            return 0;
        }

        $changed = 0;
        $events = DB::table('activities')->where('event', 'like', $this->oldPrefix($forward).'%')->distinct()->pluck('event');

        foreach ($events as $event) {
            $changed += DB::table('activities')->where('event', $event)->update(['event' => $this->eventKey((string) $event, $forward)]);
        }

        return $changed;
    }

    private function renameColumn(string $table, string $column, bool $forward): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        [$from, $to] = $forward ? ['projects', 'locations'] : ['locations', 'projects'];

        return DB::table($table)->where($column, $from)->update([$column => $to]);
    }

    /**
     * The JSON of every notification that may name an old key, read and
     * written in PHP (a JSON path update cannot rename object keys).
     */
    private function rewriteNotificationData(bool $forward): int
    {
        if (! Schema::hasTable('notifications')) {
            return 0;
        }

        $changed = 0;
        $needles = $forward ? ['%project%'] : ['%location%', '%centers%'];

        DB::table('notifications')
            ->where(fn ($query) => array_map(fn (string $needle) => $query->orWhere('data', 'like', $needle), $needles))
            ->select(['id', 'data'])
            ->lazyById(200, 'id')
            ->each(function (object $row) use ($forward, &$changed): void {
                $data = json_decode((string) $row->data, true);

                if (! is_array($data)) {
                    return;
                }

                $rewritten = $this->rewriteData($data, $forward);

                if ($rewritten !== $data) {
                    DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode($rewritten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    $changed++;
                }
            });

        return $changed;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function rewriteData(array $data, bool $forward): array
    {
        if (is_string($data['key'] ?? null)) {
            $data['key'] = $this->lineKey($data['key'], $forward);
        }

        if (is_array($data['actions'] ?? null)) {
            foreach ($data['actions'] as $index => $action) {
                if (is_array($action) && is_string($action['type'] ?? null) && str_starts_with($action['type'], $this->oldPrefix($forward))) {
                    $data['actions'][$index]['type'] = $this->eventKey($action['type'], $forward);
                }
            }
        }

        if (is_array($data['params'] ?? null)) {
            $data['params'] = $this->rewriteParams($data['params'], $forward);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<array-key, mixed>
     */
    private function rewriteParams(array $params, bool $forward): array
    {
        foreach ($params as $name => $param) {
            if (! is_array($param)) {
                continue;
            }

            if (is_array($param['event_counts'] ?? null)) {
                $param['event_counts'] = $this->renameKeys($param['event_counts'], fn (string $key): string => str_starts_with($key, $this->oldPrefix($forward)) ? $this->eventKey($key, $forward) : $key);
            }

            if (is_array($param['digest_sections'] ?? null)) {
                $lines = $forward ? self::RenamedDigestLines : array_flip(self::RenamedDigestLines);
                $param['digest_sections'] = $this->renameKeys($param['digest_sections'], fn (string $key): string => $lines[$key] ?? $key);
            }

            $params[$name] = $param;
        }

        return $params;
    }

    /**
     * A muted module moves to its new name; a person who already muted the
     * new name keeps that one row (the pair is unique).
     */
    private function renameMutes(bool $forward): int
    {
        if (! Schema::hasTable('notification_mutes')) {
            return 0;
        }

        [$from, $to] = $forward ? ['projects', 'locations'] : ['locations', 'projects'];
        $already = DB::table('notification_mutes')->where('module', $to)->pluck('user_id')->all();

        $dropped = $already === [] ? 0 : DB::table('notification_mutes')->where('module', $from)->whereIn('user_id', $already)->delete();

        return $dropped + DB::table('notification_mutes')->where('module', $from)->update(['module' => $to]);
    }

    /**
     * The admin's per-event overrides are one JSON object keyed by event; an
     * override already stored under the new key wins.
     */
    private function renameOverrides(bool $forward): int
    {
        if (! Schema::hasTable('notification_settings')) {
            return 0;
        }

        $stored = DB::table('notification_settings')->where('key', 'event_overrides')->value('value');
        $overrides = $stored === null ? null : json_decode((string) $stored, true);

        if (! is_array($overrides)) {
            return 0;
        }

        $renamed = [];
        $changed = 0;

        foreach ($overrides as $key => $override) {
            $key = (string) $key;

            if (! str_starts_with($key, $this->oldPrefix($forward))) {
                $renamed[$key] = $override;

                continue;
            }

            $new = $this->eventKey($key, $forward);
            $renamed[$new] = array_key_exists($new, $overrides) ? $overrides[$new] : $override;
            $changed++;
        }

        if ($changed > 0) {
            DB::table('notification_settings')->where('key', 'event_overrides')->update([
                'value' => json_encode($renamed === [] ? new stdClass : $renamed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ]);
        }

        return $changed;
    }

    /**
     * A notification's lang line: a catalog event (`notifications.events.`
     * + key, maybe `_you`), or one of the renamed alert lines.
     */
    private function lineKey(string $line, bool $forward): string
    {
        $lines = $forward ? self::RenamedLines : array_flip(self::RenamedLines);

        if (array_key_exists($line, $lines)) {
            return $lines[$line];
        }

        $prefix = 'notifications.events.';

        if (! str_starts_with($line, $prefix.$this->oldPrefix($forward))) {
            return $line;
        }

        return $prefix.$this->eventKey(substr($line, strlen($prefix)), $forward);
    }

    /**
     * An event key under its other name: `project.closed` <=> `location.stopped`,
     * otherwise the prefix swaps.
     */
    private function eventKey(string $key, bool $forward): string
    {
        $renamed = $forward ? self::RenamedEvents : array_flip(self::RenamedEvents);

        if (array_key_exists($key, $renamed)) {
            return $renamed[$key];
        }

        return $this->newPrefix($forward).substr($key, strlen($this->oldPrefix($forward)));
    }

    private function oldPrefix(bool $forward): string
    {
        return $forward ? 'project.' : 'location.';
    }

    private function newPrefix(bool $forward): string
    {
        return $forward ? 'location.' : 'project.';
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  callable(string): string  $rename
     * @return array<string, mixed>
     */
    private function renameKeys(array $values, callable $rename): array
    {
        $renamed = [];

        foreach ($values as $key => $value) {
            $renamed[$rename((string) $key)] = $value;
        }

        return $renamed;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function report(array $counts, bool $forward): void
    {
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            return;
        }

        $lines = [$forward ? '  Center event keys (project.* → location.*):' : '  Center event keys (location.* → project.*):'];

        foreach ($counts as $what => $count) {
            $lines[] = sprintf('    %-22s %d', $what, $count);
        }

        fwrite(STDOUT, implode(PHP_EOL, $lines).PHP_EOL);
    }
};
