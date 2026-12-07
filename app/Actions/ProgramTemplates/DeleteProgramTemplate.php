<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\ProgramTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager deletes a program template from the Library, with its
 * indicator and question choices, extra fields and file kinds. Refused while
 * a report template was built from it, and for the last template of its
 * program (the wizard always needs one to start from).
 */
final class DeleteProgramTemplate
{
    public function handle(ProgramTemplate $programTemplate): void
    {
        Gate::authorize('manage', $programTemplate);

        DB::transaction(function () use ($programTemplate): void {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);

            ProgramTemplate::query()->where('program_id', $locked->program_id)->lockForUpdate()->get();

            if ($reason = self::refusal($locked)) {
                throw ValidationException::withMessages(['programTemplate' => $reason]);
            }

            $locked->delete();
        });
    }

    /**
     * Why the template cannot be deleted, or null when it can.
     */
    public static function refusal(ProgramTemplate $programTemplate): ?string
    {
        if ($programTemplate->reportTemplates()->exists()) {
            return __('program_templates.show.delete_blocked_used');
        }

        if (! ProgramTemplate::query()->where('program_id', $programTemplate->program_id)->whereKeyNot($programTemplate->id)->exists()) {
            return __('program_templates.show.delete_blocked_last');
        }

        return null;
    }
}
