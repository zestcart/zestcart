/**
 * Tabs (segmented filter) and pagination.
 */
import { Children, cloneElement, isValidElement, useCallback, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import Button from './Button';
import Icon from './Icon';
import { __ } from '@wordpress/i18n';

const isActive = ( el ) => /(^|\s)is-active(\s|$)/.test( el.props.className || '' );

/**
 * A segmented tab bar that never wraps: tabs that don't fit move into a "More" menu.
 * The active tab always stays in the bar.
 *
 * @param {Object} props
 * @param {string} [props.label]     Accessible name.
 * @param {string} [props.role]      Role of the bar, e.g. "tablist" (default: a nav landmark).
 * @param {*}      props.children    The tabs: elements with the zc-tabs__tab class.
 */
export function TabBar( { label, role, children } ) {
	const items = Children.toArray( children ).filter( isValidElement );
	const active = items.findIndex( isActive );
	const wrap = useRef();
	const measure = useRef();
	const moreRef = useRef();
	const [ shown, setShown ] = useState( null ); // Indices in the bar; null = all.
	const [ open, setOpen ] = useState( false );

	const fit = useCallback( () => {
		const w = wrap.current;
		const m = measure.current;
		if ( ! w || ! m || ! w.clientWidth ) {
			return;
		}
		const style = getComputedStyle( m );
		const gap = parseFloat( style.columnGap ) || 0;
		const frame = m.offsetWidth - m.clientWidth + parseFloat( style.paddingLeft ) + parseFloat( style.paddingRight );
		const kids = [ ...m.children ];
		const more = kids.pop().getBoundingClientRect().width;
		const widths = kids.map( ( k ) => k.getBoundingClientRect().width );
		// Never narrower than the active tab plus "More", so the active tab always stays visible.
		w.style.minWidth = `${ Math.ceil( frame + more + ( active >= 0 ? gap + widths[ active ] : 0 ) ) }px`;
		const avail = w.clientWidth;
		const all = frame + widths.reduce( ( a, b ) => a + b, 0 ) + gap * Math.max( 0, widths.length - 1 );
		let next = null;
		if ( all > avail + 0.5 ) {
			// Active tab first, then the others in order, until one doesn't fit.
			const order = active >= 0 ? [ active, ...widths.keys() ].filter( ( i, n ) => n === 0 || i !== active ) : [ ...widths.keys() ];
			let used = frame + more;
			next = [];
			for ( const i of order ) {
				if ( used + gap + widths[ i ] > avail && i !== active ) {
					break;
				}
				used += gap + widths[ i ];
				next.push( i );
			}
			next.sort( ( a, b ) => a - b );
		}
		setShown( ( prev ) => ( String( prev ) === String( next ) ? prev : next ) );
	}, [ active ] );

	useLayoutEffect( () => {
		fit();
		if ( typeof ResizeObserver === 'undefined' ) {
			return;
		}
		const ro = new ResizeObserver( () => fit() );
		ro.observe( wrap.current );
		ro.observe( measure.current );
		return () => ro.disconnect();
	}, [ fit, items.length ] );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		const away = ( e ) => moreRef.current && ! moreRef.current.contains( e.target ) && setOpen( false );
		const key = ( e ) => {
			if ( 'Escape' === e.key ) {
				setOpen( false );
				moreRef.current?.querySelector( 'button' )?.focus();
			}
		};
		document.addEventListener( 'mousedown', away );
		document.addEventListener( 'keydown', key );
		return () => {
			document.removeEventListener( 'mousedown', away );
			document.removeEventListener( 'keydown', key );
		};
	}, [ open ] );

	const visible = shown ? items.filter( ( _, i ) => shown.includes( i ) ) : items;
	const hidden = shown ? items.filter( ( _, i ) => ! shown.includes( i ) ) : [];
	const moreLabel = __( 'More', 'zestcart' );
	const Tag = role ? 'div' : 'nav';

	return (
		<div className="zc-tabbar" ref={ wrap }>
			<Tag className="zc-tabs" role={ role } aria-label={ label }>
				{ visible }
				{ hidden.length > 0 && (
					<div className="zc-tabs__more" ref={ moreRef }>
						<button
							type="button"
							className={ `zc-tabs__tab ${ open ? 'is-open' : '' }` }
							aria-haspopup="menu"
							aria-expanded={ open }
							onClick={ () => setOpen( ( o ) => ! o ) }
						>
							{ moreLabel }
							<Icon name="chevron-down" size={ 14 } />
						</button>
						{ open && (
							<div className="zc-tabs__menu" role="menu">
								{ hidden.map( ( el ) =>
									cloneElement( el, {
										role: 'menuitem',
										className: ( el.props.className || '' ).replace( 'zc-tabs__tab', 'zc-tabs__menu-item' ),
										onClick: ( e ) => {
											setOpen( false );
											el.props.onClick?.( e );
										},
									} )
								) }
							</div>
						) }
					</div>
				) }
			</Tag>
			<div className="zc-tabbar__measure" aria-hidden="true">
				<div className="zc-tabs" ref={ measure }>
					{ items }
					<button type="button" className="zc-tabs__tab" tabIndex={ -1 }>
						{ moreLabel }
						<Icon name="chevron-down" size={ 14 } />
					</button>
				</div>
			</div>
		</div>
	);
}

/**
 * Filter tabs with optional counts.
 *
 * @param {Object} props
 * @param {Array<{value: string, label: string, count?: number}>} props.tabs
 * @param {string}   props.value
 * @param {Function} props.onChange
 * @param {string}   [props.label] Accessible name for the tab list.
 */
export function Tabs( { tabs, value, onChange, label = __( 'Filter', 'zestcart' ) } ) {
	return (
		<TabBar role="tablist" label={ label }>
			{ tabs.map( ( t ) => (
				<button
					key={ t.value }
					type="button"
					role="tab"
					aria-selected={ t.value === value }
					className={ `zc-tabs__tab ${ t.value === value ? 'is-active' : '' }` }
					onClick={ () => onChange( t.value ) }
				>
					{ t.label }
					{ typeof t.count === 'number' && <span className="zc-tabs__count">{ t.count }</span> }
				</button>
			) ) }
		</TabBar>
	);
}

/**
 * "1–20 of 45" with previous/next.
 */
export function Pagination( { page, perPage, total, onChange } ) {
	if ( total <= perPage ) {
		return null;
	}
	const from = ( page - 1 ) * perPage + 1;
	const to = Math.min( total, page * perPage );
	const pages = Math.ceil( total / perPage );
	return (
		<nav className="zc-pagination" aria-label={ __( 'Pagination', 'zestcart' ) }>
			<span className="zc-pagination__info">
				{ from }–{ to } of { total }
			</span>
			<div className="zc-row">
				<Button size="sm" icon="chevron-left" aria-label={ __( 'Previous page', 'zestcart' ) } disabled={ page <= 1 } onClick={ () => onChange( page - 1 ) } />
				<Button size="sm" icon="chevron-right" aria-label={ __( 'Next page', 'zestcart' ) } disabled={ page >= pages } onClick={ () => onChange( page + 1 ) } />
			</div>
		</nav>
	);
}
