<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\ReportTemplates\SaveReportTemplateFillers;
use App\Actions\ReportTemplates\SaveReportTemplateWatchers;
use App\Actions\ReportTemplates\SetReportTemplateReviewer;
use App\Models\HrEmployee;
use App\Models\MealCoverageAssignment;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Notifications\EmployeeRecipients;
use App\Support\MealCoverage;
use App\Support\MonthlyReportPreparers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The "People" fold of a report template's page (Task 1.6, widened by Rami's
 * notes of 2026-12-04): four kinds of person.
 *
 * - Fills it: the main person (the only one who presses Send) and the people
 *   beside them (report_template_fillers).
 * - Reviews it: the MEAL officer who validates the reports of this place. Set
 *   here, it is the place's own officer (SetReportTemplateReviewer); left
 *   empty, the governorate's officer from Admin → Cities reviews; with none,
 *   reports of the place cannot be sent.
 * - Reads only / Comments only: people who read the template and its
 *   reports and hear about its changes; commenters also write in its
 *   comments (report_template_watchers).
 *
 * Only the MEAL Manager edits, through Edit → Save → Confirm
 * (EditsTemplateSections); everyone else reads. The form starts from what is
 * stored when the page opens and again on Cancel.
 *
 * Used by report-templates/show only. The page provides `$reportTemplateId`.
 *
 * @property int $reportTemplateId
 * @property-read ReportTemplate $reportTemplate  #[Computed] reportTemplate() of ManagesTemplateLines
 * @property-read list<array{id: int, name: string}> $fillerOptions  #[Computed] fillerOptions()
 * @property-read list<array{id: int, name: string}> $reviewerOptions  #[Computed] reviewerOptions()
 * @property-read list<array{id: int, name: string}> $watcherOptions  #[Computed] watcherOptions()
 * @property-read array{name: string|null, source: 'place'|'city'|'none', userId: int|null} $templateReviewer  #[Computed] templateReviewer()
 */
trait ManagesTemplateFillers
{
    /** The kinds of person a row can be added to. */
    private const array PERSON_LISTS = ['fills' => 'otherFillerIds', 'reads' => 'readerIds', 'comments' => 'commenterIds'];

    public string $mainFillerId = '';

    /** @var list<string> */
    public array $otherFillerIds = [];

    /** The user who reviews this place; '' leaves it to the governorate's officer. */
    public string $reviewerUserId = '';

    /** @var list<string> */
    public array $readerIds = [];

    /** @var list<string> */
    public array $commenterIds = [];

    public function mountManagesTemplateFillers(): void
    {
        $this->loadFillerForm();
    }

    /**
     * The people who can be picked to fill: users with an active HR account
     * and an employee who may write reports
     * (MonthlyReportPreparers::FillerPermissions), by name. Only the MEAL
     * Manager's form reads it.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function fillerOptions(): array
    {
        return $this->personOptions(MonthlyReportPreparers::whereMayFill(User::query())->withActiveHrAccount()->whereNotNull('employee_id')->get());
    }

    /**
     * The people who can be picked to review: users who approve reports
     * (SetReportTemplateReviewer::eligible), by name.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function reviewerOptions(): array
    {
        return $this->personOptions(SetReportTemplateReviewer::eligible()->get());
    }

    /**
     * The people who can be added to read or comment: any user with an
     * active HR account, by name.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function watcherOptions(): array
    {
        return $this->personOptions(User::query()->withActiveHrAccount()->get());
    }

    /**
     * Who reviews the reports of this place and where that comes from: the
     * place's own officer or the governorate's. With neither, nobody: the
     * MEAL Manager no longer stands in and reports cannot be sent.
     *
     * @return array{name: string|null, source: 'place'|'city'|'none', userId: int|null}
     */
    #[Computed]
    public function templateReviewer(): array
    {
        $place = $this->reportTemplate->place();
        $placeEmployee = $place->isUnset() ? null : MealCoverageAssignment::query()->where('scope_key', 'place:'.$place->key())->value('employee_id');
        $employeeId = MealCoverage::officerForPlace($place);

        if ($employeeId === null) {
            return ['name' => null, 'source' => 'none', 'userId' => null];
        }

        $source = $placeEmployee !== null && (int) $placeEmployee === $employeeId ? 'place' : 'city';
        $userId = app(EmployeeRecipients::class)->usersFor([$employeeId])[$employeeId] ?? null;

        return [
            'name' => HrEmployee::query()->find($employeeId, HrEmployee::NameColumns)?->name,
            'source' => $source,
            'userId' => $userId === null ? null : (int) $userId,
        ];
    }

    public function addFillerRow(): void
    {
        $this->otherFillerIds[] = '';
    }

    public function removeFillerRow(int $index): void
    {
        array_splice($this->otherFillerIds, $index, 1);
    }

    /**
     * Add an empty row to "Also fills it", "Reads only" or "Comments only".
     */
    public function addPersonRow(string $kind): void
    {
        $list = self::PERSON_LISTS[$kind] ?? null;

        if ($list !== null) {
            $this->{$list}[] = '';
        }
    }

    public function removePersonRow(string $kind, int $index): void
    {
        $list = self::PERSON_LISTS[$kind] ?? null;

        if ($list !== null) {
            $rows = $this->{$list};
            array_splice($rows, $index, 1);
            $this->{$list} = $rows;
        }
    }

    /**
     * Write the whole People list (from the confirm dialog of
     * EditsTemplateSections): fillers, the reviewer and the readers, in one
     * transaction so a refusal keeps none of it.
     */
    private function applyTemplateFillers(ReportTemplate $template): bool
    {
        $others = $this->pickedIds($this->otherFillerIds);

        try {
            DB::transaction(function () use ($template, $others): void {
                app(SaveReportTemplateFillers::class)->handle($template, (int) $this->mainFillerId, $others);
                app(SaveReportTemplateWatchers::class)->handle($template, $this->pickedIds($this->readerIds), $this->pickedIds($this->commenterIds));

                if ($this->reviewerUserId !== (string) ($this->templateReviewer['source'] === 'place' ? $this->templateReviewer['userId'] : '')) {
                    app(SetReportTemplateReviewer::class)->handle($template, $this->reviewerUserId === '' ? null : (int) $this->reviewerUserId);
                }
            });
        } catch (ValidationException $exception) {
            $this->setErrorBag(collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [match ($key) {
                'mealEmployeeId', 'mealTargetId' => 'reviewerUserId',
                'otherFillerIds' => $this->unknownOtherFillerKey($others),
                default => $key,
            } => $messages])->all());

            return false;
        }

        $this->resetErrorBag();
        unset($this->templateReviewer);
        $this->loadFillerForm();

        return true;
    }

    /**
     * The select of the first other person who cannot fill the report, so
     * the refusal shows under it.
     *
     * @param  list<int>  $others
     */
    private function unknownOtherFillerKey(array $others): string
    {
        $unknown = SaveReportTemplateFillers::unknownUserIds($others);

        foreach ($this->otherFillerIds as $index => $id) {
            if (in_array((int) $id, $unknown, true)) {
                return 'otherFillerIds.'.$index;
            }
        }

        return 'mainFillerId';
    }

    private function loadFillerForm(): void
    {
        $stored = $this->reportTemplate->fillers()->orderBy('id')->get(['user_id', 'is_main']);
        $watchers = $this->reportTemplate->watchers()->orderBy('id')->get(['user_id', 'can_comment']);
        $reviewer = $this->templateReviewer;

        $this->mainFillerId = (string) ($stored->firstWhere('is_main', true)->user_id ?? '');
        $this->otherFillerIds = array_values($stored->where('is_main', false)->map(fn ($filler): string => (string) $filler->user_id)->all());
        $this->reviewerUserId = $reviewer['source'] === 'place' && $reviewer['userId'] !== null ? (string) $reviewer['userId'] : '';
        $this->readerIds = array_values($watchers->where('can_comment', false)->map(fn ($watcher): string => (string) $watcher->user_id)->all());
        $this->commenterIds = array_values($watchers->where('can_comment', true)->map(fn ($watcher): string => (string) $watcher->user_id)->all());
    }

    /**
     * @param  list<string>  $ids
     * @return list<int>
     */
    private function pickedIds(array $ids): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter($ids, fn (string $id): bool => $id !== ''))));
    }

    /**
     * @param  iterable<User>  $users
     * @return list<array{id: int, name: string}>
     */
    private function personOptions(iterable $users): array
    {
        return array_values(collect($users)
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->all());
    }
}
