<?php
declare(strict_types=1);

use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationRepositoryInterface;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\ConfigurationValidator;

require_once __DIR__ . '/../src/Core/Configuration/ConfigurationCatalogue.php';
require_once __DIR__ . '/../src/Core/Configuration/ConfigurationValidator.php';
require_once __DIR__ . '/../src/Core/Configuration/ConfigurationRepositoryInterface.php';
require_once __DIR__ . '/../src/Core/Configuration/ConfigurationService.php';

function check_true(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Configuration centre unit failed: ' . $message);
    }
}
function expect_code(callable $fn, string $code, string $message): void {
    try {
        $fn();
    } catch (Throwable $error) {
        check_true($error->getMessage() === $code, $message . ' (expected ' . $code . ', got ' . $error->getMessage() . ')');
        return;
    }
    throw new RuntimeException('Configuration centre unit failed: expected exception ' . $code . ' — ' . $message);
}

final class MemoryConfigurationRepository implements ConfigurationRepositoryInterface {
    public array $values = array();
    public array $versions = array();
    public array $drafts = array();
    public array $commands = array();
    public array $audits = array();
    public string $failOnWriteKey = '';
    private int $nextVersionId = 1;

    public function activeRows(): array {
        $out = array();
        foreach ($this->values as $key => $row) $out[$key] = array('value' => $row['value'], 'version' => $row['version']);
        return $out;
    }
    public function draft(string $id): ?array {
        return $this->drafts[$id] ?? null;
    }
    public function saveDraft(string $id, int $ownerId, array $baseVersions, array $changes, string $reason, string $status, string $now): void {
        $existing = $this->drafts[$id] ?? array();
        $this->drafts[$id] = array(
            'id' => $id, 'owner_id' => $ownerId, 'base_versions' => $baseVersions, 'changes' => $changes,
            'reason' => $reason, 'status' => $status, 'updated_at_utc' => $now,
            'created_at_utc' => $existing['created_at_utc'] ?? $now,
        );
    }
    public function transaction(callable $callback) {
        $snapshot = array($this->values, $this->versions, $this->drafts, $this->commands, $this->audits, $this->nextVersionId);
        try {
            return $callback();
        } catch (Throwable $error) {
            [$this->values, $this->versions, $this->drafts, $this->commands, $this->audits, $this->nextVersionId] = $snapshot;
            throw $error;
        }
    }
    public function lockKeys(array $keys): array {
        $out = array();
        foreach ($keys as $key) $out[(string) $key] = (int) ($this->values[$key]['version'] ?? 0);
        return $out;
    }
    public function ownerDraft(int $ownerId): ?array {
        foreach (array_reverse($this->drafts, true) as $id => $draft) {
            if ((int) ($draft['owner_id'] ?? 0) === $ownerId && ($draft['status'] ?? '') === 'draft') return $this->draft((string) $id);
        }
        return null;
    }
    public function writeValues(int $actorId, string $batchId, string $reason, string $now, array $values, bool $force = false): array {
        $written = array();
        foreach ($values as $key => $value) {
            if ($this->failOnWriteKey !== '' && $key === $this->failOnWriteKey) {
                throw new RuntimeException('configuration_value_persistence_failed');
            }
            $current = (int) ($this->values[$key]['version'] ?? 0);
            $previous = $this->values[$key]['value'] ?? null;
            if (!$force && $current > 0 && $previous === $value) {
                $written[$key] = array('previous' => $previous, 'value' => $value, 'version' => $current, 'previous_version' => $current, 'changed' => false);
                continue;
            }
            $version = $current + 1;
            $this->versions[$key][] = array(
                'id' => $this->nextVersionId++, 'config_key' => $key, 'version' => $version,
                'previous' => $previous, 'value' => $value, 'batch_id' => $batchId, 'reason' => $reason,
                'status' => 'published', 'effective_at_utc' => $now, 'modified_at_utc' => $now,
                'published_at_utc' => $now, 'actor_id' => $actorId,
            );
            $this->values[$key] = array('value' => $value, 'version' => $version, 'batch_id' => $batchId);
            if (!empty((ConfigurationCatalogue::all()[$key] ?? array())['sensitive'])) $this->audit('configuration.sensitive_published', (string) $key, $actorId, $batchId, $reason, $now);
            $written[$key] = array('previous' => $previous, 'value' => $value, 'version' => $version, 'previous_version' => $current, 'changed' => true);
        }
        return $written;
    }
    public function command(string $idempotencyKey): ?array {
        return $this->commands[$idempotencyKey] ?? null;
    }
    public function saveCommand(string $idempotencyKey, string $operation, int $actorId, array $result, string $now, ?string $batchId): void {
        $this->commands[$idempotencyKey] = $result;
    }
    public function history(string $key, int $limit = 100): array {
        $rows = array_reverse($this->versions[$key] ?? array());
        return array_slice($rows, 0, $limit);
    }
    public function version(string $key, int $version): ?array {
        foreach ($this->versions[$key] ?? array() as $row) {
            if ((int) $row['version'] === $version) return array('config_key' => $key, 'version' => $version, 'value' => $row['value']);
        }
        return null;
    }
    public function audit(string $event, string $key, int $actorId, ?string $batchId, string $reason, string $now): void {
        $this->audits[] = array('event' => $event, 'key' => $key, 'actor' => $actorId, 'batch' => $batchId, 'reason' => $reason, 'at' => $now);
    }
}

// Catalogue and registry invariants.
$sections = ConfigurationCatalogue::sections();
check_true(count($sections) === 10, 'ten sections');
check_true(array_keys($sections) === array('content', 'notifications', 'appearance', 'policies', 'pricing', 'business_parameters', 'features', 'navigation', 'translations', 'announcements'), 'section order and names');
$registryErrors = ConfigurationValidator::validateRegistry();
check_true($registryErrors === array(), 'registry defaults validate: ' . json_encode($registryErrors));
$all = ConfigurationCatalogue::all();
foreach ($all as $key => $def) {
    check_true(isset($sections[$def['section']]), 'key ' . $key . ' belongs to known section');
    check_true(isset($def['label_en'], $def['label_fa'], $def['description_en'], $def['description_fa'], $def['type'], $def['scope'], $def['effective_behavior']), 'metadata complete for ' . $key);
    check_true(!array_key_exists('dependencies', $def) || is_array($def['dependencies']), 'dependencies array for ' . $key);
}
check_true($all['business.reminder.intro_lead_minutes']['editable'] === true && $all['business.reminder.intro_lead_minutes']['unit'] === 'minutes', 'reminder parameter editable and typed');
check_true($all['business.booking.offer_window']['editable'] === false, 'authority-owned parameter hidden from editing');
check_true($all['appearance.approved_icon']['type'] === 'select' && isset($all['appearance.approved_icon']['options']['none']), 'approved icon select allowlist');
check_true(!isset($all['feature.admin_compact_density']), 'no duplicate density flag');
check_true(!isset($all['home.cta']) && !isset($all['translation.home.cta']), 'no duplicate translation key');

// Validator: safe values.
$hero = ConfigurationValidator::validate('content.home.hero_eyebrow', '  دلنوازان  ');
check_true($hero['ok'] && $hero['value'] === 'دلنوازان', 'text trims and accepts Persian');
$color = ConfigurationValidator::validate('appearance.color.primary', '#AABBCC');
check_true($color['ok'] && $color['value'] === '#aabbcc', 'hex colour normalised');
$integer = ConfigurationValidator::validate('business.reminder.intro_lead_minutes', '120');
check_true($integer['ok'] && $integer['value'] === 120, 'integer accepts validated string');
$bool = ConfigurationValidator::validate('feature.public_announcements', 'on');
check_true($bool['ok'] && $bool['value'] === true, 'boolean parses on');
$url = ConfigurationValidator::validate('content.footer.instagram_url', 'https://www.instagram.com/delnavazan/');
check_true($url['ok'] && $url['value'] === 'https://www.instagram.com/delnavazan/', 'https URL accepted');
$html = ConfigurationValidator::validate('content.home.notice_html', '<p>سلام <strong>دوست</strong> <a href="https://example.com/a?b=1">پیوند</a></p>');
check_true($html['ok'] && str_contains($html['value'], '<strong>دوست</strong>') && str_contains($html['value'], 'href="https://example.com/a?b=1"'), 'safe rich text retained');
check_true($html['ok'] && str_contains($html['value'], 'rel="noopener noreferrer"'), 'external link gets safe rel');

// Validator: injection, malformed input and bounds fail closed.
foreach (array(
    '<script>alert(1)</script>' => 'script tag',
    '<p onclick="alert(1)">x</p>' => 'event handler',
    '<p><a href="javascript:alert(1)">x</a></p>' => 'javascript URL',
    '<iframe src="https://example.com"></iframe>' => 'iframe tag',
    '<p><?php echo 1; ?></p>' => 'PHP tag',
    '<p><img src=x onerror=alert(1)></p>' => 'image handler',
) as $payload => $label) {
    $result = ConfigurationValidator::validate('content.home.notice_html', $payload);
    check_true(!$result['ok'], 'unsafe HTML rejected: ' . $label);
}
foreach (array(
    array('appearance.color.primary', 'red', 'colour keyword'),
    array('appearance.color.primary', '#fff', 'short colour'),
    array('business.reminder.intro_lead_minutes', 4, 'below minimum'),
    array('business.reminder.intro_lead_minutes', 10081, 'above maximum'),
    array('business.reminder.intro_lead_minutes', '12px', 'non numeric'),
    array('appearance.approved_icon', 'custom-svg', 'unapproved icon'),
    array('content.footer.instagram_url', 'javascript:alert(1)', 'javascript URL'),
    array('content.footer.instagram_url', 'https://user:pass@example.com/', 'URL credentials'),
    array('content.home.hero_eyebrow', "bad\x00text", 'control byte'),
    array('content.home.hero_eyebrow', '<b>HTML in text</b>', 'tag in text'),
    array('content.footer.contact_email', 'not-an-email', 'invalid email'),
) as [$key, $value, $label]) {
    $result = ConfigurationValidator::validate($key, $value);
    check_true(!$result['ok'], 'invalid value rejected: ' . $label);
}

// Translation placeholder contract.
$translationKeys = array_values(array_filter(array_keys($all), static fn($key) => str_starts_with($key, 'translation.portal.welcome.')));
check_true(count($translationKeys) === 2, 'welcome translation has fa and en keys');
$faWelcome = 'translation.portal.welcome.fa';
$enWelcome = 'translation.portal.welcome.en';
check_true(str_contains((string) $all[$faWelcome]['default'], '{name}'), 'fa welcome default carries placeholder');
$validTranslation = ConfigurationValidator::validate($faWelcome, 'سلام {name} عزیز');
check_true($validTranslation['ok'], 'matching placeholder accepted');
foreach (array('سلام دوست', 'سلام {{name}}', 'سلام {other}', 'سلام {name', '') as $bad) {
    $result = ConfigurationValidator::validate($faWelcome, $bad);
    check_true(!$result['ok'], 'malformed or mismatched placeholder rejected: ' . $bad);
}
$fallback = $all[$faWelcome]['fallback_key'] ?? '';
check_true($fallback === $enWelcome, 'translation fallback key paired');

// Announcements validation.
$announcement = ConfigurationValidator::validate('announcements.items', array(array(
    'title' => 'تعطیلی نوروز', 'message' => 'کلاس‌ها هفتهٔ آینده برگزار می‌شوند.', 'audience' => 'student',
    'style' => 'info', 'link_label' => 'جزئیات', 'link_url' => 'https://delnavazan.com/faq/',
    'starts_at' => '2026-03-20 10:00', 'ends_at' => '2026-03-27 10:00', 'enabled' => true,
)));
check_true($announcement['ok'] && count($announcement['value']) === 1, 'announcement accepted');
check_true(str_starts_with($announcement['value'][0]['id'], 'ann-'), 'announcement id generated');
check_true($announcement['value'][0]['starts_at'] === '2026-03-20 10:00:00', 'announcement date normalised UTC');
$badWindow = ConfigurationValidator::validate('announcements.items', array(
    array('title' => 'x', 'message' => 'y', 'starts_at' => '2026-03-27 10:00', 'ends_at' => '2026-03-20 10:00'),
));
check_true(!$badWindow['ok'], 'announcement end before start rejected');
foreach (array(
    array(array('title' => '', 'message' => 'y')),
    array(array('title' => 'x', 'message' => '<b>bad</b>')),
    array(array('title' => 'x', 'message' => 'y', 'link_label' => 'click')),
    array(array('title' => 'x', 'message' => 'y', 'link_url' => 'javascript:alert(1)')),
    array(array('title' => 'x', 'message' => 'y', 'unknown' => true)),
    array(array('id' => 'dup', 'title' => 'x', 'message' => 'y'), array('id' => 'dup', 'title' => 'a', 'message' => 'b')),
) as $invalidItems) {
    $result = ConfigurationValidator::validate('announcements.items', $invalidItems);
    check_true(!$result['ok'], 'invalid announcement rejected: ' . json_encode($invalidItems));
}
$many = array();
for ($i = 0; $i < 21; $i++) $many[] = array('title' => 't' . $i, 'message' => 'm' . $i);
$result = ConfigurationValidator::validate('announcements.items', $many);
check_true(!$result['ok'], 'more than 20 announcements rejected');

// Unknown / secret-looking keys rejected, registry unknown sections rejected.
$result = ConfigurationValidator::validate('integration.secret.api_key', 'value');
check_true(!$result['ok'], 'secret-looking key rejected');
$result = ConfigurationValidator::validate('not.a.real.key', 'value');
check_true(!$result['ok'], 'unknown key rejected');
$result = ConfigurationValidator::validate('business.booking.offer_window', 'value');
check_true(!$result['ok'], 'validator rejects read-only metadata');

// Service lifecycle with an in-memory repository.
$repo = new MemoryConfigurationRepository();
$clock = static function () use (&$now) { return $now; };
$now = '2026-12-16 10:00:00';
$logoIds = array(123);
$service = new ConfigurationService($repo, static fn(int $id): bool => in_array($id, $logoIds, true), $clock);
check_true($service->current('content.home.hero_eyebrow') === 'دلنوازان', 'default active value');
check_true(count($service->search('announcement', 'announcements')) >= 1, 'searchable catalogue');
check_true(isset($service->search('رنگ', 'appearance')['appearance.color.primary']), 'search includes Persian labels');
expect_code(static fn() => $service->validateValues(array()), 'configuration_changes_required', 'empty publish set rejected');
expect_code(static fn() => $service->validateValues(array('business.booking.offer_window' => 'x')), 'managed_by_external_authority', 'authority-managed parameter cannot publish');
expect_code(static fn() => $service->validateValues(array('notifications.email_template' => 'x')), 'configuration_key_unknown', 'unknown key rejected');
expect_code(static fn() => $service->publish(array('content.home.hero_eyebrow' => 'تازه'), 7, '', 'idem-reason'), 'publish_reason_required', 'publish requires reason');

// Draft is invisible to active state until published.
$draft = $service->saveDraft(null, 7, array('content.home.hero_eyebrow' => 'پیش‌نویس'), 'آماده‌سازی متن');
$draftId = $draft['id'];
check_true($service->current('content.home.hero_eyebrow') === 'دلنوازان', 'draft does not affect active config');
$preview = $service->previewDraft($draft);
check_true($preview['proposed']['content.home.hero_eyebrow'] === 'پیش‌نویس' && $preview['rows'][0]['changed'] === true, 'preview shows proposed config');
$published = $service->publishDraft($draftId, 7, 'انتشار متن', 'draft-publish-1');
check_true($published['saved'] === 1 && $service->current('content.home.hero_eyebrow') === 'پیش‌نویس', 'draft published to active config');
check_true($service->history('content.home.hero_eyebrow')[0]['version'] === 1, 'version one recorded');
$replay = $service->publishDraft($draftId, 7, 'انتشار متن', 'draft-publish-1');
check_true($replay['batch_id'] === $published['batch_id'] && count($service->history('content.home.hero_eyebrow')) === 1, 'idempotent replay does not create a second version');
expect_code(static fn() => $service->publishDraft($draftId, 7, 'دوباره', 'draft-publish-2'), 'draft_unavailable', 'published draft cannot be republished');

// Discard and ownership.
$otherDraft = $service->saveDraft(null, 8, array('content.home.hero_lead' => 'متن تازه'), 'پیش‌نویس دیگر');
expect_code(static fn() => $service->saveDraft($otherDraft['id'], 7, array('content.home.hero_lead' => 'x'), 'دستکاری'), 'draft_unavailable', 'another administrator cannot overwrite draft');
$service->discardDraft($otherDraft['id'], 8);
expect_code(static fn() => $service->publishDraft($otherDraft['id'], 8, 'انتشار', 'discarded-1'), 'draft_unavailable', 'discarded draft cannot publish');

// Multi-key atomic batch and rollback on storage failure.
$batch = $service->publish(array(
    'content.home.hero_lead' => 'متن معرفی تازه',
    'content.home.story_heading' => 'داستان ما',
), 9, 'به‌روزرسانی متن صفحه اصلی', 'batch-1');
check_true($batch['saved'] === 2 && $batch['rows']['content.home.hero_lead']['version'] === 1 && $batch['rows']['content.home.story_heading']['version'] === 1, 'multi-key publish increments versions atomically');
$histA = $service->history('content.home.hero_lead')[0];
$histB = $service->history('content.home.story_heading')[0];
check_true($histA['batch_id'] === $batch['batch_id'] && $histB['batch_id'] === $batch['batch_id'], 'related keys share one publication batch');
$repo->failOnWriteKey = 'content.home.enrol_heading';
expect_code(static fn() => $service->publish(array('content.home.pricing_heading' => 'x', 'content.home.enrol_heading' => 'y'), 9, 'خطای آزمایشی', 'rollback-1'), 'configuration_value_persistence_failed', 'storage failure aborts batch');
check_true($service->current('content.home.pricing_heading') === $service->catalogue()['content.home.pricing_heading']['default'], 'failed batch rolled back earlier key');
$repo->failOnWriteKey = '';

// Stale draft protection.
$staleDraft = $service->saveDraft(null, 10, array('content.home.faq_heading' => 'پرسش‌ها'), 'پیش‌نویس قدیمی');
$service->publish(array('content.home.faq_heading' => 'پرسش‌های تازه'), 11, 'انتشار همکار', 'concurrent-1', false, array('content.home.faq_heading' => 0));
expect_code(static fn() => $service->publishDraft($staleDraft['id'], 10, 'انتشار دیررس', 'stale-1'), 'stale_configuration_version', 'stale draft refused after concurrent publish');
check_true($service->current('content.home.faq_heading') === 'پرسش‌های تازه', 'stale draft did not overwrite newer value');
expect_code(static fn() => $service->publish(array('content.home.faq_heading' => 'x'), 10, 'r', 'expected-old', false, array('content.home.faq_heading' => 0)), 'stale_configuration_version', 'stale expected version refused');

// Sensitive confirmation and audit.
expect_code(static fn() => $service->publish(array('content.footer.contact_email' => 'hello@example.com'), 12, 'تغییر ایمیل', 'sensitive-1'), 'sensitive_confirmation_required', 'sensitive value requires explicit confirmation');
$sensitive = $service->publish(array('content.footer.contact_email' => 'hello@example.com'), 12, 'تغییر ایمیل', 'sensitive-1', true);
check_true($sensitive['saved'] === 1 && $service->current('content.footer.contact_email') === 'hello@example.com', 'sensitive value publishes with confirmation');
check_true(count(array_filter($repo->audits, static fn($row) => $row['event'] === 'configuration.sensitive_published' && $row['key'] === 'content.footer.contact_email')) === 1, 'sensitive publication audited');

// Logo validation callback.
expect_code(static fn() => $service->publish(array('appearance.logo_attachment_id' => 999), 12, 'لوگو', 'logo-1', true), 'invalid_logo_attachment', 'non-image logo attachment rejected');
$logo = $service->publish(array('appearance.logo_attachment_id' => 123), 12, 'لوگو', 'logo-2', true);
check_true($logo['saved'] === 1 && $service->current('appearance.logo_attachment_id') === 123, 'validated media logo accepted');

// Restore creates a new version and never deletes history.
$v1 = $service->publish(array('feature.public_announcements' => true), 13, 'فعال‌سازی', 'toggle-1')['rows']['feature.public_announcements']['version'];
$v2 = $service->publish(array('feature.public_announcements' => false), 13, 'غیرفعال‌سازی', 'toggle-2')['rows']['feature.public_announcements']['version'];
$restored = $service->restore('feature.public_announcements', $v1, 13, 'بازگردانی', 'restore-1');
check_true($service->current('feature.public_announcements') === true && $restored['rows']['feature.public_announcements']['version'] === 3, 'restore publishes a new version with old value');
$history = $service->history('feature.public_announcements');
check_true(count($history) === 3 && $history[0]['version'] === 3 && $history[1]['version'] === 2 && $history[2]['version'] === 1, 'restore preserves complete history');
check_true($history[0]['previous'] === false && $history[0]['value'] === true && $history[0]['reason'] === 'بازگردانی', 'new version records previous and new value');
$service->publish(array('feature.public_announcements' => false), 13, 'غیرفعال‌سازی دوباره', 'toggle-3');
$defaultRestore = $service->restore('feature.public_announcements', null, 13, 'بازگشت به پیش‌فرض', 'restore-default-1');
check_true($service->current('feature.public_announcements') === true && $defaultRestore['rows']['feature.public_announcements']['version'] === 5 && count($service->history('feature.public_announcements')) === 5, 'default restore appends version 5');
expect_code(static fn() => $service->restore('feature.public_announcements', 999, 13, 'ناموجود', 'restore-missing'), 'configuration_version_not_found', 'unknown version restore rejected');

// Version search and exact history metadata.
$row = $service->history('feature.public_announcements')[0];
foreach (array('config_key', 'version', 'previous', 'value', 'batch_id', 'reason', 'status', 'effective_at_utc', 'modified_at_utc', 'published_at_utc', 'actor_id') as $field) {
    check_true(array_key_exists($field, $row), 'history field present: ' . $field);
}
check_true($service->validateDraftFreshness(array('base_versions' => array('feature.public_announcements' => 5))) === true, 'freshness accepts current base');
check_true($service->validateDraftFreshness(array('base_versions' => array('feature.public_announcements' => 4))) === false, 'freshness rejects old base');

// Reminder interval and navigation/feature runtime shape sanity via catalogue defaults.
check_true($service->current('business.reminder.intro_lead_minutes') === 1440 && $service->current('business.reminder.lesson_lead_minutes') === 1440, 'default reminder intervals preserve 24h');
check_true($service->current('navigation.admin.configuration.label') === 'Configuration Centre', 'configuration navigation label editable with default');
check_true($service->current('appearance.dashboard.density') === 'comfortable', 'default dashboard density preserved');


// Review regression: invalid value preserves the validator error code.
$validation_failed = false;
try {
    $service->validateValues(array('appearance.color.primary' => 'not-a-color'));
} catch (Throwable $error) {
    $validation_failed = $error->getMessage() !== '' && $error->getMessage() !== 'configuration_invalid';
}
check_true($validation_failed, 'invalid configuration value keeps a specific validation error');

// Review regression: restoring an already-active value still appends a new audited version.
$p1 = $service->publish(array('feature.dashboard_instructions' => false), 20, 'restore regression base', 'restore-reg-base');
$before_history = count($service->history('feature.dashboard_instructions'));
$r = $service->restore('feature.dashboard_instructions', $p1['rows']['feature.dashboard_instructions']['version'], 20, 'restore same active value', 'restore-reg-same');
$after_history = count($service->history('feature.dashboard_instructions'));
check_true($after_history === $before_history + 1, 'restore of an already-active value appends a new version');
check_true(!empty($r['restored_to_version']), 'restore reports restored version');

// Review regression: idempotency keys are scoped to operation/actor/payload, so a different payload is not silently replayed.
$a1 = $service->publish(array('feature.public_announcements' => false), 20, 'scoped key first', 'same-raw-key');
$a2 = $service->publish(array('feature.public_announcements' => true), 20, 'scoped key second payload', 'same-raw-key');
check_true(($a2['rows']['feature.public_announcements']['value'] ?? null) === true, 'same raw key with different payload applies new payload');
check_true(count($service->history('feature.public_announcements')) >= 2, 'scoped idempotency retains immutable history');

require __DIR__ . '/configuration-rest-controller-unit.php';

echo "Configuration centre unit: PASS\n";
