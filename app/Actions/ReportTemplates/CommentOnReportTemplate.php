<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateComment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The program manager (or the MEAL Manager) leaves a comment on a report
 * template (Task 1.6). Records `report_template.commented`, which tells the
 * MEAL Manager and the program manager (never the author).
 */
final class CommentOnReportTemplate
{
    /**
     * @throws ValidationException when the comment is empty or too long
     */
    public function handle(ReportTemplate $template, User $user, string $body): ReportTemplateComment
    {
        Gate::forUser($user)->authorize('comment', $template);

        $data = Validator::make(
            ['commentBody' => trim($body)],
            ['commentBody' => ['required', 'string', 'max:1000']],
            attributes: ['commentBody' => __('template_talk.comments.body_label')],
        )->validate();

        return DB::transaction(function () use ($template, $user, $data): ReportTemplateComment {
            $comment = $template->comments()->create(['user_id' => $user->id, 'body' => $data['commentBody']]);

            $template->recordActivity('report_template.commented', properties: [
                'comment_id' => $comment->id,
                'note' => Str::limit($comment->body, 200),
            ]);

            return $comment;
        });
    }
}
