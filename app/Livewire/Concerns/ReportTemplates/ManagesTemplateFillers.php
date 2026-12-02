<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\ReportTemplates\SaveReportTemplateFillers;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\MonthlyReportPreparers;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The "Who fills the report" fold of a report template's page (Task 1.6): the
 * main person and the people beside them. Only the MEAL Manager edits the
 * list (the action authorizes `manage`); everyone else reads it. The form
 * starts from the stored fillers when the page opens.
 *
 * Used by report-templates/show only. The page provides `$reportTemplateId`.
 *
 * @property int $reportTemplateId
 * @property-read ReportTemplate $reportTemplate  #[Computed] reportTemplate() of ManagesTemplateLines
 * @property-read list<array{id: int, name: string}> $fillerOptions  #[Computed] fillerOptions()
 */
trait ManagesTemplateFillers
{
    public string $mainFillerId = '';

    /** @var list<string> */
    public array $otherFillerIds = [];

    public function mountManagesTemplateFillers(): void
    {
        $this->loadFillerForm();
    }

    /**
     * The people who can be picked: users with an active HR account and an
     * employee who may write reports (MonthlyReportPreparers::FillerPermissions),
     * by name. Only the MEAL Manager's form reads it.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function fillerOptions(): array
    {
        return array_values(MonthlyReportPreparers::whereMayFill(User::query())->withActiveHrAccount()->whereNotNull('employee_id')->get()
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->all());
    }

    public function addFillerRow(): void
    {
        $this->otherFillerIds[] = '';
    }

    public function removeFillerRow(int $index): void
    {
        array_splice($this->otherFillerIds, $index, 1);
    }

    public function saveFillers(): void
    {
        $template = ReportTemplate::query()->findOrFail($this->reportTemplateId);
        $others = array_map(intval(...), array_filter($this->otherFillerIds, fn (string $id): bool => $id !== ''));

        try {
            app(SaveReportTemplateFillers::class)->handle($template, (int) $this->mainFillerId, array_values($others));
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->errors());

            return;
        }

        $this->resetErrorBag();
        $this->loadFillerForm();

        Flux::toast(variant: 'success', text: __('template_talk.fillers.saved'));
    }

    private function loadFillerForm(): void
    {
        $stored = $this->reportTemplate->fillers()->orderBy('id')->get(['user_id', 'is_main']);

        $this->mainFillerId = (string) ($stored->firstWhere('is_main', true)->user_id ?? '');
        $this->otherFillerIds = array_values($stored->where('is_main', false)->map(fn ($filler): string => (string) $filler->user_id)->all());
    }
}
