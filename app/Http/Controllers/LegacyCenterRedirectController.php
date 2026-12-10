<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Locations\LocationRedirects;
use Illuminate\Http\RedirectResponse;

/**
 * Old links to a center page (`/projects/{slug}`) and to its files keep
 * working after the page is gone (spec 2026-12-09 §6.4): a 301 to the
 * center's card on its proposal, or to the file on the proposal, which
 * authorizes as usual. An unknown slug is a 404.
 */
final class LegacyCenterRedirectController extends Controller
{
    public function __construct(private LocationRedirects $redirects) {}

    public function show(string $slug): RedirectResponse
    {
        $row = $this->redirects->rowForSlug($slug) ?? abort(404);

        return redirect()->to($row->url(), 301);
    }

    public function file(string $slug, int $media): RedirectResponse
    {
        $row = $this->redirects->rowForSlug($slug) ?? abort(404);
        $row->loadMissing('proposal');

        return redirect()->route('proposals.files.download', [$row->proposal, $media], 301);
    }
}
