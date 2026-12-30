<?php
/**
 * Customer accounts.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Customers;

use WP_Error;
use WP_User;
use ZestCart\Orders\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shoppers with an account are WordPress users with the "Customer" role, linked to
 * their zestcart_customers record. They log in, register and manage their details on the
 * My account page; they never see wp-admin.
 *
 * Passwords and sessions are WordPress's own (wp_signon, auth cookies, the standard
 * reset-password email), so security plugins and SSO keep working.
 */
final class Accounts {

	public const ROLE = 'zestcart_customer';

	/**
	 * Query arg carrying the address-confirmation token.
	 */
	public const CLAIM_ARG = 'zestcart_claim';

	/**
	 * Field name for the "send the link again" form on My account.
	 */
	public const CLAIM_FIELD = 'zestcart_claim_resend';

	/**
	 * Nonce action for that form.
	 */
	public const CLAIM_NONCE = 'zestcart_claim_resend';

	/**
	 * Query arg carrying the "confirm my new email" token.
	 */
	public const EMAIL_ARG = 'zestcart_email_change';

	/**
	 * User meta holding a new email address until its owner confirms it.
	 */
	public const PENDING_EMAIL_META = '_zestcart_pending_email';

	/**
	 * Hidden field naming which account form was posted without JavaScript.
	 */
	public const FORM_FIELD = 'zestcart_account_form';

	/**
	 * Nonce action for those forms.
	 */
	public const FORM_NONCE = 'zestcart_account_form';

	/**
	 * Outcome of an account form posted without JavaScript, for the page to show:
	 * { form: string, message: string, failed: bool, fields: array }.
	 *
	 * @var array<string, mixed>|null
	 */
	public static ?array $form_result = null;

	/**
	 * How long a confirmation link stays valid.
	 */
	public const CLAIM_TTL = 3 * DAY_IN_SECONDS;

	/**
	 * Rate limit on re-sending the confirmation link, per user.
	 */
	private const CLAIM_RESEND_MINUTES = 5;

	private const MIN_PASSWORD = 8;
	private const MAX_FAILS    = 5;
	private const LOCK_MINUTES = 15;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private CustomerRepository $customers;

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Customers.
	 * @param OrderRepository    $orders    Orders.
	 */
	public function __construct( CustomerRepository $customers, OrderRepository $orders ) {
		$this->customers = $customers;
		$this->orders    = $orders;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'admin_init', array( $this, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( $this, 'admin_bar' ) );
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
		add_action( 'lostpassword_post', array( $this, 'lostpassword_redirect' ), 10, 2 );
		add_filter( 'wp_redirect', array( $this, 'lostpassword_page' ) );
		add_action( 'template_redirect', array( $this, 'handle_claim_link' ), 1 );
		add_action( 'template_redirect', array( $this, 'handle_claim_resend' ), 2 );
		add_action( 'template_redirect', array( $this, 'handle_email_change_link' ), 1 );
		add_action( 'template_redirect', array( $this, 'handle_form_post' ), 3 );
		add_action( 'profile_update', array( $this, 'email_changed_elsewhere' ), 10, 2 );
	}

	/**
	 * Handles the "send the link again" form on My account.
	 *
	 * A plain POST, not a REST call: the account page is server-rendered and has to keep working
	 * without JavaScript.
	 */
	public function handle_claim_resend(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked on the next line.
		if ( ! isset( $_POST[ self::CLAIM_FIELD ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::CLAIM_NONCE ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}

		$result = $this->send_claim_email( wp_get_current_user() );
		$state  = is_wp_error( $result ) ? ( 'zestcart_claim_throttled' === $result->get_error_code() ? 'throttled' : 'failed' ) : 'sent';

		wp_safe_redirect( add_query_arg( 'claim', $state, \ZestCart\Frontend\Pages::url( 'account' ) ) );
		exit;
	}

	// ── Confirming the address ─────────────────────────────────────────

	/**
	 * Whether the signed-in user has confirmed the address on their customer record.
	 *
	 * Until they have, their record's stored history is withheld: it may belong to someone else,
	 * because WordPress lets anyone register with an address it does not already know.
	 *
	 * @param WP_User $user User.
	 */
	public function is_claimed( WP_User $user ): bool {
		return ! empty( $this->customers->for_user( $user )['claimed'] );
	}

	/**
	 * The customer record to *show* for a user.
	 *
	 * A guest record that has not been confirmed is returned with its history blanked: the ID and
	 * email are the user's own, but the name, phone, addresses, order count and spend are not
	 * returned, so nothing another person entered is displayed or copied forward.
	 *
	 * @param WP_User $user User.
	 * @return array<string, mixed>
	 */
	public function read_customer( WP_User $user ): array {
		$customer = $this->customers->for_user( $user );
		if ( ! empty( $customer['claimed'] ) ) {
			return $customer;
		}

		return array_merge(
			$customer,
			array(
				'first_name'  => '',
				'last_name'   => '',
				'phone'       => '',
				'billing'     => array(),
				'shipping'    => array(),
				'order_count' => 0,
				'total_spent' => 0,
				'marketing'   => false,
			)
		);
	}

	/**
	 * Emails the signed-in user a link that confirms they can read their own address. For a new
	 * account it is the welcome email.
	 *
	 * @param WP_User $user    User.
	 * @param bool    $welcome Just registered.
	 * @return true|WP_Error
	 */
	public function send_claim_email( WP_User $user, bool $welcome = false ) {
		$lock = 'zestcart_claim_sent_' . $user->ID;
		if ( get_transient( $lock ) ) {
			return new WP_Error(
				'zestcart_claim_throttled',
				sprintf(
					/* translators: %d: minutes. */
					__( 'We just sent that link. Check your inbox — you can ask for another in %d minutes.', 'zestcart' ),
					self::CLAIM_RESEND_MINUTES
				),
				array( 'status' => 429 )
			);
		}

		$email = (string) $user->user_email;
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'zestcart_claim_no_email', __( 'Your account has no email address to confirm.', 'zestcart' ), array( 'status' => 400 ) );
		}

		$url = add_query_arg( self::CLAIM_ARG, $user->ID . ':' . self::claim_token( $user->ID, $email ), home_url( '/' ) );

		$store    = (string) \ZestCart\Emails\Template::settings()['from_name'];
		$template = new \ZestCart\Emails\Template();
		$html     = $welcome
			? $template->layout(
				/* translators: %s: store name. */
				sprintf( __( 'Welcome to %s', 'zestcart' ), $store ),
				$template->paragraph( __( 'Your account is ready. Confirm your email address so we know it’s you: your orders, downloads and subscriptions then show in My account.', 'zestcart' ) )
				. $template->button( $url, __( 'Confirm my email', 'zestcart' ) )
				/* translators: %s: link to My account. */
				. $template->paragraph( sprintf( __( 'You can sign in any time at %s.', 'zestcart' ), \ZestCart\Frontend\Pages::url( 'account' ) ) )
				. $template->paragraph( __( 'If you didn’t create this account, ignore this email.', 'zestcart' ) ),
				__( 'Confirm your email to finish setting up your account.', 'zestcart' )
			)
			: $template->layout(
				__( 'Confirm your email address', 'zestcart' ),
				$template->paragraph( __( 'Confirm this address and anything you ordered with it before will appear in your account. If you did not ask for this, ignore this email — nothing changes.', 'zestcart' ) )
				. $template->button( $url, __( 'Confirm my email', 'zestcart' ) )
			);

		$sent = zestcart()->emails->send(
			array( $email ),
			array(
				'subject' => $welcome
					/* translators: %s: store name. */
					? sprintf( __( 'Welcome to %s: confirm your email', 'zestcart' ), $store )
					/* translators: %s: store name. */
					: sprintf( __( 'Confirm your email address at %s', 'zestcart' ), $store ),
				'html'    => $html,
				'text'    => \ZestCart\Emails\Template::to_text( $html ),
			)
		);

		if ( ! $sent ) {
			return new WP_Error( 'zestcart_claim_not_sent', __( 'That email could not be sent. Check the store’s email setup.', 'zestcart' ), array( 'status' => 500 ) );
		}

		set_transient( $lock, 1, self::CLAIM_RESEND_MINUTES * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Handles the link from the email: `?zestcart_claim={user id}:{token}`.
	 *
	 * The token proves the address, so it is checked first and independently of the session. The
	 * signed-in user must still be the account the token was issued for — otherwise a forwarded
	 * link would let one person confirm another's address.
	 */
	public function handle_claim_link(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential; it is verified below.
		if ( ! isset( $_GET[ self::CLAIM_ARG ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw   = sanitize_text_field( wp_unslash( (string) $_GET[ self::CLAIM_ARG ] ) );
		$parts = explode( ':', $raw, 2 );
		$id    = (int) $parts[0];
		$token = (string) ( $parts[1] ?? '' );
		$user  = $id > 0 ? get_userdata( $id ) : false;
		$url   = \ZestCart\Frontend\Pages::url( 'account' );

		if ( ! $user ) {
			wp_safe_redirect( add_query_arg( 'claim', 'invalid', $url ) );
			exit;
		}

		if ( ! is_user_logged_in() ) {
			// Send them through sign-in and back to this same link, so the token is not lost.
			wp_safe_redirect( wp_login_url( add_query_arg( self::CLAIM_ARG, $raw, home_url( '/' ) ) ) );
			exit;
		}

		if ( get_current_user_id() !== $id || ! self::claim_token_valid( $id, (string) $user->user_email, $token ) ) {
			wp_safe_redirect( add_query_arg( 'claim', 'invalid', $url ) );
			exit;
		}

		$customer = $this->customers->for_user( $user );
		$this->customers->claim( (int) $customer['id'] );

		wp_safe_redirect( add_query_arg( 'claim', 'done', $url ) );
		exit;
	}

	/**
	 * Handles the account forms (log in, create account, reset password, details, addresses) when
	 * they are posted as plain forms, without JavaScript. They run exactly the code the Store API
	 * uses: wp_signon() and wp_insert_user(), so WordPress's `authenticate` filters and
	 * login-limiting plugins apply either way. The password travels in the POST body only.
	 */
	public function handle_form_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is verified below, before anything is read.
		if ( ! isset( $_POST[ self::FORM_FIELD ] ) || 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}
		$form  = sanitize_key( wp_unslash( (string) $_POST[ self::FORM_FIELD ] ) );
		$nonce = isset( $_POST['_zestcart_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_zestcart_nonce'] ) ) : '';
		// phpcs:enable
		if ( ! wp_verify_nonce( $nonce, self::FORM_NONCE ) ) {
			self::$form_result = array(
				'form'    => $form,
				'message' => __( 'Your session expired. Refresh the page and try again.', 'zestcart' ),
				'failed'  => true,
				'fields'  => array(),
			);
			return;
		}
		$text     = static function ( string $key ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
		};
		$password = static function ( string $key ): string {
			// Passwords are not sanitized (that would change them); they only go to wp_signon(),
			// wp_insert_user() or wp_check_password().
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; see comment.
			return isset( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_POST['redirect_to'] ) ) : '';
		$redirect = '' !== $redirect ? wp_validate_redirect( $redirect, \ZestCart\Frontend\Pages::url( 'account' ) ) : \ZestCart\Frontend\Pages::url( 'account' );
		$ip       = \ZestCart\Support\ClientIp::get();
		$result   = null;
		$success  = '';

		switch ( $form ) {
			case 'login':
				if ( is_user_logged_in() ) {
					wp_safe_redirect( $redirect );
					exit;
				}
				$result = $this->login( $text( 'login_login' ), $password( 'login_password' ), '' !== $text( 'login_remember' ), $ip );
				if ( ! is_wp_error( $result ) ) {
					wp_safe_redirect( $redirect );
					exit;
				}
				break;
			case 'register':
				if ( ! zestcart()->settings->get( 'account_registration' ) || is_user_logged_in() ) {
					return;
				}
				$result = $this->register(
					array(
						'email'        => $text( 'reg_email' ),
						'password'     => $password( 'reg_password' ),
						'first_name'   => $text( 'reg_first_name' ),
						'last_name'    => $text( 'reg_last_name' ),
						'require_name' => true,
					)
				);
				if ( ! is_wp_error( $result ) ) {
					wp_safe_redirect( $redirect );
					exit;
				}
				break;
			case 'lost':
				$result  = $this->lost_password( $text( 'lost_email' ), $ip );
				$success = __( 'If that email has an account, a reset link is on its way. Check your inbox.', 'zestcart' );
				break;
			case 'details':
				if ( ! is_user_logged_in() ) {
					return;
				}
				$input = array(
					'first_name'       => $text( 'first_name' ),
					'last_name'        => $text( 'last_name' ),
					'email'            => $text( 'email' ),
					'current_password' => $password( 'current_password' ),
					'new_password'     => $password( 'new_password' ),
				);
				if ( zestcart()->settings->get( 'marketing_opt_in' ) || zestcart()->customers->marketing( wp_get_current_user()->user_email ) ) {
					$input['marketing_opt_in'] = '' !== $text( 'marketing_opt_in' );
				}
				$result  = $this->save_details( wp_get_current_user(), $input );
				$success = is_array( $result ) && ! empty( $result['notice'] ) ? (string) $result['notice'] : __( 'Account details saved.', 'zestcart' );
				break;
			case 'addresses':
				if ( ! is_user_logged_in() ) {
					return;
				}
				$input = array( 'shipping_same' => '' !== $text( 'shipping_same' ) );
				foreach ( array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' ) as $f ) {
					foreach ( array( 'billing', 'shipping' ) as $type ) {
						// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
						if ( isset( $_POST[ $type . '_' . $f ] ) ) {
							$input[ $type ][ $f ] = $text( $type . '_' . $f );
						}
					}
				}
				$result  = $this->save_addresses( wp_get_current_user(), $input );
				$success = __( 'Addresses saved.', 'zestcart' );
				break;
			default:
				return;
		}

		$error             = is_wp_error( $result ) ? $result : null;
		$data              = $error ? (array) $error->get_error_data() : array();
		self::$form_result = array(
			'form'    => $form,
			'message' => $error ? $error->get_error_message() : $success,
			'failed'  => (bool) $error,
			'fields'  => isset( $data['fields'] ) ? (array) $data['fields'] : array(),
		);
	}

	/**
	 * Emails a link to a new address the user wants to switch to. The address is kept in user
	 * meta, not on the account, until the link is opened.
	 *
	 * @param WP_User $user  User.
	 * @param string  $email New address (already validated and free).
	 * @return true|WP_Error
	 */
	public function send_email_change( WP_User $user, string $email ) {
		$lock = 'zestcart_email_change_sent_' . $user->ID;
		if ( get_transient( $lock ) ) {
			return new WP_Error(
				'zestcart_email_change_throttled',
				/* translators: %d: minutes. */
				sprintf( __( 'We just sent a confirmation link. You can ask for another in %d minutes.', 'zestcart' ), self::CLAIM_RESEND_MINUTES ),
				array( 'status' => 429 )
			);
		}
		update_user_meta( $user->ID, self::PENDING_EMAIL_META, $email );

		$url      = add_query_arg( self::EMAIL_ARG, $user->ID . ':' . self::claim_token( $user->ID, 'change:' . $email ), home_url( '/' ) );
		$store    = (string) \ZestCart\Emails\Template::settings()['from_name'];
		$template = new \ZestCart\Emails\Template();
		$html     = $template->layout(
			__( 'Confirm your new email address', 'zestcart' ),
			/* translators: %s: store name. */
			$template->paragraph( sprintf( __( 'Someone asked to use this address for their account at %s. Open the link to confirm: the account’s email changes only then.', 'zestcart' ), $store ) )
			. $template->button( $url, __( 'Confirm my new email', 'zestcart' ) )
			. $template->paragraph( __( 'If you didn’t ask for this, ignore this email — nothing changes.', 'zestcart' ) )
		);
		$sent = zestcart()->emails->send(
			array( $email ),
			array(
				/* translators: %s: store name. */
				'subject' => sprintf( __( 'Confirm your new email address at %s', 'zestcart' ), $store ),
				'html'    => $html,
				'text'    => \ZestCart\Emails\Template::to_text( $html ),
			)
		);
		if ( ! $sent ) {
			delete_user_meta( $user->ID, self::PENDING_EMAIL_META );
			return new WP_Error( 'zestcart_email_change_not_sent', __( 'That email could not be sent. Check the store’s email setup.', 'zestcart' ), array( 'status' => 500 ) );
		}
		set_transient( $lock, 1, self::CLAIM_RESEND_MINUTES * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Handles the link from the "confirm your new email" message:
	 * `?zestcart_email_change={user id}:{token}`. Only the signed-in owner of the account can use
	 * it, and only for the address it was sent to.
	 */
	public function handle_email_change_link(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential; it is verified below.
		if ( ! isset( $_GET[ self::EMAIL_ARG ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw   = sanitize_text_field( wp_unslash( (string) $_GET[ self::EMAIL_ARG ] ) );
		$parts = explode( ':', $raw, 2 );
		$id    = (int) $parts[0];
		$token = (string) ( $parts[1] ?? '' );
		$url   = \ZestCart\Frontend\Pages::url( 'account' );
		$user  = $id > 0 ? get_userdata( $id ) : false;

		if ( $user && ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( add_query_arg( self::EMAIL_ARG, $raw, home_url( '/' ) ) ) );
			exit;
		}
		$email = $user ? strtolower( (string) get_user_meta( $id, self::PENDING_EMAIL_META, true ) ) : '';
		if ( ! $user || get_current_user_id() !== $id || ! is_email( $email ) || ! self::claim_token_valid( $id, 'change:' . $email, $token ) ) {
			wp_safe_redirect( add_query_arg( 'email_change', 'invalid', $url ) );
			exit;
		}
		if ( email_exists( $email ) || $this->email_taken_by_guest( $email ) ) {
			delete_user_meta( $id, self::PENDING_EMAIL_META );
			wp_safe_redirect( add_query_arg( 'email_change', 'taken', $url ) );
			exit;
		}

		$this->change_email( $user, $email );
		delete_user_meta( $id, self::PENDING_EMAIL_META );
		wp_safe_redirect( add_query_arg( 'email_change', 'done', $url ) );
		exit;
	}

	/**
	 * Moves an account and its customer record to a new, proven address.
	 *
	 * A record whose old address was never confirmed is let go first (it becomes a guest record
	 * again), so proving a new address can't open someone else's guest orders.
	 *
	 * @param WP_User $user  User.
	 * @param string  $email New address, proven by the person signed in.
	 */
	private function change_email( WP_User $user, string $email ): void {
		$customer = $this->customers->for_user( $user );
		if ( empty( $customer['claimed'] ) ) {
			$this->customers->detach( (int) $customer['id'] );
		}
		self::$changing_email = true;
		wp_update_user(
			array(
				'ID'         => $user->ID,
				'user_email' => $email,
			)
		);
		self::$changing_email = false;
		$user                 = get_userdata( $user->ID );
		$customer             = $this->customers->for_user( $user );
		$this->customers->update( (int) $customer['id'], array( 'email' => $email ) );
		$this->customers->claim( (int) $customer['id'] );
	}

	/**
	 * Set while change_email() updates the user, so email_changed_elsewhere() leaves it alone.
	 *
	 * @var bool
	 */
	private static bool $changing_email = false;

	/**
	 * Keeps the customer record in step when a user's email is changed outside the store (by an
	 * administrator, or through WordPress's own profile screen): the record takes the new address
	 * and must be confirmed again before its history shows. Without this, guest orders placed
	 * later with the old address would still land in this account.
	 *
	 * @param int   $user_id  User ID.
	 * @param mixed $old_user The user before the change (a WP_User).
	 */
	public function email_changed_elsewhere( int $user_id, $old_user ): void {
		if ( self::$changing_email || ! $old_user instanceof WP_User ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || strtolower( (string) $user->user_email ) === strtolower( (string) $old_user->user_email ) ) {
			return;
		}
		$customer = $this->customers->for_user( $old_user );
		$email    = strtolower( (string) $user->user_email );
		if ( $this->email_taken_by_guest( $email ) ) {
			// Another record already holds the new address: start this user on a fresh, unclaimed one.
			$this->customers->detach( (int) $customer['id'] );
			return;
		}
		$this->customers->update( (int) $customer['id'], array( 'email' => $email ) );
		$this->customers->unclaim( (int) $customer['id'] );
		delete_user_meta( $user_id, self::PENDING_EMAIL_META );
	}

	/**
	 * Signed token for a user's address, or '' when the site has no secret to sign with.
	 *
	 * Stateless on purpose: it survives an email being opened on another device, and it stops
	 * working on its own — there is nothing to clean up and nothing stored in the database.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Address being confirmed.
	 */
	public static function claim_token( int $user_id, string $email ): string {
		$expires = time() + self::CLAIM_TTL;

		return $expires . '.' . self::sign( $user_id, $email, $expires );
	}

	/**
	 * Whether a token is well-formed, unexpired and correctly signed.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Address being confirmed.
	 * @param string $token   Token from the link.
	 */
	public static function claim_token_valid( int $user_id, string $email, string $token ): bool {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		$expires = (int) $parts[0];
		if ( $expires < time() ) {
			return false;
		}

		return hash_equals( self::sign( $user_id, $email, $expires ), (string) $parts[1] );
	}

	/**
	 * Signs the address being confirmed together with the account it belongs to.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Address being confirmed.
	 * @param int    $expires Expiry timestamp.
	 */
	private static function sign( int $user_id, string $email, int $expires ): string {
		return hash_hmac( 'sha256', $user_id . '|' . strtolower( $email ) . '|' . $expires, wp_salt( 'auth' ) );
	}

	/**
	 * Adds the Customer role (on install and upgrade).
	 */
	public static function add_role(): void {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'Customer', array( 'read' => true ) ); // English, like WordPress's roles; shown translated (Installer::translate_role()).
		}
	}

	/**
	 * Whether a user is only a shopper (no back-office rights).
	 *
	 * @param WP_User $user User.
	 */
	public static function is_shopper( WP_User $user ): bool {
		return in_array( self::ROLE, (array) $user->roles, true ) && ! user_can( $user, 'edit_posts' ) && ! user_can( $user, \ZestCart\Plugin::CAPABILITY );
	}

	/**
	 * Whether an account belongs to the site's team (anyone who can edit content or run the store).
	 * Team accounts sign in at wp-login.php, where two-factor and CAPTCHA plugins apply.
	 *
	 * @param WP_User $user User.
	 */
	public static function is_staff( WP_User $user ): bool {
		foreach ( array( 'edit_posts', 'manage_options', \ZestCart\Plugin::CAPABILITY, \ZestCart\Plugin::ORDERS_CAPABILITY ) as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * After "Lost your password?" on wp-login.php: shoppers go back to My account; everyone else
	 * stays on WordPress's own screen. Runs when the form is sent, once WordPress knows whose
	 * account it is, and only when the form didn't ask for a page of its own.
	 *
	 * @param \WP_Error     $errors    Errors so far.
	 * @param WP_User|false $user_data Account the form named, if any.
	 */
	public function lostpassword_redirect( $errors, $user_data = false ): void {
		if ( ! $user_data instanceof WP_User || ! self::is_shopper( $user_data ) || $errors->has_errors() ) {
			return;
		}
		self::$reset_by_shopper = true;
	}

	/**
	 * Set when a shopper sends WordPress's lost-password form (see lostpassword_redirect()).
	 *
	 * @var bool
	 */
	private static bool $reset_by_shopper = false;

	/**
	 * After a shopper sends WordPress's lost-password form, WordPress shows its own "check your
	 * email" screen; send them back to My account instead (unless the form asked for a page).
	 *
	 * @param string $location Where WordPress redirects to.
	 */
	public function lostpassword_page( $location ): string {
		$location = (string) $location;
		return self::$reset_by_shopper && str_contains( $location, 'checkemail=confirm' ) ? add_query_arg( 'reset', 'sent', \ZestCart\Frontend\Pages::url( 'account' ) ) : $location;
	}

	/**
	 * Sends shoppers who open wp-admin to My account instead.
	 */
	public function keep_out_of_admin(): void {
		if ( wp_doing_ajax() || ! is_user_logged_in() || ! self::is_shopper( wp_get_current_user() ) ) {
			return;
		}
		wp_safe_redirect( \ZestCart\Frontend\Pages::url( 'account' ) );
		exit;
	}

	/**
	 * No admin bar for shoppers.
	 *
	 * @param bool $show Show.
	 */
	public function admin_bar( bool $show ): bool {
		return is_user_logged_in() && self::is_shopper( wp_get_current_user() ) ? false : $show;
	}

	/**
	 * After wp-login.php (e.g. a password reset), shoppers land on My account.
	 *
	 * @param string           $to        Redirect.
	 * @param string           $requested Requested redirect.
	 * @param WP_User|WP_Error $user      User.
	 */
	public function login_redirect( string $to, string $requested, $user ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		return $user instanceof WP_User && self::is_shopper( $user ) && '' === $requested ? \ZestCart\Frontend\Pages::url( 'account' ) : $to;
	}

	/**
	 * Creates an account and signs the shopper in.
	 *
	 * @param array<string, mixed> $input email, password, first_name, last_name.
	 * @param bool                 $sign_in Set the login cookie.
	 * @return int|WP_Error User ID.
	 */
	public function register( array $input, bool $sign_in = true ) {
		$email  = strtolower( sanitize_email( (string) ( $input['email'] ?? '' ) ) );
		$pass   = (string) ( $input['password'] ?? '' );
		$first  = mb_substr( sanitize_text_field( (string) ( $input['first_name'] ?? '' ) ), 0, 100 );
		$last   = mb_substr( sanitize_text_field( (string) ( $input['last_name'] ?? '' ) ), 0, 100 );
		$errors = array();

		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'zestcart' );
		} elseif ( email_exists( $email ) ) {
			$errors['email'] = __( 'An account already uses this email. Log in instead, or reset your password.', 'zestcart' );
		}
		$weak = self::password_problem( $pass );
		if ( $weak ) {
			$errors['password'] = $weak;
		}
		if ( ! empty( $input['require_name'] ) && '' === $first ) {
			$errors['first_name'] = __( 'This field is required.', 'zestcart' );
		}

		/**
		 * Validates registration (e.g. a terms checkbox or captcha from an add-on).
		 *
		 * @param array $errors Field errors.
		 * @param array $input  Input.
		 */
		$errors = (array) apply_filters( 'zestcart_registration_errors', $errors, $input );
		if ( $errors ) {
			return self::invalid( $errors );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => self::username_for( $email ),
				'user_email'   => $email,
				'user_pass'    => $pass,
				'first_name'   => $first,
				'last_name'    => $last,
				'display_name' => '' !== trim( "$first $last" ) ? trim( "$first $last" ) : strstr( $email, '@', true ),
				'role'         => self::ROLE,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error( 'zestcart_registration_failed', $user_id->get_error_message(), array( 'status' => 400 ) );
		}
		$user     = get_userdata( $user_id );
		$customer = $this->customers->for_user( $user );

		// Every new account confirms its address: the welcome email carries the link.
		if ( empty( $customer['claimed'] ) ) {
			$this->send_claim_email( $user, true );
		}

		// A record that already existed for this address (a guest's) keeps its details until the
		// address is confirmed; a new record was created with the account's name.
		if ( ( '' !== $first || '' !== $last ) && ! empty( $customer['claimed'] ) ) {
			$this->customers->update(
				$customer['id'],
				array(
					'first_name' => $first,
					'last_name'  => $last,
				)
			);
		}
		if ( $sign_in ) {
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true, is_ssl() );
		}

		/**
		 * Fires after a shopper creates an account.
		 *
		 * @param int $user_id     WordPress user ID.
		 * @param int $customer_id ZestCart customer ID.
		 */
		do_action( 'zestcart_customer_registered', $user_id, $customer['id'] );
		return $user_id;
	}

	/**
	 * Signs a shopper in. Repeated failures lock that login and that address for a while.
	 *
	 * @param string $login    Email or username.
	 * @param string $password Password.
	 * @param bool   $remember Stay signed in.
	 * @param string $ip       Client address.
	 * @return WP_User|WP_Error
	 */
	public function login( string $login, string $password, bool $remember, string $ip ) {
		$login = trim( $login );
		// Per login from one address: 5 failures. Per address: 15 (several people can share one IP).
		// Counting per login and address, not per login alone, so a stranger who knows a customer's
		// email can't lock them out.
		$limits = array(
			'zestcart_login_' . md5( 'u|' . strtolower( $login ) . '|' . $ip ) => self::MAX_FAILS,
			'zestcart_login_' . md5( 'ip|' . $ip ) => self::MAX_FAILS * 3,
		);
		$keys   = array_keys( $limits );
		foreach ( $limits as $key => $limit ) {
			if ( (int) get_transient( $key ) >= $limit ) {
				return new WP_Error(
					'zestcart_login_locked',
					/* translators: %d: minutes. */
					sprintf( __( 'Too many failed attempts. Try again in %d minutes, or reset your password.', 'zestcart' ), self::LOCK_MINUTES ),
					array( 'status' => 429 )
				);
			}
		}
		if ( '' === $login || '' === $password ) {
			return self::invalid( array( 'login' => __( 'Enter your email and password.', 'zestcart' ) ) );
		}
		if ( is_email( $login ) ) {
			$by_email = get_user_by( 'email', $login );
			$login    = $by_email ? $by_email->user_login : $login;
		}
		// The team signs in at wp-login.php, where two-factor and CAPTCHA plugins run. Said only
		// after the right password, so this form can't be used to find out who is on the team.
		$account = get_user_by( 'login', $login );
		if ( $account instanceof WP_User && self::is_staff( $account ) ) {
			if ( wp_check_password( $password, $account->user_pass, $account->ID ) ) {
				return new WP_Error(
					'zestcart_login_staff',
					/* translators: %s: WordPress login URL. */
					sprintf( __( 'Team accounts sign in at %s.', 'zestcart' ), wp_login_url() ),
					array(
						'status'    => 403,
						'login_url' => wp_login_url(),
					)
				);
			}
			foreach ( $keys as $key ) {
				set_transient( $key, (int) get_transient( $key ) + 1, self::LOCK_MINUTES * MINUTE_IN_SECONDS );
			}
			return new WP_Error( 'zestcart_login_failed', __( 'That email and password don’t match an account.', 'zestcart' ), array( 'status' => 401 ) );
		}
		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => $password,
				'remember'      => $remember,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			foreach ( $keys as $key ) {
				set_transient( $key, (int) get_transient( $key ) + 1, self::LOCK_MINUTES * MINUTE_IN_SECONDS );
			}
			// One message for "no such user" and "wrong password", so emails can't be probed.
			return new WP_Error( 'zestcart_login_failed', __( 'That email and password don’t match an account.', 'zestcart' ), array( 'status' => 401 ) );
		}
		foreach ( $keys as $key ) {
			delete_transient( $key );
		}
		wp_set_current_user( $user->ID );
		$customer = $this->customers->for_user( $user );

		// Same on sign-in: someone who registered before but never confirmed gets another link
		// (rate-limited inside send_claim_email()).
		if ( empty( $customer['claimed'] ) ) {
			$this->send_claim_email( $user );
		}

		return $user;
	}

	/**
	 * Sends a "choose a new password" email. The answer is the same whether or not the email has an
	 * account, so addresses can't be probed. Limited per address and per email.
	 *
	 * @param string $email Email.
	 * @param string $ip    Client address.
	 * @return true|WP_Error
	 */
	public function lost_password( string $email, string $ip ) {
		$email = trim( $email );
		if ( ! is_email( $email ) ) {
			return self::invalid( array( 'email' => __( 'Enter the email you shop with.', 'zestcart' ) ) );
		}
		$limits = array(
			'zestcart_lost_' . md5( 'u|' . strtolower( $email ) ) => 3,
			'zestcart_lost_' . md5( 'ip|' . $ip ) => 10,
		);
		foreach ( $limits as $key => $limit ) {
			if ( (int) get_transient( $key ) >= $limit ) {
				return new WP_Error(
					'zestcart_lost_locked',
					/* translators: %d: minutes. */
					sprintf( __( 'Too many reset requests. Try again in %d minutes.', 'zestcart' ), self::LOCK_MINUTES ),
					array( 'status' => 429 )
				);
			}
		}
		foreach ( array_keys( $limits ) as $key ) {
			set_transient( $key, (int) get_transient( $key ) + 1, self::LOCK_MINUTES * MINUTE_IN_SECONDS );
		}
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			retrieve_password( $user->user_login );
		}
		return true;
	}

	/**
	 * Everything My account shows for the signed-in user.
	 *
	 * @param WP_User $user User.
	 * @param int     $page Orders page.
	 * @return array<string, mixed>
	 */
	public function overview( WP_User $user, int $page = 1 ): array {
		$customer = $this->read_customer( $user );
		$claimed  = ! empty( $customer['claimed'] );

		// Nothing is listed until the address is confirmed. The record this account is attached to
		// may belong to someone else — WordPress does not verify a registration address — so its
		// orders are not shown on the strength of an email match alone.
		$orders = $claimed
			? $this->orders->list(
				array(
					'customer_id' => $customer['id'],
					'page'        => $page,
					'per_page'    => 10,
				)
			)
			: array(
				'items' => array(),
				'total' => 0,
			);
		return array(
			'user'           => array(
				'email'      => $user->user_email,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
				'name'       => $user->display_name,
			),
			'customer'       => $customer,
			'orders'         => array_map(
				function ( array $o ): array {
					$key = (string) $this->orders->meta( (int) $o['id'], '_order_key' );
					return array(
						'number'      => $o['number'],
						'status'      => $o['status'],
						'created_at'  => $o['created_at'],
						'total'       => $o['total'],
						'currency'    => $o['currency'],
						'item_count'  => $o['item_count'],
						'url'         => \ZestCart\Frontend\PaymentReturn::order_received_url( $o + array( 'order_key' => $key ) ),
						'invoice_url' => zestcart()->invoices->invoice( (int) $o['id'] ) ? \ZestCart\Documents\Invoices::customer_url( array( 'order_key' => $key ) ) : null,
					);
				},
				$orders['items']
			),
			'total'          => $orders['total'],
			// The storefront explains the situation and offers to send the link again.
			'claim_required' => ! $claimed,
		);
	}

	/**
	 * Saves the address book.
	 *
	 * @param WP_User              $user  User.
	 * @param array<string, mixed> $input billing{}, shipping{}, shipping_same (copy billing into shipping).
	 * @return array<string, mixed>|WP_Error Customer.
	 */
	public function save_addresses( WP_User $user, array $input ) {
		// The record this account is linked to may be a guest's (WordPress doesn't verify the address
		// an account is registered with). Until the owner of the address confirms it, nothing is
		// written to the record and nothing from it is returned.
		if ( ! $this->is_claimed( $user ) ) {
			return self::claim_required();
		}
		$customer = $this->read_customer( $user );
		$fields   = array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' );
		$clean    = array();
		$errors   = array();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( ! isset( $input[ $type ] ) || ! is_array( $input[ $type ] ) ) {
				continue;
			}
			$a = array();
			foreach ( $fields as $f ) {
				$v       = trim( sanitize_text_field( (string) ( $input[ $type ][ $f ] ?? '' ) ) );
				$a[ $f ] = mb_substr( 'country' === $f ? strtoupper( $v ) : $v, 0, in_array( $f, array( 'line1', 'line2' ), true ) ? 255 : 100 );
			}
			if ( '' !== $a['country'] && ! preg_match( '/^[A-Z]{2}$/', $a['country'] ) ) {
				$errors[ "$type.country" ] = __( 'Choose a country.', 'zestcart' );
			}
			$clean[ $type ] = $a;
		}
		if ( $errors ) {
			return self::invalid( $errors );
		}
		// "Same as my billing address": the delivery address follows the billing one.
		if ( ! empty( $input['shipping_same'] ) && isset( $clean['billing'] ) ) {
			$clean['shipping'] = $clean['billing'];
		}
		if ( isset( $clean['billing'] ) ) {
			$clean['first_name'] = $clean['billing']['first_name'];
			$clean['last_name']  = $clean['billing']['last_name'];
			$clean['phone']      = $clean['billing']['phone'];
		}
		$this->customers->update( $customer['id'], $clean );
		return $this->read_customer( $user );
	}

	/**
	 * The error for a change to the customer record before the account's address is confirmed.
	 */
	private static function claim_required(): WP_Error {
		return new WP_Error(
			'zestcart_claim_required',
			__( 'Confirm your email address first: open the link we sent you, then save again. Your account page can send the link again.', 'zestcart' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Saves name, email and password. Changing email or password needs the current password.
	 *
	 * @param WP_User              $user  User.
	 * @param array<string, mixed> $input first_name, last_name, email, current_password, new_password.
	 * @return array<string, mixed>|WP_Error What changed.
	 */
	public function save_details( WP_User $user, array $input ) {
		$first   = mb_substr( sanitize_text_field( (string) ( $input['first_name'] ?? $user->first_name ) ), 0, 100 );
		$last    = mb_substr( sanitize_text_field( (string) ( $input['last_name'] ?? $user->last_name ) ), 0, 100 );
		$email   = strtolower( sanitize_email( (string) ( $input['email'] ?? $user->user_email ) ) );
		$current = (string) ( $input['current_password'] ?? '' );
		$new     = (string) ( $input['new_password'] ?? '' );
		$errors  = array();

		$email_changes = strtolower( $user->user_email ) !== $email;
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'zestcart' );
		} elseif ( $email_changes && ( email_exists( $email ) || $this->email_taken_by_guest( $email ) ) ) {
			$errors['email'] = __( 'This email can’t be used for your account. Contact us if it’s yours.', 'zestcart' );
		}
		if ( '' !== $new ) {
			$weak = self::password_problem( $new );
			if ( $weak ) {
				$errors['new_password'] = $weak;
			}
		}
		if ( ( $email_changes || '' !== $new ) && ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
			$errors['current_password'] = __( 'Enter your current password to change your email or password.', 'zestcart' );
		}
		if ( $errors ) {
			return self::invalid( $errors );
		}

		// A new email address only replaces the old one once its owner confirms it from that
		// inbox (see handle_email_change_link()): until then the account, and the order history
		// tied to it, keep the address that was proved.
		$pending = null;
		if ( $email_changes ) {
			$sent = $this->send_email_change( $user, $email );
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}
			$pending = $email;
			$email   = strtolower( (string) $user->user_email );
		}

		$update = array(
			'ID'           => $user->ID,
			'first_name'   => $first,
			'last_name'    => $last,
			'display_name' => '' !== trim( "$first $last" ) ? trim( "$first $last" ) : $user->display_name,
		);
		if ( '' !== $new ) {
			$update['user_pass'] = $new;
		}
		$result = wp_update_user( $update );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'zestcart_account_update_failed', $result->get_error_message(), array( 'status' => 400 ) );
		}
		// The customer record (and the marketing choice for its address) only changes once the
		// address is confirmed: until then the record may hold a guest's details. The account's own
		// name above is saved either way.
		$claimed = $this->is_claimed( $user );
		if ( $claimed ) {
			$customer = $this->read_customer( $user );
			$this->customers->update(
				$customer['id'],
				array(
					'first_name' => $first,
					'last_name'  => $last,
					'email'      => $email,
				)
			);
			if ( isset( $input['marketing_opt_in'] ) ) {
				$this->customers->set_marketing( $email, (bool) $input['marketing_opt_in'], 'account' );
			}
		}
		if ( '' !== $new ) {
			// Changing the password signs out every other session; keep this one.
			wp_set_auth_cookie( $user->ID, true, is_ssl() );
		}
		return array(
			'email'            => $email,
			'email_pending'    => $pending,
			'notice'           => null === $pending ? null : sprintf(
				/* translators: %s: the new email address. */
				__( 'Saved. We sent a link to %s: your email changes when you open it.', 'zestcart' ),
				$pending
			),
			'first_name'       => $first,
			'last_name'        => $last,
			'password_changed' => '' !== $new,
			'marketing_opt_in' => $claimed ? $this->customers->marketing( $email ) : false,
		);
	}

	/**
	 * Why a password is too weak, or null.
	 *
	 * @param string $password Password.
	 */
	public static function password_problem( string $password ): ?string {
		if ( mb_strlen( $password ) < self::MIN_PASSWORD ) {
			/* translators: %d: minimum length. */
			return sprintf( __( 'Use at least %d characters.', 'zestcart' ), self::MIN_PASSWORD );
		}
		return null;
	}

	/**
	 * A unique username made from the email's name part.
	 *
	 * @param string $email Email.
	 */
	private static function username_for( string $email ): string {
		$base = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base = '' !== $base ? mb_substr( $base, 0, 50 ) : 'customer';
		$name = $base;
		$n    = 1;
		while ( username_exists( $name ) ) {
			$name = $base . '-' . ( ++$n );
		}
		return $name;
	}

	/**
	 * Whether a guest customer record (no account) already holds this email.
	 *
	 * @param string $email Email.
	 */
	private function email_taken_by_guest( string $email ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zestcart_customers WHERE email = %s", $email ) );
	}

	/**
	 * 422 with field errors.
	 *
	 * @param array<string, string> $fields Errors.
	 */
	private static function invalid( array $fields ): WP_Error {
		return new WP_Error(
			'zestcart_invalid_account',
			__( 'Please check the highlighted fields.', 'zestcart' ),
			array(
				'status' => 422,
				'fields' => $fields,
			)
		);
	}
}
