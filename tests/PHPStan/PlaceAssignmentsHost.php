<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\RespondsToPlaceAssignments;
use Livewire\Component;

/**
 * Stands in for proposals/show and report-templates/show so PHPStan analyses
 * RespondsToPlaceAssignments. The pages are single-file Livewire components
 * inside Blade, which PHPStan cannot read. Never instantiated.
 */
abstract class PlaceAssignmentsHost extends Component
{
    use RespondsToPlaceAssignments;
}
