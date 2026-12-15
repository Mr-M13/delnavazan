<?php
/** Retirement harness for the removed payment-failure/refund notifications and the retained direct-term payment link. */
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');

    require_once dirname(__DIR__) . '/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once dirname(__DIR__) . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';

    use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

    $fail = static function (string $name, bool $ok): void {
        if (!$ok) throw new RuntimeException('Payment/refund notification unit failed: ' . $name);
    };

    /* The four payment-failure/refund notifications are retired from the catalogue and producers. */
    foreach (array(
        'payment.failed.student' => 'PaymentRefundNotificationService',
        'payment.recovered.student' => 'PaymentRefundNotificationService',
        'refund.review_required.student' => 'PaymentRefundNotificationService',
        'refund.resolved.student' => 'PaymentRefundNotificationService',
    ) as $key => $retiredProducer) {
        $fail($key . ' is absent from the catalogue', NotificationCatalogue::get($key) === null);
        $fail($key . ' can never pass the WhatsApp allowlist', !NotificationCatalogue::whatsappAllowed($key));
        $fail($key . ' produces no mobile channel', !NotificationCatalogue::producesMobileChannel($key, 'sms') && !NotificationCatalogue::producesMobileChannel($key, 'whatsapp'));
    }
    $fail('the retired producer service file is removed', !is_file(dirname(__DIR__) . '/src/Core/Application/PaymentRefundNotificationService.php'));
    $fail('the retired producer service class is not loadable', !class_exists('Delnavazan\\Platform\\Core\\Application\\PaymentRefundNotificationService', false));
    $bootstrap = (string) file_get_contents(dirname(__DIR__) . '/delnavazan-platform.php');
    $fail('the retired producer registration and hooks are gone from the plugin bootstrap', !str_contains($bootstrap, 'PaymentRefundNotificationService') && !str_contains($bootstrap, 'dzn_payment_refund_notification'));

    /* The retained direct-term payment link stays live on its reviewed contract. */
    $direct = NotificationCatalogue::get('direct_term.payment_link.student');
    $fail('direct-term payment link is declared', is_array($direct));
    $fail('direct-term payment link targets the student with financial consent', $direct['audience'] === 'student' && $direct['category'] === 'payment' && $direct['consent'] === 'financial' && $direct['mandatory'] === true);
    $fail('direct-term payment link is email and portal only', $direct['channels'] === array('website', 'email'));
    $fail('direct-term payment link is produced by the canonical continuation service', $direct['producer'] === 'DirectTermContinuationService' && $direct['authority'] === 'queue' && $direct['implementation'] === 'implemented' && $direct['producer_registered'] === true);
    $fail('direct-term payment link carries no review hold and declares its variables', $direct['review'] === array() && $direct['variables'] === array('term_reference', 'amount', 'portal_url'));
    foreach (array('website', 'email') as $channel) {
        foreach (NotificationCatalogue::SUPPORTED_LOCALES as $locale) {
            $copy = NotificationCatalogue::exactCopy('direct_term.payment_link.student', $channel, $locale);
            $fail('direct-term payment link/' . $channel . '/' . $locale . ' has copy', is_array($copy) && trim((string) ($copy['body'] ?? '')) !== '');
        }
    }
    $fa = NotificationCatalogue::exactCopy('direct_term.payment_link.student', 'email', 'fa-IR');
    $en = NotificationCatalogue::exactCopy('direct_term.payment_link.student', 'email', 'en');
    $fail('direct-term payment link Persian email greets with درود', str_contains($fa['body'], 'درود') && !str_contains($fa['body'], 'سلام'));
    $fail('direct-term payment link English email greets with Hello', str_contains($en['body'], 'Hello'));
    $fail('direct-term payment link links the student portal', str_contains($fa['body'], '{{portal_url}}') && str_contains($en['body'], '{{portal_url}}'));
    $fail('direct-term payment link is never WhatsApp-eligible', !NotificationCatalogue::whatsappAllowed('direct_term.payment_link.student'));

    /* The retained renewal financial copy still obeys the approved greeting standard. */
    $renewalFa = NotificationCatalogue::exactCopy('renewal.manual_payment_required.student', 'email', 'fa-IR');
    $fail('retained renewal financial copy greets with درود and never سلام', str_contains($renewalFa['body'], 'درود') && !str_contains($renewalFa['body'], 'سلام'));

    echo "Payment/refund notification unit passed\n";
}
