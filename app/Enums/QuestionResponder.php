<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasTranslatedLabel;

/**
 * Who writes the answer to a narrative question (`answered_by` on the bank
 * and on a template's questions): the center's preparer while the report is
 * a draft, or the governorate MEAL officer after the report is sent.
 *
 * Values are lower case and casing is part of the value.
 */
enum QuestionResponder: string
{
    use HasTranslatedLabel;

    case Center = 'center';
    case Meal = 'meal';

    /**
     * All responder values, for validation rules.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
