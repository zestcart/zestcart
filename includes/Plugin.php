<?php
/**
 * Plugin bootstrap.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart;

defined( 'ABSPATH' ) || exit;

use ZestCart\Admin\Admin;
use ZestCart\Database\Migrator;
use ZestCart\Cart\CartService;
use ZestCart\Coupons\CouponRepository;
use ZestCart\Emails\Mailer;
use ZestCart\Customers\Accounts;
use ZestCart\Catalog\Downloads;
use ZestCart\Documents\Invoices;
use ZestCart\Cart\AbandonedCarts;
use ZestCart\Rest\AbandonedCartsController;
use ZestCart\Catalog\CategoryRepository;
use ZestCart\Catalog\ProductRepository;
use ZestCart\Catalog\ReviewRepository;
use ZestCart\Catalog\Purchasable;
use ZestCart\Customers\CustomerRepository;
use ZestCart\Orders\CheckoutService;
use ZestCart\Orders\OrderRepository;
use ZestCart\Orders\UnpaidOrders;
use ZestCart\Frontend\Blocks;
use ZestCart\Frontend\Shortcodes;
use ZestCart\Frontend\PaymentReturn;
use ZestCart\Frontend\Storefront;
use ZestCart\Payments\Gateways;
use ZestCart\Shipping\MethodTypes;
use ZestCart\Shipping\ShippingService;
use ZestCart\Tax\TaxService;
use ZestCart\Rest\GatewaysController;
use ZestCart\Rest\CouponsController;
use ZestCart\Rest\EmailsController;
use ZestCart\Rest\AccountController;
use ZestCart\Rest\ManualOrdersController;
use ZestCart\Rest\OnboardingController;
use ZestCart\Admin\Onboarding;
use ZestCart\Orders\ManualOrders;
use ZestCart\Rest\ShippingTaxController;
use ZestCart\Rest\OrdersController;
use ZestCart\Rest\StoreController;
use ZestCart\Rest\OverviewController;
use ZestCart\Rest\ReportsController;
use ZestCart\Rest\ProductsController;
use ZestCart\Rest\SettingsController;

/**
 * Wires every subsystem together. One instance per request.
 */
final class Plugin {

	/**
	 * Capability that grants access to the ZestCart admin.
	 */
	public const CAPABILITY = 'manage_zestcart';

	/**
	 * Handle orders only: view them, change status, add notes and tracking, print documents.
	 * Store managers have it too. The Shop staff role has only this.
	 */
	public const ORDERS_CAPABILITY = 'zestcart_manage_orders';

	/**
	 * Whether the current user can work on orders (staff or manager).
	 */
	public static function can_handle_orders(): bool {
		return current_user_can( self::ORDERS_CAPABILITY ) || current_user_can( self::CAPABILITY );
	}

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings store.
	 *
	 * @var Settings
	 */
	public Settings $settings;

	/**
	 * Product storage.
	 *
	 * @var ProductRepository
	 */
	public ProductRepository $products;

	/**
	 * Product categories.
	 *
	 * @var CategoryRepository
	 */
	public CategoryRepository $categories;

	/**
	 * Product tags.
	 *
	 * @var \ZestCart\Catalog\TagRepository
	 */
	public \ZestCart\Catalog\TagRepository $tags;

	/**
	 * Product brands.
	 *
	 * @var \ZestCart\Catalog\BrandRepository
	 */
	public \ZestCart\Catalog\BrandRepository $brands;

	/**
	 * Shipment tracking.
	 *
	 * @var \ZestCart\Orders\Shipments
	 */
	public \ZestCart\Orders\Shipments $shipments;

	/**
	 * Shipping labels from courier add-ons.
	 *
	 * @var \ZestCart\Orders\ShippingLabels
	 */
	public \ZestCart\Orders\ShippingLabels $shipping_labels;

	/**
	 * Product reviews.
	 *
	 * @var ReviewRepository
	 */
	public ReviewRepository $reviews;

	/**
	 * Customer storage.
	 *
	 * @var CustomerRepository
	 */
	public CustomerRepository $customers;

	/**
	 * Order storage.
	 *
	 * @var OrderRepository
	 */
	public OrderRepository $orders;

	/**
	 * Payment gateways.
	 *
	 * @var Gateways
	 */
	public Gateways $gateways;

	/**
	 * Shipping zones and rates.
	 *
	 * @var ShippingService
	 */
	public ShippingService $shipping;

	/**
	 * Tax rates and calculation.
	 *
	 * @var TaxService
	 */
	public TaxService $tax;

	/**
	 * Coupons.
	 *
	 * @var CouponRepository
	 */
	public CouponRepository $coupons;

	/**
	 * Transactional emails.
	 *
	 * @var Mailer
	 */
	public Mailer $emails;

	/**
	 * Customer accounts.
	 *
	 * @var Accounts
	 */
	public Accounts $accounts;

	/**
	 * Digital downloads.
	 *
	 * @var Downloads
	 */
	public Downloads $downloads;

	/**
	 * PDF invoices and packing slips.
	 *
	 * @var Invoices
	 */
	public Invoices $invoices;

	/**
	 * Abandoned-cart reminders.
	 *
	 * @var AbandonedCarts
	 */
	public AbandonedCarts $abandoned;

	/**
	 * Subscriptions.
	 *
	 * @var \ZestCart\Subscriptions\Subscriptions
	 */
	public \ZestCart\Subscriptions\Subscriptions $subscriptions;

	/**
	 * Extensions (plugins with a zestcart.json).
	 *
	 * @var \ZestCart\Extensions\Extensions
	 */
	public \ZestCart\Extensions\Extensions $extensions;

	/**
	 * Admin slots that add-ons fill with panels.
	 *
	 * @var \ZestCart\Extensions\Panels
	 */
	public \ZestCart\Extensions\Panels $panels;

	/**
	 * Shopping cart (created on first use; most requests never touch it).
	 *
	 * @var CartService|null
	 */
	private ?CartService $cart = null;

	/**
	 * Returns the shared instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Entry point, hooked to `plugins_loaded`.
	 */
	public static function boot(): void {
		$plugin = self::instance();
		$plugin->init();
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->settings        = new Settings();
		$this->products        = new ProductRepository();
		$this->categories      = new CategoryRepository();
		$this->tags            = new \ZestCart\Catalog\TagRepository();
		$this->brands          = new \ZestCart\Catalog\BrandRepository();
		$this->shipments       = new \ZestCart\Orders\Shipments();
		$this->shipping_labels = new \ZestCart\Orders\ShippingLabels();
		$this->reviews         = new ReviewRepository();
		$this->customers       = new CustomerRepository();
		$this->coupons         = new CouponRepository();
		$this->orders          = new OrderRepository( $this->customers, $this->coupons );
		$this->emails          = new Mailer( $this->orders );
		$this->accounts        = new Accounts( $this->customers, $this->orders );
		$this->downloads       = new Downloads( $this->orders, $this->products );
		$this->invoices        = new Invoices( $this->orders );
		$this->abandoned       = new AbandonedCarts( new Purchasable( $this->products ) );
		$this->subscriptions   = new \ZestCart\Subscriptions\Subscriptions( $this->orders );
		$this->extensions      = new \ZestCart\Extensions\Extensions();
		$this->panels          = new \ZestCart\Extensions\Panels();
		$this->gateways        = new Gateways();
		$this->shipping        = new ShippingService( new MethodTypes() );
		$this->tax             = new TaxService();
	}

	/**
	 * The shopper's cart.
	 */
	public function cart(): CartService {
		if ( null === $this->cart ) {
			$this->cart = new CartService( new Purchasable( $this->products ), $this->shipping, $this->tax, $this->coupons );
		}
		return $this->cart;
	}

	/**
	 * Registers hooks.
	 */
	private function init(): void {
		// zestcart.io's build: add-ons not yet updated may still name the tables of before 0.1.16.
		if ( class_exists( \ZestCart\Database\LegacyTables::class ) ) {
			\ZestCart\Database\LegacyTables::init();
		}
		// Keep the schema current after a plugin update (activation hook does not run on updates).
		// Runs on `init` (first), not now: migrations may create pages or flush rewrites, which need
		// WordPress fully loaded. Nothing reads ZestCart tables before `init`.
		add_action(
			'init',
			static function (): void {
				if ( Migrator::should_run() ) {
					Migrator::migrate();
				}
			},
			0
		);
		// If the tables couldn't be created: a notice for administrators, with Try again.
		add_action( 'admin_notices', array( Migrator::class, 'notice' ) );
		add_filter( 'gettext_with_context_default', array( Installer::class, 'translate_role' ), 10, 3 );
		add_action( 'admin_post_zestcart_db_retry', array( Migrator::class, 'retry' ) );

		// A cancelled Stripe order's Checkout page is closed, so it can't be paid later.
		add_action( 'zestcart_order_status_changed', array( \ZestCart\Payments\StripeCheckout::class, 'on_order_status' ), 10, 3 );

		// WordPress 6.7+ expects translations to load on `init`, not earlier.
		add_action(
			'init',
			static function (): void {
				load_plugin_textdomain( 'zestcart', false, dirname( plugin_basename( ZESTCART_FILE ) ) . '/languages' );
			}
		);

		add_action( 'rest_api_init', array( new SettingsController( $this->settings ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new OverviewController(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new ReportsController(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\SubscriptionsController( $this->subscriptions ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\ExtensionsController( $this->extensions ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new ProductsController( $this->products ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\CategoriesController( $this->categories ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\TagsController( $this->tags ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\BrandsController( $this->brands ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\ExportController(), 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Shipping\ShippingClasses::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Extensions\Showcase::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Orders\OrderLabels::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Orders\ShippingLabels::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Cart\CheckoutOffers::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( \ZestCart\Catalog\StockLog::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\SavedOptionsController( new \ZestCart\Catalog\SavedOptions() ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new \ZestCart\Rest\ReviewsController( $this->reviews ), 'register_routes' ) );
		( new \ZestCart\Catalog\ReviewHooks( $this->reviews ) )->init();
		( new \ZestCart\Customers\Privacy() )->init();
		add_action( 'rest_api_init', array( new OrdersController( $this->orders, $this->customers, $this->gateways ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new GatewaysController( $this->gateways ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new ShippingTaxController( $this->shipping, $this->tax ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new CouponsController( $this->coupons, $this->products ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new EmailsController( $this->emails, $this->orders ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new AccountController( $this->accounts ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new OnboardingController( new Onboarding() ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new AbandonedCartsController( $this->abandoned ), 'register_routes' ) );
		add_action(
			'rest_api_init',
			function (): void {
				$manual = new ManualOrders( $this->orders, $this->customers, new Purchasable( $this->products ), $this->tax );
				( new ManualOrdersController( $manual, $this->orders ) )->register_routes();
			}
		);
		add_action(
			'rest_api_init',
			function (): void {
				$checkout = new CheckoutService( $this->cart(), $this->orders, $this->customers, $this->gateways );
				( new StoreController( $this->cart(), $checkout, $this->orders, $this->gateways ) )->register_routes();
			}
		);

		$this->emails->init();
		$this->accounts->init();
		$this->downloads->init();
		$this->shipping_labels->init();
		$this->invoices->init();
		$this->abandoned->init();
		$this->subscriptions->init();
		\ZestCart\Payments\PayPalBilling::register();
		\ZestCart\Webhooks\Webhooks::init();
		\ZestCart\Support\Currencies::init();
		\ZestCart\Support\Deprecated::init();
		( new UnpaidOrders( $this->orders ) )->init();
		( new Storefront( $this->products ) )->init();
		$blocks = new Blocks( $this->products, $this->orders, $this->gateways, array( $this, 'cart' ) );
		$blocks->init();
		( new Shortcodes( $blocks, $this->products ) )->init();

		if ( is_admin() ) {
			( new Admin() )->init();
			( new Onboarding() )->init();
		} else {
			( new PaymentReturn( $this->orders, $this->gateways, array( $this, 'cart' ) ) )->init();
		}

		// Extensions load on `init` (translations are ready then), with every service in place.
		add_action( 'init', array( $this->extensions, 'load' ), 1 );

		/**
		 * Fires once ZestCart's services exist (on plugins_loaded). Extension bootstraps
		 * load later, on `init`; they use `zestcart_extensions_loaded` instead.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'zestcart_loaded', $this );
	}
}
