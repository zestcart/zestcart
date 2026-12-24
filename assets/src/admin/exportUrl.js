/**
 * Link to a CSV export on the admin REST API. Opening it downloads the file (the REST nonce
 * goes in the URL because a plain link can't send headers).
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * @param {string} path   e.g. 'orders/export'
 * @param {Object} params Query parameters; empty ones are left out.
 */
export default function exportUrl( path, params = {} ) {
	const query = new URLSearchParams();
	Object.entries( params ).forEach( ( [ k, v ] ) => v !== '' && v !== null && v !== undefined && query.set( k, v ) );
	query.set( '_wpnonce', apiFetch.nonceMiddleware?.nonce || window.wpApiSettings?.nonce || '' );
	return `${ window.zestcart.restUrl }${ path }?${ query }`;
}
