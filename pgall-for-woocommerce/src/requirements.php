<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'pafw_sub_unmet_requirements' ) ) {
	function pafw_sub_unmet_requirements( $php_version, $wcs_active, $wc_version, $multisite = false ) {
		$unmet = array();

		if ( version_compare( $php_version, '8.0', '<' ) ) {
			$unmet[] = 'php';
		}

		if ( null === $wc_version || version_compare( $wc_version, '10.0.0-dev', '<' ) ) {
			$unmet[] = 'wc';
		}

		if ( $wcs_active ) {
			$unmet[] = 'wcs';
		}

		if ( $multisite ) {
			$unmet[] = 'multisite';
		}

		return $unmet;
	}
}

if ( ! function_exists( 'pafw_sub_is_wcs_active' ) ) {
	function pafw_sub_is_wcs_active() {
		if ( class_exists( 'WC_Subscriptions', false ) || function_exists( 'wcs_is_subscription' ) ) {
			return true;
		}

		if ( function_exists( 'is_plugin_active' ) ) {
			$plugins = array(
				'woocommerce-subscriptions/woocommerce-subscriptions.php',
				'woocommerce-subscription/woocommerce-subscription.php',
			);

			foreach ( $plugins as $plugin ) {
				if ( is_plugin_active( $plugin ) ) {
					return true;
				}
			}
		}

		return false;
	}
}

if ( ! function_exists( 'pafw_sub_notice_messages' ) ) {
	function pafw_sub_notice_messages( $unmet ) {
		$messages = array();

		foreach ( $unmet as $code ) {
			if ( 'php' === $code ) {
				$messages[] = __( '심플페이 구독 기능은 PHP 8.0 이상에서만 사용할 수 있어 비활성화되었습니다. 결제 기능에는 영향이 없습니다.', 'pgall-for-woocommerce' );
			} elseif ( 'wc' === $code ) {
				$messages[] = __( '심플페이 구독 기능은 WooCommerce 10.0 이상에서만 사용할 수 있어 비활성화되었습니다. 결제 기능에는 영향이 없습니다.', 'pgall-for-woocommerce' );
			} elseif ( 'wcs' === $code ) {
				$messages[] = __( 'WooCommerce Subscriptions가 활성화되어 있어 심플페이 구독 기능이 비활성화되었습니다.', 'pgall-for-woocommerce' );
			} elseif ( 'multisite' === $code ) {
				$messages[] = __( '심플페이 구독 기능은 멀티사이트를 지원하지 않아 비활성화되었습니다. 결제 기능에는 영향이 없습니다.', 'pgall-for-woocommerce' );
			}
		}

		return $messages;
	}
}

if ( ! function_exists( 'pafw_sub_can_show_settings' ) ) {
	function pafw_sub_can_show_settings( $unmet ) {
		return array() === array_diff( $unmet, array( 'wcs' ) );
	}
}

if ( ! function_exists( 'pafw_sub_visible_notices' ) ) {
	function pafw_sub_visible_notices( $unmet, $toggle ) {
		if ( 'yes' !== $toggle ) {
			return array();
		}

		return pafw_sub_notice_messages( $unmet );
	}
}
