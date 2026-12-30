<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Automatic settlement found an effective delivery outcome that cannot be proven to have been
 * produced for the exact attempted automatic assessment. Callers must refuse without changing
 * attendance authority or adopting newer delivery truth.
 */
final class CanonicalAttendanceSettlementPredecessorConflictException extends \InvalidArgumentException {}
