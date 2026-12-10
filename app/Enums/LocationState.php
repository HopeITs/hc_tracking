<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasStatusTone;
use App\Enums\Concerns\HasTranslatedLabel;

/**
 * Where a center of a proposal stands today (spec 2026-12-09 §6.2).
 *
 * A center has no lifecycle of its own any more: this is never stored. It is
 * read from facts — the proposal's status and dates, the responsible's answer,
 * MEAL's template confirmation and the center's own joined / stopped dates —
 * by `ProposalLocation::state()`. Labels live in `lang/{locale}/enums.php`
 * under `location_state`.
 */
enum LocationState: string implements HasStatusTone
{
    use HasTranslatedLabel;

    /** The proposal is not approved by the donor (still in the pipeline, or rejected). */
    case NotFunded = 'not_funded';

    /** The responsible refused the appointment; every change is blocked. */
    case Declined = 'declined';

    case WaitingForResponsible = 'waiting_for_responsible';

    case WaitingForTemplate = 'waiting_for_template';

    /** Funded and ready, but its period has not started yet. */
    case NotStarted = 'not_started';

    case Running = 'running';

    /** Stopped before the proposal ended (every HR center, for a row with centers). */
    case Stopped = 'stopped';

    /** The proposal reached final reports or completion, or the period ran out. */
    case Ended = 'ended';

    /**
     * A heroicon that carries the state next to its word, so it is never
     * told by colour alone.
     */
    public function icon(): string
    {
        return match ($this) {
            self::NotFunded => 'document-text',
            self::Declined => 'no-symbol',
            self::WaitingForResponsible => 'user-circle',
            self::WaitingForTemplate => 'clipboard-document-list',
            self::NotStarted => 'calendar',
            self::Running => 'play-circle',
            self::Stopped => 'stop-circle',
            self::Ended => 'check-circle',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::NotFunded, self::NotStarted, self::Ended => StatusTone::Neutral,
            self::WaitingForResponsible, self::WaitingForTemplate => StatusTone::Warn,
            self::Declined => StatusTone::Critical,
            self::Running => StatusTone::Active,
            self::Stopped => StatusTone::Good,
        };
    }

    /**
     * Whether work at the center is still ahead: everything but a stopped or
     * ended center. A rejected proposal's center is answered by
     * `ProposalLocation::isOpen()`, which knows the proposal.
     */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Stopped, self::Ended], true);
    }

    /**
     * The states a center waits in before it runs, for filters and badges.
     *
     * @return list<self>
     */
    public static function waiting(): array
    {
        return [self::WaitingForResponsible, self::WaitingForTemplate];
    }
}
