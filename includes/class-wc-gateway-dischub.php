<?php
/**
 * DiscHub WooCommerce Payment Gateway Class
 *
 * Implements WC_Payment_Gateway for DiscHub Zimbabwean payment gateway.
 * Supports Seamless On-Site Mobile Money (EcoCash & InnBucks).
 *
 * @package DiscHub_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_Gateway_Dischub extends WC_Payment_Gateway {

	/**
	 * Action Scheduler hook name for pending order reconciliation.
	 */
	const RECONCILE_ACTION_HOOK = 'dischub_wc_reconcile_pending_order';

	/**
	 * Action Scheduler group name.
	 */
	const RECONCILE_ACTION_GROUP = 'dischub-for-woocommerce';

	/**
	 * DiscHub API Client instance.
	 *
	 * @var Dischub_API
	 */
	public $api;

	/**
	 * DiscHub API Key.
	 *
	 * @var string
	 */
	public $api_key;

	/**
	 * DiscHub Merchant Recipient Email.
	 *
	 * @var string
	 */
	public $recipient_email;

	/**
	 * Debug logging enabled.
	 *
	 * @var string
	 */
	public $debug;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'dischub';
		$this->has_fields         = true;
		$this->method_title       = __( 'DiscHub (EcoCash & InnBucks)', 'dischub-for-woocommerce' );
		$this->method_description = __( 'Accept seamless mobile payments via EcoCash and InnBucks securely through DiscHub.', 'dischub-for-woocommerce' );
		$this->icon               = DISCHUB_WC_URL . 'assets/images/dischub-badge.svg';
		$this->supports           = array( 'products' );

		// Load form fields and settings.
		$this->init_form_fields();
		$this->init_settings();

		// Define user configuration variables.
		$this->title           = $this->get_option( 'title', __( 'DiscHub (EcoCash & InnBucks)', 'dischub-for-woocommerce' ) );
		$this->description     = $this->get_option( 'description', __( 'Pay securely on this website with EcoCash or InnBucks.', 'dischub-for-woocommerce' ) );
		$this->api_key         = $this->get_option( 'api_key' );
		$this->recipient_email = $this->get_option( 'recipient_email' );
		$this->debug           = $this->get_option( 'debug' );

		// Initialize API client.
		$this->api = new Dischub_API(
			$this->api_key,
			$this->recipient_email,
			'yes' === $this->debug
		);

		// Actions & Hooks.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_wc_gateway_dischub', array( $this, 'handle_webhook' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_onsite_assets' ) );
		add_action( 'template_redirect', array( $this, 'handle_payment_redirects' ) );

		// Render Waiting/Polling Widget on order-pay receipt page and clean confirmation on Thank You page.
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'render_receipt_payment_widget' ) );
		add_action( 'woocommerce_before_thankyou', array( $this, 'render_onsite_thankyou_widget' ), 5 );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'render_onsite_thankyou_widget' ), 5 );
	}

	/**
	 * Initialize Gateway Settings Form Fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable/Disable', 'dischub-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable DiscHub (EcoCash & InnBucks)', 'dischub-for-woocommerce' ),
				'default' => 'no',
			),
			'title'           => array(
				'title'       => __( 'Title', 'dischub-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Payment gateway title visible to customers on checkout.', 'dischub-for-woocommerce' ),
				'default'     => __( 'DiscHub (EcoCash & InnBucks)', 'dischub-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'dischub-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Payment method description visible on checkout.', 'dischub-for-woocommerce' ),
				'default'     => __( 'Pay securely on this website with EcoCash or InnBucks.', 'dischub-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_key'         => array(
				'title'       => __( 'DiscHub API Key', 'dischub-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Enter your DiscHub API Key generated from your DiscHub Merchant Dashboard.', 'dischub-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
				'placeholder' => 'e.g. 6945f57cdbf14b00812cb15df1933f2a',
			),
			'recipient_email' => array(
				'title'       => __( 'DiscHub Merchant Email', 'dischub-for-woocommerce' ),
				'type'        => 'email',
				'description' => __( 'The email address associated with your DiscHub merchant account.', 'dischub-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
				'placeholder' => 'e.g. merchant@yourdomain.com',
			),
			'debug'           => array(
				'title'       => __( 'Debug Logging', 'dischub-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable debug logging to WooCommerce logs', 'dischub-for-woocommerce' ),
				'default'     => 'no',
				'description' => sprintf(
					/* translators: %s: URL to WooCommerce logs */
					__( 'View logs in <a href="%s">WooCommerce &gt; Status &gt; Logs</a> (look for dischub-for-woocommerce).', 'dischub-for-woocommerce' ),
					esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) )
				),
			),
		);
	}

	/**
	 * Verify that the current request has permission to view or poll a given order's status.
	 *
	 * @param WC_Order $order WooCommerce Order object.
	 * @return bool
	 */
	private function can_access_order_status( WC_Order $order ) {
		$request_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' !== $request_key && $order->key_is_valid( $request_key ) ) {
			return true;
		}

		$order_user_id = (int) $order->get_user_id();
		return is_user_logged_in() && $order_user_id > 0 && $order_user_id === get_current_user_id();
	}

	/**
	 * Handle clean redirects between the order-pay receipt page and order-received Thank You page.
	 */
	public function handle_payment_redirects() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			return;
		}

		// Case 1: Customer returns to order-pay receipt URL after payment was already confirmed (e.g., via Action Scheduler).
		if ( is_wc_endpoint_url( 'order-pay' ) && ! isset( $_GET['pay_for_order'] ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			if ( ! $order_id ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
				return;
			}

			if ( $order->is_paid() || $order->has_status( 'on-hold' ) ) {
				if ( $order->is_paid() && function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
					WC()->cart->empty_cart();
				}
				wp_safe_redirect( $this->get_return_url( $order ) );
				exit;
			}

			return;
		}

		// Case 2: Customer visits order-received while order is still pending confirmation.
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			$order_id = absint( get_query_var( 'order-received' ) );
			if ( ! $order_id ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
				return;
			}

			if ( $order->has_status( 'pending' ) ) {
				$has_ref = '' !== (string) $order->get_meta( '_dischub_order_id' );
				wp_safe_redirect( $order->get_checkout_payment_url( $has_ref ) );
				exit;
			}
		}
	}

	/**
	 * Enqueue frontend assets cleanly across order-pay receipt, order-received, and checkout/form-pay screens.
	 */
	public function enqueue_onsite_assets() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			return;
		}

		// 1. Order-Pay Receipt Screen (where waiting/polling runs).
		if ( is_wc_endpoint_url( 'order-pay' ) && ! isset( $_GET['pay_for_order'] ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			if ( ! $order_id ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
				return;
			}

			wp_enqueue_style(
				'dischub-onsite-css',
				DISCHUB_WC_URL . 'assets/css/dischub-onsite.css',
				array(),
				DISCHUB_WC_VERSION
			);

			if ( $order->is_paid() || $order->has_status( array( 'failed', 'cancelled', 'on-hold' ) ) ) {
				return;
			}

			wp_enqueue_script(
				'dischub-onsite-js',
				DISCHUB_WC_URL . 'assets/js/dischub-onsite.js',
				array(),
				DISCHUB_WC_VERSION,
				true
			);

			wp_localize_script(
				'dischub-onsite-js',
				'dischubOnsiteConfig',
				array(
					'ajaxUrl'   => WC_AJAX::get_endpoint( 'dischub_poll_order_status' ),
					'orderId'   => $order->get_id(),
					'orderKey'  => $order->get_order_key(),
					'nonce'     => wp_create_nonce( 'dischub_poll_order_' . $order->get_id() ),
					'returnUrl' => esc_url_raw( $this->get_return_url( $order ) ),
					'payUrl'    => esc_url_raw( $order->get_checkout_payment_url( false ) ),
					'i18n'      => array(
						'checkingIn'       => __( 'Checking for payment confirmation in:', 'dischub-for-woocommerce' ),
						'verifying'        => __( 'Verifying payment with DiscHub...', 'dischub-for-woocommerce' ),
						'verifyingBtn'     => __( 'Verifying with DiscHub...', 'dischub-for-woocommerce' ),
						'manualCheckBtn'   => __( "I've Approved on My Phone - Check Status Now", 'dischub-for-woocommerce' ),
						'confirmed'        => __( 'Payment Confirmed! Redirecting to your order confirmation...', 'dischub-for-woocommerce' ),
						'onHold'           => __( 'Payment received and placed on hold for verification. Redirecting...', 'dischub-for-woocommerce' ),
						'failed'           => __( 'Payment Failed or Timed Out. Please try again.', 'dischub-for-woocommerce' ),
						/* translators: %s: Failure reason from DiscHub */
						'failedWithReason' => __( 'Payment Failed: %s', 'dischub-for-woocommerce' ),
						'timedOut'         => __( "Payment timed out or was not approved in time. Please try again, or click 'Check Status Again' if you just approved the prompt.", 'dischub-for-woocommerce' ),
						'retryBtn'         => __( 'Try Paying Again', 'dischub-for-woocommerce' ),
						'checkAgainBtn'    => __( 'Check Status Again', 'dischub-for-woocommerce' ),
						'waitingNextCheck' => __( 'Waiting for mobile approval. Next check in:', 'dischub-for-woocommerce' ),
						'retryingIn'       => __( 'Retrying in:', 'dischub-for-woocommerce' ),
						'stillWaiting'     => __( 'Still waiting for approval. Please click the button below to verify.', 'dischub-for-woocommerce' ),
						'networkError'     => __( 'Connection error while checking status. Retrying in:', 'dischub-for-woocommerce' ),
					),
				)
			);
			return;
		}

		// 2. Order-Received / Thank You Screen (CSS only; no polling JS).
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			$order_id = absint( get_query_var( 'order-received' ) );
			if ( ! $order_id ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
				return;
			}

			wp_enqueue_style(
				'dischub-onsite-css',
				DISCHUB_WC_URL . 'assets/css/dischub-onsite.css',
				array(),
				DISCHUB_WC_VERSION
			);
			return;
		}

		// 3. Classic Checkout & form-pay.php (scoped radio button alignment styles + instant processing feedback).
		$is_form_pay         = is_wc_endpoint_url( 'order-pay' ) && isset( $_GET['pay_for_order'] );
		$is_classic_checkout = function_exists( 'is_checkout' ) && is_checkout();

		if ( ( $is_classic_checkout || $is_form_pay ) && $this->is_available() ) {
			wp_enqueue_style(
				'dischub-onsite-css',
				DISCHUB_WC_URL . 'assets/css/dischub-onsite.css',
				array(),
				DISCHUB_WC_VERSION
			);

			wp_enqueue_script(
				'dischub-checkout-js',
				DISCHUB_WC_URL . 'assets/js/dischub-checkout.js',
				array( 'jquery' ),
				DISCHUB_WC_VERSION,
				true
			);

			wp_localize_script(
				'dischub-checkout-js',
				'dischubCheckoutConfig',
				array(
					'i18n' => array(
						'sendingEcocash'    => __( 'Sending EcoCash Prompt...', 'dischub-for-woocommerce' ),
						'sendingInnbucks'   => __( 'Generating InnBucks Code...', 'dischub-for-woocommerce' ),
						'processingGeneric' => __( 'Initiating DiscHub Payment...', 'dischub-for-woocommerce' ),
					),
				)
			);
		}
	}

	/**
	 * Render payment fields on Classic Checkout and Order Pay page.
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}

		$billing_phone = '';
		if ( is_object( WC()->checkout ) && is_callable( array( WC()->checkout, 'get_value' ) ) ) {
			$billing_phone = (string) WC()->checkout->get_value( 'billing_phone' );
		}

		if ( '' === trim( $billing_phone ) && function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$pay_order_id = absint( get_query_var( 'order-pay' ) );
			$pay_order    = $pay_order_id ? wc_get_order( $pay_order_id ) : false;
			if ( $pay_order instanceof WC_Order ) {
				$billing_phone = (string) $pay_order->get_billing_phone();
			}
		}
		?>
		<div id="wc-<?php echo esc_attr( $this->id ); ?>-form" class="wc-payment-form dischub-checkout-form">
			<fieldset class="dischub-payment-methods">
				<legend class="dischub-payment-methods-legend">
					<?php esc_html_e( 'Select Payment Method:', 'dischub-for-woocommerce' ); ?>
				</legend>
				<div class="dischub-method-options">
					<label class="dischub-method-option" for="dischub_method_ecocash">
						<input type="radio" id="dischub_method_ecocash" class="dischub-method-radio" name="dischub_selected_method" value="ecocash" checked="checked" />
						<span class="dischub-method-text">
							<strong><?php esc_html_e( 'EcoCash', 'dischub-for-woocommerce' ); ?></strong>
							(<?php esc_html_e( 'PIN prompt sent directly to your phone', 'dischub-for-woocommerce' ); ?>)
						</span>
					</label>
					<label class="dischub-method-option" for="dischub_method_innbucks">
						<input type="radio" id="dischub_method_innbucks" class="dischub-method-radio" name="dischub_selected_method" value="innbucks" />
						<span class="dischub-method-text">
							<strong><?php esc_html_e( 'InnBucks', 'dischub-for-woocommerce' ); ?></strong>
							(<?php esc_html_e( 'Instant Payment Code & QR Code', 'dischub-for-woocommerce' ); ?>)
						</span>
					</label>
				</div>
			</fieldset>

			<p class="form-row form-row-wide dischub-phone-row">
				<label for="dischub_phone_number" class="dischub-phone-label">
					<?php esc_html_e( 'Mobile Phone Number for Payment:', 'dischub-for-woocommerce' ); ?> <abbr class="required" title="<?php esc_attr_e( 'required', 'dischub-for-woocommerce' ); ?>">*</abbr>
				</label>
				<input type="tel" class="input-text dischub-phone-input" name="dischub_phone_number" id="dischub_phone_number" autocomplete="tel" placeholder="<?php esc_attr_e( 'e.g. 0774822032 or +263774822032', 'dischub-for-woocommerce' ); ?>" value="<?php echo esc_attr( $billing_phone ); ?>" />
				<small class="dischub-phone-help">
					<?php esc_html_e( 'Enter a valid Zimbabwean mobile number (07... or +2637...). If left empty, your billing phone number will be used.', 'dischub-for-woocommerce' ); ?>
				</small>
			</p>
			<div class="clear"></div>
		</div>
		<?php
	}

	/**
	 * Validate Classic Checkout and Order Pay payment fields before creating/processing order.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		$selected_method = isset( $_POST['dischub_selected_method'] )
			? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['dischub_selected_method'] ) ) ) )
			: 'ecocash';

		if ( ! in_array( $selected_method, array( 'ecocash', 'innbucks' ), true ) ) {
			wc_add_notice( esc_html__( 'Please select a valid DiscHub payment method (EcoCash or InnBucks).', 'dischub-for-woocommerce' ), 'error' );
			return false;
		}

		$raw_phone = isset( $_POST['dischub_phone_number'] )
			? sanitize_text_field( wp_unslash( $_POST['dischub_phone_number'] ) )
			: '';

		if ( '' === trim( $raw_phone ) && isset( $_POST['billing_phone'] ) ) {
			$raw_phone = sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) );
		}

		if ( '' === trim( $raw_phone ) && function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$pay_order_id = absint( get_query_var( 'order-pay' ) );
			$pay_order    = $pay_order_id ? wc_get_order( $pay_order_id ) : false;
			if ( $pay_order instanceof WC_Order ) {
				$raw_phone = (string) $pay_order->get_billing_phone();
			}
		}

		if ( ! Dischub_API::is_valid_zw_phone( $raw_phone ) ) {
			wc_add_notice(
				esc_html__( 'Please enter a valid Zimbabwean mobile phone number (e.g. 0771234567 or +263771234567) for EcoCash or InnBucks payment.', 'dischub-for-woocommerce' ),
				'error'
			);
			return false;
		}

		return true;
	}

	/**
	 * Custom Admin Settings Page.
	 */
	public function admin_options() {
		$webhook_url = WC()->api_request_url( 'wc_gateway_dischub' );
		?>
		<div class="dischub-admin-wrapper">
			<div class="dischub-header-card">
				<div class="dischub-header-brand">
					<h2><?php echo esc_html( $this->get_method_title() ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'Official WooCommerce integration for DiscHub — Accept payments in Zimbabwe via EcoCash and InnBucks.', 'dischub-for-woocommerce' ); ?>
					</p>
				</div>
				<div class="dischub-header-badges">
					<span class="dischub-badge dischub-badge-ver"><?php echo esc_html( 'v' . DISCHUB_WC_VERSION ); ?></span>
					<span class="dischub-badge dischub-badge-mode mode-live">
						<?php esc_html_e( 'Live Direct Mode', 'dischub-for-woocommerce' ); ?>
					</span>
				</div>
			</div>

			<div class="dischub-webhook-notice">
				<strong><?php esc_html_e( 'Live Direct Mode & Payment Confirmation:', 'dischub-for-woocommerce' ); ?></strong>
				<p style="margin:6px 0 8px 0;">
					<?php esc_html_e( 'Direct EcoCash and InnBucks requests run live against DiscHub (no sandbox/test mode simulation). Payment confirmation is handled automatically via real-time on-site status polling and WooCommerce Action Scheduler background checks (+2 min, +5 min, +15 min).', 'dischub-for-woocommerce' ); ?>
				</p>
				<small>
					<?php esc_html_e( 'Optional passive IPN fallback URL (only if manually configured in your DiscHub account):', 'dischub-for-woocommerce' ); ?>
				</small>
				<div class="dischub-webhook-box">
					<code><?php echo esc_html( $webhook_url ); ?></code>
				</div>
			</div>

			<table class="form-table">
				<?php $this->generate_settings_html(); ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Check if gateway is available for checkout.
	 *
	 * @return bool
	 */
	public function is_available() {
		$is_available = parent::is_available();

		if ( ! $is_available ) {
			return false;
		}

		// Ensure currency is supported (USD or ZWG).
		$currency = strtoupper( get_woocommerce_currency() );
		if ( ! in_array( $currency, array( 'USD', 'ZWG' ), true ) ) {
			return false;
		}

		// Check credentials.
		if ( empty( $this->api_key ) || empty( $this->recipient_email ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Process the payment and initialize transaction.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! ( $order instanceof WC_Order ) ) {
			wc_add_notice( esc_html__( 'Order not found. Please try again.', 'dischub-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Validate currency strictly.
		$currency = strtoupper( trim( (string) $order->get_currency() ) );
		if ( ! in_array( $currency, array( 'USD', 'ZWG' ), true ) ) {
			wc_add_notice( esc_html__( 'DiscHub only supports USD or ZWG currency orders.', 'dischub-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Validate DiscHub API amount limits (> 0 and < 100,000).
		$amount = round( (float) $order->get_total(), 2 );
		if ( $amount <= 0 || $amount >= 100000 ) {
			wc_add_notice(
				esc_html__( 'Order total is outside DiscHub supported limits (must be greater than 0 and less than 100,000).', 'dischub-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		// Selected payment method (EcoCash or InnBucks).
		$selected_method = 'ecocash';
		if ( isset( $_POST['dischub_selected_method'] ) ) {
			$selected_method = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['dischub_selected_method'] ) ) ) );
		} elseif ( isset( $_POST['payment_method_data']['dischub_selected_method'] ) ) {
			$selected_method = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['payment_method_data']['dischub_selected_method'] ) ) ) );
		}

		if ( ! in_array( $selected_method, array( 'ecocash', 'innbucks' ), true ) ) {
			wc_add_notice( esc_html__( 'Invalid DiscHub payment method selected.', 'dischub-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Customer Phone Number from custom field, Store API paymentMethodData, or billing phone.
		$raw_phone = '';
		if ( isset( $_POST['dischub_phone_number'] ) ) {
			$raw_phone = sanitize_text_field( wp_unslash( $_POST['dischub_phone_number'] ) );
		} elseif ( isset( $_POST['payment_method_data']['dischub_phone_number'] ) ) {
			$raw_phone = sanitize_text_field( wp_unslash( $_POST['payment_method_data']['dischub_phone_number'] ) );
		}

		if ( '' === trim( $raw_phone ) ) {
			$raw_phone = (string) $order->get_billing_phone();
		}

		$sender_phone = Dischub_API::sanitize_phone_number( $raw_phone );
		if ( '' === $sender_phone ) {
			wc_add_notice(
				esc_html__( 'Please enter a valid Zimbabwean mobile phone number (e.g. 0771234567 or +263771234567) for EcoCash or InnBucks payment.', 'dischub-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		// Generate a collision-resistant DiscHub order reference <= 30 characters.
		try {
			$unique_suffix = bin2hex( random_bytes( 3 ) );
		} catch ( Exception $e ) {
			$unique_suffix = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 6 );
		}
		$dischub_order_id = substr( 'WC' . $order->get_id() . '-' . $unique_suffix, 0, 30 );

		// Store name for recipient_name (max 100 chars).
		$store_name = trim( sanitize_text_field( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) );
		if ( '' === $store_name ) {
			$store_name = 'Merchant';
		}
		$store_name = function_exists( 'mb_substr' )
			? mb_substr( $store_name, 0, 100, 'UTF-8' )
			: substr( $store_name, 0, 100 );

		// API Request payload parameters.
		$args = array(
			'order_id'       => $dischub_order_id,
			'sender'         => $sender_phone,
			'recipient_name' => $store_name,
			'amount'         => $amount,
			'currency'       => $currency,
			'payment_method' => $selected_method,
		);

		$response = $this->api->create_order( $args );

		if ( empty( $response['success'] ) ) {
			$error_msg = ! empty( $response['error'] )
				? sanitize_text_field( (string) $response['error'] )
				: esc_html__( 'An error occurred while communicating with DiscHub.', 'dischub-for-woocommerce' );
			$order->add_order_note(
				sprintf(
					/* translators: %s: Error message */
					__( 'DiscHub initialization failed: %s', 'dischub-for-woocommerce' ),
					$error_msg
				)
			);
			wc_add_notice( $error_msg, 'error' );
			return array( 'result' => 'failure' );
		}

		// Clear stale retry metadata before recording fresh transaction state.
		$order->delete_meta_data( '_dischub_status_reason' );
		$order->delete_meta_data( '_dischub_code' );
		$order->delete_meta_data( '_dischub_qrcode' );
		$order->delete_meta_data( '_dischub_expiry' );

		// Save indexed transaction_id (HPOS) and transaction metadata.
		$order->set_transaction_id( $dischub_order_id );
		$order->update_meta_data( '_dischub_order_id', $dischub_order_id );
		$order->update_meta_data( '_dischub_method', $selected_method );
		$order->update_meta_data( '_dischub_status', 'pending' );
		$order->update_meta_data( '_dischub_initiated_at', time() );
		$order->update_meta_data( '_dischub_sender_phone', $sender_phone );

		if ( '' === trim( (string) $order->get_billing_phone() ) ) {
			$order->set_billing_phone( $sender_phone );
		}

		$resp_data = is_array( $response['data'] ?? null ) ? $response['data'] : array();
		$inner     = is_array( $resp_data['data'] ?? null ) ? $resp_data['data'] : array();

		$innbucks_code   = $resp_data['code'] ?? ( $inner['code'] ?? '' );
		$innbucks_qrcode = $resp_data['qrcode'] ?? ( $inner['qrcode'] ?? '' );
		$innbucks_expiry = $resp_data['expiry'] ?? ( $resp_data['expires_at'] ?? ( $resp_data['expiration'] ?? ( $inner['expiry'] ?? ( $inner['expires_at'] ?? '' ) ) ) );

		if ( ! empty( $innbucks_code ) ) {
			$order->update_meta_data( '_dischub_code', sanitize_text_field( (string) $innbucks_code ) );
		}
		if ( ! empty( $innbucks_qrcode ) ) {
			$order->update_meta_data( '_dischub_qrcode', sanitize_text_field( (string) $innbucks_qrcode ) );
		}
		if ( ! empty( $innbucks_expiry ) ) {
			$order->update_meta_data( '_dischub_expiry', sanitize_text_field( (string) $innbucks_expiry ) );
		}

		$order->save();
		delete_transient( 'dischub_poll_cache_' . $order->get_id() );

		// Ensure retried unpaid orders transition back to pending payment before scheduling checks (do not reduce stock prematurely).
		$init_note = sprintf(
			/* translators: 1: Method name, 2: DiscHub reference */
			__( 'DiscHub %1$s transaction initiated. Reference: %2$s. Awaiting payment.', 'dischub-for-woocommerce' ),
			ucfirst( $selected_method ),
			$dischub_order_id
		);

		if ( ! $order->is_paid() && ! $order->has_status( 'pending' ) ) {
			$order->update_status( 'pending', $init_note );
		} else {
			$order->add_order_note( $init_note );
		}

		// Schedule Action Scheduler background reconciliation checks (+2m, +5m, +15m).
		$this->schedule_reconciliation_checks( $order->get_id() );

		// Redirect to WooCommerce's order-pay receipt page (omitting pay_for_order=true) while keeping cart intact until paid.
		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Schedule Action Scheduler background checks for a pending DiscHub order.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 */
	public function schedule_reconciliation_checks( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		$this->unschedule_reconciliation_checks( $order_id );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$now     = time();
		$offsets = array( 120, 300, 900 );
		$args    = array( 'order_id' => $order_id );

		foreach ( $offsets as $offset ) {
			as_schedule_single_action(
				$now + $offset,
				self::RECONCILE_ACTION_HOOK,
				$args,
				self::RECONCILE_ACTION_GROUP
			);
		}
	}

	/**
	 * Unschedule pending Action Scheduler reconciliation checks for an order.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 */
	public function unschedule_reconciliation_checks( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions(
			self::RECONCILE_ACTION_HOOK,
			array( 'order_id' => $order_id ),
			self::RECONCILE_ACTION_GROUP
		);
	}

	/**
	 * Render On-Site Waiting & Polling widget on the WooCommerce order-pay receipt page (woocommerce_receipt_dischub).
	 *
	 * @param int $order_id Order ID.
	 */
	public function render_receipt_payment_widget( $order_id ) {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
			return;
		}

		$rendered   = true;
		$return_url = $this->get_return_url( $order );
		$pay_url    = $order->get_checkout_payment_url( false );
		$method     = $order->get_meta( '_dischub_method' ) ?: 'ecocash';
		$phone      = $order->get_meta( '_dischub_sender_phone' ) ?: $order->get_billing_phone();

		// Fallback if paid (template_redirect normally redirects to order-received).
		if ( $order->is_paid() ) {
			?>
			<div class="dischub-success-state">
				<h3 style="margin-top:0; color:#15803d;"><?php esc_html_e( 'Payment Confirmed Successfully', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:14px; font-size:1.05rem;"><?php esc_html_e( 'Your payment has been received and verified via DiscHub.', 'dischub-for-woocommerce' ); ?></p>
				<a href="<?php echo esc_url( $return_url ); ?>" class="dischub-action-btn">
					<?php esc_html_e( 'View Order Confirmation', 'dischub-for-woocommerce' ); ?>
				</a>
			</div>
			<?php
			return;
		}

		// Fallback if on-hold.
		if ( $order->has_status( 'on-hold' ) ) {
			?>
			<div class="dischub-on-hold-state">
				<h3 style="margin-top:0;"><?php esc_html_e( 'Payment Verification Pending', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:14px; font-size:1rem;"><?php esc_html_e( 'Your payment is currently on hold while our team verifies the transaction details.', 'dischub-for-woocommerce' ); ?></p>
				<a href="<?php echo esc_url( $return_url ); ?>" class="dischub-action-btn">
					<?php esc_html_e( 'View Order Details', 'dischub-for-woocommerce' ); ?>
				</a>
			</div>
			<?php
			return;
		}

		// If failed or cancelled, show failure state with Try Paying Again link to form-pay.
		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			$reason = (string) $order->get_meta( '_dischub_status_reason' );
			?>
			<div class="dischub-failed-state">
				<h3 style="margin-top:0;"><?php esc_html_e( 'Payment Not Completed', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:14px; font-size:1rem;">
					<?php
					if ( '' !== $reason ) {
						echo esc_html(
							sprintf(
								/* translators: %s: Failure reason */
								__( 'Your DiscHub payment could not be completed: %s', 'dischub-for-woocommerce' ),
								$reason
							)
						);
					} else {
						esc_html_e( 'Your DiscHub payment failed or timed out. You can try paying again below.', 'dischub-for-woocommerce' );
					}
					?>
				</p>
				<a href="<?php echo esc_url( $pay_url ); ?>" class="dischub-action-btn dischub-retry-btn">
					<?php esc_html_e( 'Try Paying Again', 'dischub-for-woocommerce' ); ?>
				</a>
			</div>
			<?php
			return;
		}
		?>
		<div id="dischub-onsite-widget"
			class="dischub-onsite-card"
			data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
			data-order-key="<?php echo esc_attr( $order->get_order_key() ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'dischub_poll_order_' . $order->get_id() ) ); ?>"
			data-ajax-url="<?php echo esc_url( WC_AJAX::get_endpoint( 'dischub_poll_order_status' ) ); ?>"
			data-return-url="<?php echo esc_url( $return_url ); ?>"
			data-pay-url="<?php echo esc_url( $pay_url ); ?>">

			<div class="dischub-onsite-header">
				<div style="margin-bottom: 14px;">
					<span class="dischub-onsite-badge">
						<span class="dischub-pulse-circle"></span>
						<?php esc_html_e( 'Awaiting Mobile Payment Approval', 'dischub-for-woocommerce' ); ?>
					</span>
				</div>

				<?php if ( 'ecocash' === $method ) : ?>
					<h2 class="dischub-onsite-title" style="font-size:1.6rem; margin-bottom:10px;">
						<?php esc_html_e( 'EcoCash PIN Prompt Sent', 'dischub-for-woocommerce' ); ?>
					</h2>
					<p class="dischub-onsite-desc" style="font-size:1.1rem;">
						<?php
						printf(
							/* translators: 1: Phone number, 2: Currency, 3: Amount */
							esc_html__( 'Please check your phone %1$s now and enter your EcoCash PIN to approve the payment of %2$s %3$s.', 'dischub-for-woocommerce' ),
							'<strong class="dischub-phone-highlight">' . esc_html( $phone ) . '</strong>',
							'<strong>' . esc_html( $order->get_currency() ) . '</strong>',
							'<strong>' . esc_html( $order->get_total() ) . '</strong>'
						);
						?>
					</p>
				<?php elseif ( 'innbucks' === $method ) : ?>
					<?php
					$code   = (string) $order->get_meta( '_dischub_code' );
					$qrcode = trim( (string) $order->get_meta( '_dischub_qrcode' ) );
					$expiry = trim( (string) $order->get_meta( '_dischub_expiry' ) );
					$qr_src = '';

					if ( '' !== $qrcode ) {
						if ( 1 === preg_match( '/^data:image\/(png|jpeg|jpg|svg\+xml);base64,[A-Za-z0-9+\/=\s]+$/i', $qrcode ) ) {
							$qr_src = $qrcode;
						} elseif ( 1 === preg_match( '/^[A-Za-z0-9+\/=\s]+$/', $qrcode ) ) {
							$qr_src = 'data:image/png;base64,' . preg_replace( '/\s+/', '', $qrcode );
						}
					}
					?>
					<h2 class="dischub-onsite-title"><?php esc_html_e( 'Complete with InnBucks', 'dischub-for-woocommerce' ); ?></h2>
					<div class="dischub-innbucks-box">
						<p><?php esc_html_e( 'Enter this authorization code in your InnBucks App:', 'dischub-for-woocommerce' ); ?></p>
						<div class="dischub-innbucks-code"><?php echo esc_html( '' !== $code ? $code : '---' ); ?></div>
						<?php if ( '' !== $qr_src ) : ?>
							<img src="<?php echo esc_attr( $qr_src ); ?>" alt="<?php esc_attr_e( 'InnBucks QR Code', 'dischub-for-woocommerce' ); ?>" class="dischub-qr-img" />
						<?php endif; ?>
						<?php if ( '' !== $expiry ) : ?>
							<p class="dischub-innbucks-expiry">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: Expiry time */
										__( 'Expires: %s', 'dischub-for-woocommerce' ),
										$expiry
									)
								);
								?>
							</p>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<!-- Countdown & Auto-Check Bar -->
				<div id="dischub-countdown-wrapper" class="dischub-countdown-wrapper">
					<div class="dischub-polling-status" role="status" aria-live="polite">
						<span class="dischub-spinner" id="dischub-spinner-icon" aria-hidden="true"></span>
						<span id="dischub-status-label"><?php esc_html_e( 'Checking for payment confirmation in:', 'dischub-for-woocommerce' ); ?></span>
						<strong id="dischub-countdown-sec" style="font-size:1.15rem; color:#0d6efd; margin-left:4px;">15s</strong>
					</div>
					<div id="dischub-progress-bar" class="dischub-progress-bar">
						<div id="dischub-progress-fill" class="dischub-progress-fill"></div>
					</div>
				</div>

				<div id="dischub-manual-check-wrap" style="margin-top: 14px;">
					<button type="button" id="dischub-manual-check-btn" class="dischub-action-btn">
						<?php esc_html_e( "I've Approved on My Phone - Check Status Now", 'dischub-for-woocommerce' ); ?>
					</button>
				</div>

				<div id="dischub-retry-wrap" class="dischub-retry-wrap" hidden>
					<a id="dischub-retry-btn" href="<?php echo esc_url( $pay_url ); ?>" class="dischub-action-btn dischub-retry-btn">
						<?php esc_html_e( 'Try Paying Again', 'dischub-for-woocommerce' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render clean confirmation / status banner on the Thank You / Order Received page (no polling widget).
	 *
	 * @param int $order_id Order ID.
	 */
	public function render_onsite_thankyou_widget( $order_id ) {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof WC_Order ) || $this->id !== $order->get_payment_method() || ! $this->can_access_order_status( $order ) ) {
			return;
		}

		$rendered = true;

		if ( $order->is_paid() ) {
			// Fallback cart cleanup if confirmed via background Action Scheduler job.
			if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
				WC()->cart->empty_cart();
			}
			?>
			<div class="dischub-success-state">
				<h3 style="margin-top:0; color:#15803d;"><?php esc_html_e( 'Payment Confirmed Successfully', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:0; font-size:1.05rem;"><?php esc_html_e( 'Your payment has been received and verified via DiscHub. Thank you for your order!', 'dischub-for-woocommerce' ); ?></p>
			</div>
			<?php
			return;
		}

		if ( $order->has_status( 'on-hold' ) ) {
			?>
			<div class="dischub-on-hold-state">
				<h3 style="margin-top:0;"><?php esc_html_e( 'Payment Verification Pending', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:0; font-size:1rem;"><?php esc_html_e( 'Your payment is currently on hold while our team verifies the transaction details. We will update your order shortly.', 'dischub-for-woocommerce' ); ?></p>
			</div>
			<?php
			return;
		}

		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			$reason = (string) $order->get_meta( '_dischub_status_reason' );
			?>
			<div class="dischub-failed-state">
				<h3 style="margin-top:0;"><?php esc_html_e( 'Payment Not Completed', 'dischub-for-woocommerce' ); ?></h3>
				<p style="margin-bottom:14px; font-size:1rem;">
					<?php
					if ( '' !== $reason ) {
						echo esc_html(
							sprintf(
								/* translators: %s: Failure reason */
								__( 'Your DiscHub payment could not be completed: %s', 'dischub-for-woocommerce' ),
								$reason
							)
						);
					} else {
						esc_html_e( 'Your DiscHub payment failed or timed out. You can try paying again below.', 'dischub-for-woocommerce' );
					}
					?>
				</p>
				<a href="<?php echo esc_url( $order->get_checkout_payment_url( false ) ); ?>" class="dischub-action-btn dischub-retry-btn">
					<?php esc_html_e( 'Try Paying Again', 'dischub-for-woocommerce' ); ?>
				</a>
			</div>
			<?php
		}
	}

	/**
	 * Handle passive Instant Payment Notification (IPN) fallback webhook from DiscHub.
	 */
	public function handle_webhook() {
		$raw_input = (string) file_get_contents( 'php://input', false, null, 0, 65536 );
		$this->api->log( 'Incoming DiscHub Webhook payload: ' . $raw_input );

		$data = json_decode( $raw_input, true );
		if ( ! is_array( $data ) && ! empty( $_POST ) ) {
			$data = wp_unslash( $_POST );
		}

		$raw_order_id = '';
		if ( is_array( $data ) && isset( $data['order_id'] ) && is_scalar( $data['order_id'] ) ) {
			$raw_order_id = (string) $data['order_id'];
		} elseif ( isset( $_GET['order_id'] ) ) {
			$raw_order_id = wp_unslash( $_GET['order_id'] );
		}

		$dischub_order_id = sanitize_text_field( $raw_order_id );

		if ( '' === $dischub_order_id ) {
			$this->api->log( 'Webhook error: Missing order_id in request.', 'error' );
			wp_send_json_error( array( 'message' => __( 'Missing order ID', 'dischub-for-woocommerce' ) ), 400 );
		}

		$order = $this->get_order_by_dischub_id( $dischub_order_id );

		if ( ! ( $order instanceof WC_Order ) ) {
			$this->api->log( "Webhook error: No matching WooCommerce order found for DiscHub ID: {$dischub_order_id}", 'error' );
			wp_send_json_error( array( 'message' => __( 'Order not found', 'dischub-for-woocommerce' ) ), 404 );
		}

		if ( $order->is_paid() ) {
			wp_send_json_success( array( 'message' => __( 'Order already paid', 'dischub-for-woocommerce' ) ), 200 );
		}

		$verification = $this->api->check_payment_status( $dischub_order_id );

		if ( empty( $verification['success'] ) ) {
			$this->api->log( "Webhook verification failed for Order ID {$dischub_order_id}: " . ( $verification['error'] ?? '' ), 'error' );
			wp_send_json_error( array( 'message' => __( 'Status verification failed', 'dischub-for-woocommerce' ) ), 400 );
		}

		$status = $verification['status'];
		$this->update_order_payment_status( $order, $status, $dischub_order_id, $verification['data'] ?? array() );

		wp_send_json_success( array( 'message' => __( 'Webhook processed successfully', 'dischub-for-woocommerce' ) ), 200 );
	}

	/**
	 * Build the external object cache lock key for a given order ID.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 * @return string
	 */
	private function get_lock_cache_key( $order_id ) {
		return 'dischub_order_lock_' . absint( $order_id );
	}

	/**
	 * Build the wp_options lock option name for a given order ID.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 * @return string
	 */
	private function get_lock_option_name( $order_id ) {
		return '_dischub_lock_' . absint( $order_id );
	}

	/**
	 * Acquire an atomic per-order processing lock to prevent poll/webhook/AS race conditions.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 * @param int $ttl Lock lifetime in seconds.
	 * @return bool True if lock acquired, false if already locked.
	 */
	private function acquire_order_lock( $order_id, $ttl = 30 ) {
		global $wpdb;

		$order_id = absint( $order_id );
		$ttl      = max( 5, absint( $ttl ) );
		$now      = time();
		$expires  = $now + $ttl;

		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $this->get_lock_cache_key( $order_id ), $expires, 'dischub_locks', $ttl );
		}

		$option_name = $this->get_lock_option_name( $order_id );

		// Remove expired stale locks before attempting atomic insert.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
				$option_name,
				$now
			)
		);

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$option_name,
				(string) $expires
			)
		);

		return 1 === (int) $inserted;
	}

	/**
	 * Release a previously acquired per-order processing lock.
	 *
	 * @param int $order_id WooCommerce Order ID.
	 */
	private function release_order_lock( $order_id ) {
		global $wpdb;

		$order_id = absint( $order_id );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $this->get_lock_cache_key( $order_id ), 'dischub_locks' );
			return;
		}

		$wpdb->delete(
			$wpdb->options,
			array( 'option_name' => $this->get_lock_option_name( $order_id ) ),
			array( '%s' )
		);
	}

	/**
	 * Helper: Update WooCommerce order status based on verified DiscHub status.
	 *
	 * @param WC_Order $order WooCommerce Order object.
	 * @param string   $status Status string to normalize.
	 * @param string   $dischub_order_id Transaction ID.
	 * @param array    $data Additional DiscHub payload details.
	 * @return bool True if the lock was acquired and processing ran, false otherwise.
	 */
	public function update_order_payment_status( $order, $status, $dischub_order_id, array $data = array() ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return false;
		}

		$order_id = $order->get_id();
		if ( ! $this->acquire_order_lock( $order_id ) ) {
			$this->api->log( "Order #{$order_id} status update skipped: another worker holds the lock." );
			return false;
		}

		try {
			$fresh_order = wc_get_order( $order_id );
			if ( ! ( $fresh_order instanceof WC_Order ) ) {
				return true;
			}

			if ( $fresh_order->is_paid() ) {
				$this->unschedule_reconciliation_checks( $order_id );
				return true;
			}

			$normalized_status = Dischub_API::normalize_status( $status );
			$meta_changed      = false;

			if ( (string) $fresh_order->get_meta( '_dischub_status' ) !== $normalized_status ) {
				$fresh_order->update_meta_data( '_dischub_status', $normalized_status );
				$meta_changed = true;
			}

			if ( ! empty( $data['timestamp'] ) ) {
				$paid_at = sanitize_text_field( (string) $data['timestamp'] );
				if ( (string) $fresh_order->get_meta( '_dischub_paid_at' ) !== $paid_at ) {
					$fresh_order->update_meta_data( '_dischub_paid_at', $paid_at );
					$meta_changed = true;
				}
			}

			if ( ! empty( $data['sender'] ) ) {
				$sender = sanitize_text_field( (string) $data['sender'] );
				if ( (string) $fresh_order->get_meta( '_dischub_sender' ) !== $sender ) {
					$fresh_order->update_meta_data( '_dischub_sender', $sender );
					$meta_changed = true;
				}
			}

			if ( 'success' === $normalized_status ) {
				$paid_currency  = strtoupper( trim( (string) ( $data['currency'] ?? '' ) ) );
				$order_currency = strtoupper( trim( (string) $fresh_order->get_currency() ) );

				if ( '' !== $paid_currency && $paid_currency !== $order_currency ) {
					$fresh_order->update_meta_data( '_dischub_status', 'mismatch' );
					$fresh_order->save();
					$fresh_order->update_status(
						'on-hold',
						sprintf(
							/* translators: 1: Paid currency, 2: Expected order currency, 3: DiscHub Order ID */
							__( 'DiscHub payment currency mismatch (paid %1$s, expected %2$s) for Ref %3$s. Manual verification required.', 'dischub-for-woocommerce' ),
							$paid_currency,
							$order_currency,
							$dischub_order_id
						)
					);
					$this->unschedule_reconciliation_checks( $order_id );
					delete_transient( 'dischub_poll_cache_' . $order_id );
					$this->api->log( "Order #{$order_id} placed on-hold due to currency mismatch ({$paid_currency} vs {$order_currency}).", 'warning' );
					return true;
				}

				$raw_amount = $data['amount'] ?? null;
				if ( null !== $raw_amount && is_numeric( $raw_amount ) ) {
					$paid_amount  = (float) $raw_amount;
					$order_amount = (float) $fresh_order->get_total();

					if ( abs( $paid_amount - $order_amount ) > 0.01 ) {
						$fresh_order->update_meta_data( '_dischub_status', 'mismatch' );
						$fresh_order->save();
						$fresh_order->update_status(
							'on-hold',
							sprintf(
								/* translators: 1: Paid amount, 2: Expected order amount, 3: DiscHub Order ID */
								__( 'DiscHub payment amount mismatch (paid %1$s, expected %2$s) for Ref %3$s. Manual verification required.', 'dischub-for-woocommerce' ),
								number_format( $paid_amount, 2, '.', '' ),
								number_format( $order_amount, 2, '.', '' ),
								$dischub_order_id
							)
						);
						$this->unschedule_reconciliation_checks( $order_id );
						delete_transient( 'dischub_poll_cache_' . $order_id );
						$this->api->log( "Order #{$order_id} placed on-hold due to amount mismatch ({$paid_amount} vs {$order_amount}).", 'warning' );
						return true;
					}
				}

				$display_amount   = ( null !== $raw_amount && is_numeric( $raw_amount ) ) ? number_format( (float) $raw_amount, 2, '.', '' ) : $fresh_order->get_total();
				$display_currency = '' !== $paid_currency ? $paid_currency : $order_currency;

				if ( $meta_changed ) {
					$fresh_order->save();
				}

				$fresh_order->payment_complete( $dischub_order_id );
				$fresh_order->add_order_note(
					sprintf(
						/* translators: 1: Currency, 2: Amount, 3: DiscHub Order ID */
						__( 'DiscHub Payment Confirmed: %1$s %2$s received successfully. DiscHub Ref: %3$s', 'dischub-for-woocommerce' ),
						$display_currency,
						$display_amount,
						$dischub_order_id
					)
				);
				$this->unschedule_reconciliation_checks( $order_id );
				delete_transient( 'dischub_poll_cache_' . $order_id );
				$this->api->log( "Order #{$order_id} marked as paid via DiscHub Ref {$dischub_order_id}." );
			} elseif ( 'failed' === $normalized_status ) {
				$status_reason = sanitize_text_field( (string) ( $data['status_reason'] ?? '' ) );
				if ( '' !== $status_reason && (string) $fresh_order->get_meta( '_dischub_status_reason' ) !== $status_reason ) {
					$fresh_order->update_meta_data( '_dischub_status_reason', $status_reason );
					$meta_changed = true;
				}

				if ( ! $fresh_order->has_status( 'failed' ) ) {
					if ( $meta_changed ) {
						$fresh_order->save();
					}

					$failure_note = sanitize_text_field( (string) ( $data['failure_note'] ?? '' ) );
					if ( '' !== $failure_note ) {
						$note = $failure_note;
					} elseif ( '' !== $status_reason ) {
						$note = sprintf(
							/* translators: 1: DiscHub Order ID, 2: Failure reason */
							__( 'DiscHub: Payment failed for transaction reference %1$s. Reason: %2$s', 'dischub-for-woocommerce' ),
							$dischub_order_id,
							$status_reason
						);
					} else {
						$note = sprintf(
							/* translators: %s: DiscHub Order ID */
							__( 'DiscHub: Payment failed for transaction reference %s.', 'dischub-for-woocommerce' ),
							$dischub_order_id
						);
					}

					$fresh_order->update_status( 'failed', $note );
					$this->api->log( "Order #{$order_id} marked as failed via DiscHub Ref {$dischub_order_id}." );
				} elseif ( $meta_changed ) {
					$fresh_order->save();
				}

				$this->unschedule_reconciliation_checks( $order_id );
				delete_transient( 'dischub_poll_cache_' . $order_id );
			} elseif ( 'pending' === $normalized_status ) {
				if ( $meta_changed ) {
					$fresh_order->save();
				}
				$this->api->log( "Order #{$order_id} DiscHub status is pending." );
			}

			return true;
		} finally {
			$this->release_order_lock( $order_id );
		}
	}

	/**
	 * Find WooCommerce Order by DiscHub Order ID (HPOS indexed transaction_id first, then meta_query).
	 *
	 * @param string $dischub_order_id DiscHub ID.
	 * @return WC_Order|false
	 */
	public function get_order_by_dischub_id( $dischub_order_id ) {
		$dischub_order_id = sanitize_text_field( (string) $dischub_order_id );
		if ( '' === $dischub_order_id ) {
			return false;
		}

		// 1. Indexed HPOS transaction_id lookup.
		$orders = wc_get_orders(
			array(
				'limit'          => 1,
				'payment_method' => $this->id,
				'transaction_id' => $dischub_order_id,
			)
		);

		if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
			return $orders[0];
		}

		// 2. HPOS-compatible meta_query fallback.
		$orders = wc_get_orders(
			array(
				'limit'          => 1,
				'payment_method' => $this->id,
				'meta_query'     => array(
					array(
						'key'     => '_dischub_order_id',
						'value'   => $dischub_order_id,
						'compare' => '=',
					),
				),
			)
		);

		if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
			return $orders[0];
		}

		// 3. Verified ID-prefix fallback (must match payment method and exact stored reference).
		if ( preg_match( '/^WC(\d+)-/i', $dischub_order_id, $matches ) ) {
			$wc_order_id = absint( $matches[1] );
			$order       = wc_get_order( $wc_order_id );
			if ( $order instanceof WC_Order && $this->id === $order->get_payment_method() ) {
				$stored_ref = (string) $order->get_meta( '_dischub_order_id' );
				if ( '' !== $stored_ref && hash_equals( $stored_ref, $dischub_order_id ) ) {
					return $order;
				}
			}
		}

		return false;
	}
}
