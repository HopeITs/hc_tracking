<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\UnreadableStoredFile;
use App\Models\Media;
use App\Models\Proposal;
use App\Support\StoredFiles;
use App\Support\UploadName;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProposalFileDownloadController extends Controller
{
    /**
     * Stream a proposal file to the browser.
     *
     * The media row must belong to the proposal in the URL: filed on the
     * proposal, on one of its status notes, or on one of its centers (spec
     * 2026-12-09: a center's files are listed read-only in the proposal's
     * documents). Anything else is a 404, whatever id the URL carries.
     */
    public function __invoke(Proposal $proposal, Media $media): StreamedResponse
    {
        Gate::authorize('view', $proposal);

        $belongsHere = match ($media->mediable_type) {
            'proposal' => $media->mediable_id === $proposal->id,
            'proposal_status_note' => $proposal->statusNotes()->whereKey($media->mediable_id)->exists(),
            'proposal_location' => $proposal->locations()->whereKey($media->mediable_id)->exists(),
            default => false,
        };

        abort_unless($belongsHere, 404);

        abort_if(
            $media->collection->isFundingPaper() && ! auth()->user()->can('funding-agreements.view'),
            403
        );

        abort_unless(Storage::disk($media->disk)->exists($media->path), 404);

        try {
            return StoredFiles::stream($media->disk, $media->path, $media->encryption_key_id, UploadName::clean($media->original_name), $media->type, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (UnreadableStoredFile $exception) {
            throw $exception->forRow('media', $media->id);
        }
    }
}
