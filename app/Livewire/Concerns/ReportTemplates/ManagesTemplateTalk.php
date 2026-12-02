<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\ReportTemplates\CommentOnReportTemplate;
use App\Actions\ReportTemplates\DecideReportTemplateChange;
use App\Actions\ReportTemplates\RequestReportTemplateChange;
use App\Enums\TemplateChangeRequestStatus;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\ReportTemplateComment;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The "Requests and comments" fold of a report template's page (Task 1.6): a
 * center manager asks the MEAL Manager for a change, the MEAL Manager marks it
 * done or declines it with a reply, and the program manager comments. The
 * actions authorize (`requestChange`, `manage`, `comment`); every request is
 * loaded through the page's own template, so another template's request is
 * never reachable by id.
 *
 * Used by report-templates/show only. The page provides `$reportTemplateId`.
 *
 * @property int $reportTemplateId
 * @property-read ReportTemplate $reportTemplate  #[Computed] reportTemplate() of ManagesTemplateLines
 * @property-read Collection<int, ReportTemplateChangeRequest> $talkRequests  #[Computed] talkRequests()
 * @property-read Collection<int, ReportTemplateComment> $talkComments  #[Computed] talkComments()
 * @property-read bool $canRequestTemplateChange  #[Computed] canRequestTemplateChange()
 * @property-read bool $canCommentOnTemplate  #[Computed] canCommentOnTemplate()
 */
trait ManagesTemplateTalk
{
    public string $changeRequestBody = '';

    public string $changeRequestReason = '';

    public string $commentBody = '';

    /** @var array<int|string, string> reply typed for each request, by request id */
    public array $changeReplies = [];

    /**
     * Newest first, with who asked and who answered.
     *
     * @return Collection<int, ReportTemplateChangeRequest>
     */
    #[Computed]
    public function talkRequests(): Collection
    {
        return $this->reportTemplate->changeRequests()->with(['requester', 'decider'])->latest('id')->get();
    }

    /**
     * Oldest first, so the thread reads top to bottom.
     *
     * @return Collection<int, ReportTemplateComment>
     */
    #[Computed]
    public function talkComments(): Collection
    {
        return $this->reportTemplate->comments()->with('author')->orderBy('id')->get();
    }

    #[Computed]
    public function canRequestTemplateChange(): bool
    {
        return Auth::user()?->can('requestChange', $this->reportTemplate) ?? false;
    }

    #[Computed]
    public function canCommentOnTemplate(): bool
    {
        return Auth::user()?->can('comment', $this->reportTemplate) ?? false;
    }

    public function sendChangeRequest(): void
    {
        $template = ReportTemplate::query()->findOrFail($this->reportTemplateId);

        try {
            app(RequestReportTemplateChange::class)->handle($template, $this->talkUser(), $this->changeRequestBody, $this->changeRequestReason);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->errors());

            return;
        }

        $this->reset('changeRequestBody', 'changeRequestReason');
        $this->resetErrorBag();
        $this->forgetTalk();

        Flux::toast(variant: 'success', text: __('template_talk.requests.sent'));
    }

    public function markChangeDone(int $requestId): void
    {
        $this->decideChange($requestId, TemplateChangeRequestStatus::Done);
    }

    public function declineChange(int $requestId): void
    {
        $this->decideChange($requestId, TemplateChangeRequestStatus::Declined);
    }

    public function sendComment(): void
    {
        $template = ReportTemplate::query()->findOrFail($this->reportTemplateId);

        try {
            app(CommentOnReportTemplate::class)->handle($template, $this->talkUser(), $this->commentBody);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->errors());

            return;
        }

        $this->reset('commentBody');
        $this->resetErrorBag();
        $this->forgetTalk();

        Flux::toast(variant: 'success', text: __('template_talk.comments.sent'));
    }

    private function decideChange(int $requestId, TemplateChangeRequestStatus $decision): void
    {
        $template = ReportTemplate::query()->findOrFail($this->reportTemplateId);
        $request = $template->changeRequests()->findOrFail($requestId);

        try {
            app(DecideReportTemplateChange::class)->handle($request, $this->talkUser(), $decision, $this->changeReplies[$requestId] ?? null);
        } catch (ValidationException $exception) {
            if ($exception->validator->errors()->has('reply')) {
                $this->addError('changeReplies.'.$requestId, $exception->validator->errors()->first('reply'));

                return;
            }

            $this->forgetTalk();
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        }

        unset($this->changeReplies[$requestId]);
        $this->resetErrorBag();
        $this->forgetTalk();

        Flux::toast(variant: 'success', text: __('template_talk.requests.decided'));
    }

    private function talkUser(): User
    {
        return Auth::user() ?? abort(403);
    }

    private function forgetTalk(): void
    {
        unset($this->talkRequests, $this->talkComments);
    }
}
