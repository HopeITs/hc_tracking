<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\AnnualPlans;

use App\Actions\Cities\AssignMealCoverage;
use App\Enums\MealCoverageScope;
use App\Models\HrEmployee;
use App\Models\MealCoverageAssignment;
use App\Support\MealCoverage;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The MEAL officer of each of the plan's governorates on the MEAL review
 * (user, 2026-12-04): follow-up tasks go to them, so the MEAL Manager sees
 * who gets them and assigns or changes one in place. The rule is the cities
 * page's: AssignMealCoverage writes the governorate's coverage and
 * authorizes itself (MealCoverageAssignmentPolicy::manage).
 *
 * The page provides cityNames() (EditsActivityPlan).
 *
 * @property-read array<int, string> $cityNames  #[Computed] cityNames()
 * @property-read array<int, array{name: string, officer: array{name: string, inactive: bool}|null}> $planOfficers  #[Computed] planOfficers()
 * @property-read bool $canAssignPlanOfficers  #[Computed] canAssignPlanOfficers()
 * @property-read Collection<int, HrEmployee> $planOfficerChoices  #[Computed] planOfficerChoices()
 */
trait AssignsPlanOfficers
{
    /** The governorate whose officer is being picked, or null. */
    public ?int $officerCityId = null;

    public ?string $officerEmployeeId = null;

    /**
     * Each governorate of the plan with its MEAL officer (null when none).
     *
     * @return array<int, array{name: string, officer: array{name: string, inactive: bool}|null}>
     */
    #[Computed]
    public function planOfficers(): array
    {
        $cityIds = array_keys($this->cityNames);
        $coverage = $cityIds === [] ? collect() : MealCoverageAssignment::query()
            ->where('scope_type', MealCoverageScope::City->value)
            ->whereIn('city_id', $cityIds)
            ->pluck('employee_id', 'city_id');
        $employees = $coverage->isEmpty() ? collect() : HrEmployee::query()
            ->whereKey($coverage->values()->unique()->all())
            ->get([...HrEmployee::NameColumns, 'is_active'])
            ->keyBy('id');
        $rows = [];

        foreach ($this->cityNames as $cityId => $cityName) {
            $employeeId = $coverage->get($cityId);
            $employee = $employeeId === null ? null : $employees->get($employeeId);

            $rows[$cityId] = [
                'name' => $cityName,
                'officer' => match (true) {
                    $employeeId === null => null,
                    $employee === null => ['name' => '#'.$employeeId, 'inactive' => true],
                    default => ['name' => $employee->name, 'inactive' => ! $employee->is_active],
                },
            ];
        }

        return $rows;
    }

    #[Computed]
    public function canAssignPlanOfficers(): bool
    {
        return Gate::allows('manage', MealCoverageAssignment::class);
    }

    /**
     * The people AssignMealCoverage accepts as an officer, for the picker
     * (read only while it is open): active in HR and able to approve reports,
     * the same short list as the cities page's.
     *
     * @return Collection<int, HrEmployee>
     */
    #[Computed]
    public function planOfficerChoices(): Collection
    {
        $employeeIds = MealCoverage::eligibleOfficerEmployeeIds();

        return $employeeIds === [] ? collect() : HrEmployee::query()
            ->whereKey($employeeIds)
            ->get(HrEmployee::NameColumns)
            ->sortBy('name')
            ->values();
    }

    public function pickPlanOfficer(int $cityId): void
    {
        Gate::authorize('manage', MealCoverageAssignment::class);

        if (! array_key_exists($cityId, $this->cityNames)) {
            return;
        }

        $current = MealCoverageAssignment::query()
            ->where('scope_type', MealCoverageScope::City->value)
            ->where('city_id', $cityId)
            ->value('employee_id');

        $this->resetErrorBag('officerEmployeeId');
        $this->officerCityId = $cityId;
        $this->officerEmployeeId = $current === null ? null : (string) $current;
    }

    public function cancelPlanOfficer(): void
    {
        $this->reset('officerCityId', 'officerEmployeeId');
        $this->resetErrorBag('officerEmployeeId');
    }

    public function savePlanOfficer(AssignMealCoverage $assignMealCoverage): void
    {
        if ($this->officerCityId === null || ! array_key_exists($this->officerCityId, $this->cityNames)) {
            $this->cancelPlanOfficer();

            return;
        }

        $this->validate(
            ['officerEmployeeId' => ['required', 'integer']],
            ['officerEmployeeId.required' => __('cities.choose_an_active_employee'), 'officerEmployeeId.integer' => __('cities.choose_an_active_employee')],
        );

        try {
            $assignMealCoverage->handle(MealCoverageScope::City, $this->officerCityId, (int) $this->officerEmployeeId);
        } catch (ValidationException $exception) {
            $this->addError('officerEmployeeId', (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->cancelPlanOfficer();
        unset($this->planOfficers);

        Flux::toast(variant: 'success', text: __('cities.meal_officer_saved'));
    }
}
