<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Rest;

use CodeMShop\PAFW\Subscription\Services\RenewalScheduler;
use CodeMShop\PAFW\Subscription\Services\StatsService;
use CodeMShop\PAFW\Subscription\Services\StatsTrend;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class StatsController {

	public const NAMESPACE = 'pafw/v1';
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}
	public function register_routes(): void {
		$this->route( '/stats/summary', 'summary', array() );
		$this->route(
			'/stats/trend',
			'trend',
			array(
				'days' => array(
					'type'              => 'integer',
					'default'           => StatsService::DEFAULT_DAYS,
					'sanitize_callback' => 'absint',
				),
				'unit' => array(
					'type'    => 'string',
					'default' => 'day',
					'enum'    => StatsTrend::UNITS,
				),
			)
		);
		$this->route( '/stats/upcoming', 'upcoming', array() );
		$this->route( '/stats/health', 'health', array() );
	}
	private function route( string $path, string $callback, array $args ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => \WP_REST_Server::READABLE,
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
	public function summary(): \WP_REST_Response {
		return new \WP_REST_Response( StatsService::default()->summary() );
	}
	public function trend( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( StatsService::default()->trend( (int) $request->get_param( 'days' ), (string) $request->get_param( 'unit' ) ) );
	}
	public function health(): \WP_REST_Response {
		$status   = RenewalScheduler::sweep_status();
		$last_run = Utc::parse( $status['last_run'] );
		$stale    = null === $last_run || ( Utc::now()->getTimestamp() - $last_run->getTimestamp() ) > RenewalScheduler::INTERVAL * 3;

		return new \WP_REST_Response(
			array(
				'renewal_schedule' => array(
					'last_run' => SubscriptionPresenter::iso( $last_run ),
					'repaired' => $status['repaired'],
					'stale'    => $stale,
					'interval' => RenewalScheduler::INTERVAL,
				),
			)
		);
	}
	public function upcoming(): \WP_REST_Response {
		return new \WP_REST_Response( StatsService::default()->upcoming() );
	}
}
