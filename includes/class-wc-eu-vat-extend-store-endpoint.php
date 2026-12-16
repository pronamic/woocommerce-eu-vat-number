<?php
/**
 * WooCommerce EU VAT Number Extend Store API.
 *
 * A class to extend the store public API with EU VAT Number related data.
 *
 * @package woocommerce-eu-vat-number
 * @since 2.8.9
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;

/**
 * WC_EU_VAT_Extend_Store_Endpoint class.
 * Extends the store API with EU VAT Number related data.
 */
class WC_EU_VAT_Extend_Store_Endpoint {
	/**
	 * Whether the current validation call must avoid registry requests.
	 *
	 * @since 3.2.2
	 * @var bool
	 */
	private $cache_only_validation = false;

	/**
	 * Plugin Identifier, unique to each plugin.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'woocommerce-eu-vat-number';

	/**
	 * Initialization.
	 */
	public function init() {
		// Extend StoreAPI.
		$this->extend_rest_api();

		// Handle Checkout.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'update_order_meta' ), 10, 2 );

		// Re-check the VAT exemption whenever the customer address changes, before totals are calculated.
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( $this, 'refresh_vat_exemption' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'refresh_vat_exemption' ) );
		add_action( 'woocommerce_store_api_checkout_update_draft', array( $this, 'refresh_vat_exemption_for_draft' ) );
	}

	/**
	 * Adding order meta data that are part of the plugin of orders created using the
	 * checkout block.
	 *
	 * @param WC_Order        $order   The order being placed.
	 * @param WP_REST_Request $request The API request currently being processed.
	 * @return void
	 */
	public function update_order_meta( $order, $request ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$billing_address = $request->get_param( 'billing_address' );
		if ( ! is_array( $billing_address ) ) {
			$billing_address = array();
		}

		$billing_country = isset( $billing_address['country'] ) ? wc_clean( $billing_address['country'] ) : '';
		$postcode        = isset( $billing_address['postcode'] ) ? wc_clean( $billing_address['postcode'] ) : '';

		if ( '' === $billing_country ) {
			$billing_country = wc_clean( $order->get_billing_country() );
		}
		if ( '' === $postcode ) {
			$postcode = wc_clean( $order->get_billing_postcode() );
		}

		// Match get_vat_country_from_customer(): with local pickup the cart needs no shipping address, so use billing.
		$country               = $billing_country;
		$needs_shipping        = WC()->cart ? WC()->cart->needs_shipping_address() : $order->needs_shipping_address();
		$used_shipping_country = false;
		$customer_obj          = WC()->customer;
		if ( $customer_obj && $needs_shipping && $customer_obj->has_shipping_address() && wc_eu_vat_use_shipping_country() ) {
			$used_shipping_country = (bool) $customer_obj->get_shipping_country();
			$country               = $customer_obj->get_shipping_country() ? wc_clean( $customer_obj->get_shipping_country() ) : $country;
			$postcode              = $customer_obj->get_shipping_postcode() ? wc_clean( $customer_obj->get_shipping_postcode() ) : '';
		}

		$extensions = $request->get_param( 'extensions' );
		if ( ! is_array( $extensions ) ) {
			$extensions = array();
		}
		$eu_vat_ext = isset( $extensions['woocommerce-eu-vat-number'] ) && is_array( $extensions['woocommerce-eu-vat-number'] )
			? $extensions['woocommerce-eu-vat-number']
			: array();

		$vat_number = '';

		if ( ! empty( $eu_vat_ext['vat_number'] ) ) {
			$vat_number = $eu_vat_ext['vat_number'];
		} elseif ( WC()->session ) {
			// Partial Store API requests (e.g. only payment_method) omit extensions; fall back like get_cart_data().
			$vat_number = WC()->session->get( 'vat_number' );
		}

		$vat_number            = is_string( $vat_number ) ? wc_clean( $vat_number ) : '';
		$is_eu_vat_country     = in_array( $country, WC_EU_VAT_Number::get_eu_countries(), true );
		$fail_handler          = get_option( 'woocommerce_eu_vat_number_failure_handling', 'reject' );
		$location_confirmation = isset( $eu_vat_ext['location_confirmation'] ) && true === $eu_vat_ext['location_confirmation'];

		// Validate against the order's country, whether the number came from the request or the session.
		if ( $is_eu_vat_country && $vat_number ) {
			// Normalize the VAT number prefix before validation (handles cases like Greece where GR != EL).
			$vat_number = WC_EU_VAT_Number::get_normalized_vat_number( $vat_number, $country );

			$preliminary_validation = WC_EU_VAT_Number::vat_number_is_valid( $vat_number, $country, $postcode );

			if ( 'reject' === $fail_handler && ( is_wp_error( $preliminary_validation ) || false === $preliminary_validation ) ) {
				wc_eu_vat_clear_tagged_error_notices_from_session();
				wc_add_notice( __( 'Invalid VAT number.', 'woocommerce-eu-vat-number' ), 'error', wc_eu_vat_notice_data() );
			}
		}

		// We set the customer's self-declared country and the country we think they are from based on their IP.
		$ip_country = WC_EU_VAT_Number::get_ip_country();
		if ( false !== $ip_country ) {
			$order->update_meta_data( '_customer_ip_country', $ip_country );
			$order->update_meta_data( '_customer_self_declared_country', $location_confirmation ? 'true' : 'false' );
		}

		// A non-EU VAT country needs no VAT-number work, but digital goods can still require location evidence.
		if ( ! $is_eu_vat_country ) {
			$this->maybe_require_location_confirmation( $billing_country, $ip_country, $location_confirmation, false );
			return;
		}

		$customer_id = $order->get_customer_id();

		if ( $customer_id && ! empty( $vat_number ) ) {
			$customer = new \WC_Customer( $customer_id );
			$customer->update_meta_data( 'vat_number', $vat_number );
			$customer->save_meta_data();
		}

		if ( ! $vat_number ) {
			if ( 'yes' === get_option( 'woocommerce_eu_vat_number_b2b', 'no' ) ) {
				wc_eu_vat_clear_tagged_error_notices_from_session();
				wc_add_notice( __( 'VAT number is required.', 'woocommerce-eu-vat-number' ), 'error', wc_eu_vat_notice_data() );
				return;
			}

			$this->maybe_require_location_confirmation( $billing_country, $ip_country, $location_confirmation, false );
			return;
		}

		// validate() reads the country from the session; point it at the order's country, not a value left by a cart request.
		if ( WC()->session ) {
			WC()->session->set( 'wc_eu_vat_current_country', $country );
			WC()->session->set( 'wc_eu_vat_used_shipping_country', $used_shipping_country );
		}

		$data = $this->validate( $vat_number );
		$order->update_meta_data( '_vat_number_is_validated', ! is_null( $data['validation']['valid'] ) ? 'true' : 'false' );
		$order->update_meta_data( '_vat_number_is_valid', true === $data['validation']['valid'] ? 'true' : 'false' );
		$order->update_meta_data( '_billing_vat_number', $vat_number );

		// Add detailed order note about VAT validation result.
		$vat_number = $data['vat_number'] ?? '';
		$is_valid   = $data['validation']['valid'] ?? null;
		wc_eu_vat_maybe_add_order_note( $order, $vat_number, $is_valid );

		$this->maybe_apply_exemption();

		// Keep the existing VAT rejection as the only error when it already blocks checkout.
		$has_blocking_vat_error = 'reject' === $fail_handler && true !== $is_valid;
		if ( ! $has_blocking_vat_error ) {
			$this->maybe_require_location_confirmation( $billing_country, $ip_country, $location_confirmation, true === $is_valid );
		}
	}

	/**
	 * Enforces the digital-goods location declaration for Store API checkouts.
	 *
	 * @param string       $billing_country       Billing country from the order request.
	 * @param string|false $ip_country            Country detected from the request IP, or false when unavailable.
	 * @param bool         $location_confirmation Whether the customer confirmed their location.
	 * @param bool         $has_valid_vat_number  Whether this is a validated B2B transaction.
	 * @return void
	 */
	private function maybe_require_location_confirmation( $billing_country, $ip_country, $location_confirmation, $has_valid_vat_number ) {
		$requires_confirmation =
			'yes' === get_option( 'woocommerce_eu_vat_number_validate_ip', 'no' ) &&
			'yes' !== get_option( 'woocommerce_eu_vat_number_b2b', 'no' ) &&
			WC()->cart &&
			WC_EU_VAT_Number::cart_has_digital_goods() &&
			WC_EU_VAT_Number::is_self_declaration_required( $ip_country, $billing_country ) &&
			! $has_valid_vat_number;

		// Remove a location error left by an earlier attempt before deciding the current request.
		wc_eu_vat_clear_tagged_error_notices_from_session();

		if ( ! $requires_confirmation || $location_confirmation ) {
			return;
		}

		/**
		 * Filters the self declared IP address.
		 *
		 * @since 2.1.10
		 */
		$ip_address = apply_filters( 'wc_eu_vat_self_declared_ip_address', WC_Geolocation::get_ip_address() );

		wc_add_notice(
			sprintf(
				/* translators: 1: IP address, 2: billing country. */
				__( 'Your IP Address (%1$s) does not match your billing country (%2$s). European VAT laws require your IP address to match your billing country when purchasing digital goods in the EU. Please confirm you are located within your billing country using the checkbox below.', 'woocommerce-eu-vat-number' ),
				$ip_address,
				$billing_country
			),
			'error',
			wc_eu_vat_notice_data()
		);
	}

	/**
	 * Registers extensions to two rest API endpoints:
	 * 1 - a cart update endpoint to get the VAT number after it has been typed and check for
	 * vat excepmption while on the checkout form.
	 * 2 - a checkout endpoint extension to inform our frontend component about the result of
	 * the validity of the VAT number and react accordingly.
	 *
	 * @return void
	 */
	public function extend_rest_api() {
		/**
		 * A cart update endpoint to get the VAT number after it has been typed and check for
		 * vat exemption while on the checkout form.
		 */
		$extend = StoreApi::container()->get( ExtendSchema::class );

		$extend->register_endpoint_data(
			array(
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => self::IDENTIFIER,
				'schema_callback' => function () {
					return array(
						'location_confirmation' => array(
							'description' => __( 'Location confirmation.', 'woocommerce-eu-vat-number' ),
							'type'        => 'boolean',
							'context'     => array(),
						),
						'vat_number'            => array(
							'description' => __( 'VAT number.', 'woocommerce-eu-vat-number' ),
							'type'        => array( 'string', 'null' ),
							'context'     => array(),
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);

		$extend->register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::IDENTIFIER,
				'schema_callback' => function () {
					return array(
						'vat_data' => array(
							'description' => __( 'VAT Data', 'woocommerce-eu-vat-number' ),
							'type'        => 'array',
							'readonly'    => true,
						),
					);
				},
				'data_callback'   => array( $this, 'get_cart_data' ),
				'schema_type'     => ARRAY_A,
			)
		);

		$extend->register_update_callback(
			array(
				'namespace' => self::IDENTIFIER,
				'callback'  => array( $this, 'set_cart_data' ),
			)
		);
	}

	/**
	 * Returns data to be used in the cart.
	 *
	 * @return array
	 */
	public function get_cart_data() {
		$vat_number = WC_EU_VAT_Number::get_checkout_vat_number_prefill();

		// The cart response is rebuilt on every cart change, and the number here is one the
		// customer already submitted, so answer from the cache rather than the registry.
		$validation_result = $this->validate_from_cache( $vat_number );
		$vat_number        = $validation_result['vat_number'] ?? $vat_number;

		return array(
			'vat_data' => array(
				'number'                 => $vat_number,
				'is_valid'               => $validation_result['validation']['valid'] ?? false,
				'error'                  => $validation_result['validation']['error'] ?? '',
				'is_required'            => get_option( 'woocommerce_eu_vat_number_b2b', 'no' ),
				'accept_if_invalid'      => 'reject' !== get_option( 'woocommerce_eu_vat_number_failure_handling', 'reject' ),
				'cart_has_digital_goods' => WC_EU_VAT_Number::cart_has_digital_goods(),
				'needs_reset'            => $this->has_vat_state_to_reset(),
			),
		);
	}

	/**
	 * Whether an empty VAT number submitted through `set_cart_data()` would change anything.
	 *
	 * The block checkout clears leftover VAT state when it loads with an empty VAT field.
	 * That request's cart response can overwrite an address the customer is already typing,
	 * so the client only sends it when this reports there is state to clear.
	 *
	 * @since 3.2.5
	 * @return bool
	 */
	private function has_vat_state_to_reset() {
		// Without a session or customer there is nothing to inspect; keep the reset.
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->customer ) {
			return true;
		}

		return ! empty( WC()->session->get( 'vat_number' ) )
			|| null !== WC()->session->get( 'wc_eu_vat_used_shipping_country', null )
			|| (bool) WC()->customer->get_is_vat_exempt();
	}

	/**
	 * Sets the data for the cart and applies the VAT exemption if needed.
	 *
	 * @param array $data Extension data received when the cart is updated.
	 */
	public function set_cart_data( $data ) {
		if ( ! isset( $data['vat_number'] ) ) {
			return;
		}

		$vat_number = $data['vat_number'];

		/**
		 * If VAT is empty:
		 * - Remove VAT from session.
		 * - Set VAT exemption to false.
		 */
		if ( empty( $vat_number ) ) {
			WC()->session->set( 'vat_number', null );
			WC()->session->set( 'wc_eu_vat_used_shipping_country', null );
			WC()->customer->set_is_vat_exempt( false );

			return;
		}

		/*
		 * The billing_country, shipping_country, needs_shipping and use_shipping_country keys in $data
		 * are client-supplied and deliberately ignored: the validation country must come from the
		 * customer address stored on the server, or a guest could validate against any country.
		 */
		$this->set_vat_country_from_customer();

		$validation_result = $this->validate( $vat_number );
		$vat_number        = $validation_result['vat_number'] ?? $vat_number;

		$this->maybe_set_vat_exemption( $validation_result );

		/**
		 * We'll save the VAT number in the session if valid so
		 * that it is available to the customer on page refresh.
		 */
		WC()->session->set( 'vat_number', $vat_number );
	}

	/**
	 * Re-validates the session VAT number against the customer's current address and re-applies the exemption.
	 *
	 * Hooked to the Store API customer-update actions, which fire before cart totals are calculated, so a
	 * stale exemption from a previous address never carries into the totals or the order.
	 *
	 * @since 3.2.2
	 * @return void
	 */
	public function refresh_vat_exemption() {
		if ( ! WC()->session || ! WC()->customer ) {
			return;
		}

		$vat_number = WC()->session->get( 'vat_number' );

		if ( ! is_string( $vat_number ) || '' === $vat_number ) {
			return;
		}

		list( $country, $use_shipping_context ) = $this->get_vat_country_from_customer();

		// The block checkout sends update-customer on every address edit. Keep a
		// confirmed exemption when the validation context is unchanged, but retry
		// non-exempt customers so a temporary registry failure can recover on a
		// later checkout recalculation. Success and failure caches prevent repeated
		// registry requests while an answer is still fresh.
		if ( WC()->session->get( 'wc_eu_vat_current_country' ) === $country
			&& (bool) WC()->session->get( 'wc_eu_vat_used_shipping_country' ) === $use_shipping_context
			&& WC()->customer->get_is_vat_exempt() ) {
			return;
		}

		$this->set_vat_country_from_customer();
		$this->maybe_set_vat_exemption( $this->validate( $vat_number ) );
	}

	/**
	 * Re-applies a recovered VAT exemption during payment-only checkout updates.
	 *
	 * WooCommerce calculates totals before firing the draft-update action. Recalculate
	 * only when validation recovery changes the exemption so the response contains the
	 * corrected totals.
	 *
	 * @since 3.2.3
	 * @return void
	 */
	public function refresh_vat_exemption_for_draft() {
		if ( ! WC()->cart || ! WC()->customer ) {
			return;
		}

		$was_exempt = WC()->customer->get_is_vat_exempt();

		$this->refresh_vat_exemption();

		if ( WC()->customer->get_is_vat_exempt() !== $was_exempt ) {
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Returns the VAT validation country, derived from the customer address held on the server.
	 *
	 * @return array {
	 *     @type string $0 Country code to validate the VAT number against.
	 *     @type bool   $1 Whether the shipping country was used.
	 * }
	 */
	private function get_vat_country_from_customer() {
		$billing_country      = WC()->customer->get_billing_country();
		$shipping_country     = WC()->customer->get_shipping_country();
		$needs_shipping       = WC()->cart ? WC()->cart->needs_shipping_address() : false;
		$use_shipping_context = $needs_shipping && wc_eu_vat_use_shipping_country();

		if ( empty( $shipping_country ) ) {
			$shipping_country = $billing_country;
		}

		return array( $use_shipping_context ? $shipping_country : $billing_country, $use_shipping_context );
	}

	/**
	 * Stores the VAT validation country in the session, derived from the customer address held on the server.
	 *
	 * @return void
	 */
	private function set_vat_country_from_customer() {
		list( $country, $use_shipping_context ) = $this->get_vat_country_from_customer();

		WC()->session->set( 'wc_eu_vat_current_country', $country );
		WC()->session->set( 'wc_eu_vat_used_shipping_country', $use_shipping_context );
	}

	/**
	 * Checks if VAT number is formatted correctly.
	 *
	 * Signature deliberately unchanged: this is a public method on a class other plugins may
	 * extend. Cache-only validation has its own entry point, validate_from_cache().
	 *
	 * @param string|null $vat_number VAT number.
	 * @return array Information about the result of the validation.
	 */
	public function validate( $vat_number = null ) {
		return $this->run_validation( $vat_number, $this->cache_only_validation );
	}

	/**
	 * Validates from what is already known, without contacting the registry.
	 *
	 * @since 3.2.2
	 *
	 * @param string|null $vat_number VAT number.
	 * @return array Information about the result of the validation.
	 */
	public function validate_from_cache( $vat_number = null ) {
		$previous_mode               = $this->cache_only_validation;
		$this->cache_only_validation = true;

		try {
			// Keep validate() as the override point used before cache-only responses existed.
			return $this->validate( $vat_number );
		} finally {
			$this->cache_only_validation = $previous_mode;
		}
	}

	/**
	 * Shared implementation behind validate() and validate_from_cache().
	 *
	 * @since 3.2.2
	 *
	 * @param string|null $vat_number  VAT number.
	 * @param bool        $cached_only Answer from the cache only, never from the registry.
	 * @return array Information about the result of the validation.
	 */
	protected function run_validation( $vat_number = null, $cached_only = false ) {
		$vat_number = ! is_null( $vat_number ) ? $vat_number : WC()->session->get( 'vat_number' );

		if ( ! $vat_number ) {
			return array(
				'vat_number' => '',
				'validation' => array(
					'valid' => null,
					'error' => false,
				),
			);
		}

		$country               = WC()->session->get( 'wc_eu_vat_current_country' );
		$used_shipping_country = false;

		if ( ! $country ) {
			$billing_country  = WC()->customer->get_billing_country();
			$shipping_country = WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : $billing_country;
			$country          = $billing_country;

			$use_shipping_country = wc_eu_vat_use_shipping_country();
			$needs_shipping       = WC()->cart ? WC()->cart->needs_shipping_address() : false;

			if ( $use_shipping_country && $needs_shipping ) {
				$country               = $shipping_country;
				$used_shipping_country = true;
			}
		} else {
			$session_used_shipping_country = WC()->session->get( 'wc_eu_vat_used_shipping_country', null );

			if ( ! is_null( $session_used_shipping_country ) ) {
				$used_shipping_country = (bool) $session_used_shipping_country;
			} else {
				// Backward compatibility for sessions created before wc_eu_vat_used_shipping_country existed.
				$shipping_country      = WC()->customer->get_shipping_country();
				$used_shipping_country = wc_eu_vat_use_shipping_country() && $shipping_country && $country === $shipping_country;
			}
		}

		// Skip validation if country is not in the EU.
		if ( ! in_array( $country, WC_EU_VAT_Number::get_eu_countries(), true ) ) {
			return array(
				'vat_number' => $vat_number,
				'validation' => array(
					'valid' => null,
					'error' => false,
				),
			);
		}

		$fail_handler = get_option( 'woocommerce_eu_vat_number_failure_handling', 'reject' );

		// Normalize the VAT number prefix before validation (handles cases like Greece where GR != EL).
		$vat_number = WC_EU_VAT_Number::get_normalized_vat_number( $vat_number, $country );

		$is_format_valid = WC_EU_VAT_Number::validate_vat_format( $vat_number, $country );

		if ( is_wp_error( $is_format_valid ) ) {
			$data['vat_number'] = $vat_number;
			$data['validation'] = array(
				'valid' => false,
				'error' => $is_format_valid->get_error_message(),
				'code'  => $is_format_valid->get_error_code(),
			);
			WC()->session->set( 'vat_number', null );
			return $data;
		}

		$is_registered_valid = $cached_only
			? WC_EU_VAT_Number::vat_number_is_valid_from_cache( $vat_number, $country )
			: WC_EU_VAT_Number::vat_number_is_valid( $vat_number, $country );

		// Nothing cached and the registry was deliberately not asked: report it as not yet
		// known, so nothing is blocked and no error is shown.
		if ( is_null( $is_registered_valid ) ) {
			$data['vat_number'] = $vat_number;
			$data['validation'] = array(
				'valid' => null,
				'error' => false,
			);

			return $data;
		}

		// Handle WP_Error (API communication errors) according to fail_handler setting.
		if ( is_wp_error( $is_registered_valid ) ) {
			$error_code    = $is_registered_valid->get_error_code();
			$error_message = $is_registered_valid->get_error_message();

			$data['vat_number'] = $vat_number;
			$data['validation'] = array(
				'valid' => false,
				'code'  => $error_code,
				'error' => 'reject' === $fail_handler ? $error_message : false,
			);

			return $data;
		}

		$vat_number_formatted = WC_EU_VAT_Number::get_formatted_vat_number( $vat_number );

		$data['vat_number'] = $is_registered_valid ? WC_EU_VAT_Number::get_vat_number_prefix( $country ) . $vat_number_formatted : $vat_number;
		$data['validation'] = array(
			'valid' => $is_registered_valid,
			'error' => false,
		);

		if ( ! $is_registered_valid ) {
			if ( 'reject' === $fail_handler ) {
				$data['validation']['error'] = sprintf(
					/* translators: 1: VAT number field label, 2: VAT Number, 3: Address type, 4: Country */
					__( 'You have entered an invalid %1$s (%2$s) for your %3$s country (%4$s).', 'woocommerce-eu-vat-number' ),
					get_option( 'woocommerce_eu_vat_number_field_label', __( 'VAT number', 'woocommerce-eu-vat-number' ) ),
					$vat_number,
					$used_shipping_country ? __( 'shipping', 'woocommerce-eu-vat-number' ) : __( 'billing', 'woocommerce-eu-vat-number' ),
					$country
				);
			} else {
				$data['validation']['error'] = false;
			}
		}

		return $data;
	}

	/**
	 * Validates VAT Number and tries to apply the exemption given the information.
	 *
	 * @param boolean $with_notices Indicates whether to add notices or just run without any feedback.
	 * This is used while changing the field on the checkout for and when submitting the order, hence
	 * the two separate use cases.
	 *
	 * @return void
	 */
	public function maybe_apply_exemption( $with_notices = true ) {
		$validation   = $this->validate();
		$fail_handler = get_option( 'woocommerce_eu_vat_number_failure_handling', 'reject' );

		if ( false === (bool) $validation['validation']['valid'] && $with_notices ) {
			switch ( $fail_handler ) {
				case 'accept_with_vat':
				case 'accept':
					// Don't add an error notice - order should be accepted.
					break;
				default:
					// 'reject' - clear stale tagged errors, then show current error (avoids 409 carrying old messages).
					wc_eu_vat_clear_tagged_error_notices_from_session();
					wc_add_notice( $validation['validation']['error'], 'error', wc_eu_vat_notice_data() );
					break;
			}
		}
		$this->maybe_set_vat_exemption( $validation );
	}

	/**
	 * Tries to apply the exemption given the information.
	 *
	 * @param  mixed $validation Result of the validation of the VAT Number.
	 */
	private function maybe_set_vat_exemption( $validation ) {
		$fail_handler = get_option( 'woocommerce_eu_vat_number_failure_handling', 'reject' );
		$vat_number   = $validation['vat_number'] ?? '';

		if ( true === (bool) $validation['validation']['valid'] ) {
			wc_eu_vat_clear_tagged_error_notices_from_session();
			WC_EU_VAT_Number::maybe_apply_vat_exemption( $vat_number, true );
		} else {
			switch ( $fail_handler ) {
				case 'accept_with_vat':
					// Accept the order but keep VAT charged; clear stale VAT API/validation errors so Store API does not 409.
					wc_eu_vat_clear_tagged_error_notices_from_session();
					WC_EU_VAT_Number::maybe_apply_vat_exemption( $vat_number, false );
					break;
				case 'accept':
					// Accept the order and remove VAT.
					// This applies whether validation failed due to invalid number OR API error.
					// The merchant has explicitly chosen to trust customers when validation fails.
					wc_eu_vat_clear_tagged_error_notices_from_session();
					WC_EU_VAT_Number::maybe_apply_vat_exemption( $vat_number, true );
					break;
				default:
					// 'reject' - don't exempt VAT (order will be blocked anyway).
					// Stale notices are cleared in maybe_apply_exemption() before the current reject notice is added.
					WC_EU_VAT_Number::maybe_apply_vat_exemption( $vat_number, false );
					break;
			}
		}
	}
}
