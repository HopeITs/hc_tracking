<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasTranslatedLabel;

/**
 * What kind of answer an extra field of a report template takes
 * (`report_template_fields.type`, `program_template_fields.type`).
 */
enum ExtraFieldType: string
{
    use HasTranslatedLabel;

    case Number = 'number';
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Date = 'date';
    case YesNo = 'yes_no';
    case Choice = 'choice';

    /**
     * All type values, for validation rules.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
