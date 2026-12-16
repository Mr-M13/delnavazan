<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\NotificationSupport;

require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';

/**
 * Teacher contact projection for the rule engine. dzn_teachers remains the contact source of truth.
 *
 * Unlike students there is no teacher consent/guardian authority today and legacy dispatch already
 * emails and texts teachers, so eligibility defaults to opted-in and the same read-only authority
 * filters are honoured when they exist. The returned shape is deliberately identical to the student
 * projection so the transport composition can consume either contact without branching.
 */
final class TeacherNotificationContactReadModel {
    public function recipient(string $audience, string $recipientKind, int $subjectAggregateId): ?array {
        if ($audience !== 'teacher' || $recipientKind !== 'teacher' || $subjectAggregateId < 1) return null;
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_teachers';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,status,email,phone,whatsapp_phone,timezone,locale,wordpress_user_id,archived_at FROM {$table} WHERE id=%d LIMIT 1",
            $subjectAggregateId
        ), ARRAY_A);
        if (!is_array($row) || $row['archived_at'] !== null) return null;

        $email = trim((string) ($row['email'] ?? ''));
        $phone = trim((string) ($row['phone'] ?? ''));
        $wa = trim((string) ($row['whatsapp_phone'] ?? ''));
        $emailEligible = $email !== '' && is_email($email);
        $smsEligible = $phone !== '';
        $waEligible = $wa !== '';

        $route = apply_filters('dzn_notification_teacher_route', null, $subjectAggregateId, $row);
        if (!in_array($route, array('email', 'mobile'), true)) {
            $route = $emailEligible ? 'email' : ($waEligible || $smsEligible ? 'mobile' : null);
        }
        $consent = apply_filters('dzn_notification_teacher_opted_in', true, $subjectAggregateId, $row);
        $smsConsent = apply_filters('dzn_notification_teacher_sms_opted_in', null, $subjectAggregateId, $row);
        $optedIn = $consent === true;
        $smsOptedIn = is_bool($smsConsent) ? $smsConsent : $optedIn;

        $contact = array(
            'route' => $route,
            'email' => $email, 'email_eligible' => $emailEligible,
            'sms' => $phone, 'sms_eligible' => $smsEligible, 'sms_opted_in' => $smsOptedIn,
            'whatsapp' => $wa, 'whatsapp_eligible' => $waEligible,
            'locale' => (string) ($row['locale'] ?: 'fa-IR'),
        );
        $routeResolvable = ($route === 'email' && $emailEligible) || ($route === 'mobile' && ($waEligible || $smsEligible));
        $envelope = $routeResolvable ? NotificationSupport::encryptEnvelope($contact) : null;
        $digestInput = strtolower($email) . '|' . $phone . '|' . $wa;
        return array(
            'resolvable' => $routeResolvable && is_array($envelope),
            'opted_in' => $optedIn,
            'sms_opted_in' => $smsOptedIn,
            'guardian_authority_present' => false,
            'recipient_digest' => hash_hmac('sha256', 'recipient:teacher:' . $subjectAggregateId, NotificationSupport::salt()),
            'contact_digest' => hash_hmac('sha256', 'contact:teacher:' . $digestInput, NotificationSupport::salt()),
            'contact_envelope' => $envelope['envelope'] ?? null,
            'contact_cipher_version' => $envelope['cipher_version'] ?? null,
            'contact_expires_at' => gmdate('Y-m-d H:i:s', time() + 900),
            'timezone' => (string) ($row['timezone'] ?: ''),
            'academy_timezone' => (string) (function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC'),
            'locale' => (string) ($row['locale'] ?: 'fa-IR'),
        );
    }
}
