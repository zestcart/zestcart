import { __ } from '@wordpress/i18n';
/**
 * Command registry for the Cmd/Ctrl+K palette.
 *
 * Core registers navigation commands; extensions call
 * `window.zestcart.commands.register( { id, label, group, icon, keywords, run } )`.
 */
const commands = new Map();
const listeners = new Set();

// Cached snapshot: useSyncExternalStore needs a stable reference between changes.
let snapshot = [];

const notify = () => {
	snapshot = [ ...commands.values() ];
	listeners.forEach( ( fn ) => fn() );
};

export function registerCommand( command ) {
	if ( ! command?.id || typeof command.run !== 'function' ) {
		throw new Error( __( 'ZestCart command needs an id and a run() function.', 'zestcart' ) );
	}
	commands.set( command.id, { group: __( 'Actions', 'zestcart' ), keywords: [], ...command } );
	notify();
	return () => {
		commands.delete( command.id );
		notify();
	};
}

export function getCommands() {
	return snapshot;
}

export function subscribe( fn ) {
	listeners.add( fn );
	return () => listeners.delete( fn );
}

/**
 * Ranks commands for a query: label prefix > word prefix > substring > keyword.
 *
 * @param {Array}  list
 * @param {string} query
 */
export function filterCommands( list, query ) {
	const q = query.trim().toLowerCase();
	if ( ! q ) {
		return list;
	}
	const scored = [];
	for ( const c of list ) {
		const label = c.label.toLowerCase();
		let score = 0;
		if ( label.startsWith( q ) ) {
			score = 4;
		} else if ( label.split( /\s+/ ).some( ( w ) => w.startsWith( q ) ) ) {
			score = 3;
		} else if ( label.includes( q ) ) {
			score = 2;
		} else if ( c.keywords.some( ( k ) => k.toLowerCase().includes( q ) ) ) {
			score = 1;
		}
		if ( score ) {
			scored.push( [ score, c ] );
		}
	}
	return scored.sort( ( a, b ) => b[ 0 ] - a[ 0 ] ).map( ( [ , c ] ) => c );
}
