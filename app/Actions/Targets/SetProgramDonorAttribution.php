<?php

declare(strict_types=1);

namespace App\Actions\Targets;

use App\Enums\DonorAttribution;
use App\Models\Program;
use App\Policies\ReportTemplatePolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Set how a program combines one indicator's targets across donors
 * (contracts §12.4, D-40/D-46). Held by the MEAL Manager (ReportTemplatePolicy::buildsTemplates);
 * the change is logged on the program as `program.updated`.
 */
final class SetProgramDonorAttribution
{
    public function handle(Program $program, DonorAttribution $attribution): Program
    {
        $user = Auth::user();

        if ($user === null || ! ReportTemplatePolicy::buildsTemplates($user)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($program, $attribution): Program {
            $locked = Program::query()->whereKey($program->getKey())->lockForUpdate()->firstOrFail();
            $locked->fill(['donor_attribution' => $attribution])->save();

            return $locked;
        });
    }
}
