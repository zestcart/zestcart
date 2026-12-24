/**
 * Categories for the admin, loaded once and shared by the product list, editor and the
 * Categories screen. Call refreshCategories() after changing them.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from '../../api';

let cache = null;
let pending = null;
const listeners = new Set();

export function loadCategories( force = false ) {
	if ( cache && ! force ) {
		return Promise.resolve( cache );
	}
	if ( ! pending || force ) {
		pending = api( '/categories' ).then( ( list ) => {
			cache = list;
			pending = null;
			listeners.forEach( ( fn ) => fn( list ) );
			return list;
		} );
	}
	return pending;
}

export const refreshCategories = () => loadCategories( true );

/**
 * The category list (null while loading), kept current across screens.
 */
export function useCategories() {
	const [ list, setList ] = useState( cache );
	useEffect( () => {
		listeners.add( setList );
		loadCategories().then( setList ).catch( () => setList( [] ) );
		return () => listeners.delete( setList );
	}, [] );
	return list;
}

/**
 * Select options with the tree shown by indentation ("— Shirts").
 *
 * @param {Array}  list    Categories in tree order.
 * @param {string} first   Label of the first, empty option.
 * @param {Array}  exclude IDs to leave out.
 */
export function categoryOptions( list, first, exclude = [] ) {
	return [ { value: '', label: first } ].concat(
		( list || [] )
			.filter( ( c ) => ! exclude.includes( c.id ) )
			.map( ( c ) => ( { value: String( c.id ), label: `${ '— '.repeat( c.depth ) }${ c.name }` } ) )
	);
}

/**
 * A category's ID and every ID below it.
 *
 * @param {Array}  list Categories.
 * @param {number} id   Category ID.
 */
export function descendantIds( list, id ) {
	const ids = [ id ];
	let grew = true;
	while ( grew ) {
		grew = false;
		( list || [] ).forEach( ( c ) => {
			if ( ids.includes( c.parent_id ) && ! ids.includes( c.id ) ) {
				ids.push( c.id );
				grew = true;
			}
		} );
	}
	return ids;
}
