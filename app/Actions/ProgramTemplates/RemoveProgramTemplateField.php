<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\ProgramTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The MEAL Manager removes an extra field from a program template and the
 * template is marked `has_unapplied_changes`. Running report templates keep
 * their copy until the change is applied to them (ApplyProgramTemplate then
 * marks it removed there).
 */
final class RemoveProgramTemplateField
{
    public function handle(ProgramTemplate $programTemplate, int $fieldId): void
    {
        Gate::authorize('manage', $programTemplate);

        DB::transaction(function () use ($programTemplate, $fieldId): void {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);

            $locked->fields()->whereKey($fieldId)->firstOrFail()->delete();
            $locked->forceFill(['has_unapplied_changes' => true])->save();
            $programTemplate->forceFill(['has_unapplied_changes' => true]);
        });
    }
}
