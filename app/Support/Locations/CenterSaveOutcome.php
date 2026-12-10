<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Models\ProposalLocation;

/**
 * What saving or deleting a center did: the saved row when the change was
 * applied at once, or the change request it raised on a proposal the donor
 * approved (then `center` is null). A delete carries neither.
 */
final readonly class CenterSaveOutcome
{
    public function __construct(public ?ProposalLocation $center, public ?int $changeRequestId) {}

    /**
     * Whether the change waits in a change request instead of being applied.
     */
    public function wasRequested(): bool
    {
        return $this->changeRequestId !== null;
    }
}
