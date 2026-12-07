<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MonthlyReportNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note the program manager leaves on an approved monthly report (Rami's
 * answers, 2026-12-04). It changes nothing in the report; the MEAL officer,
 * the MEAL Manager and the center are told. Written only by
 * AddMonthlyReportNote.
 *
 * @property int $id
 * @property int $monthly_report_id
 * @property int|null $user_id
 * @property string $body
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['monthly_report_id', 'user_id', 'body'])]
class MonthlyReportNote extends Model
{
    /** @use HasFactory<MonthlyReportNoteFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<MonthlyReport, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(MonthlyReport::class, 'monthly_report_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_report_id' => 'integer',
            'user_id' => 'integer',
        ];
    }
}
