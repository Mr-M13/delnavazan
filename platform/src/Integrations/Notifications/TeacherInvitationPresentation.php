<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/** Editable, validated copy for the bounded one-time invitation delivery adapter. */
final class TeacherInvitationPresentation {
    public const SUBJECT = 'دعوت به پنل مدرس دلنوازان';
    public const BODY = "درود،\n\nبرای شروع همکاری در پنل مدرس دلنوازان، کد یک‌بارمصرف زیر را کامل کپی کنید:\n\n{{invitation_code}}\n\nسپس صفحهٔ امن دعوت را باز کنید و کد را در کادر «کد دعوت» بچسبانید:\n{{claim_url}}\n\nاین کد فقط یک‌بار قابل استفاده است، تا ۷ روز اعتبار دارد و نباید با دیگران به اشتراک گذاشته شود. اگر منتظر این دعوت نبودید، این پیام را نادیده بگیرید.\n\nبا احترام،\nگروه دلنوازان";
    private const ALLOWED = array('claim_url', 'invitation_code');

    /**
     * The catalogue is the single editable source: the published Teacher-invitation email when one
     * exists, otherwise the reviewed default in the same catalogue. The one-time secret is still
     * added only at the delivery boundary, never stored in copy.
     */
    public static function values(): array {
        try {
            $active = (new NotificationTemplateLibrary())->activeCopy('teacher.invitation_issued.teacher', 'email', NotificationCatalogue::PRIMARY_LOCALE);
            if (is_array($active)) return self::validate((string) ($active['subject'] ?? ''), (string) ($active['body'] ?? ''));
        } catch (\Throwable) {}
        return self::validate(self::SUBJECT, self::BODY);
    }
    public static function validate(string $subject, string $body): array {
        $subject = trim(sanitize_text_field($subject));
        $body = trim(str_replace("\r\n", "\n", sanitize_textarea_field($body)));
        if ($subject === '' || strlen($subject) > 180 || $body === '' || strlen($body) > 5000 || str_contains($body, '<')) throw new \InvalidArgumentException('notification_copy_invalid');
        foreach (array($subject, $body) as $text) {
            preg_match_all('/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $matches);
            foreach ($matches[1] as $code) if (!in_array($code, self::ALLOWED, true)) throw new \InvalidArgumentException('notification_placeholder_invalid');
            if (preg_match('/\{\{[^}]*\}\}/', preg_replace('/\{\{([a-z][a-z0-9_]*)\}\}/', '', $text))) throw new \InvalidArgumentException('notification_placeholder_invalid');
        }
        if (preg_match('~https?://[^\s]*\{\{invitation_code\}\}|\{\{invitation_code\}\}[^\s]*https?://~i', $body)) throw new \InvalidArgumentException('notification_secret_in_url');
        foreach (self::ALLOWED as $required) if (!str_contains($body, '{{'.$required.'}}')) throw new \InvalidArgumentException('notification_required_field_missing');
        return array('subject' => $subject, 'body' => $body);
    }
    public static function render(string $text, string $claimUrl, string $secret): string {
        return strtr($text, array('{{claim_url}}' => $claimUrl, '{{invitation_code}}' => $secret));
    }
}
