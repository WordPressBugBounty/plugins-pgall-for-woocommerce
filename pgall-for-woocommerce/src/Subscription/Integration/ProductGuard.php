<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;
final class ProductGuard {

	private const NOTICE_TRANSIENT = 'pafw_sub_blocked_delete_';
	public static function register(): void {
		add_filter( 'pre_trash_post', array( self::class, 'guard_trash' ), 10, 2 );
		add_filter( 'pre_delete_post', array( self::class, 'guard_delete' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'render_notice' ) );
	}
	public static function unregister(): void {
		remove_filter( 'pre_trash_post', array( self::class, 'guard_trash' ), 10 );
		remove_filter( 'pre_delete_post', array( self::class, 'guard_delete' ), 10 );
		remove_action( 'admin_notices', array( self::class, 'render_notice' ) );
	}
	public static function guard_trash( $trash, $post ) {
		return self::decide( $trash, $post );
	}
	public static function guard_delete( $delete, $post ) {
		return self::decide( $delete, $post );
	}
	public static function open_count( int $product_id ): int {
		return ( new SubscriptionRepository() )->count_open_by_product( $product_id );
	}
	public static function message( int $count ): string {
		return sprintf(
			// translators: %d: number of open subscriptions.
			__( '이 상품으로 진행 중인 구독이 %d건 있어 삭제할 수 없습니다. 판매를 중단하려면 구독 옵션을 끄거나 비공개로 바꿔 주세요.', 'pgall-for-woocommerce' ),
			$count
		);
	}
	public static function render_notice(): void {
		$key     = self::NOTICE_TRANSIENT . get_current_user_id();
		$message = get_transient( $key );
		if ( ! is_string( $message ) || '' === $message ) {
			return;
		}

		delete_transient( $key );
		printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $message ) );
	}
	private static function decide( $decision, $post ) {
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return $decision;
		}

		$count = self::open_count( (int) $post->ID );
		if ( $count < 1 ) {
			return $decision;
		}

		if ( is_admin() && get_current_user_id() > 0 ) {
			set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), self::message( $count ), 60 );
		}

		return false;
	}
}
