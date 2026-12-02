<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\ProgramTemplate;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager creates a program template (a program and a name) or
 * renames one. A new template starts empty; its indicators and questions
 * are chosen through UpdateProgramTemplateChoices.
 */
final class SaveProgramTemplate
{
    /**
     * @param  array{name?: ?string, program_id?: int|string|null}  $input
     *
     * @throws ValidationException
     */
    public function handle(?ProgramTemplate $programTemplate, array $input): ProgramTemplate
    {
        Gate::authorize('manage', $programTemplate ?? ProgramTemplate::class);

        $name = is_string($input['name'] ?? null) ? trim($input['name']) : null;

        if ($programTemplate === null) {
            /** @var array{name: string, program_id: int} $validated */
            $validated = Validator::make(
                ['name' => $name, 'program_id' => $input['program_id'] ?? null],
                [
                    'name' => ['required', 'string', 'max:150'],
                    'program_id' => ['required', 'integer', 'exists:programs,id'],
                ],
                $this->messages(),
            )->validate();

            return ProgramTemplate::query()->create($validated);
        }

        /** @var array{name: string} $validated */
        $validated = Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:150']], $this->messages())->validate();

        $programTemplate->update($validated);

        return $programTemplate;
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'name.required' => __('program_templates.enter_name'),
            'name.max' => __('program_templates.name_too_long'),
            'program_id.required' => __('program_templates.choose_program'),
            'program_id.exists' => __('program_templates.choose_program'),
        ];
    }
}
