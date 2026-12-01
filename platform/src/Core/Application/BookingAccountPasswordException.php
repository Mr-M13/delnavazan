<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The password typed into the public booking form does not meet the published shape.
 *
 * This is a fixable form error, never a credential failure: it is raised before any account lookup,
 * carries no email or password material, and is not counted against the per-email login throttle.
 */
final class BookingAccountPasswordException extends \InvalidArgumentException {
    public const TOO_SHORT = 'too_short';
    public const TOO_LONG = 'too_long';
    public const MISMATCH = 'mismatch';

    private string $reason;

    public function __construct( string $reason ) {
        parent::__construct( 'Booking account password rejected: ' . $reason );
        $this->reason = $reason;
    }

    public function reasonCode(): string {
        return $this->reason;
    }
}
