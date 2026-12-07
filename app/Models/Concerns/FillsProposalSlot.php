<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Keeps `slot_proposal_id` equal to `proposal_id`, or 0 when there is none,
 * so a unique index can hold one row per proposal and one without (NULLs
 * repeat in a unique index). It is a plain column, not a generated one:
 * MySQL 8 refuses a stored generated column over a cascading foreign key.
 */
trait FillsProposalSlot
{
    public static function bootFillsProposalSlot(): void
    {
        static::saving(function (Model $model): void {
            $model->setAttribute('slot_proposal_id', $model->getAttribute('proposal_id') ?? 0);
        });
    }
}
