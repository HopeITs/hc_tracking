<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\Centers\ManagesCenterForm;
use App\Livewire\Concerns\Centers\ReadsCenters;
use Livewire\Component;

/**
 * Stands in for centers/index, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the Centers traits are never
 * analysed. It declares the page's own members the traits read. Never
 * instantiated.
 */
abstract class CentersIndexPageHost extends Component
{
    use ManagesCenterForm;
    use ReadsCenters;

    public string $search = '';

    public string $state = '';

    public string $program = '';

    public string $city = '';

    public string $proposal = '';

    public string $responsible = '';

    public bool $mine = false;

    public int $shown = self::CenterPageSize;
}
