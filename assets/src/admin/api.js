import apiFetch from '@wordpress/api-fetch';

const base = window.zestcart?.restPath || '/zestcart/v1';

/**
 * Thin wrapper over wp.apiFetch (which already sends the REST nonce).
 *
 * @param {string} path   Route under /zestcart/v1.
 * @param {Object} [opts] apiFetch options.
 */
export function api( path, opts = {} ) {
	return apiFetch( { path: `${ base }${ path }`, ...opts } );
}

/**
 * The WordPress language as a BCP 47 tag ("ar", "fr-FR"), for Intl formatting. Falls back to
 * the page's language attribute.
 */
export function locale() {
	const tag = window.zestcart?.locale || document.documentElement.lang || undefined;
	try {
		return tag ? Intl.getCanonicalLocales( tag )[ 0 ] : undefined;
	} catch ( e ) {
		return undefined;
	}
}

/**
 * Formats minor units as money.
 *
 * @param {number} minor
 * @param {string} code
 */
export function formatMoney( minor, code ) {
	const currency = ( window.zestcart?.currencies || [] ).find( ( c ) => c.code === code );
	const decimals = currency?.decimals ?? 2;
	try {
		return new Intl.NumberFormat( locale(), { style: 'currency', currency: code } ).format( minor / 10 ** decimals );
	} catch ( e ) {
		return `${ currency?.symbol ?? '' }${ ( minor / 10 ** decimals ).toFixed( decimals ) }`;
	}
}

/**
 * Short date and time in the viewer's locale, e.g. "18 Nov 2026, 14:02".
 *
 * @param {string|null} iso
 */
export function formatDateTime( iso ) {
	if ( ! iso ) {
		return '—';
	}
	return new Intl.DateTimeFormat( locale(), { dateStyle: 'medium', timeStyle: 'short' } ).format( new Date( iso ) );
}

/**
 * Relative time for recent dates ("5 min ago"), otherwise the date.
 *
 * @param {string|null} iso
 */
export function timeAgo( iso ) {
	if ( ! iso ) {
		return '—';
	}
	const seconds = Math.round( ( Date.now() - new Date( iso ).getTime() ) / 1000 );
	const rtf = new Intl.RelativeTimeFormat( locale(), { numeric: 'auto' } );
	if ( seconds < 60 ) {
		return rtf.format( 0, 'second' );
	}
	if ( seconds < 3600 ) {
		return rtf.format( -Math.round( seconds / 60 ), 'minute' );
	}
	if ( seconds < 86400 ) {
		return rtf.format( -Math.round( seconds / 3600 ), 'hour' );
	}
	if ( seconds < 7 * 86400 ) {
		return rtf.format( -Math.round( seconds / 86400 ), 'day' );
	}
	return new Intl.DateTimeFormat( locale(), { dateStyle: 'medium' } ).format( new Date( iso ) );
}
