import './public-path';
import './rtl-chunks';
import { createRoot } from '@wordpress/element';
import { registerCommand } from '../ui';
import * as commands from '../ui/commands';
import App from './App';
import { applyTheme } from './theme';
import { SETTINGS_INDEX, settingsUrl } from './settingsIndex';
import { publicApi, screenUrl } from './extend';
import './admin.css';
import { __, sprintf } from '@wordpress/i18n';

const config = window.zestcart || {};

// Public API for add-ons: see extend.js and docs/extensions.md.
window.zestcart = { ...config, ...publicApi( commands ) };

// Cmd+K entries for add-on screens.
( config.extScreens || [] ).forEach( ( s ) =>
	registerCommand( {
		id: `ext-${ s.key }`,
		label: sprintf( /* translators: %s: s.title */ __( 'Go to %s', 'zestcart' ), s.title ),
		group: __( 'Navigate', 'zestcart' ),
		icon: s.icon || 'box',
		keywords: [ s.section, 'add-on', 'extension' ],
		run: () => {
			window.location.href = screenUrl( s );
		},
	} )
);

applyTheme();

const nav = [
	[ 'dashboard', __( 'Dashboard', 'zestcart' ), 'dashboard', [ 'home', 'overview' ] ],
	[ 'orders', __( 'Orders', 'zestcart' ), 'orders', [ 'sales', 'fulfil' ] ],
	[ 'products', __( 'Products', 'zestcart' ), 'products', [ 'catalog', 'inventory', 'stock' ] ],
	[ 'customers', __( 'Customers', 'zestcart' ), 'customers', [ 'people', 'buyers' ] ],
	[ 'settings', __( 'Settings', 'zestcart' ), 'settings', [ 'store', 'currency', 'tax', 'preferences' ] ],
	[ 'plugins', __( 'Plugins', 'zestcart' ), 'market', [ 'add-ons', 'addons', 'extensions', 'install', 'csv import', 'licence', 'license' ] ],
	[ 'themes', __( 'Themes', 'zestcart' ), 'appearance', [ 'design', 'look', 'template', 'store theme' ] ],
	[ 'ui-kit', 'UI kit', 'appearance', [ 'design', 'components', 'icons' ] ],
];

nav.forEach( ( [ key, label, icon, keywords ] ) => {
	registerCommand( {
		id: `go-${ key }`,
		label: sprintf( /* translators: %s: label */ __( 'Go to %s', 'zestcart' ), label ),
		group: __( 'Navigate', 'zestcart' ),
		icon,
		keywords,
		hint: key === config.screen ? __( 'Current', 'zestcart' ) : undefined,
		run: () => {
			window.location.href = config.urls[ key ];
		},
	} );
} );

registerCommand( {
	id: 'go-coupons',
	label: __( 'Go to Coupons', 'zestcart' ),
	group: __( 'Navigate', 'zestcart' ),
	icon: 'coupon',
	keywords: [ 'discount', 'promo', 'code', 'voucher' ],
	run: () => {
		window.location.href = `${ config.urls.orders }&section=coupons`;
	},
} );

registerCommand( {
	id: 'setup',
	label: __( 'Set up your store (guided)', 'zestcart' ),
	group: __( 'Navigate', 'zestcart' ),
	icon: 'sparkles',
	keywords: [ 'wizard', 'onboarding', 'start', 'checklist', 'welcome' ],
	run: () => {
		window.location.href = config.urls.dashboard.replace( 'page=zestcart', 'page=zestcart-setup' ) + '&step=type';
	},
} );

registerCommand( {
	id: 'subscriptions',
	label: __( 'Go to Subscriptions', 'zestcart' ),
	group: __( 'Navigate', 'zestcart' ),
	icon: 'orders',
	keywords: [ 'subscriptions', 'recurring', 'renewals', 'members', 'subscribers' ],
	run: () => {
		window.location.href = `${ config.urls.orders }&section=subscriptions`;
	},
} );

registerCommand( {
	id: 'abandoned-carts',
	label: __( 'Go to Abandoned carts', 'zestcart' ),
	group: __( 'Navigate', 'zestcart' ),
	icon: 'orders',
	keywords: [ 'abandoned', 'recovery', 'reminders', 'left cart' ],
	run: () => {
		window.location.href = `${ config.urls.orders }&section=abandoned`;
	},
} );

[
	[ 'sales', __( 'Sales report', 'zestcart' ), [ 'reports', 'revenue', 'net sales', 'analytics', 'stats' ] ],
	[ 'products', __( 'Best-selling products', 'zestcart' ), [ 'reports', 'top products', 'units sold' ] ],
	[ 'customers', __( 'Customers report', 'zestcart' ), [ 'reports', 'top customers', 'new customers', 'returning' ] ],
	[ 'tax', __( 'Tax report', 'zestcart' ), [ 'reports', 'gst', 'vat', 'tax collected', 'filing' ] ],
].forEach( ( [ report, label, keywords ] ) =>
	registerCommand( {
		id: `report-${ report }`,
		label: sprintf( /* translators: %s: label */ __( 'Go to %s', 'zestcart' ), label ),
		group: __( 'Navigate', 'zestcart' ),
		icon: 'sales',
		keywords,
		run: () => {
			window.location.href = `${ config.urls.dashboard }&section=reports&report=${ report }`;
		},
	} )
);

registerCommand( {
	id: 'new-order',
	label: __( 'Create order', 'zestcart' ),
	group: __( 'Create', 'zestcart' ),
	icon: 'orders',
	keywords: [ 'manual', 'phone', 'invoice', 'quote' ],
	run: () => {
		window.location.href = `${ config.urls.orders }&view=new`;
	},
} );

registerCommand( {
	id: 'new-coupon',
	label: __( 'Create coupon', 'zestcart' ),
	group: __( 'Create', 'zestcart' ),
	icon: 'plus',
	keywords: [ 'discount', 'promo', 'code' ],
	run: () => {
		window.location.href = `${ config.urls.orders }&section=coupons&view=new`;
	},
} );

// Every setting is one Cmd+K away.
SETTINGS_INDEX.forEach( ( e ) =>
	registerCommand( {
		id: e.id,
		label: sprintf( /* translators: %s: e.label */ __( 'Settings: %s', 'zestcart' ), e.label ),
		group: __( 'Settings', 'zestcart' ),
		icon: 'settings',
		keywords: e.keywords,
		run: () => {
			window.location.href = settingsUrl( e );
		},
	} )
);

registerCommand( {
	id: 'toggle-theme',
	label: __( 'Toggle dark mode', 'zestcart' ),
	group: __( 'Preferences', 'zestcart' ),
	icon: 'moon',
	keywords: [ 'theme', 'light', 'appearance' ],
	run: () => applyTheme( document.body.dataset.zcTheme === 'dark' ? 'light' : 'dark' ),
} );

// Draw once the page has loaded, so add-on scripts (loaded after this one) have registered.
const start = () => {
	const mount = document.getElementById( 'zestcart-root' );
	if ( mount ) {
		createRoot( mount ).render( <App screen={ config.screen } /> );
	}
};
if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
