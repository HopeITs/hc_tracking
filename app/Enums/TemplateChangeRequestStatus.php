<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasStatusTone;
use App\Enums\Concerns\HasTranslatedLabel;

/**
 * Where a center manager's request to change a report template stands
 * (`report_template_change_requests.status`): waiting for the MEAL Manager,
 * done by them, or declined with a reply.
 *
 * Values are lower case and casing is part of the value.
 */
enum TemplateChangeRequestStatus: string implements HasStatusTone
{
    use HasTranslatedLabel;

    case Open = 'open';
    case Done = 'done';
    case Declined = 'declined';

    /**
     * The shared visual tone for this case; exhaustive, no default arm.
     */
    public function tone(): StatusTone
    {
        return match ($this) {
            self::Open => StatusTone::Warn,
            self::Done => StatusTone::Good,
            self::Declined => StatusTone::Neutral,
        };
    }
}
