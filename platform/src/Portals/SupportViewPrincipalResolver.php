<?php
namespace Delnavazan\Platform\Portals;

/**
 * Read-only principal resolver for an active Support View.
 *
 * It implements the same resolve() contract as the ordinary resolver, but
 * returns the target person's canonical principal regardless of who is signed
 * in. It is only ever constructed from a validated
 * {@see SupportViewSessionService} context, which requires an administrator and
 * a single active principal link.
 */
final class SupportViewPrincipalResolver extends PortalPrincipalResolver {
    public function __construct(
        private int $wordpressUserId,
        private string $kind,
        private int $principalId
    ) {
        if (!in_array($kind, SupportViewSessionService::kinds(), true) || $principalId < 1 || $wordpressUserId < 1) {
            throw new \InvalidArgumentException('portal_principal_unresolved');
        }
    }

    public function wordpressUserId(): int {
        return $this->wordpressUserId;
    }

    public function resolve(string $requiredKind, ?int $studentId = null): array {
        if ($requiredKind !== 'any' && $requiredKind !== $this->kind) {
            throw new \InvalidArgumentException('portal_principal_kind_not_permitted');
        }
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $table = $p . ($this->kind === SupportViewSessionService::KIND_TEACHER ? 'teachers' : 'students');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT uid,reference_code FROM {$table} WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",
            $this->principalId
        ));
        if (!$row || trim((string) ($row->uid ?? '')) === '' || trim((string) ($row->reference_code ?? '')) === '') {
            throw new \InvalidArgumentException('portal_principal_unresolved');
        }
        $linkTable = $p . ($this->kind === SupportViewSessionService::KIND_TEACHER ? 'teacher_principal_links' : 'student_principal_links');
        $linkedAt = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT linked_at FROM {$linkTable} WHERE " . ($this->kind === SupportViewSessionService::KIND_TEACHER ? 'teacher_id' : 'student_id') . "=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL"
            . ($this->kind === SupportViewSessionService::KIND_STUDENT ? ' AND active_slot=1' : '')
            . ' LIMIT 1',
            $this->principalId,
            $this->wordpressUserId
        ));
        if ($linkedAt === '') {
            throw new \InvalidArgumentException('portal_principal_unresolved');
        }
        return array(
            'kind' => $this->kind,
            'id' => $this->principalId,
            'uid' => (string) $row->uid,
            'display_reference' => (string) $row->reference_code,
            'linked_at' => $linkedAt,
        );
    }
}
