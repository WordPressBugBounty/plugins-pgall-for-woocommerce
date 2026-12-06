<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Models\SubscriptionPlan;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Services\RetryNow;
use CodeMShop\PAFW\Subscription\Services\SubscriptionCanceller;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Settings;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class MyAccount {

	public const ENDPOINT = 'pafw-subscription';

	private const REWRITE_OPTION  = 'pafw_sub_rewrite_version';
	private const REWRITE_VERSION = '1';
	private const ACTIONS         = array( 'cancel', 'resume', 'retry' );
	public static function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu_items' ), 20 );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( self::class, 'endpoint_title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( self::class, 'render' ) );
		add_action( 'init', array( self::class, 'maybe_flush_rewrite_rules' ), 99 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_assets' ) );

		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_pafw_subscription_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}
	public static function add_query_var( $vars ): array {
		$vars                   = is_array( $vars ) ? $vars : array();
		$vars[ self::ENDPOINT ] = self::ENDPOINT;

		return $vars;
	}
	public static function menu_items( $items ): array {
		$items   = is_array( $items ) ? $items : array();
		$user_id = get_current_user_id();

		if ( $user_id < 1 || null === ( new SubscriptionRepository() )->find_by_user( $user_id ) ) {
			return $items;
		}

		$result = array();
		foreach ( $items as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'orders' === $key ) {
				$result[ self::ENDPOINT ] = __( '내 구독', 'pgall-for-woocommerce' );
			}
		}

		// 주문 메뉴가 없는 구성이면 로그아웃 앞에 붙인다.
		if ( ! isset( $result[ self::ENDPOINT ] ) ) {
			$logout = $result['customer-logout'] ?? null;
			unset( $result['customer-logout'] );
			$result[ self::ENDPOINT ] = __( '내 구독', 'pgall-for-woocommerce' );
			if ( null !== $logout ) {
				$result['customer-logout'] = $logout;
			}
		}

		return $result;
	}
	public static function endpoint_title(): string {
		return __( '내 구독', 'pgall-for-woocommerce' );
	}
	public static function maybe_flush_rewrite_rules(): void {
		if ( self::REWRITE_VERSION === get_option( self::REWRITE_OPTION ) ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::REWRITE_OPTION, self::REWRITE_VERSION );
	}
	public static function enqueue_assets(): void {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( self::ENDPOINT ) ) {
			return;
		}

		$root = dirname( __DIR__, 3 );
		$css  = $root . '/assets/subscription/my-account.css';

		wp_enqueue_style( 'pafw-sub-my-account', plugins_url( 'assets/subscription/my-account.css', $root . '/pgall-for-woocommerce.php' ), array(), file_exists( $css ) ? (string) filemtime( $css ) : '1' );

		// 결제 요청 버튼은 한 번 누르면 비활성화한다 (서버 잠금과 5분 제한이 이중 방어).
		wp_register_script( 'pafw-sub-my-account', '', array(), '1', true );
		wp_enqueue_script( 'pafw-sub-my-account' );
		wp_add_inline_script(
			'pafw-sub-my-account',
			"document.addEventListener('submit',function(e){var f=e.target;if(f&&f.hasAttribute('data-pafw-once')){var b=f.querySelector('button[type=submit]');if(b){setTimeout(function(){b.disabled=true;},0);}}});"
		);
	}
	public static function available_actions( Subscription $subscription ): array {
		switch ( $subscription->status->value ) {
			case 'active':
				return array( 'cancel', 'change_payment' );
			case 'past_due':
				return array( 'retry', 'change_payment', 'cancel' );
			case 'pending_cancel':
				return array( 'resume' );
			case 'paused':
				return array( 'cancel' );
			case 'cancelled':
			case 'expired':
				return array( 'resubscribe' );
			default: // pending.
				return array();
		}
	}
	public static function render(): void {
		echo self::render_to_string( get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 템플릿에서 이미 이스케이프한 HTML.
	}
	public static function render_to_string( int $user_id ): string {
		$subscription = $user_id > 0 ? ( new SubscriptionRepository() )->find_by_user( $user_id ) : null;

		ob_start();

		if ( null === $subscription ) {
			self::template( 'subscription/empty.php', array() );
		} else {
			$view = self::build_view( $subscription );

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 읽기 전용 화면 전환이며 상태를 바꾸지 않는다.
			$confirm = isset( $_GET['pafw_confirm'] ) ? sanitize_key( wp_unslash( (string) $_GET['pafw_confirm'] ) ) : '';
			if ( 'cancel' === $confirm && in_array( 'cancel', $view['actions'], true ) ) {
				self::template( 'subscription/confirm-cancel.php', array( 'view' => $view ) );
			} else {
				self::template( 'subscription/my-subscription.php', array( 'view' => $view ) );
			}
		}

		return (string) ob_get_clean();
	}
	public static function process_action( string $action, int $user_id ): array {
		if ( $user_id < 1 || ! in_array( $action, self::ACTIONS, true ) ) {
			return self::result( 'error', __( '요청을 처리할 수 없습니다.', 'pgall-for-woocommerce' ) );
		}

		$subscription = ( new SubscriptionRepository() )->find_by_user( $user_id );
		if ( null === $subscription ) {
			return self::result( 'error', __( '진행 중인 구독이 없습니다.', 'pgall-for-woocommerce' ) );
		}

		try {
			switch ( $action ) {
				case 'cancel':
					$after = SubscriptionCanceller::default()->cancel( $subscription->id, Actor::customer() );
					if ( SubscriptionStatus::pending_cancel() === $after->status && null !== $after->cancel_at ) {
						return self::result(
							'success',
							sprintf(
								// translators: %s: date.
								__( '구독 해지가 예약되었습니다. %s까지 이용하실 수 있으며 이후 자동 결제되지 않습니다.', 'pgall-for-woocommerce' ),
								Utc::to_site( $after->cancel_at, 'Y-m-d' )
							)
						);
					}

					return self::result( 'success', __( '구독이 해지되었습니다.', 'pgall-for-woocommerce' ) );

				case 'resume':
					SubscriptionCanceller::default()->resume( $subscription->id, Actor::customer() );

					return self::result( 'success', __( '해지 예약을 철회했습니다. 구독이 계속됩니다.', 'pgall-for-woocommerce' ) );

				default:
					$outcome = RetryNow::default()->charge_now( $subscription->id, Actor::customer() );
					if ( RetryNow::SUCCESS === $outcome['result'] ) {
						return self::result( 'success', __( '결제가 완료되었습니다. 구독이 정상으로 돌아왔습니다.', 'pgall-for-woocommerce' ) );
					}
					if ( RetryNow::WAITING === $outcome['result'] ) {
						return self::result( 'notice', __( '이전 결제의 결과를 확인하는 중입니다. 잠시 후 다시 확인해 주세요.', 'pgall-for-woocommerce' ) );
					}

					return self::result( 'error', __( '결제에 실패했습니다. 결제수단을 확인한 뒤 다시 시도해 주세요.', 'pgall-for-woocommerce' ) );
			}
		} catch ( Ex $e ) {
			return self::result( 'error', self::reason_message( $e ) );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Customer action %s failed for user %d: %s', $action, $user_id, $e->getMessage() ) );

			return self::result( 'error', __( '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.', 'pgall-for-woocommerce' ) );
		}
	}
	public static function handle_cancel(): void {
		self::handle( 'cancel' );
	}
	public static function handle_resume(): void {
		self::handle( 'resume' );
	}
	public static function handle_retry(): void {
		self::handle( 'retry' );
	}
	private static function handle( string $action ): void {
		check_admin_referer( 'pafw_subscription_' . $action );

		$result = self::process_action( $action, get_current_user_id() );

		// 폼 제출은 admin-post.php 로 들어오므로 WooCommerce 의 화면용 함수와 세션이 아직 없을 수 있다. 알림을 남기려면 먼저 준비한다.
		if ( ! function_exists( 'wc_add_notice' ) ) {
			WC()->frontend_includes();
		}
		if ( null === WC()->session && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		wc_add_notice( $result['message'], $result['type'] );

		wp_safe_redirect( wc_get_account_endpoint_url( self::ENDPOINT ) );
		exit;
	}
	private static function reason_message( Ex $e ): string {
		switch ( $e->reason() ) {
			case Ex::NOT_FOUND:
				return __( '진행 중인 구독이 없습니다.', 'pgall-for-woocommerce' );
			case Ex::BUSY:
				return __( '결제가 진행 중입니다. 잠시 후 다시 시도해 주세요.', 'pgall-for-woocommerce' );
			case Ex::TOO_LATE:
				return __( '해지 예정일이 지나 철회할 수 없습니다.', 'pgall-for-woocommerce' );
			case Ex::TOO_SOON:
				$minutes = max( 1, (int) ceil( ( (int) ( $e->data()['retry_after'] ?? 60 ) ) / 60 ) );

				return sprintf(
					// translators: %d: minutes.
					__( '방금 결제를 시도했습니다. 약 %d분 뒤에 다시 시도해 주세요.', 'pgall-for-woocommerce' ),
					$minutes
				);
		}

		return __( '현재 상태에서는 할 수 없는 요청입니다.', 'pgall-for-woocommerce' );
	}
	private static function result( string $type, string $message ): array {
		return array(
			'type'    => $type,
			'message' => $message,
		);
	}
	private static function build_view( Subscription $subscription ): array {
		$product = wc_get_product( $subscription->product_id );
		$token   = \WC_Payment_Tokens::get_customer_default_token( $subscription->user_id );
		$card    = '';
		if ( $token instanceof \WC_Payment_Token ) {
			$card = $token->get_display_name();
		}

		$grace_end = null;
		if ( null !== $subscription->last_failed_at ) {
			$grace_end = Settings::retry_policy()->expires_at( $subscription->last_failed_at );
		}

		$account = wc_get_account_endpoint_url( self::ENDPOINT );

		return array(
			'subscription'    => $subscription,
			'status_slug'     => $subscription->status->value,
			'status_label'    => $subscription->status->label(),
			'product_name'    => $product instanceof \WC_Product ? $product->get_name() : __( '(삭제된 상품)', 'pgall-for-woocommerce' ),
			'amount_html'     => wc_price( (float) $subscription->amount ),
			'period_label'    => SubscriptionPlan::from_meta( 'yes', $subscription->period_unit, (string) $subscription->period_interval )->label(),
			'next_payment'    => null !== $subscription->next_payment_at ? Utc::to_site( $subscription->next_payment_at ) : '',
			'cancel_at'       => null !== $subscription->cancel_at ? Utc::to_site( $subscription->cancel_at ) : '',
			'grace_end'       => null !== $grace_end ? Utc::to_site( $grace_end ) : '',
			'card'            => $card,
			'orders'          => self::recent_orders( $subscription ),
			'actions'         => self::available_actions( $subscription ),
			'account_url'     => $account,
			'confirm_url'     => add_query_arg( 'pafw_confirm', 'cancel', $account ),
			'payment_url'     => wc_get_account_endpoint_url( 'payment-methods' ),
			'resubscribe_url' => self::resubscribe_url( $product ),
		);
	}
	private static function recent_orders( Subscription $subscription ): array {
		$orders = wc_get_orders(
			array(
				'customer_id' => $subscription->user_id,
				'limit'       => 5,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'status'      => 'any',
				'meta_key'    => '_pafw_subscription_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'  => (string) $subscription->id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		$rows = array();
		foreach ( $orders as $order ) {
			// 조회 조건이 무시되는 저장소를 만나도 다른 주문을 보여 주지 않는다.
			if ( (string) $subscription->id !== (string) $order->get_meta( '_pafw_subscription_id' ) ) {
				continue;
			}

			$created = $order->get_date_created();
			$rows[]  = array(
				'number' => (string) $order->get_order_number(),
				'url'    => $order->get_view_order_url(),
				'date'   => null !== $created ? wc_format_datetime( $created ) : '',
				'total'  => $order->get_formatted_order_total(),
				'status' => wc_get_order_status_name( $order->get_status() ),
			);
		}

		return $rows;
	}
	private static function resubscribe_url( $product ): string {
		if ( $product instanceof \WC_Product && 'publish' === $product->get_status() && ProductMeta::plan_for( $product )->enabled ) {
			return $product->get_permalink();
		}

		return wc_get_page_permalink( 'shop' );
	}
	private static function template( string $name, array $args ): void {
		wc_get_template( $name, $args, 'pafw/', dirname( __DIR__, 3 ) . '/templates/' );
	}
}
