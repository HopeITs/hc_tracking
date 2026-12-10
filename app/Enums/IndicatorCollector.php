<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasTranslatedLabel;

/**
 * Who collects an Indicator Library entry (`library_indicators.collected_by`).
 *
 * The default for a report template line's `entered_by`, and the default
 * denominator basis of a percentage entry.
 *
 * Values are lower case and casing is part of the value.
 */
enum IndicatorCollector: string
{
    use HasTranslatedLabel;

    case CenterTeam = 'center_team';
    case Meal = 'meal';

    /**
     * The value `center_team` had until 2026-12-10. Stored rows were
     * migrated; older framework files and saved links may still carry it.
     */
    public const LegacyCenterTeam = 'project_team';

    /**
     * All collector values, for validation rules and console prompts.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Every value accepted on input: the current ones plus the legacy
     * `project_team`, which {@see self::tryFromAccepted()} maps to `center_team`.
     *
     * @return array<int, string>
     */
    public static function acceptedValues(): array
    {
        return [...self::values(), self::LegacyCenterTeam];
    }

    /**
     * The case for a value from a file or a link, reading the legacy
     * `project_team` as the center team.
     */
    public static function tryFromAccepted(string $value): ?self
    {
        return self::tryFrom($value === self::LegacyCenterTeam ? self::CenterTeam->value : $value);
    }

    /**
     * The denominator a percentage collected this way uses unless MEAL
     * overrides it: a center team counts against the fixed target
     * beneficiaries, MEAL enters numerator and denominator (D-25).
     */
    public function defaultDenominatorBasis(): DenominatorBasis
    {
        return match ($this) {
            self::CenterTeam => DenominatorBasis::Fixed,
            self::Meal => DenominatorBasis::Entered,
        };
    }
}
