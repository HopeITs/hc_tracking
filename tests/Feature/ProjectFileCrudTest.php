<?php

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('uploading a valid file creates a media row and writes the file to disk', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $file = validUpload('signed-agreement.pdf', 100);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openCreateFileModal')
        ->set('newFile', $file)
        ->set('fileCategory', MediaCollection::Agreement->value)
        ->set('fileDisplayName', 'Signed agreement')
        ->call('saveFile')
        ->assertHasNoErrors();

    $media = Media::where('mediable_type', 'proposal_location')->where('mediable_id', $row->id)->sole();

    expect($media->collection)->toBe(MediaCollection::Agreement)
        ->and($media->type)->toBe(FileType::Pdf)
        ->and($media->original_name)->toBe('Signed agreement.pdf')
        ->and($media->disk)->toBe('local')
        ->and($media->uploaded_by)->toBe($user->id);

    Storage::disk('local')->assertExists($media->path);
})->skip('Removed with the project page (spec 2026-12-09): adding a file to a center is dropped (decision 8); new files go on the proposal');

test('a display name typed without an extension keeps the uploaded files real extension, so the download filename still opens correctly', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $file = validUpload('photo.jpg', 100);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openCreateFileModal')
        ->set('newFile', $file)
        ->set('fileCategory', MediaCollection::Photo->value)
        ->set('fileDisplayName', 'Site visit')
        ->call('saveFile')
        ->assertHasNoErrors();

    $media = Media::where('mediable_type', 'proposal_location')->where('mediable_id', $row->id)->sole();

    expect($media->original_name)->toBe('Site visit.jpg');
})->skip('Removed with the project page (spec 2026-12-09): adding a file to a center is dropped (decision 8); new files go on the proposal');

test('uploading a file over 5mb is refused on upload and stores no row, disk file or temporary file', function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $file = UploadedFile::fake()->create('too-big.pdf', 5121, 'application/pdf');

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openCreateFileModal')
        ->set('newFile', $file)
        ->assertHasErrors(['newFile' => fn (array $rules, array $messages) => in_array('The file field must not be greater than 5120 kilobytes.', $messages, true)])
        ->assertSet('newFile', null)
        ->set('fileCategory', MediaCollection::Agreement->value)
        ->call('saveFile')
        ->assertHasErrors('newFile');

    expect(Media::where('mediable_type', 'proposal_location')->where('mediable_id', $row->id)->count())->toBe(0)
        ->and(Storage::disk('tmp-for-tests')->allFiles())->toBe([]);
    Storage::disk('local')->assertDirectoryEmpty('media/locations/'.$row->id);
})->skip('Removed with the project page (spec 2026-12-09): adding a file to a center is dropped (decision 8); new files go on the proposal');

test('uploading a file with a disallowed extension is refused on upload and stores no row or temporary file', function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $file = UploadedFile::fake()->create('script.exe', 100, 'application/x-msdownload');

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openCreateFileModal')
        ->set('newFile', $file)
        ->assertHasErrors(['newFile' => fn (array $rules, array $messages) => in_array('The file field must be a file of type: pdf, docx, xlsx, jpg, png.', $messages, true)])
        ->assertSet('newFile', null)
        ->set('fileCategory', MediaCollection::Agreement->value)
        ->call('saveFile')
        ->assertHasErrors('newFile');

    expect(Media::where('mediable_type', 'proposal_location')->where('mediable_id', $row->id)->count())->toBe(0)
        ->and(Storage::disk('tmp-for-tests')->allFiles())->toBe([]);
})->skip('Removed with the project page (spec 2026-12-09): adding a file to a center is dropped (decision 8); new files go on the proposal');

test('editing a file updates its category and display name only', function () {
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $media = Media::factory()->inCollection(MediaCollection::Other)->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'original_name' => 'old-name.pdf',
        'path' => 'media/locations/'.$row->id.'/original-path.pdf',
        'type' => FileType::Pdf,
        'size' => 12345,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openEditFileModal', $media->id)
        ->set('fileCategory', MediaCollection::Mou->value)
        ->set('fileDisplayName', 'New name')
        ->call('saveFile')
        ->assertHasNoErrors();

    $media->refresh();

    expect($media->collection)->toBe(MediaCollection::Mou)
        ->and($media->original_name)->toBe('New name.pdf')
        ->and($media->path)->toBe('media/locations/'.$row->id.'/original-path.pdf')
        ->and($media->disk)->toBe('local')
        ->and($media->size)->toBe(12345);
})->skip('Removed with the project page (spec 2026-12-09): editing a center\'s file is dropped (decision 8); its files are read-only');

test('editing a file with a display name that already carries the right extension does not double it', function () {
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'type' => FileType::Pdf,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openEditFileModal', $media->id)
        ->set('fileCategory', MediaCollection::Other->value)
        ->set('fileDisplayName', 'Already Named.pdf')
        ->call('saveFile')
        ->assertHasNoErrors();

    expect($media->refresh()->original_name)->toBe('Already Named.pdf');
})->skip('Removed with the project page (spec 2026-12-09): editing a center\'s file is dropped (decision 8); its files are read-only');

test('deleting a file removes the media row and the file from disk', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $path = 'media/locations/'.$row->id.'/doomed.pdf';
    Storage::disk('local')->put($path, 'content');
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'path' => $path,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('confirmDeleteFile', $media->id)
        ->call('deleteFile');

    expect(Media::find($media->id))->toBeNull();
    Storage::disk('local')->assertMissing($path);
})->skip('Removed with the project page (spec 2026-12-09): deleting a center\'s file is dropped (decision 8); its files are read-only');

test('a file of a center downloads through the file route of its proposal', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $path = 'media/locations/'.$row->id.'/report.pdf';
    Storage::disk('local')->put($path, 'file contents');
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'path' => $path,
        'original_name' => 'report.pdf',
    ]);

    $this->actingAs($user)
        ->get(route('proposals.files.download', [$row->proposal, $media]))
        ->assertOk()
        ->assertDownload('report.pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('downloading a file of a center stops scripted mass downloads but leaves other users unaffected', function () {
    $this->freezeTime();
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $colleague = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $path = 'media/locations/'.$row->id.'/report.pdf';
    Storage::disk('local')->put($path, 'file contents');
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'path' => $path,
        'original_name' => 'report.pdf',
    ]);

    foreach (range(1, 60) as $attempt) {
        $this->actingAs($user)->get(route('proposals.files.download', [$row->proposal, $media]))->assertOk();
    }

    $this->actingAs($user)
        ->get(route('proposals.files.download', [$row->proposal, $media]))
        ->assertStatus(429);

    $this->actingAs($colleague)
        ->get(route('proposals.files.download', [$row->proposal, $media]))
        ->assertOk();
});

test('downloading a file of a center returns 404 instead of crashing when the media row has no real file on disk', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $row->id,
        'path' => 'media/never-actually-written.pdf',
    ]);

    $this->actingAs($user)
        ->get(route('proposals.files.download', [$row->proposal, $media]))
        ->assertNotFound();
});

test('the file route of a proposal rejects a file of a center of another proposal', function () {
    Storage::fake('local');
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $otherRow = placeRowFrom();
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $otherRow->id,
    ]);

    $this->actingAs($user)
        ->get(route('proposals.files.download', [$row->proposal, $media]))
        ->assertNotFound();
});

test('editing and deleting reject a media id belonging to a different project', function () {
    $user = User::factory()->role('General Manager')->create();
    $row = placeRowFrom();
    $otherRow = placeRowFrom();
    $media = Media::factory()->create([
        'mediable_type' => 'proposal_location',
        'mediable_id' => $otherRow->id,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('openEditFileModal', $media->id)
        ->assertNotFound();

    Livewire::actingAs($user)
        ->test('pages::projects.show', ['project' => $row->slug])
        ->set('tab', 'files')
        ->call('confirmDeleteFile', $media->id)
        ->assertNotFound();

    expect(Media::find($media->id))->not->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): editing and deleting a center\'s file are dropped (decision 8); the proposal route\'s own BOLA case stays above');
