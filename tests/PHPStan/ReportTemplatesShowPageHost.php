<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\ReportTemplates\EditsTemplateSections;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateFillers;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateLines;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateQuestions;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateSettings;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateTalk;
use App\Livewire\Concerns\ReportTemplates\ShowsTemplateTabs;
use Livewire\Component;

/**
 * Stands in for report-templates/show, with the traits that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the traits are never analysed.
 * It declares the page's own members the traits read. Never instantiated.
 */
abstract class ReportTemplatesShowPageHost extends Component
{
    use EditsTemplateSections;
    use ManagesTemplateFillers;
    use ManagesTemplateLines;
    use ManagesTemplateQuestions;
    use ManagesTemplateSettings;
    use ManagesTemplateTalk;
    use ShowsTemplateTabs;

    public int $reportTemplateId;

    /**
     * The page's header facts, read by the preview tab.
     *
     * @return array{governorate: string|null, program: string|null, programManager: string|null, location: string|null, fillers: list<string>, mealOfficer: string|null}
     */
    public function templateFacts(): array
    {
        return ['governorate' => null, 'program' => null, 'programManager' => null, 'location' => null, 'fillers' => [], 'mealOfficer' => null];
    }
}
