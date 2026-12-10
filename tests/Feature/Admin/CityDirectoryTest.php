<?php

use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Livewire;

test('guests are redirected from the city directory', function () {
    $this->get(route('admin.cities.index'))->assertRedirect(route('login'));
});

test('all authenticated roles can view the city directory', function (string $roleName) {
    $user = User::factory()->role($roleName)->create();

    $this->actingAs($user)
        ->get(route('admin.cities.index'))
        ->assertOk()
        ->assertSeeText('Cities')
        ->assertSee(route('admin.cities.index'), false);
})->with([
    'team member' => 'Team Member',
    'manager' => 'Managers',
    'meal' => 'MEAL',
    'admin' => 'Super Admin',
]);

test('the directory lists every hr city in english and arabic, active or not', function () {
    insertHrCity('Damascus', 'دمشق');
    insertHrCity('Tartus', 'طرطوس', isActive: false);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSee('Damascus')
        ->assertSee('دمشق')
        ->assertSee('Tartus')
        ->assertSee(__('cities.hr_closed'));
});

test('the directory searches english and arabic names and clears the search', function () {
    insertHrCity('Damascus', 'دمشق');
    insertHrCity('Aleppo', 'حلب');

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'grid') // the map keeps every city visible; this exercises the grid's own hide-on-search behaviour
        ->set('search', 'Damas')
        ->assertSee('Damascus')
        ->assertDontSee('Aleppo')
        ->set('search', 'حلب')
        ->assertSee('Aleppo')
        ->assertDontSee('Damascus')
        ->call('clearSearch')
        ->assertSet('search', '')
        ->assertSee('Damascus');
});

test('each city shows how many centers run in it', function () {
    $aleppo = insertHrCity('Aleppo');
    insertHrCity('Homs');
    // Y-16 (D-93): the city directory counts the places that run in a city.
    foreach (range(1, 2) as $ignored) {
        placeRowFrom(['city_id' => $aleppo], 'active');
    }

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSee('2 centers')
        ->assertSee('0 centers');
});

test('city names are escaped in the directory', function () {
    $unsafeName = '<script>alert("city")</script>';
    insertHrCity($unsafeName);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSee($unsafeName)
        ->assertDontSee($unsafeName, false);
});

test('the directory offers no way to change hr cities', function () {
    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertDontSee('Add city')
        ->assertDontSee('data-test="create-city-button"', false);
});

test('the summary strip reports the portfolio footprint independent of the search', function () {
    $aleppo = insertHrCity('Aleppo');
    insertHrCity('Homs');
    insertHrCity('Tartus', 'طرطوس', isActive: false);
    placeRowFrom(['city_id' => $aleppo, 'target_beneficiaries' => 500], 'active');
    placeRowFrom(['city_id' => $aleppo, 'target_beneficiaries' => 300], 'closed');

    $component = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('search', 'Homs'); // search narrows the grid, not the portfolio-wide summary

    expect($component->instance()->summary())->toBe([
        'totalCities' => 3,
        'activeCities' => 2,
        'coveredCities' => 1,
        'openCenters' => 1,
        'beneficiaries' => 800,
    ]);
});

test('the directory filters by active status', function () {
    insertHrCity('Damascus');
    insertHrCity('Tartus', 'طرطوس', isActive: false);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'grid') // the map keeps every city visible; this exercises the grid's own hide-on-filter behaviour
        ->set('status', 'active')
        ->assertSee('Damascus')
        ->assertDontSee('Tartus')
        ->set('status', 'inactive')
        ->assertDontSee('Damascus')
        ->assertSee('Tartus')
        ->set('status', '')
        ->assertSee('Damascus')
        ->assertSee('Tartus');
});

test('the directory sorts cities by center count, and old links asking for projects still sort that way', function () {
    $aleppo = insertHrCity('Aleppo');
    $homs = insertHrCity('Homs');
    foreach (range(1, 3) as $ignored) {
        placeRowFrom(['city_id' => $aleppo], 'active');
    }
    placeRowFrom(['city_id' => $homs], 'active');

    $component = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('sort', 'centers');

    expect($component->instance()->cities()->pluck('name')->all())->toBe(['Aleppo', 'Homs']);

    $bookmark = Livewire::withQueryParams(['sort' => 'projects'])
        ->actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSet('sort', 'centers');

    expect($bookmark->instance()->cities()->pluck('name')->all())->toBe(['Aleppo', 'Homs']);
});

test('each city card and map panel links to the Centers page filtered by that city', function () {
    $aleppo = insertHrCity('Aleppo');
    $centersUrl = e(route('centers.index', ['city' => $aleppo]));

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'grid')
        ->assertSeeHtml('href="'.$centersUrl.'"')
        ->assertSeeHtml('aria-label="'.e(__('cities.view_centers_in_name', ['name' => 'Aleppo'])).'"')
        ->assertDontSee('/projects?city=', false)
        ->set('view', 'map')
        ->assertSeeHtml('data-test="map-city-centers-link"')
        ->assertSeeHtml('href="'.$centersUrl.'"');
});

test('the map view plots every city, even one the search would hide in the grid', function () {
    insertHrCity('Aleppo');
    insertHrCity('Homs');

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'map')
        ->set('search', 'Homs')
        ->assertSee('Aleppo') // dimmed on the map, but never removed from it
        ->assertSee('Homs')
        ->assertDontSee('/projects?city=', false);
});

test('a city with no plotted position falls into the "not shown on map" tray', function () {
    insertHrCity('Neverland');

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'map')
        ->assertSee('Neverland')
        ->assertSee(__('cities.not_shown_on_map'));
});

test('the coverage map is the default view', function () {
    insertHrCity('Aleppo');

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSet('view', 'map')
        ->assertSee(__('cities.coverage_map'));
});

test('each governorate shows its meal officer in the grid and on the map, flagging an officer inactive in hr', function (string $view) {
    $aleppo = insertHrCity('Aleppo');
    $homs = insertHrCity('Homs', 'حمص');
    Activity::withoutRecording(function () use ($aleppo, $homs): void {
        MealCoverageAssignment::factory()->forCity($aleppo)->create(['employee_id' => insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Ali')]);
        MealCoverageAssignment::factory()->forCity($homs)->create(['employee_id' => insertHrEmployee(firstNameEn: 'Rami', lastNameEn: 'Saleh', isActive: false)]);
    });

    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::admin.cities')
        ->set('view', $view)
        ->assertSee(__('cities.meal_officer'))
        ->assertSee('Nour Ali')
        ->assertSee('Rami Saleh')
        ->assertSee(__('cities.responsible_inactive'));
})->with(['grid', 'map']);

function cityCoverageTemplate(int $city, string $name): ReportTemplate
{
    $program = Program::factory()->create(['name_en' => $name]);

    return ReportTemplate::factory()->create([
        'city_id' => $city, 'program_id' => $program->id, 'center_id' => null, 'city_wide' => true,
    ]);
}

test('the place officers section shows direct and inherited officers and searches places', function () {
    $aleppo = insertHrCity('Aleppo');
    $own = cityCoverageTemplate($aleppo, 'Wells Of Hope');
    cityCoverageTemplate($aleppo, 'Study Zone');
    Activity::withoutRecording(function () use ($aleppo, $own): void {
        MealCoverageAssignment::factory()->forCity($aleppo)->create(['employee_id' => insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Ali')]);
        MealCoverageAssignment::factory()->forPlace($own->place())->create(['employee_id' => insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Haddad')]);
    });

    Livewire::actingAs(User::factory()->role('MEAL')->create())
        ->test('pages::admin.cities')
        ->assertSee(__('cities.meal_place_officers'))
        ->assertSee('Lina Haddad')
        ->assertSee(__('cities.inherited_from_governorate'))
        ->set('centerSearch', 'Wells')
        ->assertSee('Wells Of Hope')
        ->assertDontSee('Study Zone');
});

test('the meal manager assigns a governorate officer through the modal', function () {
    $aleppo = insertHrCity('Aleppo');
    $officer = tap(insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Ali'), fn (int $id) => userWithRole('MEAL', $id));

    $component = Livewire::actingAs(mealManager())
        ->test('pages::admin.cities')
        ->set('view', 'grid')
        ->assertSeeHtml('data-test="assign-meal-officer-city-'.$aleppo.'"');

    expect(html_entity_decode($component->html(), ENT_QUOTES))->toContain('wire:click="openMealModal('.Js::from('city').', '.Js::from($aleppo).')"');

    $component->call('openMealModal', 'city', $aleppo)
        ->assertSet('showMealModal', true)
        ->set('mealEmployeeId', (string) $officer)
        ->call('saveMealCoverage')
        ->assertHasNoErrors()
        ->assertSet('showMealModal', false)
        ->assertSee('Nour Ali');

    expect(DB::table('meal_coverages')->where('city_id', $aleppo)->value('employee_id'))->toBe($officer);
});

test('the meal manager assigns and reassigns a place officer through the modal', function () {
    $place = cityCoverageTemplate(insertHrCity('Aleppo'), 'Wells Of Hope')->place();
    $officer = tap(insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Haddad'), fn (int $id) => userWithRole('MEAL', $id));
    $next = tap(insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Ali'), fn (int $id) => userWithRole('MEAL', $id));

    $component = Livewire::actingAs(mealManager())
        ->test('pages::admin.cities')
        ->assertSeeHtml('data-test="assign-meal-officer-place-'.$place->key().'"')
        ->call('openMealModal', 'place', $place->key())
        ->set('mealEmployeeId', (string) $officer)
        ->call('saveMealCoverage')->assertHasNoErrors();

    expect(html_entity_decode($component->html(), ENT_QUOTES))->toContain('wire:click="openMealModal('.Js::from('place').', '.Js::from($place->key()).')"');

    $component->call('openMealModal', 'place', $place->key())
        ->assertSet('showMealModal', true)
        ->assertSet('mealEmployeeId', (string) $officer)
        ->set('mealEmployeeId', (string) $next)
        ->call('saveMealCoverage')->assertHasNoErrors();

    expect(DB::table('meal_coverages')->where('scope_key', 'place:'.$place->key())->sole()->employee_id)->toBe($next);
});

test('the modal refuses an employee inactive in hr and warns about a city inactive in hr', function () {
    $tartus = insertHrCity('Tartus', 'طرطوس', isActive: false);

    Livewire::actingAs(mealManager())
        ->test('pages::admin.cities')
        ->call('openMealModal', 'city', $tartus)
        ->assertSee(__('cities.city_inactive_in_hr'))
        ->set('mealEmployeeId', (string) insertHrEmployee(isActive: false))
        ->call('saveMealCoverage')
        ->assertHasErrors(['mealEmployeeId'])
        ->assertSet('showMealModal', true);

    expect(DB::table('meal_coverages')->count())->toBe(0);
});

test('the officer picker offers only active people who can approve reports and warns about the current inactive officer', function () {
    $place = cityCoverageTemplate(insertHrCity('Aleppo'), 'Wells Of Hope')->place();
    $manager = mealManager();
    $current = insertHrEmployee(firstNameEn: 'Former', lastNameEn: 'Officer', isActive: false);
    $inactive = insertHrEmployee(firstNameEn: 'Other', lastNameEn: 'Inactive', isActive: false);
    $eligible = tap(insertHrEmployee(firstNameEn: 'Eligible', lastNameEn: 'Officer'), fn (int $id) => userWithRole('MEAL', $id));
    $cannotApprove = tap(insertHrEmployee(firstNameEn: 'Center', lastNameEn: 'Manager'), fn (int $id) => userWithRole('Managers', $id));
    $withoutAccount = insertHrEmployee(firstNameEn: 'No', lastNameEn: 'Account');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forPlace($place)->create(['employee_id' => $current]));

    Livewire::actingAs($manager)
        ->test('pages::admin.cities')
        ->call('openMealModal', 'place', $place->key())
        ->assertSet('mealEmployeeId', null)
        ->assertSee('Former Officer · '.__('cities.responsible_inactive'))
        ->assertDontSeeHtml('data-option-value="'.$current.'"')
        ->assertDontSeeHtml('data-option-value="'.$inactive.'"')
        ->assertDontSeeHtml('data-option-value="'.$cannotApprove.'"')
        ->assertDontSeeHtml('data-option-value="'.$withoutAccount.'"')
        ->assertSeeHtml('data-option-value="'.$eligible.'"')
        ->set('mealEmployeeId', (string) $eligible)
        ->call('saveMealCoverage')
        ->assertHasNoErrors()
        ->assertSet('showMealModal', false);

    expect(DB::table('meal_coverages')->where('scope_key', 'place:'.$place->key())->sole()->employee_id)->toBe($eligible);
});

test('without the meal manager slot the assign controls are hidden and the actions are forbidden', function () {
    $aleppo = insertHrCity('Aleppo');
    $employeeId = insertHrEmployee();
    holdMealManagerSlot();
    $user = userWithRole('MEAL', $employeeId);
    placeRowFrom(['city_id' => $aleppo], 'active');
    $fresh = fn () => Livewire::actingAs($user)->test('pages::admin.cities')->set('view', 'grid');

    $fresh()->assertDontSeeHtml('data-test="assign-meal-officer-');
    $fresh()->call('openMealModal', 'city', $aleppo)->assertForbidden();
    $fresh()
        ->set('mealScope', 'city')
        ->set('mealTargetId', $aleppo)
        ->set('mealEmployeeId', (string) insertHrEmployee())
        ->call('saveMealCoverage')
        ->assertForbidden();

    expect(DB::table('meal_coverages')->count())->toBe(0);
});

test('meal coverage adds a flat number of queries however many cities and centers have officers', function () {
    $user = User::factory()->role('Team Member')->create();
    $render = function () use ($user): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($user)->test('pages::admin.cities')->set('view', 'grid');

        return $queries;
    };
    $cover = function (): void {
        $cityId = insertHrCity(fake()->unique()->city());
        $template = cityCoverageTemplate($cityId, fake()->unique()->word());
        Activity::withoutRecording(function () use ($cityId, $template): void {
            MealCoverageAssignment::factory()->forCity($cityId)->create();
            MealCoverageAssignment::factory()->forPlace($template->place())->create();
        });
    };

    $cover();
    $render(); // warms the remembered HR lookups and the settings cache
    $few = $render();

    foreach (range(1, 4) as $ignored) {
        $cover();
    }

    // The new programs drop the remembered program names (Program::namesById), one reload that is not per city.
    $render();

    expect($render())->toBe($few);
});

/*
| Page review, 6 Nov 2026: the beneficiary target read "People reached", three
| projects tied to a city HR does not list counted as a covered city yet showed
| nowhere, one of them claimed an officer "inherited from the governorate",
| "Inactive" sat next to running projects, and A–Z put " Al-Hasakah" (a
| leading space in HR) before Aleppo.
*/

test('the beneficiary figure is the target, formatted, never "reached"', function () {
    $aleppo = insertHrCity('Aleppo');
    placeRowFrom(['city_id' => $aleppo, 'target_beneficiaries' => 65750], 'active');

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->assertSeeText(__('cities.beneficiaries_targeted'))
        ->assertSeeText('65,750')
        ->assertDontSeeText('People reached');
});

test('centers whose city HR does not list are counted apart, shown and linked, not lost', function () {
    $aleppo = insertHrCity('Aleppo');
    $missingCityId = $aleppo + 100;
    placeRowFrom(['city_id' => $aleppo], 'active');
    foreach (range(1, 2) as $ignored) {
        placeRowFrom(['city_id' => $missingCityId], 'active');
    }

    $component = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'map');

    expect($component->instance()->summary()['coveredCities'])->toBe(1)
        ->and($component->instance()->unknownCityCenters())->toBe([
            ['cityId' => $missingCityId, 'total' => 2, 'href' => route('centers.index', ['city' => $missingCityId])],
        ]);

    $component->assertSeeHtml('data-unknown-city')
        ->assertSeeHtml('href="'.e(route('centers.index', ['city' => $missingCityId])).'"')
        ->assertSeeText(__('cities.unknown_city'));
});

test('a place with no governorate HR knows says so instead of inheriting', function () {
    $aleppo = insertHrCity('Aleppo');
    cityCoverageTemplate($aleppo + 100, 'Orphan Centre');

    Livewire::actingAs(User::factory()->role('MEAL')->create())
        ->test('pages::admin.cities')
        ->assertSeeText('Orphan Centre')
        ->assertSeeText(__('cities.no_governorate'))
        ->assertDontSeeText(__('cities.inherited_from_governorate'));
});

test('A to Z ignores the spaces HR stores around a city name', function () {
    insertHrCity(' Deir Az-zor', 'دير الزور');
    insertHrCity('Aleppo');
    insertHrCity(' Al-Hasakah', 'الحسكة');

    $names = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'grid')
        ->instance()->cities()->getCollection()->map(fn ($city): string => trim($city->name_en))->all();

    expect($names)->toBe(['Al-Hasakah', 'Aleppo', 'Deir Az-zor']);
});

test('the card badge is one word with the full HR meaning as its tooltip, so the city name keeps its room', function () {
    insertHrCity('Al-Hasakah', 'الحسكة', isActive: false);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('pages::admin.cities')
        ->set('view', 'grid')
        ->assertSeeHtml('title="'.__('cities.hr_closed').'"')
        ->assertSeeText(__('cities.hr_closed_short'))
        ->assertSeeHtml('class="text-base font-bold break-words');
});

test('a Super Admin assigns officers, and others are told who can', function () {
    $aleppo = insertHrCity('Aleppo');
    holdMealManagerSlot(insertHrEmployee(firstNameEn: 'Rami', lastNameEn: 'Osman'));
    placeRowFrom(['city_id' => $aleppo], 'active');
    $admin = userWithRole('Super Admin', insertHrEmployee());

    Livewire::actingAs($admin)->test('pages::admin.cities')->set('view', 'grid')
        ->assertSeeHtml('data-test="assign-meal-officer-city-'.$aleppo.'"')
        ->call('openMealModal', 'city', $aleppo)
        ->set('mealEmployeeId', (string) tap(insertHrEmployee(), fn (int $id) => userWithRole('MEAL', $id)))
        ->call('saveMealCoverage')
        ->assertHasNoErrors();

    expect(DB::table('meal_coverages')->where('city_id', $aleppo)->count())->toBe(1);

    Livewire::actingAs(userWithRole('MEAL', insertHrEmployee()))->test('pages::admin.cities')
        ->assertSeeHtml('data-meal-manager-only')
        ->assertSee(__('cities.meal_manager_only', ['name' => 'Rami Osman']))
        ->assertDontSeeHtml('data-test="assign-meal-officer-');
});

test('while the MEAL Manager seat is vacant any MEAL user assigns officers and the page says so', function () {
    $aleppo = insertHrCity('Aleppo');
    placeRowFrom(['city_id' => $aleppo], 'active');

    Livewire::actingAs(userWithRole('MEAL', insertHrEmployee()))->test('pages::admin.cities')->set('view', 'grid')
        ->assertSeeHtml('data-meal-manager-vacant')
        ->assertSeeHtml('data-test="assign-meal-officer-city-'.$aleppo.'"');

    Livewire::actingAs(userWithRole('Team Member', insertHrEmployee()))->test('pages::admin.cities')->set('view', 'grid')
        ->assertDontSeeHtml('data-test="assign-meal-officer-');
});
