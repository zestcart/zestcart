<?php
/**
 * A product's subscription plan: how often it bills, trial, sign-up fee, how many payments.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;
use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Stored as product meta `subscription` and copied onto each subscription when it starts,
 * so changing a product later never changes what existing subscribers pay.
 *
 * Shape: { enabled, interval (1–12), period (day|week|month|year), trial_days (0–365),
 * signup_fee (minor units, store currency, or null), length (payments in total, or null for
 * until cancelled) }. Works on simple, digital and variable products; variants keep their
 * own prices and share the plan.
 */
final class Plan {

	public const META    = 'subscription';
	public const PERIODS = array( 'day', 'week', 'month', 'year' );

	/**
	 * An empty (off) plan.
	 *
	 * @return array<string, mixed>
	 */
	public static function none(): array {
		return array(
			'enabled'    => false,
			'interval'   => 1,
			'period'     => 'month',
			'trial_days' => 0,
			'signup_fee' => null,
			'length'     => null,
		);
	}

	/**
	 * Cleans editor input.
	 *
	 * @param mixed                 $raw    Raw input.
	 * @param string                $type   Product type.
	 * @param array<string, string> $errors Field errors (added to).
	 * @return array<string, mixed>
	 */
	public static function clean( $raw, string $type, array &$errors ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$plan = self::none();
		if ( empty( $raw['enabled'] ) ) {
			return $plan;
		}
		if ( ! in_array( $type, array( 'simple', 'digital', 'variable' ), true ) ) {
			$errors['subscription.enabled'] = __( 'Products sold on another site can’t be subscriptions.', 'zestcart' );
			return $plan;
		}
		$plan['enabled']  = true;
		$plan['interval'] = (int) ( $raw['interval'] ?? 1 );
		if ( $plan['interval'] < 1 || $plan['interval'] > 12 ) {
			$errors['subscription.interval'] = __( 'Every 1 to 12.', 'zestcart' );
		}
		$plan['period']     = in_array( $raw['period'] ?? '', self::PERIODS, true ) ? (string) $raw['period'] : 'month';
		$trial              = $raw['trial_days'] ?? 0;
		$plan['trial_days'] = is_numeric( $trial ) ? (int) $trial : 0;
		if ( $plan['trial_days'] < 0 || $plan['trial_days'] > 365 ) {
			$errors['subscription.trial_days'] = __( 'From 0 to 365 days.', 'zestcart' );
		}
		$fee = $raw['signup_fee'] ?? null;
		if ( null !== $fee && '' !== $fee ) {
			if ( ! is_numeric( $fee ) || (int) $fee < 0 ) {
				$errors['subscription.signup_fee'] = __( 'Enter an amount, or leave it empty.', 'zestcart' );
			}
			$plan['signup_fee'] = max( 0, (int) $fee ) ? max( 0, (int) $fee ) : null;
		}
		$length = $raw['length'] ?? null;
		if ( null !== $length && '' !== $length && 0 !== (int) $length ) {
			$plan['length'] = (int) $length;
			if ( $plan['length'] < 1 || $plan['length'] > 1000 ) {
				$errors['subscription.length'] = __( 'From 1 to 1,000 payments, or empty to keep going until cancelled.', 'zestcart' );
			}
		}
		return $plan;
	}

	/**
	 * A plan from stored meta (tolerant of old or partial data).
	 *
	 * @param mixed $raw Stored value.
	 * @return array<string, mixed>
	 */
	public static function from( $raw ): array {
		$errors = array();
		$type   = 'simple';
		$plan   = self::clean( $raw, $type, $errors );
		return $errors ? self::none() : $plan;
	}

	/**
	 * "month", "3 months", "week"…
	 *
	 * @param array<string, mixed> $plan Plan.
	 */
	public static function every( array $plan ): string {
		$n = (int) $plan['interval'];
		if ( 1 === $n ) {
			$single = array(
				'day'   => __( 'day', 'zestcart' ),
				'week'  => __( 'week', 'zestcart' ),
				'month' => __( 'month', 'zestcart' ),
				'year'  => __( 'year', 'zestcart' ),
			);
			return $single[ $plan['period'] ] ?? $single['month'];
		}
		$labels = array(
			/* translators: %d: number of days (2 or more). */
			'day'   => _n( '%d day', '%d days', $n, 'zestcart' ),
			/* translators: %d: number of weeks (2 or more). */
			'week'  => _n( '%d week', '%d weeks', $n, 'zestcart' ),
			/* translators: %d: number of months (2 or more). */
			'month' => _n( '%d month', '%d months', $n, 'zestcart' ),
			/* translators: %d: number of years (2 or more). */
			'year'  => _n( '%d year', '%d years', $n, 'zestcart' ),
		);
		return sprintf( $labels[ $plan['period'] ] ?? $labels['month'], $n );
	}

	/**
	 * What follows a price: "/ month", "every 3 months".
	 *
	 * @param array<string, mixed> $plan Plan.
	 */
	public static function per( array $plan ): string {
		return 1 === (int) $plan['interval']
			/* translators: %s: period, e.g. "month". */
			? sprintf( __( '/ %s', 'zestcart' ), self::every( $plan ) )
			/* translators: %s: period, e.g. "3 months". */
			: sprintf( __( 'every %s', 'zestcart' ), self::every( $plan ) );
	}

	/**
	 * The terms besides the price: "7-day free trial · ₹199 sign-up fee · 12 payments".
	 *
	 * @param array<string, mixed> $plan     Plan.
	 * @param string               $currency ISO code.
	 * @param int                  $fee      Sign-up fee in $currency.
	 */
	public static function terms( array $plan, string $currency, int $fee ): string {
		$extra = array();
		if ( $plan['trial_days'] > 0 ) {
			/* translators: %d: days. */
			$extra[] = sprintf( _n( '%d-day free trial', '%d-day free trial', (int) $plan['trial_days'], 'zestcart' ), (int) $plan['trial_days'] );
		}
		if ( $fee > 0 ) {
			/* translators: %s: amount. */
			$extra[] = sprintf( __( '%s sign-up fee', 'zestcart' ), Money::format( $fee, $currency ) );
		}
		if ( null !== $plan['length'] ) {
			/* translators: %d: number of payments. */
			$extra[] = sprintf( _n( '%d payment', '%d payments', (int) $plan['length'], 'zestcart' ), (int) $plan['length'] );
		}
		return implode( ' · ', $extra );
	}

	/**
	 * "₹499 / month", "₹1,299 every 3 months", with trial, fee and length when set.
	 *
	 * @param array<string, mixed> $plan     Plan.
	 * @param int                  $price    Recurring price (minor units, $currency).
	 * @param string               $currency ISO code.
	 * @param int|null             $fee      Sign-up fee already in $currency (default: the plan's, unconverted).
	 */
	public static function describe( array $plan, int $price, string $currency, ?int $fee = null ): string {
		$fee   = $fee ?? ( null === $plan['signup_fee'] ? 0 : (int) $plan['signup_fee'] );
		$text  = Money::format( $price, $currency ) . ' ' . self::per( $plan );
		$terms = self::terms( $plan, $currency, $fee );
		return '' !== $terms ? $text . ' · ' . $terms : $text;
	}

	/**
	 * $from plus $times billing periods (UTC, "Y-m-d H:i:s"). Callers count from the
	 * subscription's anchor date, so a plan started on 31 Jan bills 29 Feb, then 31 Mar:
	 * short months clamp to their last day without dragging later dates earlier.
	 *
	 * @param array<string, mixed> $plan  Plan.
	 * @param string               $from  UTC datetime.
	 * @param int                  $times Periods to add.
	 */
	public static function advance( array $plan, string $from, int $times = 1 ): string {
		$d = new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) );
		$n = (int) $plan['interval'] * $times;
		if ( 'month' === $plan['period'] || 'year' === $plan['period'] ) {
			$months = 'year' === $plan['period'] ? 12 * $n : $n;
			$day    = (int) $d->format( 'j' );
			$first  = $d->modify( 'first day of this month' )->modify( "+$months months" );
			$d      = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), min( $day, (int) $first->format( 't' ) ) );
		} else {
			$d = $d->modify( '+' . ( 'week' === $plan['period'] ? 7 * $n : $n ) . ' days' );
		}
		return $d->format( 'Y-m-d H:i:s' );
	}
}
