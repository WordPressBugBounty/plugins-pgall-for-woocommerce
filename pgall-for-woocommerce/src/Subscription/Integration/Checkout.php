<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Services\CartPolicy;

defined( 'ABSPATH' ) || exit;
final class Checkout {

	public const SESSION_RETURN_KEY = 'pafw_sub_return_to_checkout';
	public static function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'validate_add_to_cart' ), 20, 4 );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart_items' ) );
		add_filter( 'woocommerce_coupons_enabled', array( self::class, 'filter_coupons_enabled' ) );
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'filter_coupon_valid' ), 10, 1 );

		add_filter( 'pafw_cart_has_subscription', array( self::class, 'filter_cart_has_subscription' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'filter_gateways' ), 20 );

		add_action( 'template_redirect', array( self::class, 'maybe_redirect_guest' ) );
		add_filter( 'woocommerce_login_redirect', array( self::class, 'filter_login_redirect' ) );
		add_filter( 'woocommerce_registration_redirect', array( self::class, 'filter_login_redirect' ) );

		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'store_api_cart_errors' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'validate_store_api_checkout' ), 10, 1 );
	}
	public static function message_for( string $code ): string {
		switch ( $code ) {
			case CartPolicy::MULTIPLE:
				return __( '구독 상품은 한 번에 하나만 구매할 수 있습니다.', 'pgall-for-woocommerce' );
			case CartPolicy::QUANTITY:
				return __( '구독 상품은 수량을 1개로만 구매할 수 있습니다.', 'pgall-for-woocommerce' );
			case CartPolicy::MIXED:
				return __( '구독 상품은 다른 상품과 함께 구매할 수 없습니다.', 'pgall-for-woocommerce' );
			case CartPolicy::COUPON:
				return __( '구독 상품에는 쿠폰을 사용할 수 없습니다.', 'pgall-for-woocommerce' );
			case 'pafw_login_required':
				return __( '구독 상품은 로그인 후 구매할 수 있습니다.', 'pgall-for-woocommerce' );
			case 'pafw_existing_subscription':
				return __( '일시정지되었거나 처리 중인 구독이 있어 새로 구매할 수 없습니다. 고객센터에 문의해 주세요.', 'pgall-for-woocommerce' );
		}

		return __( '구독 상품을 구매할 수 없습니다.', 'pgall-for-woocommerce' );
	}
	private static function session(): ?\WC_Session_Handler {
		$session = WC()->session;

		return $session instanceof \WC_Session_Handler ? $session : null;
	}
	private static function cart_lines( ?\WC_Cart $cart ): array {
		$lines = array();

		if ( null === $cart ) {
			return $lines;
		}

		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;

			$lines[] = array(
				'subscription' => $product instanceof \WC_Product && ProductMeta::plan_for( $product )->enabled,
				'quantity'     => (int) ( $item['quantity'] ?? 0 ),
			);
		}

		return $lines;
	}
	private static function cart_has_subscription( ?\WC_Cart $cart ): bool {
		foreach ( self::cart_lines( $cart ) as $line ) {
			if ( $line['subscription'] ) {
				return true;
			}
		}

		return false;
	}
	public static function validate_add_to_cart( $valid, $product_id, $quantity = 1, $variation_id = 0 ): bool {
		if ( ! $valid ) {
			return false;
		}

		$product = wc_get_product( $variation_id ? (int) $variation_id : (int) $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return true;
		}

		$lines   = self::cart_lines( WC()->cart );
		$lines[] = array(
			'subscription' => ProductMeta::plan_for( $product )->enabled,
			'quantity'     => (int) $quantity,
		);

		$errors = CartPolicy::cart_errors( $lines, false );
		if ( array() === $errors ) {
			return true;
		}

		wc_add_notice( self::message_for( $errors[0] ), 'error' );

		return false;
	}
	public static function check_cart_items(): void {
		foreach ( CartPolicy::cart_errors( self::cart_lines( WC()->cart ), false ) as $code ) {
			wc_add_notice( self::message_for( $code ), 'error' );
		}
	}
	public static function store_api_cart_errors( $errors, $cart = null ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		foreach ( CartPolicy::cart_errors( self::cart_lines( $cart instanceof \WC_Cart ? $cart : WC()->cart ), false ) as $code ) {
			$errors->add( 'pafw_' . $code, self::message_for( $code ) );
		}
	}
	public static function filter_coupon_valid( $valid ) {
		if ( $valid && self::cart_has_subscription( WC()->cart ) ) {
			throw new \Exception( esc_html( self::message_for( CartPolicy::COUPON ) ), 109 );
		}

		return $valid;
	}
	public static function filter_coupons_enabled( $enabled ): bool {
		if ( ! $enabled ) {
			return false;
		}

		// WooCommerce 가 init 중에 한 번 물어 오는데, 이때(wp_loaded 이전)는 장바구니를 읽으면 안 된다 (WooCommerce 가 잘못된 사용으로 기록한다).
		// 이후 화면에서 다시 묻는 시점에는 판정한다.
		if ( ! did_action( 'wp_loaded' ) ) {
			return true;
		}

		return ! self::cart_has_subscription( function_exists( 'WC' ) ? WC()->cart : null );
	}
	public static function filter_cart_has_subscription( $has_subscription, $cart = null ): bool {
		if ( $has_subscription ) {
			return true;
		}

		return self::cart_has_subscription( $cart instanceof \WC_Cart ? $cart : WC()->cart ) || self::pay_order_has_subscription();
	}
	private static function pay_order_has_subscription(): bool {
		global $wp;

		$order_id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
		if ( $order_id < 1 ) {
			return false;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$product = $item->get_product();
				if ( $product instanceof \WC_Product && ProductMeta::plan_for( $product )->enabled ) {
					return true;
				}
			}
		}

		return false;
	}
	public static function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || ! ( self::cart_has_subscription( WC()->cart ) || self::pay_order_has_subscription() ) ) {
			return $gateways;
		}

		return array_filter(
			$gateways,
			static fn( $gateway ): bool => is_object( $gateway ) && is_callable( array( $gateway, 'supports' ) ) && (bool) call_user_func( array( $gateway, 'supports' ), 'pafw' ) && (bool) call_user_func( array( $gateway, 'supports' ), 'subscriptions' )
		);
	}
	public static function maybe_redirect_guest(): void {
		$session = self::session();
		if ( ! function_exists( 'is_checkout' ) || null === $session ) {
			return;
		}

		$is_endpoint = is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' );

		if ( ! CartPolicy::should_redirect_guest( is_checkout(), is_user_logged_in(), $is_endpoint, self::cart_has_subscription( WC()->cart ) ) ) {
			return;
		}

		$session->set_customer_session_cookie( true );
		$session->set( self::SESSION_RETURN_KEY, '1' );
		wc_add_notice( self::message_for( 'pafw_login_required' ), 'notice' );

		wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
		exit;
	}
	public static function filter_login_redirect( $redirect ) {
		$session = self::session();
		if ( null === $session || '1' !== $session->get( self::SESSION_RETURN_KEY ) ) {
			return $redirect;
		}

		$session->set( self::SESSION_RETURN_KEY, null );

		return self::cart_has_subscription( WC()->cart ) ? wc_get_checkout_url() : $redirect;
	}
	public static function validate_checkout( $data, $errors ): void {
		unset( $data );

		$code = self::checkout_error_code();
		if ( null !== $code && $errors instanceof \WP_Error ) {
			$errors->add( $code, self::message_for( $code ) );
		}
	}
	public static function validate_store_api_checkout( $order = null ): void {
		unset( $order );

		$code = self::checkout_error_code();
		if ( null !== $code ) {
			throw new RouteException( esc_html( $code ), esc_html( self::message_for( $code ) ), 403 );
		}
	}
	private static function checkout_error_code(): ?string {
		if ( ! self::cart_has_subscription( WC()->cart ) ) {
			return null;
		}

		if ( ! is_user_logged_in() ) {
			return 'pafw_login_required';
		}

		$existing = ( new SubscriptionRepository() )->find_by_user( get_current_user_id() );
		if ( ! CartPolicy::can_purchase_with( $existing ? $existing->status : null ) ) {
			return 'pafw_existing_subscription';
		}

		return null;
	}
}
