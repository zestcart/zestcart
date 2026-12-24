/**
 * Saved variant options (Size, Colour…), loaded once and shared by the variant editor and
 * the Options screen. saveSavedOptions() replaces the whole list.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from '../../api';

let cache = null;
let pending = null;
const listeners = new Set();

const publish = ( list ) => {
	cache = list;
	listeners.forEach( ( fn ) => fn( list ) );
	return list;
};

export function loadSavedOptions() {
	if ( cache ) {
		return Promise.resolve( cache );
	}
	if ( ! pending ) {
		pending = api( '/saved-options' ).then( ( list ) => {
			pending = null;
			return publish( list );
		} );
	}
	return pending;
}

/**
 * Replaces the saved list. Rejects with the API error (data.fields) when something is invalid.
 *
 * @param {Array} options [{ id?, name, values }]
 */
export const saveSavedOptions = ( options ) => api( '/saved-options', { method: 'PUT', data: { options } } ).then( publish );

/**
 * The saved list (null while loading), kept current across screens.
 */
export function useSavedOptions() {
	const [ list, setList ] = useState( cache );
	useEffect( () => {
		listeners.add( setList );
		loadSavedOptions().then( setList ).catch( () => setList( [] ) );
		return () => listeners.delete( setList );
	}, [] );
	return list;
}
