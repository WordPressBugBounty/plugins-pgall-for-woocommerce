<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/requirements.php';

add_action(
	'plugins_loaded',
	function () {
		$pafw_sub_unmet = pafw_sub_unmet_requirements(
			PHP_VERSION,
			pafw_sub_is_wcs_active(),
			defined( 'WC_VERSION' ) ? WC_VERSION : null,
			function_exists( 'is_multisite' ) && is_multisite()
		);

		if ( ! empty( $pafw_sub_unmet ) ) {
			add_action(
				'admin_notices',
				function () use ( $pafw_sub_unmet ) {
					if ( ! current_user_can( 'manage_woocommerce' ) ) {
						return;
					}

					// 오토로더를 올리기 전이라 FeatureSwitch 대신 옵션을 직접 읽는다.
					$pafw_sub_messages = pafw_sub_visible_notices( $pafw_sub_unmet, get_option( 'pafw_sub_enabled', 'no' ) );

					foreach ( $pafw_sub_messages as $pafw_sub_message ) {
						echo '<div class="notice notice-warning"><p>' . esc_html( $pafw_sub_message ) . '</p></div>';
					}
				}
			);
		}

		if ( ! pafw_sub_can_show_settings( $pafw_sub_unmet ) ) {
			return;
		}

		require_once __DIR__ . '/Autoloader.php';

		// 요구사항이 충족되지 않으면 Plugin 클래스를 불러오지 못하게 한다.
		// 다른 플러그인(문자 알림톡)이 이 클래스의 존재로 구독 모듈 사용 가능 여부를 판단한다.
		\CodeMShop\PAFW\Autoloader::register(
			'CodeMShop\\PAFW\\',
			__DIR__,
			empty( $pafw_sub_unmet ) ? array() : array( 'CodeMShop\\PAFW\\Subscription\\Plugin' )
		);

		// 설정 화면 연결과 기능 토글 처리는 기능이 꺼져 있거나 WCS 가 활성이어도 동작해야 한다.
		\CodeMShop\PAFW\Subscription\Integration\SettingsFields::register();
		\CodeMShop\PAFW\Subscription\Support\FeatureSwitch::register();

		// 요구사항을 충족하고 기능을 켠 사이트에서만 모듈을 올린다 (그 외에는 구독 훅, 예약 작업, 메뉴가 없다).
		if ( empty( $pafw_sub_unmet ) && \CodeMShop\PAFW\Subscription\Support\FeatureSwitch::enabled() ) {
			\CodeMShop\PAFW\Subscription\Plugin::init();
		}
	},
	20
);
