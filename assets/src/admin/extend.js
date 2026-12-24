/**
 * What add-ons get on window.zestcart in the admin (documented in docs/extensions.md):
 *
 *   zestcart.ui        the UI kit: Button, Card, DataTable, TextInput, Toggle, Modal, useToast…
 *   zestcart.api       { fetch( path, options ) for ZestCart's API (/orders…), request( options ) for any
 *                      WordPress REST route (your own: { path: '/my-addon/v1/…' }), formatMoney, timeAgo }
 *   zestcart.route     { navigate, switchSection, readRoute }
 *   zestcart.screens   { register( key, Component ) }        key = "my-addon/import" (from the manifest)
 *   zestcart.slots     { register( slot, id, Component ) }   slot = order.sidebar | product.sidebar | dashboard.cards
 *   zestcart.commands  { register( command ) }                Cmd+K entries
 *   zestcart.element   wp.element (React) for add-ons that don't bundle it
 *
 * Add-on scripts load after ZestCart's and before the admin draws, so registering at
 * the top level of the script is enough.
 */
import apiFetch from '@wordpress/api-fetch';
import * as element from '@wordpress/element';
import * as ui from '../ui';
import { api, formatMoney, timeAgo } from './api';
import { navigate, readRoute, switchSection } from './route';

const screens = new Map();
const slots = new Map();
const listeners = new Set();
const changed = () => listeners.forEach( ( fn ) => fn() );

export function getScreen( key ) {
	return screens.get( key );
}

export function getSlotComponents( slot ) {
	return [ ...( slots.get( slot ) || new Map() ).entries() ];
}

/** Re-render when add-ons register late (e.g. a script loaded on demand). */
export function onRegistryChange( fn ) {
	listeners.add( fn );
	return () => listeners.delete( fn );
}

/** Screens add-ons added to a core section, from the manifest (window.zestcart.extScreens). */
export function screensFor( section ) {
	return ( window.zestcart.extScreens || [] ).filter( ( s ) => s.section === section );
}

/** Link to an add-on screen inside its section. */
export function screenUrl( screen ) {
	return `${ window.zestcart.urls[ screen.section ] }&ext=${ encodeURIComponent( screen.key ) }`;
}

export function publicApi( commands ) {
	return {
		ui,
		element,
		api: { fetch: api, request: apiFetch, formatMoney, timeAgo },
		route: { navigate, readRoute, switchSection },
		commands: { register: commands.registerCommand },
		screens: {
			register( key, Component ) {
				if ( typeof key !== 'string' || typeof Component !== 'function' ) {
					// eslint-disable-next-line no-console
					console.warn( 'zestcart.screens.register( key, Component ) needs a string key and a component.' );
					return;
				}
				screens.set( key, Component );
				changed();
			},
		},
		slots: {
			register( slot, id, Component ) {
				if ( ! [ 'order.sidebar', 'product.sidebar', 'dashboard.cards' ].includes( slot ) || typeof Component !== 'function' ) {
					// eslint-disable-next-line no-console
					console.warn( `zestcart.slots.register: unknown slot "${ slot }" or missing component.` );
					return;
				}
				if ( ! slots.has( slot ) ) {
					slots.set( slot, new Map() );
				}
				slots.get( slot ).set( id, Component );
				changed();
			},
		},
	};
}
