<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

/**
 * Safe, deterministic evaluator for admin-configured notification conditions.
 *
 * A condition tree is plain JSON authored by an authorised administrator. It can never contain code:
 * the only operations are the allowlisted field/operator/value triples below, evaluated against the
 * typed facts of one published event payload. The evaluator fails closed — an unknown field, an
 * operator that the field's contract does not permit, or an invalid value shape evaluates to `false`
 * instead of throwing into the dispatch path.
 *
 * Shape (two levels, AND/OR between groups and inside each group):
 *   {"op":"all","groups":[{"op":"any","conditions":[{"field":"payment_state","operator":"eq","value":"pending"}]}]}
 * For authoring convenience a single flat group is accepted:
 *   {"op":"all","conditions":[...]}
 */
final class NotificationConditionEvaluator {
    public const OPS_SCALAR = array('eq', 'neq', 'in', 'not_in');
    public const OPS_NUMBER = array('eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'in', 'not_in');
    public const OPS_PRESENCE = array('exists', 'not_exists');

    /**
     * @param array $tree         decoded condition tree (see class docblock)
     * @param array $fields       allowlist: field => array{type:string,operators:string[]}
     * @param array $facts        flattened typed payload facts (scalars and string-indexed arrays only)
     */
    public static function evaluate(array $tree, array $fields, array $facts): bool {
        if (empty($tree)) return true; // no conditions configured: the rule always fires
        $op = strtolower((string) ($tree['op'] ?? ''));
        if (!in_array($op, array('all', 'any'), true)) return false;
        if (isset($tree['groups']) && is_array($tree['groups'])) {
            $results = array();
            foreach ($tree['groups'] as $group) {
                if (!is_array($group)) return false;
                $results[] = self::evaluateGroup($group, $fields, $facts);
            }
            if ($results === array()) return true;
            return $op === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
        }
        return self::evaluateGroup($tree, $fields, $facts);
    }

    /** @return array<string,string> human-readable reasons for every failing condition */
    public static function failures(array $tree, array $fields, array $facts): array {
        $reasons = array();
        self::collect($tree, $fields, $facts, $reasons, '');
        return $reasons;
    }

    private static function collect(array $tree, array $fields, array $facts, array &$reasons, string $path): bool {
        if (empty($tree)) return true;
        $op = strtolower((string) ($tree['op'] ?? ''));
        if (isset($tree['groups']) && is_array($tree['groups'])) {
            $results = array();
            foreach ($tree['groups'] as $i => $group) {
                if (!is_array($group)) { $reasons[] = $path . 'group[' . $i . '] invalid'; return false; }
                $results[] = self::collect($group, $fields, $facts, $reasons, $path . 'g' . $i . '.');
            }
            if ($results === array()) return true;
            return $op === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
        }
        $ok = self::evaluateGroup($tree, $fields, $facts);
        if (!$ok) {
            foreach ((array) ($tree['conditions'] ?? array()) as $i => $condition) {
                if (!is_array($condition)) { $reasons[] = $path . 'condition[' . $i . '] invalid'; continue; }
                if (!self::condition((array) $condition, $fields, $facts)) {
                    $reasons[] = $path . 'condition[' . $i . '] failed: ' . (string) ($condition['field'] ?? '?')
                        . ' ' . (string) ($condition['operator'] ?? '?') . ' ' . json_encode($condition['value'] ?? null);
                }
            }
        }
        return $ok;
    }

    private static function evaluateGroup(array $group, array $fields, array $facts): bool {
        $op = strtolower((string) ($group['op'] ?? 'all'));
        if (!in_array($op, array('all', 'any'), true)) return false;
        $conditions = (array) ($group['conditions'] ?? array());
        if ($conditions === array()) return true;
        $results = array();
        foreach ($conditions as $condition) {
            if (!is_array($condition)) return false;
            $results[] = self::condition($condition, $fields, $facts);
        }
        return $op === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
    }

    /** @return bool false on any invalid shape: the configured condition never matches by accident. */
    private static function condition(array $condition, array $fields, array $facts): bool {
        $field = (string) ($condition['field'] ?? '');
        $operator = (string) ($condition['operator'] ?? '');
        $value = $condition['value'] ?? null;
        if ($field === '' || $operator === '') return false;
        $contract = $fields[$field] ?? null;
        if (!is_array($contract)) return false;
        $type = (string) ($contract['type'] ?? 'string');
        $allowed = (array) ($contract['operators'] ?? array());
        if (!in_array($operator, $allowed, true)) return false;
        $fact = array_key_exists($field, $facts) ? $facts[$field] : null;

        if ($operator === 'exists') return $fact !== null && $fact !== '';
        if ($operator === 'not_exists') return $fact === null || $fact === '';

        if ($fact === null || $fact === '') return false;

        switch ($type) {
            case 'number':
                if (!is_numeric($fact)) return false;
                return self::numberOp($operator, (float) $fact, $value);
            case 'boolean':
                if (!is_bool($fact)) return false;
                return self::scalarOp($operator, $fact ? 'true' : 'false', $value);
            case 'list':
                if (!is_array($fact)) return false;
                $fact = array_map('strval', $fact);
                return self::scalarOp($operator, $fact, $value);
            default: // string
                if (is_array($fact)) return false;
                return self::scalarOp($operator, (string) $fact, $value);
        }
    }

    private static function numberOp(string $op, float $fact, $value): bool {
        switch ($op) {
            case 'eq': return is_numeric($value) && (float) $value === $fact;
            case 'neq': return !is_numeric($value) || (float) $value !== $fact;
            case 'gt': return is_numeric($value) && $fact > (float) $value;
            case 'gte': return is_numeric($value) && $fact >= (float) $value;
            case 'lt': return is_numeric($value) && $fact < (float) $value;
            case 'lte': return is_numeric($value) && $fact <= (float) $value;
            case 'between':
                return is_array($value) && count($value) === 2 && is_numeric($value[0] ?? null)
                    && is_numeric($value[1] ?? null) && $fact >= (float) $value[0] && $fact <= (float) $value[1];
            case 'in': return is_array($value) && in_array($fact, array_map('floatval', array_values(array_filter($value, 'is_numeric'))), true);
            case 'not_in': return !(is_array($value) && in_array($fact, array_map('floatval', array_values(array_filter($value, 'is_numeric'))), true));
        }
        return false;
    }

    private static function scalarOp(string $op, $fact, $value): bool {
        switch ($op) {
            case 'eq':
                return is_array($fact)
                    ? (is_array($value) && $fact === array_map('strval', array_values($value)))
                    : ((is_scalar($value) || $value === null) && $fact === (string) $value);
            case 'neq':
                return is_array($fact)
                    ? !(is_array($value) && $fact === array_map('strval', array_values($value)))
                    : !((is_scalar($value) || $value === null) && $fact === (string) $value);
            case 'in':
                return is_array($value) && in_array($fact, array_map('strval', array_values($value)), true);
            case 'not_in':
                return is_array($value) && !in_array($fact, array_map('strval', array_values($value)), true);
        }
        return false;
    }

    /**
     * Validate a decoded condition tree against an event's field allowlist. Returns ['ok'=>bool,'errors'=>string[]].
     * Unknown fields or operators are authoring errors, surfaced in the dashboard before saving.
     */
    public static function validate(array $tree, array $fields): array {
        $errors = array();
        if (empty($tree)) return array('ok' => true, 'errors' => array());
        self::validateGroup($tree, $fields, $errors, '');
        return array('ok' => $errors === array(), 'errors' => $errors);
    }

    private static function validateGroup(array $group, array $fields, array &$errors, string $path): void {
        $op = strtolower((string) ($group['op'] ?? ''));
        if (!in_array($op, array('all', 'any'), true)) { $errors[] = $path . 'op must be all or any'; return; }
        if (isset($group['groups'])) {
            if (!is_array($group['groups']) || $group['groups'] === array()) { $errors[] = $path . 'groups must be a non-empty array'; return; }
            foreach ($group['groups'] as $i => $nested) {
                if (!is_array($nested)) { $errors[] = $path . 'groups[' . $i . '] must be an object'; continue; }
                self::validateGroup($nested, $fields, $errors, $path . 'groups[' . $i . '].');
            }
            return;
        }
        $conditions = (array) ($group['conditions'] ?? array());
        if ($conditions === array()) { $errors[] = $path . 'conditions must be a non-empty array'; return; }
        foreach ($conditions as $i => $condition) {
            if (!is_array($condition)) { $errors[] = $path . 'conditions[' . $i . '] must be an object'; continue; }
            $field = (string) ($condition['field'] ?? '');
            $operator = (string) ($condition['operator'] ?? '');
            $contract = $fields[$field] ?? null;
            if ($contract === null) { $errors[] = $path . 'conditions[' . $i . '] unknown field "' . $field . '"'; continue; }
            if (!in_array($operator, (array) ($contract['operators'] ?? array()), true)) {
                $errors[] = $path . 'conditions[' . $i . '] operator "' . $operator . '" not allowed for field "' . $field . '"';
                continue;
            }
            $type = (string) ($contract['type'] ?? 'string');
            $value = $condition['value'] ?? null;
            if (in_array($operator, self::OPS_PRESENCE, true)) {
                if (array_key_exists('value', $condition)) $errors[] = $path . 'conditions[' . $i . '] presence operators take no value';
                continue;
            }
            if ($operator === 'between') {
                if (!is_array($value) || count($value) !== 2 || !is_numeric($value[0] ?? null) || !is_numeric($value[1] ?? null)) {
                    $errors[] = $path . 'conditions[' . $i . '] between requires a [min,max] numeric pair';
                }
                continue;
            }
            if (in_array($operator, array('in', 'not_in'), true)) {
                if (!is_array($value) || $value === array()) $errors[] = $path . 'conditions[' . $i . '] ' . $operator . ' requires a non-empty array value';
                continue;
            }
            if ($type === 'number' && !is_numeric($value)) { $errors[] = $path . 'conditions[' . $i . '] value must be numeric for field "' . $field . '"'; continue; }
            if ($type === 'boolean' && !is_bool($value)) { $errors[] = $path . 'conditions[' . $i . '] value must be true or false for field "' . $field . '"'; continue; }
            if ($type === 'string' && (!is_scalar($value) && $value !== null)) $errors[] = $path . 'conditions[' . $i . '] value must be a string for field "' . $field . '"';
        }
    }
}
