/**
 * In-screen routing by query string (list ↔ detail), so the back button and
 * shared links work: …&page=zestcart-orders&id=12, …&view=new.
 */
export function readRoute() {
	const p = new URLSearchParams( window.location.search );
	const section = p.get( 'section' ) || null;
	if ( p.get( 'id' ) ) {
		return { view: 'edit', id: Number( p.get( 'id' ) ), section };
	}
	return { view: p.get( 'view' ) === 'new' ? 'new' : 'list', section };
}

/**
 * Switches to another section of the same screen (e.g. Orders → Coupons), at its list.
 *
 * @param {string|null} section Section key, or null for the screen's main section.
 */
export function switchSection( section ) {
	const url = new URL( window.location.href );
	[ 'id', 'view', 'search', 'section' ].forEach( ( k ) => url.searchParams.delete( k ) );
	if ( section ) {
		url.searchParams.set( 'section', section );
	}
	window.history.pushState( {}, '', url );
	window.dispatchEvent( new Event( 'zestcart:route' ) );
}

/**
 * Navigates within the current screen without a page load.
 *
 * @param {Object}  route   { view: 'list'|'new'|'edit', id? }
 * @param {boolean} replace Replace the history entry instead of pushing.
 */
export function navigate( route, replace = false ) {
	const url = new URL( window.location.href );
	url.searchParams.delete( 'id' );
	url.searchParams.delete( 'view' );
	if ( route.view === 'edit' ) {
		url.searchParams.set( 'id', String( route.id ) );
	} else if ( route.view === 'new' ) {
		url.searchParams.set( 'view', 'new' );
	}
	window.history[ replace ? 'replaceState' : 'pushState' ]( {}, '', url );
	window.dispatchEvent( new Event( 'zestcart:route' ) );
}

/**
 * Subscribes a component to route changes. Returns an unsubscribe function.
 *
 * @param {Function} fn Called after back/forward or navigate().
 */
export function onRouteChange( fn ) {
	const sync = () => {
		fn( readRoute() );
		window.scrollTo( 0, 0 );
	};
	window.addEventListener( 'popstate', sync );
	window.addEventListener( 'zestcart:route', sync );
	return () => {
		window.removeEventListener( 'popstate', sync );
		window.removeEventListener( 'zestcart:route', sync );
	};
}
