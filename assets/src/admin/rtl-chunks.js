/**
 * Right-to-left languages (Arabic, Hebrew, Persian, Urdu…): screens that load later bring their
 * own stylesheet, and webpack's loader always asks for the left-to-right one. The build writes a
 * mirrored copy of each (products-rtl.css next to chunks/products.1a2b3c4d.css), so point the
 * loader at it. The LTR file's hash goes on as ?v= so updates still bust caches.
 * Imported by index.js right after the public path, before any screen loads.
 */
/* global __webpack_require__ */
if ( document.documentElement.dir === 'rtl' && typeof __webpack_require__ !== 'undefined' && __webpack_require__.miniCssF ) {
	const ltr = __webpack_require__.miniCssF;
	// eslint-disable-next-line no-undef, camelcase
	__webpack_require__.miniCssF = ( id ) => ltr( id ).replace( /^chunks\/(.+)\.([a-f0-9]{8})\.css$/, '$1-rtl.css?v=$2' );
}
