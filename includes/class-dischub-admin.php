<?php
/**
 * DiscHub Admin Functions & Meta Boxes
 *
 * Adds DiscHub transaction meta box to WooCommerce Order Edit screens (Classic and HPOS).
 *
 * @package DiscHub_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Dischub_Admin {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_meta_box' ), 10, 2 );
		add_action( 'admin_post_dischub_refresh_status', array( __CLASS__, 'handle_manual_status_refresh' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'display_admin_notices' ) );
	}

	/**
	 * Resolve the active WooCommerce order admin screen ID (HPOS or Classic).
	 *
	 * @return string
	 */
	private static function get_order_screen_id() {
		if (
			class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
			&& function_exists( 'wc_get_page_screen_id' )
		) {
			return wc_get_page_screen_id( 'shop-order' );
		}

		return 'shop_order';
	}

	/**
	 * Enqueue admin styles only on WooCommerce order screens and the DiscHub settings section.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue_admin_assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$order_screen_ids = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$order_screen_ids[] = wc_get_page_screen_id( 'shop-order' );
		}

		$is_order_screen = in_array( $screen->id, $order_screen_ids, true );

		$tab              = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section          = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		$is_dischub_panel = 'woocommerce_page_wc-settings' === $screen->id && 'checkout' === $tab && 'dischub' === $section;

		if ( $is_order_screen || $is_dischub_panel ) {
			wp_enqueue_style(
				'dischub-admin-css',
				DISCHUB_WC_URL . 'assets/css/dischub-admin.css',
				array(),
				DISCHUB_WC_VERSION
			);
		}
	}

	/**
	 * Display transient admin notices if available.
	 */
	public static function display_admin_notices() {
		$notice = get_transient( 'dischub_admin_notice_' . get_current_user_id() );
		if ( ! empty( $notice ) && is_array( $notice ) ) {
			delete_transient( 'dischub_admin_notice_' . get_current_user_id() );
			$class   = ( 'error' === ( $notice['type'] ?? '' ) ) ? 'notice-error' : 'notice-success';
			$message = $notice['message'] ?? '';
			?>
			<div class="notice <?php echo esc_attr( $class ); ?> is-dismissible">
				<p><?php echo esc_html( $message ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Register Meta Box on WooCommerce Order screen only for DiscHub orders.
	 *
	 * @param string           $post_type Current screen/post type.
	 * @param WP_Post|WC_Order $post_or_order Order or post object.
	 */
	public static function add_order_meta_box( $post_type = '', $post_or_order = null ) {
		$screen = self::get_order_screen_id();
		if ( $post_type !== $screen ) {
			return;
		}

		$order = null;
		if ( $post_or_order instanceof WC_Order ) {
			$order = $post_or_order;
		} elseif ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) {
			$order = wc_get_order( $post_or_order->ID );
		}

		if ( ! ( $order instanceof WC_Order ) || 'dischub' !== $order->get_payment_method() ) {
			return;
		}

		add_meta_box(
			'dischub_order_details',
			__( 'DiscHub Payment Information', 'dischub-for-woocommerce' ),
			array( __CLASS__, 'render_order_meta_box' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Render Meta Box content.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or Order object.
	 */
	public static function render_order_meta_box( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! ( $order instanceof WC_Order ) || 'dischub' !== $order->get_payment_method() ) {
			echo '<p>' . esc_html__( 'This order was not placed with DiscHub.', 'dischub-for-woocommerce' ) . '</p>';
			return;
		}

		$dischub_order_id = (string) $order->get_meta( '_dischub_order_id' );
		$dischub_method   = strtolower( (string) $order->get_meta( '_dischub_method' ) );
		$dischub_status   = (string) ( $order->get_meta( '_dischub_status' ) ?: 'pending' );
		$dischub_reason   = (string) $order->get_meta( '_dischub_status_reason' );
		$dischub_paid_at  = (string) $order->get_meta( '_dischub_paid_at' );
		$dischub_sender   = (string) ( $order->get_meta( '_dischub_sender' ) ?: $order->get_meta( '_dischub_sender_phone' ) );

		$method_label = 'innbucks' === $dischub_method
			? __( 'InnBucks', 'dischub-for-woocommerce' )
			: __( 'EcoCash', 'dischub-for-woocommerce' );

		$refresh_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'dischub_refresh_status',
					'order_id' => $order->get_id(),
				),
				admin_url( 'admin-post.php' )
			),
			'dischub_refresh_status_' . $order->get_id()
		);
		?>
		<div class="dischub-meta-container">
			<div class="dischub-meta-row">
				<strong><?php esc_html_e( 'DiscHub Reference:', 'dischub-for-woocommerce' ); ?></strong>
				<code><?php echo esc_html( '' !== $dischub_order_id ? $dischub_order_id : __( 'Not generated', 'dischub-for-woocommerce' ) ); ?></code>
			</div>
			<div class="dischub-meta-row">
				<strong><?php esc_html_e( 'Payment Method:', 'dischub-for-woocommerce' ); ?></strong>
				<span class="dischub-badge dischub-badge-ver"><?php echo esc_html( $method_label ); ?></span>
			</div>
			<div class="dischub-meta-row">
				<strong><?php esc_html_e( 'Payment Status:', 'dischub-for-woocommerce' ); ?></strong>
				<span class="dischub-status-badge status-<?php echo esc_attr( $dischub_status ); ?>">
					<?php echo esc_html( ucfirst( $dischub_status ) ); ?>
				</span>
			</div>
			<?php if ( '' !== $dischub_reason ) : ?>
				<div class="dischub-meta-row">
					<strong><?php esc_html_e( 'Status Reason:', 'dischub-for-woocommerce' ); ?></strong>
					<span><?php echo esc_html( $dischub_reason ); ?></span>
				</div>
			<?php endif; ?>
			<?php if ( '' !== $dischub_sender ) : ?>
				<div class="dischub-meta-row">
					<strong><?php esc_html_e( 'Sender Phone:', 'dischub-for-woocommerce' ); ?></strong>
					<span><?php echo esc_html( $dischub_sender ); ?></span>
				</div>
			<?php endif; ?>
			<?php if ( '' !== $dischub_paid_at ) : ?>
				<div class="dischub-meta-row">
					<strong><?php esc_html_e( 'Timestamp:', 'dischub-for-woocommerce' ); ?></strong>
					<span><?php echo esc_html( $dischub_paid_at ); ?></span>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $dischub_order_id ) : ?>
				<hr class="dischub-divider" />
				<div class="dischub-meta-actions">
					<a href="<?php echo esc_url( $refresh_url ); ?>" class="button button-secondary dischub-refresh-btn">
						<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Check Status on DiscHub', 'dischub-for-woocommerce' ); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle manual status refresh button click via admin-post.php.
	 */
	public static function handle_manual_status_refresh() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Unauthorized action.', 'dischub-for-woocommerce' ), 403 );
		}

		$order_id = isset( $_REQUEST['order_id'] ) ? absint( wp_unslash( $_REQUEST['order_id'] ) ) : 0;
		if ( ! $order_id ) {
			wp_die( esc_html__( 'Missing order ID.', 'dischub-for-woocommerce' ), 400 );
		}

		check_admin_referer( 'dischub_refresh_status_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof WC_Order ) || 'dischub' !== $order->get_payment_method() ) {
			wp_die( esc_html__( 'Order not found.', 'dischub-for-woocommerce' ), 404 );
		}

		$gateway          = function_exists( 'dischub_wc_get_gateway' ) ? dischub_wc_get_gateway() : null;
		$dischub_order_id = (string) $order->get_meta( '_dischub_order_id' );

		if ( ! $gateway || '' === $dischub_order_id ) {
			wp_safe_redirect( $order->get_edit_order_url() );
			exit;
		}

		$result = $gateway->api->check_payment_status( $dischub_order_id );

		if ( ! empty( $result['success'] ) ) {
			$gateway->update_order_payment_status( $order, $result['status'], $dischub_order_id, $result['data'] ?? array() );
			$status_label = ucfirst( (string) $result['status'] );
			$reason       = sanitize_text_field( (string) ( $result['status_reason'] ?? '' ) );

			if ( 'failed' === $result['status'] && '' !== $reason ) {
				$message = sprintf(
					/* translators: 1: DiscHub status, 2: DiscHub order ID, 3: Failure reason */
					__( 'DiscHub Status: %1$s for %2$s (%3$s)', 'dischub-for-woocommerce' ),
					$status_label,
					$dischub_order_id,
					$reason
				);
			} else {
				$message = sprintf(
					/* translators: 1: DiscHub status, 2: DiscHub order ID */
					__( 'DiscHub Status: %1$s for %2$s', 'dischub-for-woocommerce' ),
					$status_label,
					$dischub_order_id
				);
			}

			set_transient(
				'dischub_admin_notice_' . get_current_user_id(),
				array(
					'type'    => 'success',
					'message' => $message,
				),
				45
			);
		} else {
			$error_msg = ! empty( $result['error'] ) ? $result['error'] : __( 'Unable to retrieve status from DiscHub.', 'dischub-for-woocommerce' );
			set_transient(
				'dischub_admin_notice_' . get_current_user_id(),
				array(
					'type'    => 'error',
					'message' => $error_msg,
				),
				45
			);
		}

		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}
}
