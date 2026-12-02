<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A center manager asks the MEAL Manager to change a report template, and
 * says why (Task 1.6). Only a location responsible at the template's place
 * who may see it can ask (ReportTemplatePolicy::requestChange). Records
 * `report_template.change_requested`, which tells the MEAL Manager.
 */
final class RequestReportTemplateChange
{
    /**
     * @throws ValidationException when the request or the reason is empty or too long
     */
    public function handle(ReportTemplate $template, User $user, string $body, string $reason): ReportTemplateChangeRequest
    {
        Gate::forUser($user)->authorize('requestChange', $template);

        $data = Validator::make(
            ['changeRequestBody' => trim($body), 'changeRequestReason' => trim($reason)],
            ['changeRequestBody' => ['required', 'string', 'max:1000'], 'changeRequestReason' => ['required', 'string', 'max:1000']],
            attributes: [
                'changeRequestBody' => __('template_talk.requests.body_label'),
                'changeRequestReason' => __('template_talk.requests.reason_label'),
            ],
        )->validate();

        return DB::transaction(function () use ($template, $user, $data): ReportTemplateChangeRequest {
            $request = $template->changeRequests()->create([
                'requested_by' => $user->id,
                'body' => $data['changeRequestBody'],
                'reason' => $data['changeRequestReason'],
            ]);

            $template->recordActivity('report_template.change_requested', properties: [
                'request_id' => $request->id,
                'note' => Str::limit($request->body, 200),
            ]);

            return $request;
        });
    }
}
