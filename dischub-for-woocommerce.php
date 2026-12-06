<?php
/**
 * Plugin Name:        DiscHub for WooCommerce
 * Plugin URI:         https://github.com/ManyikaMedia/dischub-for-woocommerce
 * Description:        Accept EcoCash and InnBucks payments seamlessly via DiscHub Payment Gateway on WooCommerce.
 * Version:            1.1.0
 * Author:             Manyika Media
 * Author URI:         https://manyikamedia.co.zw
 * License:            GPLv2 or later
 * License URI:        https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:        dischub-for-woocommerce
 * Domain Path:        /languages
 * Requires at least:  6.5
 * Requires PHP:       8.1
 * Requires Plugins:   woocommerce
 * WC requires at least: 8.0
 * WC tested up to:    11.3
 *
 * @package DiscHub_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Global Plugin Constants.
define( 'DISCHUB_WC_VERSION', '1.1.0' );
define( 'DISCHUB_WC_FILE', __FILE__ );
define( 'DISCHUB_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'DISCHUB_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'DISCHUB_WC_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Load plugin textdomain on init (WordPress 6.7+ requirement).
 */
function dischub_wc_load_textdomain() {
	load_plugin_textdomain( 'dischub-for-woocommerce', false, dirname( DISCHUB_WC_BASENAME ) . '/languages' );
}
add_action( 'init', 'dischub_wc_load_textdomain' );

/**
 * Declare HPOS and Checkout Block compatibility.
 * Must be executed at global scope to fire before woocommerce_init completes.
 */
function dischub_wc_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DISCHUB_WC_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DISCHUB_WC_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'dischub_wc_declare_compatibility' );

/**
 * Register WooCommerce Blocks support integration at global scope.
 */
function dischub_wc_register_blocks_support() {
	if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		require_once DISCHUB_WC_PATH . 'includes/class-dischub-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
				$payment_method_registry->register( new Dischub_Blocks_Support() );
			}
		);
	}
}
add_action( 'woocommerce_blocks_loaded', 'dischub_wc_register_blocks_support' );

/**
 * Retrieve the single registered WC_Gateway_Dischub instance without re-registering hooks.
 *
 * @return WC_Gateway_Dischub|null
 */
function dischub_wc_get_gateway() {
	if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
		return null;
	}

	$gateways = WC()->payment_gateways()->payment_gateways();
	if ( isset( $gateways['dischub'] ) && $gateways['dischub'] instanceof WC_Gateway_Dischub ) {
		return $gateways['dischub'];
	}

	return null;
}

/**
 * Primary plugin initialization routine hooked to plugins_loaded.
 */
function dischub_wc_init() {
	// Verify primary dependency presence.
	if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action( 'admin_notices', 'dischub_wc_missing_woocommerce_notice' );
		return;
	}

	// Load auxiliary currency classes after verifying WooCommerce existence.
	require_once DISCHUB_WC_PATH . 'includes/class-dischub-currencies.php';
	if ( class_exists( 'Dischub_Currencies' ) ) {
		Dischub_Currencies::init();
	}

	// Load core gateway logic and administrative interfaces.
	require_once DISCHUB_WC_PATH . 'includes/class-dischub-api.php';
	require_once DISCHUB_WC_PATH . 'includes/class-wc-gateway-dischub.php';
	require_once DISCHUB_WC_PATH . 'includes/class-dischub-admin.php';

	if ( class_exists( 'Dischub_Admin' ) ) {
		Dischub_Admin::init();
	}

	// Register payment gateway with WooCommerce framework.
	add_filter( 'woocommerce_payment_gateways', 'dischub_wc_add_gateway' );

	// Register AJAX polling endpoints.
	add_action( 'wp_ajax_dischub_poll_order_status', 'dischub_wc_ajax_poll_order_status' );
	add_action( 'wp_ajax_nopriv_dischub_poll_order_status', 'dischub_wc_ajax_poll_order_status' );
	add_action( 'wc_ajax_dischub_poll_order_status', 'dischub_wc_ajax_poll_order_status' );

	// Register Action Scheduler background reconciliation handler.
	add_action( 'dischub_wc_reconcile_pending_order', 'dischub_wc_handle_reconcile_pending_order', 10, 1 );
}
add_action( 'plugins_loaded', 'dischub_wc_init' );

/**
 * Display error notification if WooCommerce dependency is unmet.
 */
function dischub_wc_missing_woocommerce_notice() {
	?>
	<div class="notice notice-error is-dismissible">
		<p>
			<strong><?php esc_html_e( 'DiscHub for WooCommerce', 'dischub-for-woocommerce' ); ?></strong>
			<?php esc_html_e( 'requires WooCommerce to be installed and active.', 'dischub-for-woocommerce' ); ?>
		</p>
	</div>
	<?php
}

/**
 * Inject DiscHub class into registered WooCommerce gateways.
 *
 * @param array $gateways Registered gateway class names.
 * @return array Modified gateway collection.
 */
function dischub_wc_add_gateway( $gateways ) {
	$gateways[] = 'WC_Gateway_Dischub';
	return $gateways;
}

/**
 * Action Scheduler callback: Reconcile a pending DiscHub order in the background.
 *
 * @param int $order_id WooCommerce Order ID.
 */
function dischub_wc_handle_reconcile_pending_order( $order_id ) {
	$order_id = absint( $order_id );
	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! ( $order instanceof WC_Order ) || 'dischub' !== $order->get_payment_method() ) {
		return;
	}

	$gateway = dischub_wc_get_gateway();

	if ( $order->is_paid() || $order->has_status( array( 'failed', 'cancelled', 'on-hold' ) ) ) {
		if ( $gateway ) {
			$gateway->unschedule_reconciliation_checks( $order_id );
		}
		return;
	}

	$dischub_order_id = (string) $order->get_meta( '_dischub_order_id' );
	if ( '' === $dischub_order_id || ! $gateway ) {
		return;
	}

	$result = $gateway->api->check_payment_status( $dischub_order_id );
	if ( ! empty( $result['success'] ) && in_array( $result['status'] ?? '', array( 'success', 'pending', 'failed' ), true ) ) {
		if ( 'pending' === $result['status'] ) {
			$initiated_at = absint( $order->get_meta( '_dischub_initiated_at' ) );
			if ( ! $initiated_at ) {
				$date_created = $order->get_date_created();
				$initiated_at = $date_created ? $date_created->getTimestamp() : 0;
			}

			if ( $initiated_at > 0 && ( time() - $initiated_at ) >= ( 14 * MINUTE_IN_SECONDS ) ) {
				$timeout_message = __( 'DiscHub payment timed out after 15 minutes without confirmation.', 'dischub-for-woocommerce' );
				$gateway->update_order_payment_status(
					$order,
					'failed',
					$dischub_order_id,
					array(
						'status_reason' => __( 'Payment timed out after 15 minutes without confirmation.', 'dischub-for-woocommerce' ),
						'failure_note'  => $timeout_message,
					)
				);
				return;
			}
		}

		$gateway->update_order_payment_status( $order, $result['status'], $dischub_order_id, $result['data'] ?? array() );
	}
}

/**
 * AJAX Handler: Poll Order Status.
 */
function dischub_wc_ajax_poll_order_status() {
	$raw_order_id = isset( $_POST['order_id'] )
		? wp_unslash( $_POST['order_id'] )
		: ( isset( $_GET['order_id'] ) ? wp_unslash( $_GET['order_id'] ) : 0 );
	$order_id     = absint( $raw_order_id );

	$order_key = isset( $_POST['order_key'] )
		? sanitize_text_field( wp_unslash( $_POST['order_key'] ) )
		: ( isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( $_GET['order_key'] ) ) : '' );

	if ( ! $order_id || '' === $order_key ) {
		wp_send_json_error( array( 'error' => __( 'Missing order parameters.', 'dischub-for-woocommerce' ) ), 400 );
	}

	if ( false === check_ajax_referer( 'dischub_poll_order_' . $order_id, 'nonce', false ) ) {
		wp_send_json_error( array( 'error' => __( 'Security verification failed.', 'dischub-for-woocommerce' ) ), 403 );
	}

	$order = wc_get_order( $order_id );
	if ( ! ( $order instanceof WC_Order ) || 'dischub' !== $order->get_payment_method() || ! $order->key_is_valid( $order_key ) ) {
		wp_send_json_error( array( 'error' => __( 'Unauthorized order access.', 'dischub-for-woocommerce' ) ), 403 );
	}

	// Short-circuit if order has already reached a finalized or held state.
	if ( $order->is_paid() ) {
		if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
			WC()->cart->empty_cart();
		}
		wp_send_json_success(
			array(
				'status'       => 'success',
				'order_status' => $order->get_status(),
			)
		);
	}

	if ( $order->has_status( 'on-hold' ) ) {
		wp_send_json_success(
			array(
				'status'       => 'on-hold',
				'order_status' => $order->get_status(),
			)
		);
	}

	if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
		wp_send_json_success(
			array(
				'status'       => 'failed',
				'order_status' => $order->get_status(),
				'reason'       => (string) $order->get_meta( '_dischub_status_reason' ),
			)
		);
	}

	// Enforce a 5-second cooldown window per order ID to throttle outbound API calls.
	$cache_key     = 'dischub_poll_cache_' . $order_id;
	$cached_result = get_transient( $cache_key );
	if ( is_array( $cached_result ) && isset( $cached_result['status'] ) ) {
		if ( 'success' === $cached_result['status'] && function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
			WC()->cart->empty_cart();
		}
		wp_send_json_success( $cached_result );
	}

	$dischub_order_id = (string) $order->get_meta( '_dischub_order_id' );
	if ( '' === $dischub_order_id ) {
		wp_send_json_error( array( 'error' => __( 'Missing transaction reference.', 'dischub-for-woocommerce' ) ), 400 );
	}

	$gateway = dischub_wc_get_gateway();
	if ( ! $gateway ) {
		wp_send_json_error( array( 'error' => __( 'Payment subsystem unavailable.', 'dischub-for-woocommerce' ) ), 500 );
	}

	$result = $gateway->api->check_payment_status( $dischub_order_id );

	if ( ! empty( $result['success'] ) && in_array( $result['status'] ?? '', array( 'success', 'pending', 'failed' ), true ) ) {
		$status        = $result['status'];
		$lock_acquired = $gateway->update_order_payment_status( $order, $status, $dischub_order_id, $result['data'] ?? array() );

		if ( ! $lock_acquired ) {
			wp_send_json_success(
				array(
					'status'       => 'pending',
					'order_status' => $order->get_status(),
					'reason'       => '',
				)
			);
		}

		$refreshed_order = wc_get_order( $order_id );
		$fresh_status    = ( $refreshed_order instanceof WC_Order ) ? $refreshed_order->get_status() : $order->get_status();

		$response_status = $status;
		$reason          = '';

		if ( $refreshed_order instanceof WC_Order ) {
			if ( $refreshed_order->is_paid() ) {
				$response_status = 'success';
				if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
					WC()->cart->empty_cart();
				}
			} elseif ( $refreshed_order->has_status( 'on-hold' ) ) {
				$response_status = 'on-hold';
			} elseif ( $refreshed_order->has_status( array( 'failed', 'cancelled' ) ) ) {
				$response_status = 'failed';
				$reason          = (string) $refreshed_order->get_meta( '_dischub_status_reason' );
			}
		}

		$payload = array(
			'status'       => $response_status,
			'order_status' => $fresh_status,
			'reason'       => $reason,
		);

		set_transient( $cache_key, $payload, 5 );
		wp_send_json_success( $payload );
	}

	$fallback_payload = array(
		'status'       => 'pending',
		'order_status' => $order->get_status(),
		'reason'       => '',
	);
	set_transient( $cache_key, $fallback_payload, 5 );
	wp_send_json_success( $fallback_payload );
}

/**
 * Register administrative settings link on Plugins management screen.
 *
 * @param array $links Array of existing action links.
 * @return array Modified list of action links.
 */
function dischub_wc_plugin_action_links( $links ) {
	if ( ! is_array( $links ) ) {
		$links = array();
	}

	$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=dischub' );
	$custom_links = array(
		'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'dischub-for-woocommerce' ) . '</a>',
	);
	return array_merge( $custom_links, $links );
}
add_filter( 'plugin_action_links_' . DISCHUB_WC_BASENAME, 'dischub_wc_plugin_action_links' );
