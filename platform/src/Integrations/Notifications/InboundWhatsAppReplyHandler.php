<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * One verified inbound WhatsApp message, reduced to the facts a reply handler may trust.
 *
 * The webhook owns signature verification, event de-duplication and STOP suppression. A handler only
 * decides whether the text is a Student absence reply and which Lesson occurrence it belongs to, so
 * the webhook unit can exercise the routing without loading the canonical attendance services.
 */
interface InboundWhatsAppReplyHandler {
    /**
     * @param string $phone sender number as the provider normalised it
     * @param string $text message body from the provider envelope
     * @param string $occurredAt provider instant in UTC ('Y-m-d H:i:s')
     * @param string $eventDigest keyed digest of the provider event id, stable across retries
     * @return array{outcome:string,detail:?string}
     */
    public function handle(string $phone,string $text,string $occurredAt,string $eventDigest):array;
}
