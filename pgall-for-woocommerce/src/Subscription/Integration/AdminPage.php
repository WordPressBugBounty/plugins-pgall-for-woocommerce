<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

defined( 'ABSPATH' ) || exit;
final class AdminPage {

	public const SLUG           = 'pafw-subscriptions';
	public const DASHBOARD_SLUG = 'pafw-subscription-dashboard';
	public const PARENT         = 'pafw_setting';
	public const CAPABILITY     = 'manage_woocommerce';
	private const AFTER = 'pafw_health_status';
	private static $hooks = array();
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'in_admin_header', array( self::class, 'hide_notices' ), 1000 );
	}
	public static function unregister(): void {
		remove_action( 'admin_menu', array( self::class, 'add_menu' ), 20 );
		remove_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		remove_action( 'in_admin_header', array( self::class, 'hide_notices' ), 1000 );
		self::$hooks = array();
	}
	public static function add_menu(): void {
		$list      = add_submenu_page(
			self::PARENT,
			__( '구독관리', 'pgall-for-woocommerce' ),
			__( '구독관리', 'pgall-for-woocommerce' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' )
		);
		$dashboard = add_submenu_page(
			self::PARENT,
			__( '구독 대시보드', 'pgall-for-woocommerce' ),
			__( '구독 대시보드', 'pgall-for-woocommerce' ),
			self::CAPABILITY,
			self::DASHBOARD_SLUG,
			array( self::class, 'render' )
		);

		self::$hooks = array();
		if ( is_string( $list ) ) {
			self::$hooks['list'] = $list;
		}
		if ( is_string( $dashboard ) ) {
			self::$hooks['dashboard'] = $dashboard;
		}

		self::move_after_payment_statistics();
	}
	private static function move_after_payment_statistics(): void {
		global $submenu;

		$rows = $submenu[ self::PARENT ] ?? null;
		if ( ! is_array( $rows ) ) {
			return;
		}

		$ours   = array();
		$others = array();
		foreach ( $rows as $row ) {
			if ( in_array( $row[2] ?? '', array( self::SLUG, self::DASHBOARD_SLUG ), true ) ) {
				$ours[] = $row;
			} else {
				$others[] = $row;
			}
		}

		$position = array_search( self::AFTER, array_column( $others, 2 ), true );
		if ( false === $position ) {
			return;
		}

		array_splice( $others, (int) $position + 1, 0, $ours );
		$submenu[ self::PARENT ] = $others; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 서브메뉴 순서를 바꾼다.
	}
	public static function hide_notices(): void {
		if ( ! self::is_current_screen() ) {
			return;
		}

		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
		remove_all_actions( 'network_admin_notices' );
	}
	private static function is_current_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof \WP_Screen && in_array( $screen->id, self::$hooks, true );
	}
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( '이 화면을 볼 권한이 없습니다.', 'pgall-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap"><div id="pafw-admin-root"></div>';
		if ( ! self::built() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( '관리자 화면이 빌드되지 않았습니다. admin-app 폴더에서 npm install, npm run build 를 실행해 주세요.', 'pgall-for-woocommerce' ) . '</p></div>';
		}
		echo '</div>';
	}
	public static function enqueue( $hook_suffix ): void {
		$page = is_string( $hook_suffix ) ? array_search( $hook_suffix, self::$hooks, true ) : false;
		if ( false === $page || ! self::built() ) {
			return;
		}

		$dir   = self::build_dir();
		$asset = include $dir . '/index.min.asset.php';
		$asset = is_array( $asset ) ? $asset : array();
		$url   = plugins_url( 'admin-app/build/', dirname( __DIR__, 3 ) . '/pgall-for-woocommerce.php' );
		$ver   = (string) ( $asset['version'] ?? '1' );

		wp_enqueue_script( 'pafw-sub-admin', $url . 'index.min.js', (array) ( $asset['dependencies'] ?? array() ), $ver, true );
		wp_localize_script(
			'pafw-sub-admin',
			'pafwSubAdmin',
			array(
				'page'        => $page,
				'settingsUrl' => admin_url( 'admin.php?page=pafw_setting' ),
				// 화면의 날짜와 금액 표기에 쓴다 (브라우저 언어가 아니라 사이트 언어와 상점 통화를 따른다).
				'locale'      => str_replace( '_', '-', determine_locale() ),
				'currency'    => get_woocommerce_currency(),
				'decimals'    => wc_get_price_decimals(),
			)
		);
		// 화면 문자열 번역: languages/{도메인}-{로케일}-{스크립트 경로 해시}.json 을 읽는다.
		wp_set_script_translations( 'pafw-sub-admin', 'pgall-for-woocommerce', dirname( __DIR__, 3 ) . '/languages' );

		$css = file_exists( $dir . '/style-index.min.css' ) ? 'style-index.min.css' : '';
		if ( '' !== $css ) {
			wp_enqueue_style( 'pafw-sub-admin', $url . $css, array(), $ver );
		}
	}
	private static function build_dir(): string {
		return dirname( __DIR__, 3 ) . '/admin-app/build';
	}
	private static function built(): bool {
		return file_exists( self::build_dir() . '/index.min.asset.php' ) && file_exists( self::build_dir() . '/index.min.js' );
	}
}
