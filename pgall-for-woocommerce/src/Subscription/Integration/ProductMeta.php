<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Models\SubscriptionPlan;

defined( 'ABSPATH' ) || exit;
final class ProductMeta {

	public const META_ENABLED  = '_pafw_sub_enabled';
	public const META_UNIT     = '_pafw_sub_period_unit';
	public const META_INTERVAL = '_pafw_sub_period_interval';
	public static function register(): void {
		add_action( 'woocommerce_product_options_pricing', array( self::class, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
		add_filter( 'woocommerce_get_price_html', array( self::class, 'filter_price_html' ), 20, 2 );
	}
	public static function plan_for( \WC_Product $product ): SubscriptionPlan {
		if ( ! $product->is_type( 'simple' ) ) {
			return SubscriptionPlan::from_meta( 'no', '', '' );
		}

		try {
			return SubscriptionPlan::from_meta(
				$product->get_meta( self::META_ENABLED, true, 'edit' ),
				$product->get_meta( self::META_UNIT, true, 'edit' ),
				$product->get_meta( self::META_INTERVAL, true, 'edit' )
			);
		} catch ( \InvalidArgumentException $e ) {
			return SubscriptionPlan::from_meta( 'no', '', '' );
		}
	}
	public static function apply( \WC_Product $product, array $input ): ?string {
		if ( 'yes' !== ( $input['enabled'] ?? 'no' ) ) {
			$product->update_meta_data( self::META_ENABLED, 'no' );

			return null;
		}

		$error = self::validate( $product, $input );
		if ( null !== $error ) {
			$product->update_meta_data( self::META_ENABLED, 'no' );

			return $error;
		}

		$product->update_meta_data( self::META_ENABLED, 'yes' );
		$product->update_meta_data( self::META_UNIT, (string) $input['unit'] );
		$product->update_meta_data( self::META_INTERVAL, (string) $input['interval'] );

		return null;
	}
	private static function validate( \WC_Product $product, array $input ): ?string {
		if ( ! $product->is_type( 'simple' ) ) {
			return __( '구독은 단순 상품에서만 설정할 수 있습니다.', 'pgall-for-woocommerce' );
		}

		$sale  = (string) $product->get_sale_price( 'edit' );
		$price = '' !== $sale ? $sale : (string) $product->get_regular_price( 'edit' );
		if ( (float) wc_format_decimal( $price ) <= 0 ) {
			return __( '구독 상품은 판매가가 0원보다 커야 합니다.', 'pgall-for-woocommerce' );
		}

		try {
			SubscriptionPlan::from_meta( 'yes', $input['unit'] ?? null, $input['interval'] ?? null );
		} catch ( \InvalidArgumentException $e ) {
			return __( '구독 결제 주기가 올바르지 않습니다. 단위(주/월/년)와 간격을 확인하세요. 간격은 주 52, 월 24, 년 5까지 지정할 수 있습니다.', 'pgall-for-woocommerce' );
		}

		return null;
	}
	public static function render(): void {
		global $product_object;

		echo '<div class="options_group show_if_simple pafw-sub-fields">';

		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_ENABLED,
				'label'       => __( '구독 상품', 'pgall-for-woocommerce' ),
				'description' => __( '이 상품을 정기결제(구독)로 판매합니다. 구독 금액은 최초 주문 총액입니다.', 'pgall-for-woocommerce' ),
				'value'       => $product_object instanceof \WC_Product ? $product_object->get_meta( self::META_ENABLED, true, 'edit' ) : 'no',
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => self::META_UNIT,
				'label'   => __( '결제 주기 단위', 'pgall-for-woocommerce' ),
				'options' => array(
					'week'  => __( '주', 'pgall-for-woocommerce' ),
					'month' => __( '월', 'pgall-for-woocommerce' ),
					'year'  => __( '년', 'pgall-for-woocommerce' ),
				),
				'value'   => $product_object instanceof \WC_Product ? (string) $product_object->get_meta( self::META_UNIT, true, 'edit' ) : 'month',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::META_INTERVAL,
				'label'             => __( '결제 주기 간격', 'pgall-for-woocommerce' ),
				'description'       => __( '1이면 매주/매월/매년, 2이면 2주/2개월/2년마다 결제합니다. (주 52, 월 24, 년 5까지)', 'pgall-for-woocommerce' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '52',
					'step' => '1',
				),
				'value'             => $product_object instanceof \WC_Product ? (string) $product_object->get_meta( self::META_INTERVAL, true, 'edit' ) : '1',
			)
		);

		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			echo '<p class="form-field"><em>' . esc_html__( '내 계정 페이지의 회원가입이 꺼져 있습니다. 구독은 회원만 구매할 수 있으므로 WooCommerce 설정 > 계정 및 개인정보에서 가입을 허용하세요.', 'pgall-for-woocommerce' ) . '</em></p>';
		}

		echo '</div>';
	}
	public static function save( \WC_Product $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC_Admin_Meta_Boxes::save_meta_boxes 가 nonce 와 edit_post 권한을 이미 검증했다.
		$input = array(
			'enabled'  => isset( $_POST[ self::META_ENABLED ] ) ? 'yes' : 'no',
			'unit'     => isset( $_POST[ self::META_UNIT ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_UNIT ] ) ) : '',
			'interval' => isset( $_POST[ self::META_INTERVAL ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_INTERVAL ] ) ) : '',
		);
		// phpcs:enable

		$error = self::apply( $product, $input );

		if ( null !== $error && class_exists( '\WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error( $error );
		}
	}
	public static function filter_price_html( $price, $product ): string {
		$price = (string) $price;

		if ( ! $product instanceof \WC_Product ) {
			return $price;
		}

		$plan = self::plan_for( $product );
		if ( ! $plan->enabled ) {
			return $price;
		}

		return $price . ' <span class="pafw-sub-period">/ ' . esc_html( $plan->label() ) . '</span>';
	}
}
