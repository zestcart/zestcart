import { lazy, Suspense, useState } from '@wordpress/element';
import { CommandPalette, Icon, Kbd, ToastProvider, modKey } from '../ui';
import { ExtensionScreen } from './Slots';
import { screensFor } from './extend';
import { __ } from '@wordpress/i18n';

// One chunk per screen: a page loads only the screen it shows.
const Dashboard = lazy( () => import( /* webpackChunkName: "dashboard" */ './screens/Dashboard' ) );
const Orders = lazy( () => import( /* webpackChunkName: "orders" */ './screens/Orders' ) );
const Products = lazy( () => import( /* webpackChunkName: "products" */ './screens/Products' ) );
const Customers = lazy( () => import( /* webpackChunkName: "customers" */ './screens/Customers' ) );
const Settings = lazy( () => import( /* webpackChunkName: "settings" */ './screens/Settings' ) );
const UiKit = lazy( () => import( /* webpackChunkName: "ui-kit" */ './screens/UiKit' ) );
const Setup = lazy( () => import( /* webpackChunkName: "setup" */ './screens/Setup' ) );
// Plugins and Themes: the ZestCart Add-on Manager's screen when it's active, else where to get add-ons.
const Addons = lazy( () => import( /* webpackChunkName: "addons" */ './screens/Addons' ) );
const AddonPlugins = () => <Addons type="plugins" />;
const AddonThemes = () => <Addons type="themes" />;

const SCREENS = {
	dashboard: [ Dashboard, __( 'Dashboard', 'zestcart' ), 'dashboard' ],
	orders: [ Orders, __( 'Orders', 'zestcart' ), 'orders' ],
	products: [ Products, __( 'Products', 'zestcart' ), 'products' ],
	customers: [ Customers, __( 'Customers', 'zestcart' ), 'customers' ],
	settings: [ Settings, __( 'Settings', 'zestcart' ), 'settings' ],
	plugins: [ AddonPlugins, __( 'Plugins', 'zestcart' ), 'market' ],
	themes: [ AddonThemes, __( 'Themes', 'zestcart' ), 'appearance' ],
	'ui-kit': [ UiKit, 'UI kit', 'appearance' ],
	setup: [ Setup, __( 'Set up your store', 'zestcart' ), 'sparkles' ],
};

export default function App( { screen } ) {
	const [ paletteOpen, setPaletteOpen ] = useState( false );
	const [ Screen, title, icon ] = SCREENS[ screen ] || SCREENS.dashboard;
	// An add-on's screen inside this section: …&ext=my-addon/import.
	const extKey = new URLSearchParams( window.location.search ).get( 'ext' );
	const extMeta = extKey ? screensFor( screen ).find( ( s ) => s.key === extKey ) : null;

	return (
		<ToastProvider>
			<div className="zc-app">
				<div className="zc-topbar">
					<div className="zc-topbar__crumbs">
						<a className="zc-topbar__brand" href={ window.zestcart.urls.dashboard }>
							<Logo />
							<span>{ __( 'ZestCart', 'zestcart' ) }</span>
						</a>
						<Icon name="chevron-right" size={ 14 } className="zc-topbar__sep" />
						<span className="zc-topbar__here">
							<Icon name={ icon } size={ 16 } />
							{ extKey ? <a href={ window.zestcart.urls[ screen ] }>{ title }</a> : title }
						</span>
						{ extKey && (
							<>
								<Icon name="chevron-right" size={ 14 } className="zc-topbar__sep" />
								<span className="zc-topbar__here">{ extMeta ? extMeta.title : __( 'Add-on', 'zestcart' ) }</span>
							</>
						) }
					</div>
					<button type="button" className="zc-topbar__search" onClick={ () => setPaletteOpen( true ) }>
						<Icon name="search" size={ 16 } />
						<span>{ __( 'Search or jump to…', 'zestcart' ) }</span>
						<span className="zc-topbar__keys">
							<Kbd>{ modKey }</Kbd>
							<Kbd>K</Kbd>
						</span>
					</button>
				</div>
				<main className="zc-main">
					<Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /><span className="zc-skeleton" /></div> }>
						{ extKey ? <ExtensionScreen extKey={ extKey } section={ screen } /> : <Screen /> }
					</Suspense>
				</main>
			</div>
			<CommandPalette open={ paletteOpen } onOpenChange={ setPaletteOpen } />
		</ToastProvider>
	);
}

/**
 * ZestCart mark: a citrus slice. Placeholder until the brand logo is designed.
 */
export function Logo( { size = 22 } ) {
	return (
		<svg width={ size } height={ size } viewBox="0 0 24 24" aria-hidden="true" className="zc-logo">
			<circle cx="12" cy="12" r="11" fill="var(--zc-brand-500)" />
			<circle cx="12" cy="12" r="8.5" fill="var(--zc-brand-100)" />
			<g stroke="var(--zc-brand-500)" strokeWidth="1.4" strokeLinecap="round">
				<line x1="12" y1="4" x2="12" y2="20" />
				<line x1="5.1" y1="8" x2="18.9" y2="16" />
				<line x1="5.1" y1="16" x2="18.9" y2="8" />
			</g>
			<circle cx="12" cy="12" r="1.6" fill="var(--zc-brand-500)" />
		</svg>
	);
}
