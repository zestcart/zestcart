<?php
/**
 * Abandoned-cart reminders and recovery.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Cart;

use WP_Error;
use ZestCart\Catalog\Purchasable;

defined( 'ABSPATH' ) || exit;

/**
 * A cart counts as abandoned when it has items and an email (typed at checkout),
 * no order came of it, and nothing changed for the first reminder's delay. Up to
 * three reminders go out at the configured delays, each with a link that reopens
 * that exact cart; the last can carry a one-time discount code. Reminders stop when
 * the shopper orders, empties the cart, or unsubscribes (per email address).
 *
 * The check runs on the existing 15-minute ZestCart cron.
 */
final class AbandonedCarts {

	public const OPTION = 'zestcart_abandoned_settings';
	public const HOOK   = 'zestcart_abandoned_carts';

	/**
	 * Line resolver (current names, prices, images).
	 *
	 * @var Purchasable
	 */
	private Purchasable $purchasable;

	/**
	 * Constructor.
	 *
	 * @param Purchasable $purchasable Line resolver.
	 */
	public function __construct( Purchasable $purchasable ) {
		$this->purchasable = $purchasable;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'cron' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
		add_action( 'template_redirect', array( $this, 'maybe_handle_link' ), 0 );
		add_action( 'zestcart_cart_converted', array( $this, 'on_converted' ), 10, 2 );
		add_action( 'zestcart_order_status_changed', array( $this, 'on_unpaid_cancel' ), 10, 3 );
	}

	/**
	 * An order that was never paid was cancelled (released after the hold time, or the shopper
	 * gave up on the payment page): its cart goes back into the reminders, timed from when the
	 * shopper left, so someone who reached the payment step still hears from the store.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function on_unpaid_cancel( int $order_id, string $from, string $to ): void {
		global $wpdb;
		if ( 'cancelled' !== $to || ! in_array( $from, array( 'pending', 'failed' ), true ) ) {
			return;
		}
		$order = zestcart()->orders->find( $order_id );
		if ( ! $order || null !== $order['paid_at'] || in_array( (string) ( $order['created_via'] ?? '' ), array( 'renewal', 'subscription_switch' ), true ) ) {
			return;
		}
		$p = $wpdb->prefix;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own tables; values prepared.
		$cart = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}zestcart_carts WHERE order_id = %d AND status = 'converted' ORDER BY id DESC LIMIT 1", $order_id ), ARRAY_A );
		if ( ! $cart || '' === (string) $cart['email'] || (int) $cart['item_count'] < 1 ) {
			return;
		}
		// The shopper already has the items in a newer cart (e.g. back from the payment page): that one is reminded.
		$newer = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}zestcart_carts WHERE email = %s AND status = 'active' AND item_count > 0 AND id <> %d AND updated_at >= %s", $cart['email'], $cart['id'], $order['created_at'] ) );
		if ( $newer ) {
			return;
		}
		$wpdb->update(
			"{$p}zestcart_carts",
			array(
				'status'               => 'active',
				'recovery_emails_sent' => 0,
				'updated_at'           => (string) $order['created_at'],
				'expires_at'           => gmdate( 'Y-m-d H:i:s', max( (int) strtotime( (string) $cart['expires_at'] . ' UTC' ), time() + 7 * DAY_IN_SECONDS ) ),
			),
			array( 'id' => (int) $cart['id'] )
		);
		// phpcs:enable
		zestcart()->orders->add_note( $order_id, __( 'Not paid, so the cart reminders will remind the customer.', 'zestcart' ) );
	}

	/**
	 * Runs every 15 minutes (the schedule UnpaidOrders registers).
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'zestcart_15min', self::HOOK );
		}
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{enabled: bool, require_consent: bool, delays: array<int, int>, coupon: bool, coupon_type: string, coupon_amount: float, coupon_days: int}
	 */
	public static function settings(): array {
		$s      = get_option( self::OPTION, array() );
		$s      = is_array( $s ) ? $s : array();
		$delays = array_values( array_filter( array_map( 'intval', (array) ( $s['delays'] ?? array( 1, 24, 72 ) ) ), static fn( $h ) => $h > 0 ) );
		return array(
			'enabled'         => ! array_key_exists( 'enabled', $s ) || (bool) $s['enabled'],
			'require_consent' => ! empty( $s['require_consent'] ),
			'delays'          => array_slice( $delays, 0, 3 ),
			'coupon'          => ! empty( $s['coupon'] ),
			'coupon_type'     => 'fixed_cart' === ( $s['coupon_type'] ?? '' ) ? 'fixed_cart' : 'percent',
			'coupon_amount'   => (float) ( $s['coupon_amount'] ?? 10 ),
			'coupon_days'     => max( 1, min( 60, (int) ( $s['coupon_days'] ?? 7 ) ) ),
		);
	}

	/**
	 * Validates and saves settings.
	 *
	 * @param array<string, mixed> $input Input; delays are hours after the shopper left.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_settings( array $input ) {
		$errors = array();
		$delays = array_values( array_filter( array_map( static fn( $h ) => '' === $h || null === $h ? 0 : (int) $h, (array) ( $input['delays'] ?? array() ) ) ) );
		foreach ( $delays as $i => $h ) {
			if ( $h < 1 || $h > 720 ) {
				$errors[ "delays.$i" ] = __( 'Between 1 and 720 hours.', 'zestcart' );
			} elseif ( $i > 0 && $h <= $delays[ $i - 1 ] ) {
				$errors[ "delays.$i" ] = __( 'Must be later than the reminder before.', 'zestcart' );
			}
		}
		if ( ! empty( $input['enabled'] ) && ! $delays ) {
			$errors['delays.0'] = __( 'Set when to send at least one reminder.', 'zestcart' );
		}
		$type   = 'fixed_cart' === ( $input['coupon_type'] ?? '' ) ? 'fixed_cart' : 'percent';
		$amount = $input['coupon_amount'] ?? 0;
		if ( ! empty( $input['coupon'] ) && ( ! is_numeric( $amount ) || (float) $amount <= 0 || ( 'percent' === $type && (float) $amount > 90 ) ) ) {
			$errors['coupon_amount'] = 'percent' === $type ? __( 'From 0.01% to 90%.', 'zestcart' ) : __( 'Enter an amount.', 'zestcart' );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_abandoned_settings',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option(
			self::OPTION,
			array(
				'enabled'         => ! empty( $input['enabled'] ),
				'require_consent' => ! empty( $input['require_consent'] ),
				'delays'          => array_slice( $delays, 0, 3 ),
				'coupon'          => ! empty( $input['coupon'] ),
				'coupon_type'     => $type,
				'coupon_amount'   => (float) $amount,
				'coupon_days'     => max( 1, min( 60, (int) ( $input['coupon_days'] ?? 7 ) ) ),
			),
			false
		);
		return self::settings();
	}

	// ---- Sending ----

	/**
	 * Cron entry point.
	 */
	public function cron(): void {
		$this->run();
	}

	/**
	 * Stops the schedule (plugin deactivated).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Sends the reminders that are due. Returns how many went out.
	 */
	public function run(): int {
		global $wpdb;
		$s = self::settings();
		if ( ! $s['enabled'] || ! $s['delays'] ) {
			return 0;
		}
		$p    = $wpdb->prefix;
		$sent = 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own tables; values prepared.
		foreach ( $s['delays'] as $i => $hours ) {
			$step   = $i + 1;
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
			// Carts at this step whose last activity is older than the delay. Consent only counts when asked for.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.* FROM {$p}zestcart_carts c
					 LEFT JOIN {$p}zestcart_email_optouts o ON o.email = c.email AND o.scope = 'cart_reminders'
					 WHERE c.status = 'active' AND c.email <> '' AND c.item_count > 0 AND c.expires_at > UTC_TIMESTAMP()
					   AND c.recovery_emails_sent = %d AND c.updated_at < %s AND o.email IS NULL
					   AND ( %d = 0 OR c.email_consent = 1 )
					 ORDER BY c.updated_at LIMIT 50",
					$i,
					$cutoff,
					$s['require_consent'] ? 1 : 0
				),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
				// Skip if this email already ordered since the cart was last touched (e.g. on another device).
				$ordered = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}zestcart_orders WHERE email = %s AND created_at >= %s AND status NOT IN ('cancelled','failed')", $row['email'], $row['updated_at'] ) );
				if ( $ordered ) {
					$wpdb->update( "{$p}zestcart_carts", array( 'recovery_emails_sent' => 9 ), array( 'id' => $row['id'] ) );
					continue;
				}
				// Claim the step first so a second cron run can't send the same reminder.
				$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$p}zestcart_carts SET recovery_emails_sent = %d, last_reminder_at = UTC_TIMESTAMP() WHERE id = %d AND recovery_emails_sent = %d", $step, $row['id'], $i ) );
				if ( 1 !== $claimed ) {
					continue;
				}
				$last = count( $s['delays'] ) === $step;
				if ( $this->send( $row, $step, $last && $s['coupon'] ) ) {
					++$sent;
				}
			}
		}
		// phpcs:enable
		return $sent;
	}

	/**
	 * Sends one reminder.
	 *
	 * @param array<string, mixed> $row        Cart row.
	 * @param int                  $step       1, 2 or 3.
	 * @param bool                 $with_coupon Include a one-time code.
	 */
	public function send( array $row, int $step, bool $with_coupon ): bool {
		$email = zestcart()->emails->get( 'cart_reminder_' . $step );
		if ( ! $email || ! $email->enabled() ) {
			return false;
		}
		$args = $this->email_args( $row, $with_coupon );
		if ( ! $args['items'] ) {
			return false;
		}
		$ok = zestcart()->emails->send( array( (string) $row['email'] ), $email->build( array(), $args ) );

		/**
		 * Fires after a cart reminder is sent.
		 *
		 * @param array $row  Cart row.
		 * @param int   $step 1, 2 or 3.
		 * @param bool  $ok   Whether wp_mail accepted it.
		 */
		do_action( 'zestcart_cart_reminder_sent', $row, $step, $ok );
		return $ok;
	}

	/**
	 * What a reminder shows: current names and prices, links, and the code if any.
	 *
	 * @param array<string, mixed> $row         Cart row.
	 * @param bool                 $with_coupon Create a one-time code.
	 * @return array<string, mixed>
	 */
	public function email_args( array $row, bool $with_coupon ): array {
		$items    = json_decode( (string) $row['items'], true );
		$lines    = array();
		$subtotal = 0;
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$line = $this->purchasable->resolve( (int) $item['product_id'], empty( $item['variant_id'] ) ? null : (int) $item['variant_id'] );
			if ( $line['error'] ) {
				continue; // Sold out or removed since: don't advertise it.
			}
			$price     = \ZestCart\Support\Currencies::convert( $line['unit_price'], (string) $row['currency'], true );
			$lines[]   = array(
				'name'          => $line['name'],
				'variant_label' => $line['variant_label'],
				'quantity'      => (int) $item['quantity'],
				'unit_price'    => $price,
				'image'         => $line['image'],
			);
			$subtotal += $price * (int) $item['quantity'];
		}
		return array(
			'items'           => $lines,
			'subtotal'        => $subtotal,
			'currency'        => (string) $row['currency'],
			'recover_url'     => self::link( 'zestcart_recover', (string) $row['recovery_token'], (string) ( $row['email'] ?? '' ) ),
			'unsubscribe_url' => self::link( 'zestcart_cart_optout', (string) $row['recovery_token'], (string) ( $row['email'] ?? '' ) ),
			'coupon'          => $with_coupon && $lines ? $this->coupon_for( $row ) : null,
		);
	}

	/**
	 * A single-use code for this shopper.
	 *
	 * @param array<string, mixed> $row Cart row.
	 * @return array{code: string, label: string, expires: string}|null
	 */
	private function coupon_for( array $row ): ?array {
		$s      = self::settings();
		$code   = 'BACK-' . strtoupper( wp_generate_password( 8, false ) );
		$expiry = time() + $s['coupon_days'] * DAY_IN_SECONDS;
		$saved  = zestcart()->coupons->save(
			array(
				'code'                     => $code,
				'type'                     => $s['coupon_type'],
				'amount'                   => 'percent' === $s['coupon_type'] ? $s['coupon_amount'] : (int) round( $s['coupon_amount'] ),
				/* translators: %s: email. */
				'description'              => sprintf( __( 'Cart reminder for %s', 'zestcart' ), $row['email'] ),
				'usage_limit'              => 1,
				'usage_limit_per_customer' => 1,
				'expires_at'               => gmdate( 'Y-m-d H:i:s', $expiry ),
			)
		);
		if ( is_wp_error( $saved ) ) {
			return null;
		}
		$label = 'percent' === $s['coupon_type']
			? rtrim( rtrim( number_format( $s['coupon_amount'], 2, '.', '' ), '0' ), '.' ) . '%'
			: \ZestCart\Support\Money::format( \ZestCart\Support\Currencies::convert( (int) round( $s['coupon_amount'] ), (string) $row['currency'] ), (string) $row['currency'] );
		return array(
			'code'    => $code,
			'label'   => $label,
			'expires' => wp_date( (string) get_option( 'date_format' ), $expiry ),
		);
	}

	// ---- Links ----

	/**
	 * A reminder link: the cart's recovery token plus a signature over the token and the email
	 * address the reminder went to.
	 *
	 * @param string $arg   zestcart_recover or zestcart_cart_optout.
	 * @param string $token Recovery token.
	 * @param string $email The cart's email address.
	 */
	private static function link( string $arg, string $token, string $email ): string {
		return add_query_arg(
			array(
				$arg           => $token,
				'zestcart_sig' => self::signature( $token, $email ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Signature binding a recovery token to the email address it was sent to.
	 *
	 * @param string $token Recovery token.
	 * @param string $email Email address.
	 */
	public static function signature( string $token, string $email ): string {
		return substr( hash_hmac( 'sha256', 'zestcart-cart-link|' . $token . '|' . strtolower( trim( $email ) ), wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * The cart a reminder link points to, if the link is still good for it.
	 *
	 * A link is good while the cart still has the email address the reminder was sent to: the
	 * signature covers that address, and CartService::set_email() gives the cart a new token when
	 * the address changes, so a link sent to one address can never reopen or unsubscribe another.
	 * Links in reminders sent before ZestCart signed them (no signature) keep working only for carts
	 * whose last reminder predates signing.
	 *
	 * @param string $token Recovery token from the link.
	 * @param string $sig   Signature from the link ('' when there is none).
	 * @return array<string, mixed>|null Cart row.
	 */
	private function verified_cart( string $token, string $sig ): ?array {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zestcart_carts WHERE recovery_token = %s", $token ), ARRAY_A );
		if ( ! $row || '' === (string) $row['email'] ) {
			return null;
		}
		if ( '' !== $sig ) {
			return hash_equals( self::signature( $token, (string) $row['email'] ), $sig ) ? $row : null;
		}
		$signed_since = (string) get_option( 'zestcart_cart_links_signed_at', '' );
		$reminded     = (string) ( $row['last_reminder_at'] ?? '' );
		return '' !== $signed_since && '' !== $reminded && $reminded < $signed_since ? $row : null;
	}

	/**
	 * ?zestcart_recover={token}&zestcart_sig={signature} reopens the cart; ?zestcart_cart_optout={token}&zestcart_sig=…
	 * (links with the zc_… names of earlier versions work too)
	 * asks to stop reminders for that email address, and a POST from that page confirms it.
	 *
	 * These links arrive in an email and are opened by someone who is usually not logged in,
	 * often in a different browser, so a WordPress nonce (tied to a user session) can't authorise
	 * them. The link itself is the credential: a random 128-bit token that only the reminder email
	 * contains, signed together with the email address it was sent to (see verified_cart()). The
	 * opt-out still needs a click on a confirmation button, with a nonce, so a mail scanner that
	 * prefetches links doesn't unsubscribe anyone.
	 */
	public function maybe_handle_link(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the signed token is the credential (see above); the opt-out POST also checks a nonce below.
		$recover = sanitize_key( \ZestCart\Support\QueryArg::get( 'recover' ) );
		$confirm = isset( $_POST['zestcart_confirm'] );
		if ( $confirm ) {
			// The confirmation form posts the same two values back.
			$optout = isset( $_POST['zestcart_cart_optout'] ) ? sanitize_key( wp_unslash( $_POST['zestcart_cart_optout'] ) ) : '';
			$sig    = isset( $_POST['zestcart_sig'] ) ? sanitize_key( wp_unslash( $_POST['zestcart_sig'] ) ) : '';
		} else {
			$optout = sanitize_key( \ZestCart\Support\QueryArg::get( 'cart_optout' ) );
			$sig    = sanitize_key( \ZestCart\Support\QueryArg::get( 'sig' ) );
		}
		// phpcs:enable
		if ( '' !== $recover ) {
			$row = $this->verified_cart( $recover, $sig );
			$row = $row ? zestcart()->cart()->restore( $recover ) : null;
			if ( $row && 'active' === $row['status'] ) {
				wp_safe_redirect( \ZestCart\Frontend\Pages::url( 'checkout' ) );
			} else {
				// Already ordered, or the link is old: send them to the shop rather than an error.
				wp_safe_redirect( \ZestCart\Frontend\Pages::url( 'shop' ) );
			}
			exit;
		}
		if ( '' === $optout ) {
			return;
		}
		$row = $this->verified_cart( $optout, $sig );
		if ( ! $row ) {
			wp_die(
				esc_html__( 'This link is no longer valid. If you keep getting cart reminders, reply to one and ask the store to stop them.', 'zestcart' ),
				esc_html__( 'Link expired', 'zestcart' ),
				array(
					'response'  => 404,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Back to the shop', 'zestcart' ),
				)
			);
		}
		if ( $confirm ) {
			check_admin_referer( 'zestcart_cart_optout_' . $optout );
			self::opt_out( (string) $row['email'] );
			wp_die(
				esc_html__( 'Done. We won’t send you any more cart reminders.', 'zestcart' ),
				esc_html__( 'Unsubscribed', 'zestcart' ),
				array(
					'response'  => 200,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Back to the shop', 'zestcart' ),
				)
			);
		}
		nocache_headers();
		$form = sprintf(
			'<form method="post" action="%1$s"><p>%2$s</p><input type="hidden" name="zestcart_cart_optout" value="%3$s"><input type="hidden" name="zestcart_sig" value="%4$s"><input type="hidden" name="zestcart_confirm" value="1">%5$s<p><button type="submit" class="button">%6$s</button></p></form>',
			esc_url( home_url( '/' ) ),
			esc_html__( 'Stop cart reminder emails to this address?', 'zestcart' ),
			esc_attr( $optout ),
			esc_attr( $sig ),
			wp_nonce_field( 'zestcart_cart_optout_' . $optout, '_wpnonce', false, false ),
			esc_html__( 'Unsubscribe', 'zestcart' )
		);
		wp_die(
			wp_kses(
				$form,
				array(
					'form'   => array(
						'method' => true,
						'action' => true,
					),
					'p'      => array(),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
						'id'    => true,
					),
					'button' => array(
						'type'  => true,
						'class' => true,
					),
				)
			),
			esc_html__( 'Cart reminders', 'zestcart' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Stops cart reminders for an email address.
	 *
	 * @param string $email Email.
	 */
	public static function opt_out( string $email ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}zestcart_email_optouts (email, scope, created_at) VALUES (%s, 'cart_reminders', UTC_TIMESTAMP())", strtolower( $email ) ) );
	}

	/**
	 * Marks orders that came back through a reminder.
	 *
	 * @param array<string, mixed> $row      Cart row.
	 * @param int|null             $order_id Order.
	 */
	public function on_converted( array $row, ?int $order_id ): void {
		if ( $order_id && (int) ( $row['recovery_emails_sent'] ?? 0 ) > 0 && (int) $row['recovery_emails_sent'] < 9 ) {
			zestcart()->orders->update_meta( $order_id, '_recovered_cart', (string) $row['id'] );
			/* translators: %d: number of reminders. */
			zestcart()->orders->add_note( $order_id, sprintf( _n( 'Recovered after %d cart reminder.', 'Recovered after %d cart reminders.', (int) $row['recovery_emails_sent'], 'zestcart' ), (int) $row['recovery_emails_sent'] ) );
		}
	}

	// ---- Admin ----

	/**
	 * Numbers for the last N days: abandoned carts (with an email), reminders, recovered orders and revenue.
	 *
	 * @param int $days Days.
	 * @return array<string, int|float>
	 */
	public function stats( int $days = 30 ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$delay = ( self::settings()['delays'][0] ?? 1 ) * HOUR_IN_SECONDS;
		$idle  = gmdate( 'Y-m-d H:i:s', time() - $delay );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$abandoned = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}zestcart_carts WHERE email <> '' AND item_count > 0 AND created_at >= %s AND ( recovery_emails_sent BETWEEN 1 AND 3 OR ( status = 'active' AND updated_at < %s ) )", $since, $idle ) );
		$reminded  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}zestcart_carts WHERE recovery_emails_sent BETWEEN 1 AND 3 AND created_at >= %s", $since ) );
		// Grouped by currency; orders in other currencies count at the rate they were placed at.
		$recovered = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.currency, COUNT(*) AS n, SUM((o.total - o.refunded_total) / o.exchange_rate) AS s FROM {$p}zestcart_order_meta m JOIN {$p}zestcart_orders o ON o.id = m.object_id
				 WHERE m.meta_key = '_recovered_cart' AND o.status IN ('processing','completed','on-hold') AND o.created_at >= %s GROUP BY o.currency",
				$since
			),
			ARRAY_A
		);
		$count     = (int) array_sum( array_column( $recovered, 'n' ) );
		// phpcs:enable
		return array(
			'abandoned' => $abandoned,
			'reminded'  => $reminded,
			'recovered' => $count,
			'revenue'   => \ZestCart\Support\Currencies::sum_in_base( $recovered ),
			'rate'      => $reminded ? round( $count / $reminded * 100, 1 ) : 0,
		);
	}

	/**
	 * Carts with an email, newest activity first.
	 *
	 * @param int $page Page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function list( int $page = 1 ): array {
		global $wpdb;
		$p      = $wpdb->prefix;
		$offset = ( max( 1, $page ) - 1 ) * 20;
		$delay  = ( self::settings()['delays'][0] ?? 1 ) * HOUR_IN_SECONDS;
		$idle   = gmdate( 'Y-m-d H:i:s', time() - $delay );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.email, c.item_count, c.subtotal, c.currency, c.status, c.recovery_emails_sent, c.last_reminder_at, c.recovered_at, c.order_id, c.updated_at, c.email_consent,
				        o.email AS opted_out, ord.number AS order_number
				 FROM {$p}zestcart_carts c
				 LEFT JOIN {$p}zestcart_email_optouts o ON o.email = c.email AND o.scope = 'cart_reminders'
				 LEFT JOIN {$p}zestcart_orders ord ON ord.id = c.order_id
				 WHERE c.email <> '' AND c.item_count > 0 AND ( c.status = 'converted' AND c.recovery_emails_sent BETWEEN 1 AND 3 OR c.status = 'active' AND c.updated_at < %s )
				 ORDER BY c.updated_at DESC LIMIT 20 OFFSET %d",
				$idle,
				$offset
			),
			ARRAY_A
		);
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}zestcart_carts c WHERE c.email <> '' AND c.item_count > 0 AND ( c.status = 'converted' AND c.recovery_emails_sent BETWEEN 1 AND 3 OR c.status = 'active' AND c.updated_at < %s )", $idle ) );
		// phpcs:enable
		$items = array();
		foreach ( $rows ?: array() as $r ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$stopped = 9 === (int) $r['recovery_emails_sent']; // Marker: the same email ordered another way, so reminders stopped.
			if ( 'converted' === $r['status'] ) {
				$state = 'recovered';
			} elseif ( $stopped ) {
				$state = 'ordered';
			} elseif ( $r['opted_out'] ) {
				$state = 'unsubscribed';
			} elseif ( (int) $r['recovery_emails_sent'] >= count( self::settings()['delays'] ) ) {
				$state = 'done';
			} else {
				$state = 'waiting';
			}
			$items[] = array(
				'id'           => (int) $r['id'],
				'email'        => $r['email'],
				'items'        => (int) $r['item_count'],
				'value'        => (int) $r['subtotal'],
				'currency'     => $r['currency'],
				'reminders'    => $stopped ? 0 : min( 3, (int) $r['recovery_emails_sent'] ),
				'state'        => $state,
				'order_id'     => null === $r['order_id'] ? null : (int) $r['order_id'],
				'order_number' => $r['order_number'],
				'clicked'      => null !== $r['recovered_at'],
				'updated_at'   => \ZestCart\Support\Time::iso( $r['updated_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
