<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\TemplateChangeRequestStatus;
use App\Models\ReportTemplateChangeRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager answers a change request: done, or declined with a reply
 * (Task 1.6). A request already answered is stale. Records
 * `report_template.change_decided`, which tells the person who asked.
 */
final class DecideReportTemplateChange
{
    /**
     * @throws ValidationException when declining without a reply, or the request was already answered
     */
    public function handle(ReportTemplateChangeRequest $request, User $user, TemplateChangeRequestStatus $decision, ?string $reply): ReportTemplateChangeRequest
    {
        $template = $request->template()->firstOrFail();

        Gate::forUser($user)->authorize('manage', $template);

        if ($decision === TemplateChangeRequestStatus::Open) {
            throw ValidationException::withMessages(['decision' => __('template_talk.requests.stale')]);
        }

        $reply = trim((string) $reply);
        $rules = ['string', 'max:1000', $decision === TemplateChangeRequestStatus::Declined ? 'required' : 'nullable'];
        $data = Validator::make(['reply' => $reply], ['reply' => $rules], attributes: ['reply' => __('template_talk.requests.reply_label')])->validate();

        return DB::transaction(function () use ($request, $user, $decision, $data, $template): ReportTemplateChangeRequest {
            $locked = ReportTemplateChangeRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['decision' => __('template_talk.requests.stale')]);
            }

            $locked->forceFill([
                'status' => $decision,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'reply' => $data['reply'] === '' ? null : $data['reply'],
            ])->save();

            $template->recordActivity('report_template.change_decided', properties: [
                'request_id' => $locked->id,
                'requester_id' => $locked->requested_by,
                'decision' => $decision->value,
                ...($locked->reply === null ? [] : ['note' => $locked->reply]),
            ]);

            return $locked;
        });
    }
}
