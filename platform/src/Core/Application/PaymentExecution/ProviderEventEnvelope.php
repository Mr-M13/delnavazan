<?php
namespace Delnavazan\Platform\Core\Application\PaymentExecution;

/**
 * Immutable normalised provider event (contract §5.3, §9.6, §10).
 *
 * The raw payload is never stored: only its digest and the raw type digest survive. `eventReference` is
 * raw reference material that exists in memory only for the duration of one translation; the seam
 * digests it before any storage.
 */
final class ProviderEventEnvelope {
    public function __construct(
        private string $providerKey,
        private string $eventReference,
        private string $eventType,
        private string $rawType,
        private string $payloadDigest,
        private ?string $providerOccurredAt,
        private ?int $amountMinor,
        private ?string $currency,
        private ?string $obligationReference,
        private ?string $providerAccountReference,
        private ?string $providerObjectReference,
        private string $methodFamily='other',
        private ?string $evidenceReference=null,
        private array $relatedObjectReferences=array(),
        private ?string $eventCreatedAt=null
    ){}
    public function providerKey():string{return $this->providerKey;}
    public function eventReference():string{return $this->eventReference;}
    public function eventType():string{return $this->eventType;}
    public function rawType():string{return $this->rawType;}
    public function payloadDigest():string{return $this->payloadDigest;}
    public function providerOccurredAt():?string{return $this->providerOccurredAt;}
    public function amountMinor():?int{return $this->amountMinor;}
    public function currency():?string{return $this->currency;}
    public function obligationReference():?string{return $this->obligationReference;}
    public function providerAccountReference():?string{return $this->providerAccountReference;}
    public function providerObjectReference():?string{return $this->providerObjectReference;}
    /**
     * The provider object whose identity is the evidence reference, when it differs from the event
     * reference (a Stripe refund or dispute id). Null means the event id is the evidence reference.
     */
    public function evidenceReference():?string{return $this->evidenceReference;}
    /**
     * Additional provider objects carried by the same verified event (for example the PaymentIntent
     * and Charge behind a refund). They may resolve an attribution when the event object itself has
     * no local mapping; they never widen it.
     *
     * @return list<string>
     */
    public function relatedObjectReferences():array{return $this->relatedObjectReferences;}
    /** Provider-neutral, adapter-only payment method family: recorded as a fact, never as authority. */
    public function methodFamily():string{return $this->methodFamily;}
    /** Top-level provider event creation instant (UTC), used for authoritative lifecycle ordering. */
    public function eventCreatedAt():?string{return $this->eventCreatedAt;}
    /** Whether this event carries an R1 evidence submission at all. */
    public function carriesEvidence():bool{
        return in_array($this->eventType,array('payment_succeeded','payment_failed','payment_requires_action','refund_recorded','chargeback_recorded','mandate_recorded'),true);
    }
}
