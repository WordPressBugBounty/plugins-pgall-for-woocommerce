<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class AmountCalculator {

	public const MODES      = array( 'fixed', 'percent', 'delta' );
	public const ROUNDINGS  = array( 1, 10, 100 );
	public const MAX_AMOUNT = 99999999.99;

	public const UNCHANGED      = 'unchanged';
	public const INVALID_RESULT = 'invalid_result';
	public const INVALID_INPUT  = 'invalid_input';
	public static function parse_amount( string $input, int $decimals ): ?string {
		$input    = trim( $input );
		$decimals = max( 0, min( 2, $decimals ) );

		// 형식은 소수 둘째 자리까지 받고(서버가 만든 `10000.00` 같은 값을 다시 검증할 수 있게), 통화의 허용 자릿수를 넘는 값은 아래에서 거부한다.
		if ( 1 !== preg_match( '/^\d{1,8}(\.\d{1,2})?$/', $input ) ) {
			return null;
		}

		$value = (float) $input;
		if ( round( $value, $decimals ) !== $value ) {
			return null; // 예: 소수 자릿수가 0 인 통화에서 `100.5`.
		}

		return ( $value > 0 && $value <= self::MAX_AMOUNT ) ? self::format( $value ) : null;
	}
	public static function calculate( string $current, string $mode, string $value, int $rounding, int $decimals ): array {
		if ( ! in_array( $mode, self::MODES, true ) || ! in_array( $rounding, self::ROUNDINGS, true ) ) {
			return self::reject( self::INVALID_INPUT );
		}

		$decimals = max( 0, min( 2, $decimals ) );
		$base     = (float) $current;

		if ( 'fixed' === $mode ) {
			$parsed = self::parse_amount( $value, $decimals );
			if ( null === $parsed ) {
				return self::reject( self::INVALID_INPUT );
			}
			$result = (float) $parsed;
		} else {
			if ( 1 !== preg_match( '/^[+-]?\d{1,8}(\.\d{1,2})?$/', trim( $value ) ) ) {
				return self::reject( self::INVALID_INPUT );
			}
			$number = (float) trim( $value );

			if ( 'percent' === $mode ) {
				if ( $number <= -100 || $number > 1000 ) {
					return self::reject( self::INVALID_INPUT );
				}
				$raw    = round( $base * ( 1 + $number / 100 ), 4 );
				$result = 1 === $rounding ? round( $raw, $decimals ) : round( $raw / $rounding ) * $rounding;
			} else {
				$result = round( $base + $number, $decimals );
			}
		}

		if ( $result <= 0 || $result > self::MAX_AMOUNT ) {
			return self::reject( self::INVALID_RESULT );
		}

		$amount = self::format( $result );

		return self::format( $base ) === $amount ? self::reject( self::UNCHANGED ) : array(
			'amount' => $amount,
			'reason' => null,
		);
	}
	private static function reject( string $reason ): array {
		return array(
			'amount' => null,
			'reason' => $reason,
		);
	}
	private static function format( float $value ): string {
		return number_format( $value, 2, '.', '' );
	}
}
