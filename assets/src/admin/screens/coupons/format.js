import { formatMoney, formatDateTime } from '../../api';
import { currencyCode } from '../products/format';
import { __, sprintf } from '@wordpress/i18n';

export const TYPE_LABELS = {
	percent: __( 'Percentage off', 'zestcart' ),
	fixed_cart: __( 'Fixed amount off the order', 'zestcart' ),
	fixed_product: __( 'Fixed amount off each item', 'zestcart' ),
};

export const STATE_LABELS = { active: __( 'Active', 'zestcart' ), scheduled: __( 'Scheduled', 'zestcart' ), expired: __( 'Expired', 'zestcart' ), used_up: __( 'Used up', 'zestcart' ), disabled: __( 'Disabled', 'zestcart' ) };
export const STATE_TONES = { active: 'success', scheduled: 'info', expired: 'neutral', used_up: 'warning', disabled: 'neutral' };

/**
 * "10% off", "₹100 off the order", plus "+ free delivery".
 *
 * @param {Object} c Coupon from the API.
 */
export function discountLabel( c ) {
	const code = currencyCode();
	if ( c.free_shipping && ! Number( c.amount ) ) {
		return __( 'Free delivery', 'zestcart' );
	}
	let text;
	if ( c.type === 'percent' ) {
		text = `${ Number( c.amount ) }% off`;
	} else if ( c.type === 'fixed_product' ) {
		text = sprintf( /* translators: %s: formatMoney( c.amount, code ) */ __( '%s off each item', 'zestcart' ), formatMoney( c.amount, code ) );
	} else {
		text = `${ formatMoney( c.amount, code ) } off`;
	}
	/* translators: %s: discount, e.g. 10% off. */
	return c.free_shipping ? sprintf( __( '%s + free delivery', 'zestcart' ), text ) : text;
}

export function usesLabel( c ) {
	return c.usage_limit === null ? `${ c.usage_count }` : `${ c.usage_count } / ${ c.usage_limit }`;
}

export function expiryLabel( c ) {
	return c.expires_at ? formatDateTime( c.expires_at ) : __( 'Never', 'zestcart' );
}

/** ISO (UTC) → value for <input type="datetime-local"> in the browser's time zone. */
export function toLocalInput( iso ) {
	if ( ! iso ) {
		return '';
	}
	const d = new Date( iso );
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `${ d.getFullYear() }-${ pad( d.getMonth() + 1 ) }-${ pad( d.getDate() ) }T${ pad( d.getHours() ) }:${ pad( d.getMinutes() ) }`;
}

/** <input type="datetime-local"> value → ISO (UTC), or null. */
export function fromLocalInput( value ) {
	return value ? new Date( value ).toISOString() : null;
}

/** Readable random code, no look-alike characters. */
export function generateCode() {
	const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const bytes = new Uint32Array( 8 );
	window.crypto.getRandomValues( bytes );
	return Array.from( bytes, ( b ) => chars[ b % chars.length ] ).join( '' );
}
