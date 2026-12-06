<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Rest;

use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Services\AdditionalCharger;
use CodeMShop\PAFW\Subscription\Services\AdminNoter;
use CodeMShop\PAFW\Subscription\Services\AdminSettler;
use CodeMShop\PAFW\Subscription\Services\AdminStatusChanger;
use CodeMShop\PAFW\Subscription\Services\AmountCalculator;
use CodeMShop\PAFW\Subscription\Services\AmountChanger;
use CodeMShop\PAFW\Subscription\Services\BulkAmountPlanner;
use CodeMShop\PAFW\Subscription\Services\BulkAmountRunner;
use CodeMShop\PAFW\Subscription\Services\RetryNow;
use CodeMShop\PAFW\Subscription\Services\RetryPolicy;
use CodeMShop\PAFW\Subscription\Support\InputLimits;
use CodeMShop\PAFW\Subscription\Support\Settings;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 응답에는 사유 코드로 고른 안내 문구만 담는다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AdminController {

	public const NAMESPACE = 'pafw/v1';
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}
	public function register_routes(): void {
		$id = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		$this->route(
			'/subscriptions',
			\WP_REST_Server::READABLE,
			'list_items',
			array(
				'status'     => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				),
				'product_id' => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'user_id'    => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'search'     => array(
					'type'              => 'string',
					'maxLength'         => 100,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'page'       => array(
					'type'              => 'integer',
					'default'           => 1,
					'sanitize_callback' => 'absint',
				),
				'per_page'   => array(
					'type'              => 'integer',
					'default'           => 20,
					'sanitize_callback' => 'absint',
				),
				'orderby'    => array(
					'type'              => 'string',
					'default'           => 'id',
					'sanitize_callback' => 'sanitize_key',
				),
				'order'      => array(
					'type'              => 'string',
					'default'           => 'DESC',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route( '/products', \WP_REST_Server::READABLE, 'list_products', array() );
		$this->route(
			'/customers',
			\WP_REST_Server::READABLE,
			'search_customers',
			array(
				'q' => array(
					'type'              => 'string',
					'maxLength'         => 100,
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);

		$bulk  = array(
			'ids'      => array(
				'type'     => 'array',
				'maxItems' => BulkAmountPlanner::MAX_TARGETS,
				'items'    => array( 'type' => 'integer' ),
			),
			'filters'  => array(
				'type'       => 'object',
				'properties' => array(
					'status'     => array( 'type' => 'string' ),
					'product_id' => array( 'type' => 'integer' ),
					'user_id'    => array( 'type' => 'integer' ),
					'search'     => array( 'type' => 'string' ),
				),
			),
			'mode'     => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => AmountCalculator::MODES,
			),
			'value'    => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'rounding' => array(
				'type'    => 'integer',
				'default' => 1,
				'enum'    => AmountCalculator::ROUNDINGS,
			),
		);
		$batch = array(
			'batch_id' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		$this->route( '/bulk/amount-preview', \WP_REST_Server::CREATABLE, 'bulk_amount_preview', $bulk );
		$this->route(
			'/bulk/amount-apply',
			\WP_REST_Server::CREATABLE,
			'bulk_amount_apply',
			$bulk + array(
				'preview_token' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'reason'        => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);
		$this->route( '/bulk/amount/(?P<batch_id>[0-9a-fA-F-]{36})', \WP_REST_Server::READABLE, 'bulk_amount_status', $batch );
		$this->route( '/bulk/amount/(?P<batch_id>[0-9a-fA-F-]{36})/cancel', \WP_REST_Server::CREATABLE, 'bulk_amount_cancel', $batch );
		$this->route( '/subscriptions/(?P<id>\d+)', \WP_REST_Server::READABLE, 'get_item', $id );
		$this->route(
			'/subscriptions/(?P<id>\d+)',
			\WP_REST_Server::EDITABLE,
			'change_amount',
			$id + array(
				'amount' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'reason' => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/charge',
			\WP_REST_Server::CREATABLE,
			'charge',
			$id
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/settle',
			\WP_REST_Server::CREATABLE,
			'settle',
			$id + array(
				'method' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => AdminSettler::METHODS,
				),
				'memo'   => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
				'amount' => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'notify' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			)
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/status',
			\WP_REST_Server::CREATABLE,
			'change_status',
			$id + array(
				'target'          => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => AdminStatusChanger::TARGETS,
				),
				'reason'          => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
				'next_payment_at' => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/next-payment',
			\WP_REST_Server::CREATABLE,
			'change_next_payment',
			$id + array(
				'next_payment_at' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'reason'          => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/notes',
			\WP_REST_Server::CREATABLE,
			'add_note',
			$id + array(
				'note' => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::NOTE_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);
		$this->route(
			'/subscriptions/(?P<id>\d+)/additional-charge',
			\WP_REST_Server::CREATABLE,
			'additional_charge',
			$id + array(
				'amount' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'reason' => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => InputLimits::REASON_MAX,
					'sanitize_callback' => 'sanitize_textarea_field',
				),
				'quota'  => array(
					'type'              => 'string',
					'default'           => '00',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}
	private function route( string $path, string $methods, string $callback, array $args ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => self::validated( $args ),
			)
		);
	}
	private static function validated( array $args ): array {
		foreach ( $args as $name => $definition ) {
			if ( is_array( $definition ) && ! isset( $definition['validate_callback'] ) ) {
				$args[ $name ]['validate_callback'] = 'rest_validate_request_arg';
			}
		}

		return $args;
	}
	public function permission(): bool {
		return current_user_can( 'manage_woocommerce' );
	}
	public function list_items( \WP_REST_Request $request ): \WP_REST_Response {
		$result = ( new SubscriptionRepository() )->search(
			array(
				'status'     => (string) $request->get_param( 'status' ),
				'product_id' => (int) $request->get_param( 'product_id' ),
				'user_id'    => (int) $request->get_param( 'user_id' ),
				'search'     => (string) $request->get_param( 'search' ),
			),
			(int) $request->get_param( 'page' ),
			(int) $request->get_param( 'per_page' ),
			(string) $request->get_param( 'orderby' ),
			(string) $request->get_param( 'order' )
		);

		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$response = new \WP_REST_Response( array_map( array( SubscriptionPresenter::class, 'summary' ), $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / $per_page ) ) );

		return $response;
	}
	public function search_customers( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( ( new SubscriptionRepository() )->search_customers( (string) $request->get_param( 'q' ) ) );
	}
	public function list_products(): \WP_REST_Response {
		$rows = array();
		foreach ( ( new SubscriptionRepository() )->product_ids() as $product_id ) {
			$product = wc_get_product( $product_id );
			$rows[]  = array(
				'id'   => $product_id,
				'name' => $product instanceof \WC_Product ? $product->get_name() : sprintf( '#%d', $product_id ),
			);
		}

		return new \WP_REST_Response( $rows );
	}
	public function get_item( \WP_REST_Request $request ) {
		$subscription = ( new SubscriptionRepository() )->find( (int) $request->get_param( 'id' ) );

		return null === $subscription ? $this->error( new Ex( Ex::NOT_FOUND ) ) : new \WP_REST_Response( SubscriptionPresenter::detail( $subscription ) );
	}
	public function charge( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$outcome = RetryNow::default()->charge_now( (int) $request->get_param( 'id' ), $this->admin(), false );

				return array(
					'result'       => $outcome['result'],
					'subscription' => SubscriptionPresenter::detail( $outcome['subscription'] ),
				);
			}
		);
	}
	public function settle( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$amount = (string) $request->get_param( 'amount' );
				$result = AdminSettler::default()->settle(
					(int) $request->get_param( 'id' ),
					$this->admin(),
					(string) $request->get_param( 'method' ),
					(string) $request->get_param( 'memo' ),
					'' === $amount ? null : $amount,
					(bool) $request->get_param( 'notify' )
				);

				return array(
					'order_id'     => $result['order']->get_id(),
					'warnings'     => $result['warnings'],
					'subscription' => SubscriptionPresenter::detail( $result['subscription'] ),
				);
			}
		);
	}
	public function change_status( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$subscription = AdminStatusChanger::default()->change(
					(int) $request->get_param( 'id' ),
					$this->admin(),
					(string) $request->get_param( 'target' ),
					(string) $request->get_param( 'reason' ),
					$this->date( (string) $request->get_param( 'next_payment_at' ) )
				);

				return array( 'subscription' => SubscriptionPresenter::detail( $subscription ) );
			}
		);
	}
	public function change_next_payment( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$date = $this->date( (string) $request->get_param( 'next_payment_at' ) );
				if ( null === $date ) {
					throw new Ex( Ex::INVALID, 'A valid date is required.' );
				}

				$subscription = AdminStatusChanger::default()->change_next_payment( (int) $request->get_param( 'id' ), $this->admin(), $date, (string) $request->get_param( 'reason' ) );

				return array( 'subscription' => SubscriptionPresenter::detail( $subscription ) );
			}
		);
	}
	public function add_note( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$subscription = AdminNoter::default()->add( (int) $request->get_param( 'id' ), $this->admin(), (string) $request->get_param( 'note' ) );

				return array( 'subscription' => SubscriptionPresenter::detail( $subscription ) );
			}
		);
	}
	public function change_amount( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$subscription = AmountChanger::default()->change( (int) $request->get_param( 'id' ), $this->admin(), (string) $request->get_param( 'amount' ), (string) $request->get_param( 'reason' ) );

				return array( 'subscription' => SubscriptionPresenter::detail( $subscription ) );
			}
		);
	}
	public function bulk_amount_preview( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$plan = BulkAmountPlanner::default()->plan( $this->bulk_target( $request ), (string) $request->get_param( 'mode' ), (string) $request->get_param( 'value' ), (int) $request->get_param( 'rounding' ), get_current_user_id() );

				return array(
					'summary' => $plan['summary'],
					'samples' => $plan['samples'],
					'token'   => $plan['token'],
				);
			}
		);
	}
	public function bulk_amount_apply( \WP_REST_Request $request ) {
		return $this->run(
			fn(): array => BulkAmountRunner::default()->start(
				$this->bulk_target( $request ),
				(string) $request->get_param( 'mode' ),
				(string) $request->get_param( 'value' ),
				(int) $request->get_param( 'rounding' ),
				(string) $request->get_param( 'reason' ),
				(string) $request->get_param( 'preview_token' ),
				get_current_user_id()
			)
		);
	}
	public function bulk_amount_status( \WP_REST_Request $request ) {
		return $this->run(
			static function () use ( $request ): array {
				$status = BulkAmountRunner::default()->status( (string) $request->get_param( 'batch_id' ) );
				if ( null === $status ) {
					throw new Ex( Ex::NOT_FOUND, 'Batch not found.' );
				}

				return $status;
			}
		);
	}
	public function bulk_amount_cancel( \WP_REST_Request $request ) {
		return $this->run(
			static function () use ( $request ): array {
				$runner   = BulkAmountRunner::default();
				$batch_id = (string) $request->get_param( 'batch_id' );
				if ( ! $runner->cancel( $batch_id ) ) {
					throw new Ex( Ex::NOT_FOUND, 'Batch not found.' );
				}

				return (array) $runner->status( $batch_id );
			}
		);
	}
	private function bulk_target( \WP_REST_Request $request ): array {
		$ids = $request->get_param( 'ids' );
		if ( is_array( $ids ) && array() !== $ids ) {
			return array( 'ids' => array_map( 'absint', $ids ) );
		}

		$filters = $request->get_param( 'filters' );

		return array( 'filters' => is_array( $filters ) ? $filters : array() );
	}
	public function additional_charge( \WP_REST_Request $request ) {
		return $this->run(
			function () use ( $request ): array {
				$subscription = AdditionalCharger::default()->charge(
					(int) $request->get_param( 'id' ),
					$this->admin(),
					(string) $request->get_param( 'amount' ),
					(string) $request->get_param( 'reason' ),
					(string) $request->get_param( 'quota' )
				);

				return array( 'subscription' => SubscriptionPresenter::detail( $subscription ) );
			}
		);
	}
	public function get_settings(): \WP_REST_Response {
		$policy = Settings::retry_policy();

		return new \WP_REST_Response(
			array(
				'retry_schedule'           => $policy->schedule(),
				'grace_days'               => $policy->grace_days(),
				'renewal_anchor'           => Settings::renewal_anchor(),
				'delete_data_on_uninstall' => Settings::delete_data_on_uninstall(),
			)
		);
	}
	public function update_settings( \WP_REST_Request $request ) {
		$params = $request->get_params();

		if ( isset( $params['retry_schedule'] ) ) {
			$schedule = $params['retry_schedule'];
			if ( ! is_array( $schedule ) || count( $schedule ) > 5 ) {
				return $this->error( new Ex( Ex::INVALID, 'Invalid retry schedule.' ) );
			}
			foreach ( $schedule as $days ) {
				if ( ! is_numeric( $days ) || (int) $days < 1 || (int) $days > 30 ) {
					return $this->error( new Ex( Ex::INVALID, 'Retry interval must be 1 to 30 days.' ) );
				}
			}
			update_option( Settings::OPTION_RETRY_SCHEDULE, RetryPolicy::sanitize_schedule( array_map( 'intval', array_values( $schedule ) ) ) );
		}

		if ( isset( $params['grace_days'] ) ) {
			if ( ! is_numeric( $params['grace_days'] ) || (int) $params['grace_days'] < 0 || (int) $params['grace_days'] > 30 ) {
				return $this->error( new Ex( Ex::INVALID, 'Grace period must be 0 to 30 days.' ) );
			}
			update_option( Settings::OPTION_GRACE_DAYS, (int) $params['grace_days'] );
		}

		if ( isset( $params['renewal_anchor'] ) ) {
			if ( ! in_array( $params['renewal_anchor'], array( Settings::ANCHOR_KEEP, Settings::ANCHOR_SHIFT ), true ) ) {
				return $this->error( new Ex( Ex::INVALID, 'Invalid renewal anchor.' ) );
			}
			update_option( Settings::OPTION_RENEWAL_ANCHOR, $params['renewal_anchor'] );
		}

		if ( isset( $params['delete_data_on_uninstall'] ) ) {
			if ( ! is_bool( $params['delete_data_on_uninstall'] ) ) {
				return $this->error( new Ex( Ex::INVALID, 'Invalid delete flag.' ) );
			}
			update_option( Settings::OPTION_DELETE_DATA, $params['delete_data_on_uninstall'] ? 'yes' : 'no', false );
		}

		return $this->get_settings();
	}
	private function admin(): Actor {
		return Actor::admin( max( 1, get_current_user_id() ) );
	}
	private function date( string $value ): ?\DateTimeImmutable {
		if ( '' === $value ) {
			return null;
		}

		try {
			return ( new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return Utc::now()->modify( '-1 day' ); // 잘못된 값은 과거로 만들어 서비스의 "미래 날짜 필요" 검증에서 거부한다.
		}
	}
	private function run( callable $work ) {
		try {
			return new \WP_REST_Response( $work() );
		} catch ( Ex $e ) {
			return $this->error( $e );
		} catch ( \Throwable $e ) {
			\CodeMShop\PAFW\Subscription\Support\Logger::error( 'Admin REST failed: ' . $e->getMessage() );

			return new \WP_Error( 'pafw_error', __( '요청을 처리하지 못했습니다.', 'pgall-for-woocommerce' ), array( 'status' => 500 ) );
		}
	}
	private function error( Ex $e ): \WP_Error {
		$map = array(
			Ex::NOT_FOUND   => array( 404, __( '대상을 찾을 수 없습니다.', 'pgall-for-woocommerce' ) ),
			Ex::NOT_ALLOWED => array( 409, __( '현재 상태에서는 할 수 없는 요청입니다.', 'pgall-for-woocommerce' ) ),
			Ex::BUSY        => array( 409, __( '다른 처리가 진행 중입니다. 잠시 후 다시 시도해 주세요.', 'pgall-for-woocommerce' ) ),
			Ex::TOO_SOON    => array( 429, __( '잠시 후 다시 시도해 주세요.', 'pgall-for-woocommerce' ) ),
			Ex::TOO_LATE    => array( 409, __( '처리할 수 있는 시간이 지났습니다.', 'pgall-for-woocommerce' ) ),
			Ex::INVALID     => array( 400, __( '입력값을 확인해 주세요.', 'pgall-for-woocommerce' ) ),
			Ex::STALE       => array( 409, __( '미리보기 이후 금액이 바뀌었습니다. 다시 확인해 주세요.', 'pgall-for-woocommerce' ) ),
			Ex::GATEWAY     => array( 502, __( '결제 요청이 실패했습니다.', 'pgall-for-woocommerce' ) ),
		);

		list( $status, $message ) = $map[ $e->reason() ] ?? array( 400, __( '요청을 처리할 수 없습니다.', 'pgall-for-woocommerce' ) );
		$data                     = array_merge( array( 'status' => $status ), $e->data() );

		return new \WP_Error( 'pafw_' . $e->reason(), $message, $data );
	}
}
