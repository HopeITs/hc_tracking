<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The shipped working week became Sunday to Thursday and a monthly report
 * is now due 3 working days after its month. Stored admin settings that
 * still hold the old shipped values follow; customised values are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->move('working_days', [1, 2, 3, 4, 5], [7, 1, 2, 3, 4]);
        $this->move('monthly_report_due_working_days', 5, 3);

        Cache::forget('notifications.settings');
    }

    public function down(): void
    {
        $this->move('working_days', [7, 1, 2, 3, 4], [1, 2, 3, 4, 5]);
        $this->move('monthly_report_due_working_days', 3, 5);

        Cache::forget('notifications.settings');
    }

    private function move(string $key, mixed $from, mixed $to): void
    {
        $stored = DB::table('notification_settings')->where('key', $key)->value('value');

        if ($stored !== null && json_decode($stored, true) === $from) {
            DB::table('notification_settings')->where('key', $key)->update(['value' => json_encode($to), 'updated_at' => now()]);
        }
    }
};
