<?php
/**
 * PlanSnapshot - the plan terms a subscription was sold with, and the schema they are stored in.
 *
 * A cart item keeps the terms it was last shown with, checkout copies them to the order line
 * ({@see self::to_array()}), and {@see ContractTerms} copies them to the contract as an engine
 * snapshot. A later plan change never reaches the order or the contract.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use WC_Order_Item_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Integers;

defined( 'ABSPATH' ) || exit;

/**
 * Saved plan terms.
 */
final class PlanSnapshot {

	/**
	 * Version of the payload fields this class writes.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Order line meta key holding {@see self::to_array()}.
	 */
	public const ORDER_ITEM_META_KEY = '_wcsl_plan_snapshot';

	/**
	 * Cart item data key holding {@see self::to_array()}: the terms the shopper was last shown.
	 */
	public const CART_ITEM_KEY = '_wcsl_plan_snapshot';

	/**
	 * Version the terms were saved in.
	 *
	 * @var int
	 */
	private $schema_version;

	/**
	 * The payload as saved, including fields this version does not read, so a copy keeps them.
	 *
	 * @var array<array-key, mixed>
	 */
	private $payload;

	/**
	 * Id of the plan the terms come from; 0 when the payload has none.
	 *
	 * @var int
	 */
	private $selling_plan_id;

	/**
	 * Billing payload.
	 *
	 * @var array<string, mixed>|null
	 */
	private $billing_policy;

	/**
	 * Pricing payload.
	 *
	 * @var array<string, mixed>|null
	 */
	private $pricing_policy;

	/**
	 * Read a payload. A missing or wrongly typed field reads as empty.
	 *
	 * @param array<array-key, mixed> $payload        Payload.
	 * @param int                     $schema_version Version the payload was saved in.
	 */
	private function __construct( array $payload, int $schema_version ) {
		$billing_policy = $payload['billing_policy'] ?? null;
		$pricing_policy = $payload['pricing_policy'] ?? null;

		$this->schema_version  = $schema_version;
		$this->payload         = $payload;
		$this->selling_plan_id = Integers::parse( $payload['selling_plan_id'] ?? null ) ?? 0;
		$this->billing_policy  = is_array( $billing_policy ) ? $billing_policy : null;
		$this->pricing_policy  = is_array( $pricing_policy ) ? $pricing_policy : null;
	}

	/**
	 * The current terms of a plan.
	 *
	 * @param PlanView $plan Plan.
	 */
	public static function from_plan( PlanView $plan ): self {
		return new self(
			[
				'selling_plan_id' => $plan->get_id(),
				'name'            => $plan->get_name(),
				'billing_policy'  => $plan->get_billing_policy(),
				'pricing_policy'  => $plan->get_pricing_policy(),
			],
			self::SCHEMA_VERSION
		);
	}

	/**
	 * The terms saved on an order line; null when there are none, or they are unreadable (no
	 * version, payload or plan id). `meta_exists()` tells the two apart.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function from_order_item( WC_Order_Item_Product $item ): ?self {
		return self::from_array( $item->get_meta( self::ORDER_ITEM_META_KEY ) );
	}

	/**
	 * The terms saved on a cart item; null when there are none, or they are unreadable.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	public static function from_cart_item( array $cart_item ): ?self {
		return self::from_array( $cart_item[ self::CART_ITEM_KEY ] ?? null );
	}

	/**
	 * Read what {@see self::to_array()} stored; null when it is unreadable.
	 *
	 * @param mixed $saved Stored value.
	 */
	private static function from_array( $saved ): ?self {
		$schema_version = is_array( $saved ) ? $saved['schema_version'] ?? null : null;
		$payload        = is_array( $saved ) ? $saved['payload'] ?? null : null;
		if ( ! is_int( $schema_version ) || $schema_version < 1 || ! is_array( $payload ) ) {
			return null;
		}

		$snapshot = new self( $payload, $schema_version );

		return $snapshot->get_selling_plan_id() > 0 ? $snapshot : null;
	}

	/**
	 * The terms in an engine snapshot of a Lite contract.
	 *
	 * @param SnapshotView $view Snapshot of type `plan`.
	 */
	public static function from_view( SnapshotView $view ): self {
		return new self( $view->get_payload(), $view->get_schema_version() );
	}

	/**
	 * Id of the plan the terms come from, which may be edited or deleted since; 0 when unknown.
	 */
	public function get_selling_plan_id(): int {
		return $this->selling_plan_id;
	}

	/**
	 * Billing terms; null when they cannot be billed ({@see BillingTerms::is_billable()}).
	 */
	public function get_billing_terms(): ?BillingTerms {
		return BillingTerms::from_policy( $this->billing_policy );
	}

	/**
	 * Whether the terms can be billed: they have billing terms ({@see self::get_billing_terms()}).
	 */
	public function can_be_billed(): bool {
		return null !== $this->get_billing_terms();
	}

	/**
	 * Pricing terms; empty when the plan had none.
	 */
	public function get_pricing_terms(): PricingTerms {
		return PricingTerms::from_array( $this->pricing_policy ?? [] );
	}

	/**
	 * Hash of what the shopper agrees to: the billing terms and the discount. The plan's name and
	 * id are not part of it.
	 */
	public function get_terms_hash(): string {
		$billing_terms = $this->get_billing_terms();

		return md5(
			(string) wp_json_encode(
				[
					null === $billing_terms ? null : [ $billing_terms->get_period(), $billing_terms->get_interval(), $billing_terms->get_max_cycles() ],
					$this->get_pricing_terms()->get_discount(),
				]
			)
		);
	}

	/**
	 * Whether a newer version of the plugin saved the terms, so some may be missing here.
	 */
	public function is_newer_version(): bool {
		return $this->schema_version > self::SCHEMA_VERSION;
	}

	/**
	 * The terms as stored: the saved payload, with the fields this version reads written over it.
	 * A newer version's payload is returned unchanged, since this version cannot know its shape.
	 *
	 * @return array<array-key, mixed>
	 */
	public function to_payload(): array {
		if ( $this->is_newer_version() ) {
			return $this->payload;
		}

		return array_replace(
			$this->payload,
			[
				'selling_plan_id' => $this->selling_plan_id,
				'billing_policy'  => $this->billing_policy,
				'pricing_policy'  => $this->pricing_policy,
			]
		);
	}

	/**
	 * The payload and its version. Terms from an earlier version become the current one; terms
	 * from a newer version keep theirs, with the fields this version does not read.
	 *
	 * @return array{schema_version: int, payload: array<array-key, mixed>}
	 */
	public function to_array(): array {
		return [
			'schema_version' => max( self::SCHEMA_VERSION, $this->schema_version ),
			'payload'        => $this->to_payload(),
		];
	}
}
