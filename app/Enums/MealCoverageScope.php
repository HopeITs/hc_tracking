<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a MEAL coverage row covers (`meal_coverages.scope_type`).
 */
enum MealCoverageScope: string
{
    /** Every center of a governorate (HR city). */
    case City = 'city';

    /**
     * One reporting place (a program at a center, or its field work across
     * the governorate), overriding its governorate's officer. It replaced the
     * old one-project scope (Y-14); no stored row uses that value any more.
     */
    case Place = 'place';
}
