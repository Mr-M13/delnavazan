<?php
/** Pure unit coverage for Meta WhatsApp booking group naming, retry and message rules. */
namespace {
    require_once dirname(__DIR__) . '/src/Integrations/WhatsAppGroups/WhatsAppGroupPolicy.php';

    use Delnavazan\Platform\Integrations\WhatsAppGroups\WhatsAppGroupPolicy as Policy;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

    // The platform stores no gender column: use an honorific only when the learner supplied one.
    $assert(Policy::subject('Sara', 'Mrs Sara Ahmadi', 'Piano') === 'Student Mrs Sara – Piano', 'A supplied honorific must be preserved once.');
    $assert(Policy::subject('Sara', 'Sara Ahmadi', 'Piano') === 'Student Sara – Piano', 'A missing honorific must not be guessed.');
    $assert(Policy::subject('', 'Mr Reza Karimi', 'Guitar') === 'Student Mr Reza – Guitar', 'An honorific in the full name must supply the first name.');
    $assert(Policy::subject('خانم', 'خانم نگار رضایی', 'سنتور') === 'Student خانم نگار – سنتور', 'Persian honorifics must be preserved.');
    $assert(Policy::subject('', '', '') === 'Student – Lesson', 'Empty identity and instrument must stay neutral.');
    $assert(Policy::subject(str_repeat('A', 200), '', str_repeat('B', 200)) === 'Student '.str_repeat('A', 120), 'The 128-character subject cap must trim the tail.');

    $welcome = Policy::welcomeText('Sara', 'Nima', 'Piano', '2026-12-12', '18:30:00', 'Asia/Tehran', 'https://meet.google.com/abc-defg-hij');
    $assert(str_contains($welcome, '2026-12-12 18:30'), 'The welcome must contain the lesson date and time.');
    $assert(str_contains($welcome, 'Asia/Tehran'), 'The welcome must contain the lesson timezone.');
    $assert(str_contains($welcome, 'https://meet.google.com/abc-defg-hij'), 'The welcome must contain the Google Meet link.');
    $assert(str_contains($welcome, 'Sara') && str_contains($welcome, 'Nima'), 'The welcome must name both participants.');
    $assert(str_contains(Policy::welcomeText('Sara', 'Nima', 'Piano', '2026-12-12', '18:30:00', 'Asia/Tehran', ''), 'Lesson time: 2026-12-12 18:30'), 'A missing Meet link must not remove the lesson time.');
    $assert(!str_contains(Policy::welcomeText('Sara', 'Nima', 'Piano', '', '', '', ''), 'Google Meet:'), 'An absent Meet link must not print an empty label.');
    $assert(Policy::welcomeTemplateParameters('Sara', 'Nima', '2026-12-12', '18:30:00', 'Asia/Tehran', 'https://meet.google.com/abc-defg-hij') === array('Sara', 'Nima', '2026-12-12 18:30 (Asia/Tehran)', 'https://meet.google.com/abc-defg-hij'), 'The approved welcome template must carry the same identity, time and Meet facts in a fixed order.');

    foreach (array(0, 408, 409, 425, 429, 500, 503, 599) as $status) $assert(Policy::retryableHttp($status), 'HTTP '.$status.' must be retryable.');
    foreach (array(200, 400, 401, 403, 404, 422) as $status) $assert(!Policy::retryableHttp($status), 'HTTP '.$status.' must be terminal.');

    $assert(Policy::retryDelay(1) === 60, 'The first retry must wait one minute.');
    $assert(Policy::retryDelay(3) === 240, 'The retry delay must double.');
    $assert(Policy::retryDelay(99) === 3600, 'The retry delay must stay capped at one hour.');
    $assert(Policy::MAX_ATTEMPTS === 5, 'The bounded attempt count must remain five.');
    $assert(Policy::CLAIM_STALE_SECONDS === 600, 'A crashed creation claim must be surfaced after ten minutes without a second create.');

    $assert(Policy::safeError('Graph Error: 123/abc') === 'graph_error_123_abc', 'Provider text must be reduced to a safe stable code.');
    $assert(strlen(Policy::safeError(str_repeat('x', 200))) <= 64, 'A safe error code must never exceed its column width.');
    $assert(Policy::safeError('***') === 'provider_error', 'A code with no safe characters must fall back explicitly.');

    // The Portal renders only the canonical group invite; a stored value is never trusted as-is.
    $assert(Policy::inviteUrl('https://chat.whatsapp.com/AbCdEf123456') === 'https://chat.whatsapp.com/AbCdEf123456', 'A canonical WhatsApp group invite must be rendered.');
    $assert(Policy::inviteUrl('  https://chat.whatsapp.com/AbCdEf123456  ') === 'https://chat.whatsapp.com/AbCdEf123456', 'A surrounding space must not break a valid invite.');
    $assert(Policy::inviteUrl('http://chat.whatsapp.com/AbCdEf123456') === '', 'A plain-http invite must be refused.');
    $assert(Policy::inviteUrl('https://chat.whatsapp.com.evil.example/AbCdEf123456') === '', 'A look-alike host must be refused.');
    $assert(Policy::inviteUrl('https://example.invalid/AbCdEf123456') === '', 'A foreign host must be refused.');
    $assert(Policy::inviteUrl('https://chat.whatsapp.com/short') === '', 'A malformed group code must be refused.');
    $assert(Policy::inviteUrl('https://chat.whatsapp.com/has space') === '', 'A code with whitespace must be refused.');
    $assert(Policy::inviteUrl('') === '', 'An absent invite must stay empty rather than becoming a link.');

    echo "WhatsApp booking groups unit passed\n";
}
