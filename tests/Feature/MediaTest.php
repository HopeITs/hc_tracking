<?php

use App\Enums\FileType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Insert a field-work place of its own proposal and return its id: the owner
 * a file hangs from. Field work, so the raw delete below meets no center row.
 */
function insertMediaOwningRow(): int
{
    return placeRow(['city_wide' => true])->id;
}

test('a new file takes its collection disk and upload date from the column defaults', function () {
    $user = User::factory()->create();

    $media = DB::table('media')->find(insertMedia('proposal_location', insertMediaOwningRow(), $user->id));

    expect($media->collection)->toBe('other')
        ->and($media->disk)->toBe('local')
        ->and($media->uploaded_at)->toBe(now()->toDateString());
});

test('the morph column stores the map key rather than a class name', function () {
    $user = User::factory()->create();

    $media = DB::table('media')->find(insertMedia('proposal_location', insertMediaOwningRow(), $user->id));

    expect($media->mediable_type)->toBe('proposal_location')
        ->and($media->mediable_type)->not->toContain('App\\Models');
});

test('an uploader is not deletable while their files remain', function () {
    $user = User::factory()->create();
    insertMedia('proposal_location', insertMediaOwningRow(), $user->id);

    expect(fn () => DB::table('users')->where('id', $user->id)->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('users', ['id' => $user->id]);
});

test('no foreign key protects the owner id, so a raw delete leaves the file behind', function () {
    $user = User::factory()->create();
    $rowId = insertMediaOwningRow();
    $mediaId = insertMedia('proposal_location', $rowId, $user->id);

    // A query-builder delete fires no model events, so MediaOwnerObserver never
    // runs. mediable_id carries no foreign key — a polymorphic column cannot —
    // so the database cannot stop this either. Documented, not fixed: delete
    // owners through Eloquent.
    DB::table('proposal_locations')->where('id', $rowId)->delete();

    $orphan = DB::table('media')->find($mediaId);

    expect($orphan)->not->toBeNull()
        ->and((int) $orphan->mediable_id)->toBe($rowId);
});

test('a file records its own extension and size', function () {
    $user = User::factory()->create();
    $rowId = insertMediaOwningRow();

    $mediaId = DB::table('media')->insertGetId([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $rowId,
        'path' => 'media/signed-agreement.pdf',
        'original_name' => 'signed-agreement.pdf',
        'type' => FileType::Pdf->value,
        'size' => 2_400_000,
        'uploaded_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $media = DB::table('media')->find($mediaId);

    expect($media->type)->toBe('pdf')
        ->and((int) $media->size)->toBe(2_400_000)
        ->and($media->original_name)->toBe('signed-agreement.pdf');
});
