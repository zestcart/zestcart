/**
 * Order labels, loaded once and shared by the order list and order screen.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from '../../api';

let cache = null;
const listeners = new Set();

export const publishLabels = ( list ) => {
	cache = list;
	listeners.forEach( ( fn ) => fn( list ) );
	return list;
};

export function useOrderLabels() {
	const [ list, setList ] = useState( cache );
	useEffect( () => {
		listeners.add( setList );
		if ( ! cache ) {
			api( '/order-labels' ).then( publishLabels ).catch( () => setList( [] ) );
		}
		return () => listeners.delete( setList );
	}, [] );
	return list;
}
