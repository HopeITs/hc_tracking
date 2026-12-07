<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\AnnualPlans\AssignsPlanOfficers;
use Livewire\Component;

/**
 * Stands in for annual-plans/plan so PHPStan analyses AssignsPlanOfficers.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read. The trait reads the page's cityNames() computed
 * value, declared on the trait. Never instantiated.
 */
abstract class AnnualPlanOfficersHost extends Component
{
    use AssignsPlanOfficers;
}
