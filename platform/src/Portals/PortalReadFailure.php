<?php
namespace Delnavazan\Platform\Portals;

/**
 * A portal read statement failed at the database.
 *
 * It is a service failure, never an object-level refusal: a caller must fail the read closed and
 * must not normalise it into a skipped row or an apparently empty list. The message is a
 * controlled code only, so the exception never carries SQL or a database message.
 */
final class PortalReadFailure extends \RuntimeException {
    public function __construct() {
        parent::__construct('portal_upstream_aggregate_invalid');
    }
}
