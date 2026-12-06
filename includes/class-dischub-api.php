<?php
/**
 * DiscHub API Client
 *
 * Handles HTTP requests and responses to DiscHub payment gateway REST endpoints.
 *
 * @package DiscHub_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Dischub_API {

	const CREATE_ORDER_ENDPOINT = 'https://dischub.co.zw/api/orders/create/';
	const STATUS_CHECK_ENDPOINT = 'https://dischub.co.zw/api/payment/status/3/step/';

	/**
	 * DiscHub API Key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * DiscHub Merchant Email.
	 *
	 * @var string
	 */
	private $recipient_email;

	/**
	 * Debug logging enabled.
	 *
	 * @var bool
	 */
	private $debug_logging;

	/**
	 * WC_Logger instance.
	 *
	 * @var WC_Logger|null
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param string $api_key API key.
	 * @param string $recipient_email Merchant account email.
	 * @param bool   $debug_logging Whether to log debug messages.
	 */
	public function __construct( $api_key, $recipient_email, $debug_logging = false ) {
		$this->api_key         = trim( (string) $api_key );
		$this->recipient_email = trim( (string) $recipient_email );
		$this->debug_logging   = (bool) $debug_logging;
	}

	/**
	 * Log message if debugging is enabled.
	 *
	 * @param string $message Message to log.
	 * @param string $level 'info', 'error', 'debug', etc.
	 */
	public function log( $message, $level = 'info' ) {
		if ( ! $this->debug_logging ) {
			return;
		}

		if ( null === $this->logger && function_exists( 'wc_get_logger' ) ) {
			$this->logger = wc_get_logger();
		}

		if ( $this->logger ) {
			$this->logger->log( $level, $message, array( 'source' => 'dischub-for-woocommerce' ) );
		}
	}

	/**
	 * Normalize status strings from DiscHub API into canonical status values:
	 * 'success', 'failed', or 'pending'.
	 *
	 * @param mixed $status_raw Raw status value from DiscHub.
	 * @return string 'success'|'failed'|'pending'
	 */
	public static function normalize_status( $status_raw ) {
		if ( ! is_string( $status_raw ) && ! is_numeric( $status_raw ) ) {
			return 'pending';
		}

		$status = strtolower( trim( (string) $status_raw ) );

		if ( in_array( $status, array( 'success', 'successful', 'paid', 'completed', 'complete', 'approved', 'settled' ), true ) ) {
			return 'success';
		}

		if ( in_array( $status, array( 'failed', 'failure', 'cancelled', 'canceled', 'declined', 'rejected', 'expired', 'timed_out', 'timeout' ), true ) ) {
			return 'failed';
		}

		return 'pending';
	}

	/**
	 * Create a new direct payment order on DiscHub.
	 *
	 * @param array $args Order parameters.
	 * @return array
	 */
	public function create_order( array $args ) {
		if ( empty( $this->api_key ) || empty( $this->recipient_email ) ) {
			return array(
				'success' => false,
				'error'   => __( 'DiscHub API Key or Merchant Email is missing in settings.', 'dischub-for-woocommerce' ),
			);
		}

		$order_id = substr( trim( sanitize_text_field( (string) ( $args['order_id'] ?? '' ) ) ), 0, 30 );
		if ( '' === $order_id ) {
			return array(
				'success' => false,
				'error'   => __( 'Order reference ID is missing.', 'dischub-for-woocommerce' ),
			);
		}

		$payment_method = strtolower( trim( sanitize_text_field( (string) ( $args['payment_method'] ?? '' ) ) ) );
		if ( ! in_array( $payment_method, array( 'ecocash', 'innbucks' ), true ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Unsupported DiscHub payment method.', 'dischub-for-woocommerce' ),
			);
		}

		$sender = self::sanitize_phone_number( $args['sender'] ?? '' );
		if ( '' === $sender ) {
			return array(
				'success' => false,
				'error'   => __( 'Please provide a valid Zimbabwean mobile phone number (e.g. 0771234567 or +263771234567).', 'dischub-for-woocommerce' ),
			);
		}

		$raw_recipient_name = isset( $args['recipient_name'] )
			? (string) $args['recipient_name']
			: wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$recipient_name     = trim( sanitize_text_field( $raw_recipient_name ) );
		if ( '' === $recipient_name ) {
			$recipient_name = 'Merchant';
		}
		$recipient_name = function_exists( 'mb_substr' )
			? mb_substr( $recipient_name, 0, 100, 'UTF-8' )
			: substr( $recipient_name, 0, 100 );

		$amount = round( (float) ( $args['amount'] ?? 0 ), 2 );
		if ( $amount <= 0 || $amount >= 100000 ) {
			return array(
				'success' => false,
				'error'   => __( 'Amount must be greater than 0 and less than 100,000.', 'dischub-for-woocommerce' ),
			);
		}

		$currency = strtoupper( trim( (string) ( $args['currency'] ?? '' ) ) );
		if ( ! in_array( $currency, array( 'USD', 'ZWG' ), true ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Unsupported currency. DiscHub only accepts USD or ZWG.', 'dischub-for-woocommerce' ),
			);
		}

		$payload = array(
			'order_id'       => $order_id,
			'sender'         => $sender,
			'recipient'      => $this->recipient_email,
			'recipient_name' => $recipient_name,
			'amount'         => $amount,
			'currency'       => $currency,
			'payment_method' => $payment_method,
		);

		if ( 'ecocash' === $payment_method ) {
			$payload['payment_details'] = array(
				'ecocash_number' => $sender,
			);
		}

		$this->log( 'Initiating DiscHub Order Creation: ' . wp_json_encode( $payload ) );

		$response = wp_remote_post(
			self::CREATE_ORDER_ENDPOINT,
			array(
				'method'      => 'POST',
				'timeout'     => 45,
				'redirection' => 5,
				'httpversion' => '1.1',
				'blocking'    => true,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'X-Api-Key'    => $this->api_key,
				),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			$this->log( 'DiscHub Order Creation WP_Error: ' . $error_message, 'error' );
			return array(
				'success' => false,
				'error'   => sprintf(
					/* translators: %s: Error message from WP_Error */
					__( 'Unable to connect to DiscHub: %s', 'dischub-for-woocommerce' ),
					$error_message
				),
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$body      = wp_remote_retrieve_body( $response );
		$this->log( "DiscHub Order Creation Response (HTTP {$http_code}): " . $body );

		$data = json_decode( $body, true );

		if ( $http_code < 200 || $http_code >= 300 || ! is_array( $data ) ) {
			$error_message = is_array( $data )
				? ( $data['message'] ?? ( $data['error'] ?? ( $data['detail'] ?? '' ) ) )
				: '';
			if ( '' === trim( (string) $error_message ) ) {
				$error_message = __( 'Invalid response received from DiscHub API.', 'dischub-for-woocommerce' );
			}
			return array(
				'success' => false,
				'error'   => sanitize_text_field( (string) $error_message ),
				'data'    => is_array( $data ) ? $data : array(),
			);
		}

		$status = strtolower( trim( (string) ( $data['status'] ?? '' ) ) );

		if ( 'success' === $status ) {
			return array(
				'success'        => true,
				'is_direct'      => true,
				'payment_method' => $payment_method,
				'data'           => $data,
			);
		}

		$error_message = $data['message'] ?? ( $data['error'] ?? ( $data['detail'] ?? __( 'DiscHub transaction could not be initialized.', 'dischub-for-woocommerce' ) ) );
		return array(
			'success' => false,
			'error'   => sanitize_text_field( (string) $error_message ),
			'data'    => $data,
		);
	}

	/**
	 * Check payment status of an order on DiscHub.
	 *
	 * @param string $order_id DiscHub order ID.
	 * @return array Array with 'success' (bool), 'status' (string: 'success'|'pending'|'failed'|'error'), 'status_reason' (string), 'data' (array), 'error' (string).
	 */
	public function check_payment_status( $order_id ) {
		if ( empty( $this->api_key ) || empty( $this->recipient_email ) ) {
			return array(
				'success' => false,
				'status'  => 'error',
				'error'   => __( 'DiscHub API Key or Merchant Email is missing in settings.', 'dischub-for-woocommerce' ),
			);
		}

		$order_id = substr( trim( (string) $order_id ), 0, 30 );
		if ( '' === $order_id ) {
			return array(
				'success' => false,
				'status'  => 'error',
				'error'   => __( 'Missing DiscHub order ID.', 'dischub-for-woocommerce' ),
			);
		}

		$payload = array(
			'order_id'  => $order_id,
			'recipient' => $this->recipient_email,
		);

		$this->log( 'Checking DiscHub Payment Status for Order ID: ' . $order_id );

		$response = wp_remote_post(
			self::STATUS_CHECK_ENDPOINT,
			array(
				'method'      => 'POST',
				'timeout'     => 30,
				'httpversion' => '1.1',
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'X-Api-Key'    => $this->api_key,
				),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			$this->log( 'DiscHub Status Check WP_Error: ' . $error_message, 'error' );
			return array(
				'success' => false,
				'status'  => 'error',
				'error'   => $error_message,
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$body      = wp_remote_retrieve_body( $response );
		$this->log( "DiscHub Status Check Response (HTTP {$http_code}): " . $body );

		$data = json_decode( $body, true );

		if ( $http_code < 200 || $http_code >= 300 || ! is_array( $data ) ) {
			$error_message = is_array( $data )
				? ( $data['status_reason'] ?? ( $data['message'] ?? ( $data['error'] ?? '' ) ) )
				: '';
			if ( '' === trim( (string) $error_message ) ) {
				$error_message = __( 'Invalid response format from DiscHub status endpoint.', 'dischub-for-woocommerce' );
			}
			return array(
				'success' => false,
				'status'  => 'error',
				'error'   => sanitize_text_field( (string) $error_message ),
			);
		}

		$raw_status = isset( $data['status'] ) ? $data['status'] : ( $data['data']['status'] ?? '' );

		if ( ! is_string( $raw_status ) || '' === trim( $raw_status ) || 'error' === strtolower( trim( $raw_status ) ) ) {
			$error_message = $data['status_reason'] ?? ( $data['message'] ?? ( $data['error'] ?? __( 'Unexpected status returned by DiscHub.', 'dischub-for-woocommerce' ) ) );
			return array(
				'success' => false,
				'status'  => 'error',
				'error'   => sanitize_text_field( (string) $error_message ),
			);
		}

		$normalized    = self::normalize_status( $raw_status );
		$status_reason = sanitize_text_field( (string) ( $data['status_reason'] ?? ( $data['data']['status_reason'] ?? '' ) ) );
		$currency      = strtoupper( trim( (string) ( $data['currency'] ?? ( $data['data']['currency'] ?? '' ) ) ) );
		$raw_amount    = $data['amount'] ?? ( $data['data']['amount'] ?? null );
		$amount        = is_numeric( $raw_amount ) ? (float) $raw_amount : null;

		$normalized_data                  = $data;
		$normalized_data['status_reason'] = $status_reason;
		$normalized_data['currency']      = $currency;
		$normalized_data['amount']        = $amount;

		return array(
			'success'       => true,
			'status'        => $normalized,
			'status_reason' => $status_reason,
			'raw'           => $raw_status,
			'data'          => $normalized_data,
			'error'         => ( 'failed' === $normalized ) ? $status_reason : '',
		);
	}

	/**
	 * Normalize phone numbers to DiscHub-accepted Zimbabwean mobile format:
	 * +2637XXXXXXXX. Returns empty string if invalid.
	 *
	 * @param string $phone Raw phone number.
	 * @return string Normalized phone number or empty string.
	 */
	public static function sanitize_phone_number( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( null === $digits || '' === $digits ) {
			return '';
		}

		if ( 0 === strpos( $digits, '00263' ) ) {
			$digits = ltrim( substr( $digits, 5 ), '0' );
		} elseif ( 0 === strpos( $digits, '0263' ) ) {
			$digits = ltrim( substr( $digits, 4 ), '0' );
		} elseif ( 0 === strpos( $digits, '2630' ) ) {
			$digits = substr( $digits, 4 );
		} elseif ( 0 === strpos( $digits, '263' ) ) {
			$digits = substr( $digits, 3 );
		} elseif ( 0 === strpos( $digits, '0' ) ) {
			$digits = substr( $digits, 1 );
		} elseif ( 0 !== strpos( $digits, '7' ) ) {
			return '';
		}

		if ( 1 !== preg_match( '/^7\d{8}$/', $digits ) ) {
			return '';
		}

		return '+263' . $digits;
	}

	/**
	 * Check whether a phone number is a valid Zimbabwean mobile number.
	 *
	 * @param string $phone Raw phone number.
	 * @return bool
	 */
	public static function is_valid_zw_phone( $phone ) {
		return '' !== self::sanitize_phone_number( $phone );
	}
}
