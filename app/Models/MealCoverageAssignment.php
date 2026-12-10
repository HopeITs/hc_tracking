<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\RecordsActivity;
use App\Enums\MealCoverageScope;
use App\Notifications\EmployeeRecipients;
use App\Notifications\TracksActivity;
use App\Support\MealCoverage;
use Carbon\CarbonImmutable;
use Database\Factories\MealCoverageAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The MEAL officer of one governorate (HR city) or of one reporting place
 * (contracts §12.3; the project scope went with `meal_coverages.project_id`, Y-18). Routing reads it through App\Support\MealCoverage; the
 * only writer is App\Actions\Cities\AssignMealCoverage.
 *
 * @property int $id
 * @property MealCoverageScope $scope_type
 * @property int|null $city_id
 * @property int $employee_id
 * @property int|null $assigned_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['scope_type', 'city_id', 'program_id', 'center_id', 'city_wide', 'scope_key', 'employee_id', 'assigned_by'])]
class MealCoverageAssignment extends Model implements TracksActivity
{
    /** @use HasFactory<MealCoverageAssignmentFactory> */
    use HasFactory, RecordsActivity;

    protected $table = 'meal_coverages';

    /**
     * The tracking user who made the assignment.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => MealCoverageScope::class,
            'city_id' => 'integer',
            'program_id' => 'integer',
            'center_id' => 'integer',
            'city_wide' => 'boolean',
            'employee_id' => 'integer',
            'assigned_by' => 'integer',
        ];
    }

    public function activityModule(): string
    {
        return 'cities';
    }

    public function activityLabel(): string
    {
        if ($this->activityAttribute('scope_type') === MealCoverageScope::Place) {
            $program = Program::query()->find($this->activityAttribute('program_id'))?->name;
            $site = $this->activityAttribute('city_wide')
                ? __('cities.meal_field_work')
                : HrCenter::query()->find($this->activityAttribute('center_id'))?->name;

            return implode(' · ', array_filter([$program, $site]));
        }

        return trim((string) HrCity::query()->whereKey($this->activityAttribute('city_id'))->value('name_en'));
    }

    public function activityProgramId(): ?int
    {
        if ($this->activityAttribute('scope_type') === MealCoverageScope::Place) {
            return (int) $this->activityAttribute('program_id');
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function activityEmployeeFields(): array
    {
        return ['employee_id'];
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return ['employee_id' => 'responsible_changed'];
    }

    /**
     * A new officer on a place is always "place_assigned" (D-12a, Y-14).
     */
    protected function activityEventForChange(string $field, mixed $old, mixed $new): ?string
    {
        if ($field !== 'employee_id') {
            return null;
        }

        return $this->activityAttribute('scope_type') === MealCoverageScope::Place ? 'place_assigned' : 'responsible_changed';
    }

    protected function activityCreatedEvent(): string
    {
        return $this->getMorphClass().($this->activityAttribute('scope_type') === MealCoverageScope::Place ? '.place_assigned' : '.assigned');
    }

    /**
     * The new officer's name in both languages, and for a place the
     * governorate officer it overrides (who is told about it).
     *
     * @return array<string, mixed>
     */
    protected function activityProperties(string $event): array
    {
        $employeeId = (int) $this->activityAttribute('employee_id');
        $properties = ['employee_id' => $employeeId, 'employee' => app(EmployeeRecipients::class)->names([$employeeId])[$employeeId] ?? null];

        if ($this->activityAttribute('scope_type') === MealCoverageScope::Place) {
            $properties['governorate_officer_id'] = MealCoverage::officerOfCity((int) $this->activityAttribute('city_id'));
        }

        return $properties;
    }
}
