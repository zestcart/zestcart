/**
 * Everything findable in Settings: used by the search box on the Settings screen
 * and by the Cmd+K palette. Each entry opens its tab and scrolls to its section
 * (anchor = the `zc-set-{anchor}` id on a SettingsSection, Card or row).
 */
import { filterCommands } from '../ui/commands';
import { __ } from '@wordpress/i18n';

const E = ( label, tab, anchor, keywords, hint ) => ( { id: `set-${ tab }-${ anchor || 'top' }-${ label }`, label, tab, anchor, keywords, hint } );

export const SETTINGS_INDEX = [
	// General
	E( __( 'Store name', 'zestcart' ), 'general', 'store', [ 'name', 'brand', 'title', 'shop name' ] ),
	E( __( 'Store email', 'zestcart' ), 'general', 'store', [ 'email', 'notifications', 'contact' ] ),
	E( __( 'What you sell', 'zestcart' ), 'general', 'store', [ 'store type', 'physical', 'digital', 'services' ] ),
	E( __( 'Business address', 'zestcart' ), 'general', 'address', [ 'address', 'location', 'city', 'state', 'country', 'pin', 'postcode', 'zip' ] ),
	E( __( 'Currency', 'zestcart' ), 'general', 'currency', [ 'money', 'rupee', 'inr', 'usd', 'dollar', 'euro', 'pound' ] ),
	E( __( 'Weight and dimension units', 'zestcart' ), 'general', 'currency', [ 'kg', 'grams', 'pounds', 'cm', 'inches', 'units' ] ),
	E( __( 'Webhooks', 'zestcart' ), 'webhooks', 'webhooks', [ 'webhook', 'api', 'integration', 'zapier', 'make', 'n8n', 'notify', 'callback', 'developer' ] ),
	E( __( 'Extensions', 'zestcart' ), 'extensions', null, [ 'add-ons', 'addons', 'plugins', 'integrations', 'apps', 'market' ] ),
	E( __( 'Other currencies (multi-currency)', 'zestcart' ), 'general', 'currencies', [ 'multi currency', 'exchange rate', 'switcher', 'convert', 'foreign', 'usd', 'euro', 'international' ] ),
	E( __( 'Exchange rates', 'zestcart' ), 'general', 'currencies', [ 'rate', 'conversion', 'markup', 'automatic rates' ] ),
	E( __( 'Hold stock for unpaid orders', 'zestcart' ), 'general', 'hold', [ 'reserve', 'unpaid', 'timeout', 'cancel', 'minutes' ] ),
	E( __( 'Order limits', 'zestcart' ), 'general', 'order-limits', [ 'minimum order', 'maximum order', __( 'min order amount', 'zestcart' ), 'max order', 'minimum items', 'min/max quantities' ] ),
	E( __( 'Customer accounts and sign-up', 'zestcart' ), 'general', 'accounts', [ 'register', 'registration', 'login', 'my account', 'signup' ] ),
	E( __( 'Guest checkout', 'zestcart' ), 'general', 'accounts', [ 'guest', 'account required', 'login required' ] ),
	E( __( 'Privacy requests (GDPR)', 'zestcart' ), 'general', 'privacy', [ 'gdpr', 'privacy', 'personal data', 'erase', 'export' ] ),
	E( __( 'Delete store data when ZestCart is deleted', 'zestcart' ), 'general', 'uninstall', [ 'uninstall', 'remove', 'delete data', 'clean up' ] ),
	E( __( 'Marketing emails', 'zestcart' ), 'general', 'marketing', [ 'newsletter', 'mailchimp', 'fluentcrm', 'opt in', 'consent', 'subscribe', 'email list', 'gdpr' ] ),
	E( __( 'Product reviews', 'zestcart' ), 'general', 'reviews', [ 'reviews', 'ratings', 'stars', 'moderation', 'approve', 'verified buyer' ] ),
	E( __( 'Product page: tabs, related products and sharing', 'zestcart' ), 'general', 'product-page', [ 'tabs', 'custom tab', 'returns', 'related products', 'also like', 'recommended', 'share', 'social', 'facebook', 'whatsapp', 'pinterest' ] ),
	E( __( 'Prices include tax', 'zestcart' ), 'general', 'prices-tax', [ 'inclusive', 'exclusive', 'gst included', 'vat included' ] ),
	// Payments
	E( __( 'Payment methods', 'zestcart' ), 'payments', null, [ 'gateways', 'pay', 'checkout payment' ] ),
	E( __( 'Cash on delivery', 'zestcart' ), 'payments', 'gateway-cod', [ 'cod', 'cash' ] ),
	E( __( 'Bank transfer', 'zestcart' ), 'payments', 'gateway-bank_transfer', [ 'neft', 'imps', 'wire', 'bacs', 'account number', 'ifsc' ] ),
	E( __( 'Stripe (cards)', 'zestcart' ), 'payments', 'gateway-stripe', [ 'card', 'credit card', 'apple pay', 'google pay', 'keys' ] ),
	E( __( 'PayPal', 'zestcart' ), 'payments', 'gateway-paypal', [ 'paypal', 'client id', 'secret' ] ),
	E( __( 'Razorpay (UPI, cards)', 'zestcart' ), 'payments', 'gateway-razorpay', [ 'upi', 'netbanking', 'wallet', 'india', 'key id' ] ),
	E( __( 'Webhook URLs', 'zestcart' ), 'payments', null, [ 'webhook', 'callback', __( 'notifications from provider', 'zestcart' ) ] ),
	// Shipping
	E( __( 'Delivery zones', 'zestcart' ), 'shipping', null, [ 'shipping', 'zones', 'regions', __( 'where you deliver', 'zestcart' ) ] ),
	E( __( 'Flat rate delivery', 'zestcart' ), 'shipping', null, [ 'shipping cost', 'delivery charge', 'per item' ] ),
	E( __( 'Free delivery', 'zestcart' ), 'shipping', null, [ 'free shipping', 'minimum order', 'threshold' ] ),
	E( __( 'Local pickup', 'zestcart' ), 'shipping', null, [ 'collect', 'pick up', __( 'click and collect', 'zestcart' ) ] ),
	E( __( 'Delivery outside your zones', 'zestcart' ), 'shipping', 'shipping-other', [ 'everywhere else', 'international', __( 'rest of world', 'zestcart' ) ] ),
	// Tax
	E( __( 'Tax rates', 'zestcart' ), 'tax', 'tax-rates', [ 'tax', 'vat', 'sales tax', 'rates' ] ),
	E( __( 'India GST (CGST, SGST, IGST)', 'zestcart' ), 'tax', 'tax-rates', [ 'gst', 'cgst', 'sgst', 'igst', 'india' ] ),
	E( __( 'Reduced and zero tax classes', 'zestcart' ), 'tax', 'tax-rates', [ 'class', '5%', '12%', 'exempt' ] ),
	// Checkout
	E( __( 'Slide-out cart', 'zestcart' ), 'checkout', 'cart-drawer', [ 'drawer', 'side cart', 'mini cart', 'fly-out', 'popup cart' ] ),
	E( __( 'Free-delivery bar', 'zestcart' ), 'checkout', 'cart-drawer', [ __( 'free shipping bar', 'zestcart' ), 'progress', 'add more' ] ),
	E( __( 'Suggested product (order bump)', 'zestcart' ), 'checkout', 'cart-drawer', [ 'upsell', 'cross-sell', 'order bump', 'recommend' ] ),
	E( __( 'Checkout fields', 'zestcart' ), 'checkout', 'checkout-core', [ 'phone', 'company', 'apartment', 'state', 'required', 'hidden', 'order note' ] ),
	E( __( 'Custom checkout fields', 'zestcart' ), 'checkout', 'checkout-custom', [ 'gst number', 'gstin', 'vat number', 'gift message', 'terms', 'agree', 'delivery time', 'extra field' ] ),
	// Emails
	E( __( 'Email sender and colour', 'zestcart' ), 'emails', 'email-sender', [ 'from name', 'from address', 'brand colour', 'footer', 'logo' ] ),
	E( __( 'Order confirmation email', 'zestcart' ), 'emails', 'email-order_confirmation', [ 'receipt', __( 'thank you email', 'zestcart' ) ] ),
	E( __( 'Payment received email', 'zestcart' ), 'emails', 'email-payment_received', [ __( 'bank transfer received', 'zestcart' ) ] ),
	E( __( 'Order complete email', 'zestcart' ), 'emails', 'email-order_completed', [ 'shipped', 'dispatched', 'delivered' ] ),
	E( __( 'Refund email', 'zestcart' ), 'emails', 'email-order_refunded', [ 'refund' ] ),
	E( __( 'Payment request email', 'zestcart' ), 'emails', 'email-payment_request', [ 'invoice', 'pay link', 'payment link' ] ),
	E( __( 'Note to customer email', 'zestcart' ), 'emails', 'email-customer_note', [ 'tracking', 'message customer' ] ),
	E( __( 'New order email (to you)', 'zestcart' ), 'emails', 'email-new_order', [ 'admin email', 'notification', 'alert' ] ),
	E( __( 'Low and out of stock emails', 'zestcart' ), 'emails', 'email-low_stock', [ 'inventory', 'stock alert', 'sold out' ] ),
	E( __( 'Cart reminder emails', 'zestcart' ), 'emails', 'email-cart_reminder_1', [ 'abandoned cart', 'recovery email', 'reminder' ] ),
	// Invoices
	E( __( 'Invoices', 'zestcart' ), 'invoices', 'invoices', [ 'pdf', 'invoice number', 'bill', 'receipt pdf', 'prefix' ] ),
	E( __( 'Your GSTIN / VAT number on invoices', 'zestcart' ), 'invoices', 'invoice-tax', [ 'gstin', 'vat number', 'tax id', 'abn', 'tax invoice' ] ),
	E( __( 'Attach invoices to emails', 'zestcart' ), 'invoices', 'invoice-delivery', [ 'attachment', 'pdf email', 'paper size', 'a4', 'letter' ] ),
];

/**
 * URL of an entry.
 *
 * @param {Object} e Entry.
 */
export function settingsUrl( e ) {
	const base = window.zestcart.urls.settings;
	return `${ base }${ e.tab === 'general' ? '' : `&tab=${ e.tab }` }${ e.anchor ? `#zc-set-${ e.anchor }` : '' }`;
}

/**
 * Best matches for a query (same ranking as the command palette).
 *
 * @param {string} query
 * @param {number} limit
 */
export function searchSettings( query, limit = 8 ) {
	return filterCommands( SETTINGS_INDEX, query ).slice( 0, limit );
}

/**
 * Scrolls to the section in the URL hash and flashes it, once the tab has rendered.
 * Retries briefly because tabs load their data first.
 */
export function revealHash() {
	const id = window.location.hash.slice( 1 );
	if ( ! id.startsWith( 'zc-set-' ) ) {
		return;
	}
	let tries = 0;
	const attempt = () => {
		const el = document.getElementById( id );
		if ( ! el ) {
			if ( ++tries < 30 ) {
				setTimeout( attempt, 100 );
			}
			return;
		}
		el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		el.classList.remove( 'zc-flash' );
		// Restart the animation even when the same section is found twice.
		void el.offsetWidth; // eslint-disable-line no-void
		el.classList.add( 'zc-flash' );
		el.querySelector( 'input, select, textarea, button' )?.focus( { preventScroll: true } );
	};
	attempt();
}
