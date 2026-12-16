<?php
/**
 * UK VAT Number API class
 *
 * @package woocommerce-eu-vat-number
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_EU_VAT_UK_Number_API class.
 */
class WC_EU_VAT_UK_Number_API {

	/**
	 * UK VAT Number API URL.
	 *
	 * @var string
	 */
	protected $api_url = 'https://api.service.hmrc.gov.uk/organisations/vat/check-vat-number/lookup/';

	/**
	 * UK VAT Number API Version.
	 *
	 * @var string
	 */
	protected $api_version = '1.0';


	/**
	 * Check VAT Number
	 *
	 * @param string $vat_number UK VAT Number to be validate.
	 *
	 * @return bool Whether HMRC confirmed the VAT number. False when HMRC could not find it.
	 * @throws Exception When the remote request fails.
	 * @throws UnexpectedValueException When HMRC returns an unusable response.
	 */
	public function check_vat_number( $vat_number ) {
		if ( empty( $vat_number ) ) {
			return false;
		}
		/**
		 * Filters how long a VAT lookup may take, in seconds.
		 *
		 * This filter is also applied to VIES lookups in VIES_Client::get_soap_client().
		 *
		 * @since 3.2.2
		 *
		 * @param int $timeout Time in seconds.
		 */
		$timeout = max( 1, (int) apply_filters( 'woocommerce_eu_vat_number_lookup_timeout', 10 ) );

		$api_url  = $this->api_url . $vat_number;
		$response = wp_remote_get(
			esc_url_raw( $api_url ),
			array(
				'timeout'    => $timeout,
				'headers'    => array(
					'Accept' => "application/vnd.hmrc.{$this->api_version}+json",
				),
				'user-agent' => 'WooCommerce/' . WC()->version,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$results       = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 404 === $response_code && 'NOT_FOUND' === ( $results['code'] ?? null ) ) {
			return false;
		}

		if ( 200 === $response_code && ( $results['target']['vatNumber'] ?? null ) === (string) $vat_number ) {
			return true;
		}

		throw new UnexpectedValueException( esc_html__( 'The UK VAT validation service returned an unexpected response.', 'woocommerce-eu-vat-number' ) );
	}
}
