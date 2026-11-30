<?php

use Illuminate\Support\Facades\DB;

test('a newly registered risk has not happened yet', function () {
    $id = DB::table('risks')->insertGetId([
        'name' => 'Fuel supply disruption',
        'proposal_location_id' => placeRow()->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $risk = DB::table('risks')->find($id);

    expect((bool) $risk->happened)->toBeFalse()
        ->and($risk->impact)->toBeNull()
        ->and($risk->solution)->toBeNull();
});

test('a realized risk records its impact and solution', function () {
    $id = DB::table('risks')->insertGetId([
        'name' => 'Fuel supply disruption',
        'proposal_location_id' => placeRow()->id,
        'impact' => 'Water trucking contracts lapse for six weeks, affecting 4,200 households.',
        'happened' => true,
        'solution' => 'Switched to a secondary supplier and re-tendered the trucking contract.',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $risk = DB::table('risks')->find($id);

    expect((bool) $risk->happened)->toBeTrue()
        ->and($risk->impact)->toBe('Water trucking contracts lapse for six weeks, affecting 4,200 households.')
        ->and($risk->solution)->toBe('Switched to a secondary supplier and re-tendered the trucking contract.');
});
