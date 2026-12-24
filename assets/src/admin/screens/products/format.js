import { createElement } from '@wordpress/element';
import { Badge } from '../../../ui';
import { formatMoney } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

export const currencyCode = () => window.zestcart.settings.currency;

export const currency = () => window.zestcart.currencies.find( ( c ) => c.code === currencyCode() );

export const TYPE_LABELS = {
	simple: __( 'Physical product', 'zestcart' ),
	variable: __( 'Product with variants', 'zestcart' ),
	digital: __( 'Digital product', 'zestcart' ),
	external: 'External / affiliate',
};

export const STATUS_TONES = { active: 'success', draft: 'neutral', archived: 'warning' };
export const STATUS_LABELS = { active: __( 'Active', 'zestcart' ), draft: __( 'Draft', 'zestcart' ), archived: __( 'Archived', 'zestcart' ) };

export function priceLabel( p ) {
	const code = currencyCode();
	if ( p.price_min === null || p.price_min === undefined ) {
		return '—';
	}
	if ( p.price_max !== null && p.price_max !== p.price_min ) {
		return `${ formatMoney( p.price_min, code ) } – ${ formatMoney( p.price_max, code ) }`;
	}
	return formatMoney( p.price_min, code );
}

/**
 * Stock badge for a list row.
 *
 * @param {Object} p List item.
 */
export function stockBadge( p ) {
	if ( p.type === 'external' ) {
		return createElement( 'span', { className: 'zc-muted' }, __( 'Sold elsewhere', 'zestcart' ) );
	}
	if ( p.stock_status === 'out_of_stock' ) {
		return createElement( Badge, { tone: 'danger' }, __( 'Out of stock', 'zestcart' ) );
	}
	if ( p.stock_status === 'backorder' ) {
		return createElement( Badge, { tone: 'warning' }, __( 'Backorder', 'zestcart' ) );
	}
	// Variable product where some variants aren't tracked: available, count unknown.
	if ( p.stock_total === null || ( p.type === 'variable' && p.stock_total === 0 ) ) {
		return createElement( Badge, { tone: 'success' }, __( 'In stock', 'zestcart' ) );
	}
	const low = p.stock_total <= ( p.low_stock_threshold ?? 5 );
	return createElement( Badge, { tone: low ? 'warning' : 'success' }, sprintf( /* translators: %s: number in stock. */ __( '%s in stock', 'zestcart' ), p.stock_total ) );
}
