<?php
namespace Delnavazan\Platform\Core\Application\Finance\Pricing;

use Delnavazan\Platform\Core\Application\CommercialMoney;
use Delnavazan\Platform\Core\Application\CommercialRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency;
use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CommercialAuthorityRepository,RegionalPricingRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * The single authority for student lesson prices.
 *
 * One configured amount applies to every standard Course in a region. Commercial product
 * rows remain the immutable snapshots an accepted offer points at, but they are kept in
 * step with this authority whenever a regional price changes. There is no per-instrument
 * price and no automatic exchange-rate conversion.
 *
 * Every read resolves at an instant. `effective_from` is an activation gate: a price dated in the
 * future is not selected before its effective time, and a change recorded later never rewrites the
 * interval a previously issued quote or obligation was priced in. Writes stay append-only — a
 * change closes the previous row and inserts a new one — so history and audit survive a price
 * change.
 */
final class RegionalPricingService {
    public const MANAGE_CAPABILITY = 'dzn_manage_commercial_catalogue';
    public const VIEW_CAPABILITY = 'dzn_view_finance_authority';

    /**
     * The one bundle command. Its receipt lands in the shared commercial command ledger, the
     * repository's single durable idempotency device, tagged with its own command domain so no
     * commercial reader can mistake it for a commercial command.
     */
    private const BUNDLE_COMMAND_DOMAIN = 'regional_pricing_v1';
    private const BUNDLE_COMMAND_OPERATION = 'save_bundle';

    public function __construct(
        private ?RegionalPricingRepository $repository = null,
        private ?CommercialAuthorityRepository $commercial = null
    ) {
        $this->repository ??= new RegionalPricingRepository();
        $this->commercial ??= new CommercialAuthorityRepository();
    }

    /**
     * The price in force for a region at an instant; null when the region is unconfigured then.
     *
     * Unauthenticated read used by the public site, the quote and the checkout surface. The default
     * instant is now, so a scheduled future price cannot be quoted early.
     */
    public function activeForRegion(string $regionCode, ?string $asOf = null): ?array {
        $region = RegionalPricingRule::region($regionCode);
        $row = $this->repository->effectiveAt($region, RegionalPricingRule::instant($asOf));
        return $row ? $this->shape($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public function activeAll(?string $asOf = null): array {
        $rows = array();
        foreach ($this->repository->effectiveAll(RegionalPricingRule::instant($asOf)) as $row) $rows[] = $this->shape($row);
        return $rows;
    }

    /** @return list<object> */
    public function history(string $regionCode): array {
        if (!current_user_can(self::VIEW_CAPABILITY) && !current_user_can('manage_options')) throw new \RuntimeException('Unauthorized');
        return $this->repository->history($regionCode);
    }

    /**
     * Public presentation data for the homepage and course catalogue.
     *
     * @return array<string,mixed>
     */
    public function publicConfig(): array {
        $active = array();
        foreach ($this->activeAll() as $row) $active[$row['region_code']] = $row;
        $regions = array();
        foreach (RegionalPricingRule::REGIONS as $code => $currency) {
            $row = $active[$code] ?? null;
            $label = RegionalPricingRule::REGION_LABELS[$code] ?? array('fa' => $code, 'en' => $code);
            // The two-instalment plan splits the standard term price exactly, using the same
            // deterministic decomposition as the commercial authority. Presentation never divides
            // a price in the browser.
            $instalmentMinor = $row === null ? null : CommercialMoney::splitTwo((int) $row['standard_amount_minor'])[0];
            $regions[$code] = array(
                'label' => $label['fa'],
                'labelEn' => $label['en'],
                'currency' => $currency,
                'configured' => $row !== null,
                'amount' => $row['standard_amount_minor'] ?? null,
                'display' => $row ? PricingMoney::format((int) $row['standard_amount_minor'], $currency, false) : '',
                'displayPersian' => $row ? PricingMoney::format((int) $row['standard_amount_minor'], $currency, true) : '',
                'instalmentAmount' => $instalmentMinor,
                'instalmentDisplay' => $instalmentMinor === null ? '' : PricingMoney::format($instalmentMinor, $currency, false),
                'instalmentDisplayPersian' => $instalmentMinor === null ? '' : PricingMoney::format($instalmentMinor, $currency, true),
                'introductoryMode' => $row['introductory_mode'] ?? RegionalPricingRule::INTRO_FREE,
                'introductoryAmountMinor' => $row['introductory_amount_minor'] ?? null,
                'introductoryLabel' => $row
                    ? RegionalPricingRule::introLabel((string) $row['introductory_mode'], $row['introductory_amount_minor'] === null ? null : (int) $row['introductory_amount_minor'], $currency, true)
                    : '',
                'effectiveFrom' => $row['effective_from'] ?? null,
            );
        }
        return array(
            'storageKey' => 'dzn-pricing-region',
            'detectUrl' => 'https://ipwho.is/',
            'regions' => $regions,
            'countryToRegion' => RegionalPricingRule::COUNTRY_TO_REGION,
            'defaultRegion' => RegionalPricingRule::DEFAULT_REGION,
        );
    }

    /**
     * Save the authoritative regional standard price and, atomically, the two intro fields.
     *
     * Append-only: the previous row is closed at the new row's declared `effective_from` and its
     * amounts are never rewritten, so every already-issued quote keeps the interval it was priced
     * in. The declared instant is what every later read resolves against.
     *
     * This single-region entry point owns its own transaction. The whole-bundle writer below uses
     * `writeRegion()` instead, so one operator action is one transaction rather than one per region.
     *
     * @return array{region_code:string,changed:bool,price_id:int}
     */
    public function saveRegion(array $input): array {
        if (!current_user_can(self::MANAGE_CAPABILITY) && !current_user_can('manage_options')) throw new \RuntimeException('Unauthorized');
        $this->repository->begin();
        try {
            $result = $this->writeRegion($input);
            $this->repository->commit();
            return $result;
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
    }

    /**
     * One region's versioned write. The caller owns the transaction, so a failure anywhere in a
     * bundle rolls back every region, every commercial price row, every audit row and the command
     * receipt together.
     *
     * @return array{region_code:string,changed:bool,price_id:int}
     */
    private function writeRegion(array $input): array {
        $data = RegionalPricingRule::standardPrice($input);
        $actor = $this->actor();
        $now = gmdate('Y-m-d H:i:s');
        $effectiveFrom = trim((string) ($input['effective_from'] ?? '')) !== '' ? (string) $input['effective_from'] : $now;
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $effectiveFrom)) throw new \InvalidArgumentException('invalid_effective_from');
        if ($effectiveFrom > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('invalid_effective_from');
        $existing = $this->repository->active($data['region_code'], true);
        if ($existing && $effectiveFrom < (string) $existing->effective_from) throw new \InvalidArgumentException('invalid_effective_from');
        if ($existing
            && (int) $existing->standard_amount_minor === $data['standard_amount_minor']
            && (string) $existing->currency === $data['currency']
            && (string) $existing->introductory_mode === $data['introductory_mode']
            && (int) ($existing->introductory_amount_minor ?? 0) === (int) ($data['introductory_amount_minor'] ?? 0)) {
            $this->syncProducts($data['region_code'], $data['currency'], $data['standard_amount_minor'], (string) $existing->effective_from, $now, $actor);
            return array('region_code' => $data['region_code'], 'changed' => false, 'price_id' => (int) $existing->id);
        }
        if ($existing) $this->repository->supersede((int) $existing->id, $effectiveFrom, $now, $actor);
        $id = $this->repository->insert(array(
            'uid' => Identifier::uid(), 'region_code' => $data['region_code'], 'currency' => $data['currency'],
            'standard_amount_minor' => $data['standard_amount_minor'], 'introductory_mode' => $data['introductory_mode'],
            'introductory_amount_minor' => $data['introductory_amount_minor'], 'status' => 'active', 'active_slot' => 1,
            'effective_from' => $effectiveFrom, 'effective_until' => null, 'reason_code' => 'operator_decision',
            'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
        ));
        $this->syncProducts($data['region_code'], $data['currency'], $data['standard_amount_minor'], $effectiveFrom, $now, $actor);
        $this->audit('finance_regional_prices', $id, 'record', $actor, $data['region_code']);
        return array('region_code' => $data['region_code'], 'changed' => true, 'price_id' => $id);
    }

    /**
     * Validate one whole regional-pricing form before anything is written.
     *
     * The shared introductory mode and effective date apply to every region. A changed region is
     * previewed exactly as it would resolve after saving; an unchanged region is reported as
     * unchanged. Historical rows are never mutated by this validation.
     *
     * @param array{introductory_mode?:string,effective_from?:string,regions?:array<string,array{standard_price?:string,introductory_price?:string}>} $input
     * @return array{effective_from:string,introductory_mode:string,rows:list<array<string,mixed>>,changed:int}
     */
    public function previewBundle(array $input, ?array $onlyRegions = null): array {
        if (!current_user_can(self::MANAGE_CAPABILITY) && !current_user_can('manage_options')) throw new \RuntimeException('Unauthorized');
        $mode = (string)($input['introductory_mode'] ?? RegionalPricingRule::INTRO_FREE);
        if (!in_array($mode, array(RegionalPricingRule::INTRO_FREE, RegionalPricingRule::INTRO_PAID), true)) {
            throw new \InvalidArgumentException('introductory_mode_invalid');
        }
        $effectiveFrom = trim((string)($input['effective_from'] ?? ''));
        if ($effectiveFrom === '') $effectiveFrom = gmdate('Y-m-d H:i:s');
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $effectiveFrom) || $effectiveFrom > gmdate('Y-m-d H:i:s')) {
            throw new \InvalidArgumentException('invalid_effective_from');
        }
        $active = array();
        foreach ($this->activeAll() as $row) $active[$row['region_code']] = $row;
        $rows = array();
        $changed = 0;
        $scoped = $onlyRegions === null ? null : array_values(array_unique(array_map('strval', $onlyRegions)));
        foreach (RegionalPricingRule::REGIONS as $code => $currency) {
            if ($scoped !== null && !in_array($code, $scoped, true)) continue;
            $provided = (array)($input['regions'][$code] ?? array());
            $standard = trim((string)($provided['standard_price'] ?? ''));
            $intro = trim((string)($provided['introductory_price'] ?? ''));
            $current = $active[$code] ?? null;
            if ($current !== null && $effectiveFrom < (string)$current['effective_from']) throw new \InvalidArgumentException('invalid_effective_from');
            if ($standard === '' && $current === null) continue;
            if ($standard === '') $standard = PricingMoney::fromMinor((int)$current['standard_amount_minor'], $currency);
            $data = RegionalPricingRule::standardPrice(array(
                'region_code' => $code,
                'currency' => $currency,
                'standard_price' => $standard,
                'introductory_mode' => $mode,
                'introductory_price' => $mode === RegionalPricingRule::INTRO_PAID ? $intro : '',
            ));
            $same = $current !== null
                && (int)$current['standard_amount_minor'] === (int)$data['standard_amount_minor']
                && (string)$current['introductory_mode'] === (string)$data['introductory_mode']
                && (int)($current['introductory_amount_minor'] ?? 0) === (int)($data['introductory_amount_minor'] ?? 0);
            if (!$same) $changed++;
            $rows[] = array(
                'region_code' => $code,
                'currency' => $currency,
                'label' => RegionalPricingRule::REGION_LABELS[$code] ?? array('fa' => $code, 'en' => $code),
                'standard_amount_minor' => (int)$data['standard_amount_minor'],
                'standard_display' => PricingMoney::format((int)$data['standard_amount_minor'], $currency),
                'introductory_mode' => (string)$data['introductory_mode'],
                'introductory_amount_minor' => $data['introductory_amount_minor'] === null ? null : (int)$data['introductory_amount_minor'],
                'introductory_display' => $data['introductory_amount_minor'] === null ? 'Free' : PricingMoney::format((int)$data['introductory_amount_minor'], $currency),
                'changed' => !$same,
                'current_standard_display' => $current ? PricingMoney::format((int)$current['standard_amount_minor'], $currency) : 'Not configured',
            );
        }
        if ($rows === array()) throw new \InvalidArgumentException('regional_price_required');
        return array('effective_from' => $effectiveFrom, 'introductory_mode' => $mode, 'rows' => $rows, 'changed' => $changed);
    }

    /**
     * Save the whole validated form as one atomic command.
     *
     * Every region is validated first; then one transaction covers every region, every commercial
     * price row, every audit row and the command receipt. A failure in any region rolls all of them
     * back, so an operator never sees a failure beside a partially applied bundle.
     *
     * A submission carrying a `command_key` is replayed when that key already committed: the prior
     * result is returned instead of writing a second bundle. Without a key the write still converges
     * — an unchanged region keeps its recorded row and writes no audit event — so a double submit
     * never duplicates regional prices or history.
     *
     * @return array{effective_from:string,introductory_mode:string,saved:int,rows:list<array<string,mixed>>}
     */
    public function saveBundle(array $input): array {
        if (!current_user_can(self::MANAGE_CAPABILITY) && !current_user_can('manage_options')) throw new \RuntimeException('Unauthorized');
        $rawKey = $input['command_key'] ?? '';
        if ($rawKey !== null && !is_scalar($rawKey)) throw new \InvalidArgumentException('command_key_invalid');
        $commandKey = trim((string) $rawKey);
        $keyDigest = $commandKey === '' ? null : FinanceIdempotency::commandKey($commandKey);
        $payload = null;
        $preview = null;
        $this->repository->begin();
        try {
            $preview = $this->previewBundle($input);
            $payload = FinanceIdempotency::payload($this->bundleFacts($preview));
            if ($keyDigest !== null && ($prior = $this->commercial->command($keyDigest))) {
                $result = $this->replayBundle($prior, $payload, $preview);
                $this->repository->commit();
                return $result;
            }
            $saved = 0;
            foreach ($preview['rows'] as $row) {
                $this->writeRegion(array(
                    'region_code' => $row['region_code'],
                    'currency' => $row['currency'],
                    'standard_price' => PricingMoney::fromMinor((int)$row['standard_amount_minor'], (string)$row['currency']),
                    'introductory_mode' => $preview['introductory_mode'],
                    'introductory_price' => $row['introductory_amount_minor'] === null ? '' : PricingMoney::fromMinor((int)$row['introductory_amount_minor'], (string)$row['currency']),
                    'effective_from' => $preview['effective_from'],
                ));
                $saved++;
            }
            if ($keyDigest !== null) {
                $this->commercial->insertCommand(array(
                    'uid' => Identifier::uid(), 'command_domain' => self::BUNDLE_COMMAND_DOMAIN,
                    'operation' => self::BUNDLE_COMMAND_OPERATION,
                    'command_key_digest' => $keyDigest, 'command_payload_digest' => $payload,
                    'result_state' => 'committed', 'result_id' => null,
                    'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => $this->actor(),
                ));
            }
            $this->repository->commit();
            return array('effective_from' => $preview['effective_from'], 'introductory_mode' => $preview['introductory_mode'], 'saved' => $saved, 'rows' => $preview['rows']);
        } catch (\Throwable $error) {
            $this->repository->rollback();
            // A concurrent submission of the same rendered form may have committed between our
            // lookup and our insert; the unique command key is the arbiter, and the winner's
            // receipt is the result both submissions report.
            if ($keyDigest !== null && $payload !== null && $preview !== null
                && $this->commercial->duplicate($error) === 'command_key_digest'
                && ($prior = $this->commercial->command($keyDigest))) {
                return $this->replayBundle($prior, $payload, $preview);
            }
            throw $error;
        }
    }

    /** The canonical facts one bundle command commits; the payload digest of these facts is its replay guard. */
    private function bundleFacts(array $preview): array {
        $regions = array();
        foreach ($preview['rows'] as $row) {
            $regions[] = array(
                'region_code' => (string) $row['region_code'],
                'currency' => (string) $row['currency'],
                'standard_amount_minor' => (int) $row['standard_amount_minor'],
                'introductory_mode' => (string) $row['introductory_mode'],
                'introductory_amount_minor' => $row['introductory_amount_minor'] === null ? null : (int) $row['introductory_amount_minor'],
            );
        }
        return array(
            'operation' => self::BUNDLE_COMMAND_OPERATION,
            'effective_from' => (string) $preview['effective_from'],
            'introductory_mode' => (string) $preview['introductory_mode'],
            'regions' => $regions,
        );
    }

    /**
     * The recorded result of an earlier commit of the same command key. A key reused for a
     * materially different bundle is refused rather than silently converged.
     */
    private function replayBundle(object $command, string $payload, array $preview): array {
        if (!hash_equals((string) ($command->command_payload_digest ?? ''), $payload)) throw new \RuntimeException('command_replay_conflict');
        if ((string) ($command->command_domain ?? '') !== self::BUNDLE_COMMAND_DOMAIN
            || (string) ($command->operation ?? '') !== self::BUNDLE_COMMAND_OPERATION) throw new \RuntimeException('Contaminated regional price bundle command');
        $rows = array();
        foreach ($preview['rows'] as $row) {
            $row['changed'] = false;
            $rows[] = $row;
        }
        return array(
            'effective_from' => (string) $preview['effective_from'],
            'introductory_mode' => (string) $preview['introductory_mode'],
            'saved' => count($rows), 'rows' => $rows, 'idempotent' => true,
        );
    }

    /**
     * Explicit conflict report. Conflicting old per-course prices are never silently collapsed.
     *
     * @return list<array<string,mixed>>
     */
    public function conflicts(): array {
        if (!current_user_can(self::VIEW_CAPABILITY) && !current_user_can('manage_options')) throw new \RuntimeException('Unauthorized');
        $out = array();
        foreach (array_keys(RegionalPricingRule::REGIONS) as $region) {
            $amounts = $this->repository->conflictingAmounts($region);
            $active = $this->activeForRegion($region);
            $distinct = array();
            foreach ($amounts as $row) $distinct[(string) $row->currency . ':' . (int) $row->amount_minor] = (int) $row->amount_minor;
            if (count($distinct) > 1) {
                $out[] = array('region_code' => $region, 'kind' => 'conflicting_course_prices', 'amounts' => array_values($distinct), 'currency' => RegionalPricingRule::currencyForRegion($region), 'products' => array_sum(array_map(static fn($row) => (int) $row->products, $amounts)));
            } elseif ($active && count($distinct) === 1 && !in_array((int) reset($distinct), array((int) $active['standard_amount_minor']), true)) {
                $out[] = array('region_code' => $region, 'kind' => 'commercial_prices_differ_from_authority', 'amounts' => array_values($distinct), 'currency' => RegionalPricingRule::currencyForRegion($region), 'products' => array_sum(array_map(static fn($row) => (int) $row->products, $amounts)));
            }
            $pricedIds = array_map(fn($row) => (int) $row->product_id, $this->repository->productPrices($region));
            $missing = array_values(array_filter($this->repository->activeStandardProducts(), static function($product) use ($pricedIds): bool { return !in_array((int) $product->id, $pricedIds, true); }));
            if ($missing !== array()) {
                $out[] = array('region_code' => $region, 'kind' => 'standard_products_missing_price', 'amounts' => array_values($distinct), 'currency' => RegionalPricingRule::currencyForRegion($region), 'products' => count($missing));
            }
        }
        return $out;
    }

    /** Ensure a newly created sellable product receives the current regional price. */
    public function ensureProductPrice(int $productId, int $courseId, bool $withinTransaction = false): void {
        if ($productId < 1 || $courseId < 1) return;
        if (!$withinTransaction) $this->repository->begin();
        try {
            foreach (array_keys(RegionalPricingRule::REGIONS) as $region) {
                $authority = $this->activeForRegion($region);
                if (!$authority) continue;
                $existing = $this->commercial->priceForRegion($productId, $region, true);
                if ($existing) continue;
                $now = gmdate('Y-m-d H:i:s');
                $this->repository->insertProductPrice(array(
                    'uid' => Identifier::uid(), 'reference_code' => null, 'product_id' => $productId,
                    'region_code' => $region, 'currency' => $authority['currency'],
                    'amount_minor' => (int) $authority['standard_amount_minor'], 'status' => 'active', 'active_slot' => 1,
                    'effective_from' => (string) $authority['effective_from'], 'effective_until' => null,
                    'created_at' => $now, 'updated_at' => $now, 'created_by' => $this->actor(), 'updated_by' => $this->actor(),
                    'archived_at' => null, 'archived_by' => null,
                ));
            }
            if (!$withinTransaction) $this->repository->commit();
        } catch (\Throwable $error) {
            if (!$withinTransaction) $this->repository->rollback();
            throw $error;
        }
    }

    /** Reject a per-product price that contradicts the configured authority. */
    public function assertProductPriceAllowed(string $regionCode, string $currency, int $amountMinor): void {
        $authority = $this->activeForRegion($regionCode);
        if (!$authority) return;
        if ((string) $authority['currency'] !== strtoupper($currency) || (int) $authority['standard_amount_minor'] !== $amountMinor) {
            throw new \InvalidArgumentException('regional_price_authority_conflict');
        }
    }

    private function syncProducts(string $region, string $currency, int $amountMinor, string $effectiveFrom, string $now, int $actor): void {
        $existing = array();
        foreach ($this->repository->productPrices($region) as $row) $existing[(int) $row->product_id] = $row;
        foreach ($this->repository->activeStandardProducts() as $product) {
            $productId = (int) $product->id;
            $current = $existing[$productId] ?? null;
            if ($current && (int) $current->amount_minor === $amountMinor && (string) $current->currency === $currency) continue;
            if ($current) $this->repository->setProductPriceSlot((int) $current->price_id, null, array('updated_at' => $now, 'updated_by' => $actor));
            $this->repository->insertProductPrice(array(
                'uid' => Identifier::uid(), 'reference_code' => null, 'product_id' => $productId,
                'region_code' => $region, 'currency' => $currency, 'amount_minor' => $amountMinor,
                'status' => 'active', 'active_slot' => 1, 'effective_from' => $effectiveFrom, 'effective_until' => null,
                'created_at' => $now, 'updated_at' => $now, 'created_by' => $actor, 'updated_by' => $actor,
                'archived_at' => null, 'archived_by' => null,
            ));
        }
    }

    /** @return array<string,mixed> */
    private function shape(object $row): array {
        return array(
            'price_id' => (int) $row->id,
            'region_code' => (string) $row->region_code,
            'currency' => (string) $row->currency,
            'standard_amount_minor' => (int) $row->standard_amount_minor,
            'introductory_mode' => (string) $row->introductory_mode,
            'introductory_amount_minor' => $row->introductory_amount_minor === null ? null : (int) $row->introductory_amount_minor,
            'effective_from' => (string) $row->effective_from,
        );
    }

    private function actor(): int {
        if (function_exists('get_current_user_id')) return max(0, (int) get_current_user_id());
        return 0;
    }

    private function audit(string $entity, int $id, string $action, int $actor, string $reference): void {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => substr($entity, 0, 32), 'aggregate_id' => $id, 'event_type' => $action,
            'actor_type' => 'user', 'actor_id' => $actor > 0 ? $actor : null, 'reason_code' => null,
            'safe_detail' => substr($reference, 0, 191), 'idempotency_key' => hash('sha256', $entity . ':' . $id . ':' . $action . ':' . $reference . ':' . $now),
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('Finance price audit evidence could not be recorded');
    }
}
