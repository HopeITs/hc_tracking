<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\Desk\SendNudge;
use App\Actions\ReportTemplates\BringBackReportTemplateLine;
use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\ReportTemplates\RetireReportTemplateLine;
use App\Actions\ReportTemplates\SaveReportTemplateLine;
use App\Enums\DenominatorBasis;
use App\Enums\IndicatorCollector;
use App\Enums\LineSchedule;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Models\ActivitySchedule;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\User;
use App\Support\Reporting\TemplateDirectory;
use App\Support\ReportTemplateReader;
use Flux\Flux;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The lines of a report template's own page (Build tab): the lines picked for
 * confirmation, the edit-line dialog, the retire confirmation and the bring
 * back confirmation of a retired line. Every write
 * goes through the T33 actions, which authorize `manage` themselves and load
 * each line through the template (BOLA); this trait only gates the dialogs and
 * turns refusals into translated toasts or field errors. The template is the
 * one the page was opened on (`$reportTemplateId`, locked), never found
 * through a project.
 *
 * It also holds what the questions trait shares: the template itself, who may
 * manage it, the tab's items, and `notifyTemplateChanged()` (Task 1.4:
 * `report_template.changed`, once per save on a confirmed template).
 *
 * Used by report-templates/show only. The page provides `$reportTemplateId`.
 *
 * @phpstan-type TemplateTabItems array{
 *     template: array{id: int, status: ReportTemplateStatus, pendingCount: int, confirmableCount: int, lineCount: int, proposals: list<array{id: int, name: string, number: string|null}>},
 *     groups: list<array{key: string, title: string, code: string|null, lines: list<array{id: int, name: string, code: string|null, target: string|null, status: ReportTemplateLineStatus, schedule: LineSchedule, scheduleLabel: string, scheduleMonths: list<int>, onceAfterMonths: int|null, enteredBy: IndicatorCollector, window: string, fixedDenominator: int|null, denominatorBasis: DenominatorBasis|null, denominatorLabel: string|null, updatedAt: string, unlinked: bool, needsMonths: bool, missingFixedDenominator: bool, missingDenominatorBasis: bool, confirmable: bool}>, unlinkedTargets: list<array{id: int, name: string, code: string|null, target: string|null}>}>,
 *     questions: list<array{id: int, text: string, textAr: string, textEn: string|null, frequency: NarrativeQuestionFrequency, isActive: bool, fromBank: bool, hasAnswers: bool, position: int, updatedAt: string}>
 * }
 *
 * @property int $reportTemplateId
 * @property-read ReportTemplate $reportTemplate  #[Computed] reportTemplate()
 * @property-read bool $canManageReportTemplate  #[Computed] canManageReportTemplate()
 * @property-read list<array{reason: string, proposal: Proposal, row: ProposalLocation, awaitingEmployeeId: int|null}> $templateConfirmBlockers  #[Computed] templateConfirmBlockers()
 * @property-read TemplateTabItems|array{} $reportTemplateItems  #[Computed] reportTemplateItems() (ReportTemplateReader::tabItems())
 * @property-read list<User> $templateNotifiables  #[Computed] templateNotifiables()
 */
trait ManagesTemplateLines
{
    /** @var list<int|string> */
    public array $selectedTemplateLineIds = [];

    public bool $showTemplateConfirmModal = false;

    public bool $showTemplateLineModal = false;

    public bool $showRetireTemplateLineModal = false;

    #[Locked]
    public ?int $editingTemplateLineId = null;

    #[Locked]
    public string $templateLineUpdatedAt = '';

    /** The edited line's lineVersionOf() as the dialog read it: an edit made meanwhile is stale even within the same second. */
    #[Locked]
    public string $templateLineVersion = '';

    #[Locked]
    public ?int $retiringTemplateLineId = null;

    public bool $showBringBackTemplateLineModal = false;

    #[Locked]
    public ?int $bringingBackTemplateLineId = null;

    public string $templateLineSchedule = '';

    /** @var list<int|string> */
    public array $templateLineMonths = [];

    public string $templateLineOnceAfter = '';

    public string $templateLineEnteredBy = '';

    public string $templateLineFixedDenominator = '';

    #[Computed]
    public function reportTemplate(): ReportTemplate
    {
        return ReportTemplate::query()->findOrFail($this->reportTemplateId);
    }

    #[Computed]
    public function canManageReportTemplate(): bool
    {
        return Auth::user()?->can('manage', $this->reportTemplate) ?? false;
    }

    /**
     * The places that would refuse a confirmation now, said above the
     * Confirm lines bar (user, 2026-12-04: the refusal only came as a toast
     * after the click).
     *
     * @return list<array{reason: string, proposal: Proposal, row: ProposalLocation, awaitingEmployeeId: int|null}>
     */
    #[Computed]
    public function templateConfirmBlockers(): array
    {
        return app(ConfirmReportTemplate::class)->blockingPlaces($this->reportTemplate);
    }

    /**
     * Remind the responsible a blocked place waits on to accept it (the
     * Desk poke: in-app, once a day per sender and person). Offered only
     * next to a place that waits on its responsible.
     */
    public function remindPlaceResponsible(int $rowId): void
    {
        $this->authorizeTemplate('manage');

        $blocker = collect($this->templateConfirmBlockers)->first(fn (array $blocker): bool => $blocker['row']->id === $rowId && $blocker['awaitingEmployeeId'] !== null);

        if ($blocker === null) {
            return;
        }

        $sent = app(SendNudge::class)->handle(Auth::user(), $blocker['row'], $blocker['awaitingEmployeeId'], __('report_templates.confirm_blocked.remind_note'));
        $name = HrEmployee::query()->find($blocker['awaitingEmployeeId'], HrEmployee::NameColumns)->name ?? '';

        Flux::toast(
            variant: $sent ? 'success' : 'warning',
            text: $sent ? __('report_templates.confirm_blocked.reminded', ['name' => $name]) : __('report_templates.confirm_blocked.not_reminded', ['name' => $name]),
        );
    }

    /**
     * The page's grouped lines and questions (ReportTemplateReader::tabItems()),
     * or nothing when the template is gone.
     *
     * @return TemplateTabItems|array{}
     */
    #[Computed]
    public function reportTemplateItems(): array
    {
        return app(ReportTemplateReader::class)->tabItems($this->reportTemplate) ?? [];
    }

    /**
     * The template's activity calendar (Y-06): read only, with a link to each
     * proposal's own calendar for those who may edit it there. The link also
     * needs the right to open the proposal (MEAL may edit a calendar without
     * holding `proposals.view`).
     *
     * @return array{months: list<array{key: string, label: string}>, groups: list<array{proposal: Proposal, editUrl: string|null, rows: list<array<string, mixed>>}>, multiple: bool}
     */
    #[Computed]
    public function templateCalendar(): array
    {
        $calendar = app(ReportTemplateReader::class)->calendarFor($this->reportTemplate);
        $user = Auth::user();

        $calendar['groups'] = array_map(function (array $group) use ($user): array {
            $mayEdit = $user !== null
                && $user->can('update', [ActivitySchedule::class, $group['proposal']])
                && $user->can('view', $group['proposal']);

            return [...$group, 'editUrl' => $mayEdit ? route('proposals.show', $group['proposal']).'#activity-calendar' : null];
        }, $calendar['groups']);

        return $calendar;
    }

    /**
     * Who is told when the template is confirmed or changed (Q7), for the
     * confirm dialog.
     *
     * @return list<User>
     */
    #[Computed]
    public function templateNotifiables(): array
    {
        return array_values(TemplateDirectory::notifiablesOf($this->reportTemplate)->all());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function templateScheduleOptions(): array
    {
        return array_map(fn (LineSchedule $schedule): array => ['value' => $schedule->value, 'label' => $schedule->label()], LineSchedule::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function templateCollectorOptions(): array
    {
        return array_map(fn (IndicatorCollector $collector): array => ['value' => $collector->value, 'label' => $collector->label()], IndicatorCollector::cases());
    }

    /**
     * Pick every pending line that can be confirmed.
     */
    public function selectAllPendingTemplateLines(): void
    {
        $this->authorizeTemplate('manage');

        $this->selectedTemplateLineIds = $this->confirmableLineIds();
    }

    public function askConfirmReportTemplate(): void
    {
        $this->authorizeTemplate('manage');

        $this->showTemplateConfirmModal = true;
    }

    /**
     * Confirm the selected lines; the first confirmation confirms the template.
     */
    public function confirmReportTemplate(): void
    {
        $template = $this->authorizeTemplate('manage');

        try {
            app(ConfirmReportTemplate::class)->handle($template, array_map(intval(...), $this->selectedTemplateLineIds));
        } catch (ValidationException $exception) {
            $this->showTemplateConfirmModal = false;
            $this->selectedTemplateLineIds = [];
            $this->forgetReportTemplate();
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        } catch (ModelNotFoundException) {
            $this->templateLineMissing();

            return;
        }

        $this->showTemplateConfirmModal = false;
        $this->selectedTemplateLineIds = [];
        $this->forgetReportTemplate();

        Flux::toast(variant: 'success', text: __('report_templates.tab.confirmed'));
    }

    public function openTemplateLineModal(int $lineId): void
    {
        $template = $this->authorizeTemplate('manage');

        try {
            $line = $template->lines()->findOrFail($lineId);
        } catch (ModelNotFoundException) {
            $this->templateLineMissing();

            return;
        }

        $this->resetValidation();
        $this->editingTemplateLineId = $line->id;
        $this->templateLineUpdatedAt = (string) $line->updated_at?->toDateTimeString();
        $this->templateLineVersion = $this->lineVersionOf($line);
        $this->templateLineSchedule = $line->schedule->value;
        $this->templateLineMonths = array_map(fn (mixed $month): string => (string) $month, $line->schedule_months ?? []);
        $this->templateLineOnceAfter = $line->once_after_months === null ? '' : (string) $line->once_after_months;
        $this->templateLineEnteredBy = $line->entered_by->value;
        $this->templateLineFixedDenominator = $line->fixed_denominator === null ? '' : (string) $line->fixed_denominator;
        $this->showTemplateLineModal = true;
    }

    public function saveTemplateLine(): void
    {
        $template = $this->authorizeTemplate('manage');

        if ($this->editingTemplateLineId === null) {
            return;
        }

        $stored = $template->lines()->find($this->editingTemplateLineId);

        if ($stored !== null && ! hash_equals($this->lineVersionOf($stored), $this->templateLineVersion)) {
            $this->closeTemplateLineModal();
            $this->forgetReportTemplate();
            Flux::toast(variant: 'danger', text: __('report_templates.stale'));

            return;
        }

        try {
            $line = app(SaveReportTemplateLine::class)->handle($template, $this->editingTemplateLineId, [
                'schedule' => $this->templateLineSchedule,
                'schedule_months' => array_values(array_filter($this->templateLineMonths, fn (mixed $month): bool => $month !== '')),
                'once_after_months' => $this->templateLineOnceAfter === '' ? null : $this->templateLineOnceAfter,
                'entered_by' => $this->templateLineEnteredBy,
                'fixed_denominator' => $this->templateLineFixedDenominator === '' ? null : $this->templateLineFixedDenominator,
                'expected_updated_at' => $this->templateLineUpdatedAt,
            ]);
        } catch (ValidationException $exception) {
            $this->showLineErrors($exception);

            return;
        } catch (ModelNotFoundException) {
            $this->closeTemplateLineModal();
            $this->templateLineMissing();

            return;
        }

        $this->closeTemplateLineModal();

        if (! $line->wasChanged()) {
            Flux::toast(text: __('report_templates.save.nothing_changed'));

            return;
        }

        $this->notifyTemplateChanged($template, 'line_saved');
        $this->forgetReportTemplate();

        Flux::toast(variant: 'success', text: __('report_templates.tab.saved'));
    }

    public function closeTemplateLineModal(): void
    {
        $this->showTemplateLineModal = false;
        $this->editingTemplateLineId = null;
        $this->templateLineUpdatedAt = '';
        $this->templateLineVersion = '';
        $this->templateLineSchedule = '';
        $this->templateLineMonths = [];
        $this->templateLineOnceAfter = '';
        $this->templateLineEnteredBy = '';
        $this->templateLineFixedDenominator = '';
        $this->resetValidation();
    }

    public function askRetireTemplateLine(int $lineId): void
    {
        $template = $this->authorizeTemplate('manage');

        $line = $template->lines()->whereKey($lineId)->first(['id']);

        if ($line === null) {
            $this->templateLineMissing();

            return;
        }

        $this->retiringTemplateLineId = $line->id;
        $this->showRetireTemplateLineModal = true;
    }

    public function retireTemplateLine(): void
    {
        $template = $this->authorizeTemplate('manage');

        if ($this->retiringTemplateLineId === null) {
            return;
        }

        try {
            app(RetireReportTemplateLine::class)->handle($template, $this->retiringTemplateLineId);
        } catch (ValidationException $exception) {
            $this->showRetireTemplateLineModal = false;
            $this->retiringTemplateLineId = null;
            $this->forgetReportTemplate();
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        } catch (ModelNotFoundException) {
            $this->showRetireTemplateLineModal = false;
            $this->retiringTemplateLineId = null;
            $this->templateLineMissing();

            return;
        }

        $this->showRetireTemplateLineModal = false;
        $this->retiringTemplateLineId = null;
        $this->notifyTemplateChanged($template, 'line_retired');
        $this->forgetReportTemplate();

        Flux::toast(variant: 'success', text: __('report_templates.tab.retired'));
    }

    /**
     * "Bring back" on a retired line: ask first, like Retire.
     */
    public function askBringBackTemplateLine(int $lineId): void
    {
        $template = $this->authorizeTemplate('manage');

        $line = $template->lines()->whereKey($lineId)->first(['id']);

        if ($line === null) {
            $this->templateLineMissing();

            return;
        }

        $this->bringingBackTemplateLineId = $line->id;
        $this->showBringBackTemplateLineModal = true;
    }

    /**
     * Bring the retired line back (from the dialog): it is due again from
     * this month on, and the people of the place are told.
     */
    public function bringBackTemplateLine(): void
    {
        $template = $this->authorizeTemplate('manage');

        if ($this->bringingBackTemplateLineId === null) {
            return;
        }

        $lineId = $this->bringingBackTemplateLineId;
        $this->showBringBackTemplateLineModal = false;
        $this->bringingBackTemplateLineId = null;

        try {
            app(BringBackReportTemplateLine::class)->handle($template, $lineId);
        } catch (ValidationException $exception) {
            $this->forgetReportTemplate();
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        } catch (ModelNotFoundException) {
            $this->templateLineMissing();

            return;
        }

        $this->notifyTemplateChanged($template, 'line_brought_back');
        $this->forgetReportTemplate();

        Flux::toast(variant: 'success', text: __('report_templates.tab.brought_back'));
    }

    /**
     * The confirm dialog's consequence: the first confirmation starts the
     * monthly reports, later ones add lines to reports still in draft.
     */
    public function templateConfirmMessage(): string
    {
        return $this->templateIsConfirmed()
            ? __('report_templates.show.confirm_body_confirmed')
            : __('report_templates.show.confirm_body_pending');
    }

    public function templateIsConfirmed(): bool
    {
        return $this->reportTemplate->status === ReportTemplateStatus::Confirmed;
    }

    /**
     * The template, freshly loaded and authorized for the ability.
     */
    private function authorizeTemplate(string $ability): ReportTemplate
    {
        $template = ReportTemplate::query()->findOrFail($this->reportTemplateId);

        Gate::authorize($ability, $template);

        return $template;
    }

    /**
     * Tell the people of the template's place that a confirmed template
     * changed (`report_template.changed`, Q7): once per save, never for a
     * template still waiting for its first confirmation.
     */
    private function notifyTemplateChanged(ReportTemplate $template, string $change): void
    {
        if ($template->isConfirmed()) {
            $template->recordActivity('report_template.changed', properties: ['change' => $change]);
        }
    }

    /**
     * The line as the edit dialog writes it, with its status and
     * `updated_at`: SaveReportTemplateLine compares `updated_at` to the
     * second only, so the page also compares this.
     */
    private function lineVersionOf(ReportTemplateLine $line): string
    {
        return sha1((string) json_encode([
            $line->updated_at?->format('Y-m-d H:i:s'),
            $line->status->value,
            $line->schedule->value,
            array_map(intval(...), $line->schedule_months ?? []),
            $line->once_after_months,
            $line->entered_by->value,
            $line->fixed_denominator,
        ]));
    }

    /**
     * @return list<int>
     */
    private function confirmableLineIds(): array
    {
        $ids = [];

        foreach ($this->reportTemplateItems['groups'] ?? [] as $group) {
            foreach ($group['lines'] as $line) {
                if ($line['confirmable']) {
                    $ids[] = $line['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * Put the action's messages on the dialog's fields; a stale line closes
     * the dialog and reloads the page.
     */
    private function showLineErrors(ValidationException $exception): void
    {
        $fields = [
            'schedule' => 'templateLineSchedule',
            'schedule_months' => 'templateLineMonths',
            'once_after_months' => 'templateLineOnceAfter',
            'entered_by' => 'templateLineEnteredBy',
            'fixed_denominator' => 'templateLineFixedDenominator',
        ];

        foreach ($exception->errors() as $key => $messages) {
            $field = $fields[explode('.', $key)[0]] ?? null;

            if ($field === null) {
                $this->closeTemplateLineModal();
                $this->forgetReportTemplate();
                Flux::toast(variant: 'danger', text: (string) ($messages[0] ?? __('report_templates.stale')));

                return;
            }

            $this->addError($field, (string) ($messages[0] ?? ''));
        }
    }

    private function templateLineMissing(): void
    {
        $this->showTemplateConfirmModal = false;
        $this->showTemplateLineModal = false;
        $this->selectedTemplateLineIds = [];
        $this->forgetReportTemplate();

        Flux::toast(variant: 'danger', text: __('report_templates.tab.line_missing'));
    }

    private function forgetReportTemplate(): void
    {
        unset($this->reportTemplate, $this->reportTemplateItems, $this->templateCalendar, $this->canManageReportTemplate, $this->templateNotifiables, $this->templateConfirmBlockers);
    }
}
