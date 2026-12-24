import { lazy, Suspense, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Icon, MoneyInput, PageHeader, Select, SettingsSection, Tabs, TextInput, Toggle, useToast } from '../../ui';
import TabsEditor from './products/TabsEditor';
import Currencies from './settings/Currencies';
import { currency as storeCurrency } from './products/format';
import { ExtensionLinks } from '../Slots';
import { api } from '../api';
import { revealHash, searchSettings } from '../settingsIndex';
import { __, _n, sprintf } from '@wordpress/i18n';

// Each tab except General loads when it's opened, keeping the Settings bundle small.
const Payments = lazy( () => import( /* webpackChunkName: "settings-payments" */ './settings/Payments' ) );
const Shipping = lazy( () => import( /* webpackChunkName: "settings-shipping" */ './settings/Shipping' ) );
const Tax = lazy( () => import( /* webpackChunkName: "settings-tax" */ './settings/Tax' ) );
const Emails = lazy( () => import( /* webpackChunkName: "settings-emails" */ './settings/Emails' ) );
const CheckoutFields = lazy( () => import( /* webpackChunkName: "settings-checkout-fields" */ './settings/CheckoutFields' ) );
const Invoices = lazy( () => import( /* webpackChunkName: "settings-invoices" */ './settings/Invoices' ) );
const CartDrawer = lazy( () => import( /* webpackChunkName: "settings-cart-drawer" */ './settings/CartDrawer' ) );
const CheckoutOffers = lazy( () => import( /* webpackChunkName: "settings-checkout-offers" */ './settings/CheckoutOffers' ) );
const Webhooks = lazy( () => import( /* webpackChunkName: "settings-webhooks" */ './settings/Webhooks' ) );
const Extensions = lazy( () => import( /* webpackChunkName: "settings-extensions" */ './settings/Extensions' ) );

const UNITS = {
	weight: [
		[ 'kg', __( 'Kilograms (kg)', 'zestcart' ) ],
		[ 'g', __( 'Grams (g)', 'zestcart' ) ],
		[ 'lb', __( 'Pounds (lb)', 'zestcart' ) ],
		[ 'oz', __( 'Ounces (oz)', 'zestcart' ) ],
	],
	dimension: [
		[ 'cm', __( 'Centimetres (cm)', 'zestcart' ) ],
		[ 'm', __( 'Metres (m)', 'zestcart' ) ],
		[ 'mm', __( 'Millimetres (mm)', 'zestcart' ) ],
		[ 'in', __( 'Inches (in)', 'zestcart' ) ],
		[ 'ft', __( 'Feet (ft)', 'zestcart' ) ],
	],
};

const toOptions = ( pairs ) => pairs.map( ( [ value, label ] ) => ( { value, label } ) );

// Share links on the product page, in the order they appear.
const SHARE_NETWORKS = [
	[ 'facebook', __( 'Facebook', 'zestcart' ) ],
	[ 'x', __( 'X', 'zestcart' ) ],
	[ 'pinterest', __( 'Pinterest', 'zestcart' ) ],
	[ 'whatsapp', __( 'WhatsApp', 'zestcart' ) ],
	[ 'telegram', __( 'Telegram', 'zestcart' ) ],
	[ 'linkedin', __( 'LinkedIn', 'zestcart' ) ],
	[ 'email', __( 'Email', 'zestcart' ) ],
	[ 'copy', __( 'Copy link', 'zestcart' ) ],
];

const TABS = [
	{ value: 'general', label: __( 'General', 'zestcart' ) },
	{ value: 'payments', label: __( 'Payments', 'zestcart' ) },
	{ value: 'shipping', label: __( 'Shipping', 'zestcart' ) },
	{ value: 'tax', label: __( 'Tax', 'zestcart' ) },
	{ value: 'checkout', label: __( 'Checkout', 'zestcart' ) },
	{ value: 'emails', label: __( 'Emails', 'zestcart' ) },
	{ value: 'invoices', label: __( 'Invoices', 'zestcart' ) },
	{ value: 'webhooks', label: __( 'Webhooks', 'zestcart' ) },
	{ value: 'extensions', label: __( 'Extensions', 'zestcart' ) },
];

/**
 * Settings, split into tabs. The tab lives in the URL (&tab=payments) so it can be linked to.
 */
export default function Settings() {
	const [ tab, setTab ] = useState( () => {
		const t = new URLSearchParams( window.location.search ).get( 'tab' );
		return TABS.some( ( x ) => x.value === t ) ? t : 'general';
	} );
	const choose = ( next, anchor = null ) => {
		const url = new URL( window.location.href );
		if ( next === 'general' ) {
			url.searchParams.delete( 'tab' );
		} else {
			url.searchParams.set( 'tab', next );
		}
		url.hash = anchor ? `zc-set-${ anchor }` : '';
		window.history.replaceState( {}, '', url );
		setTab( next );
		if ( anchor ) {
			revealHash();
		}
	};

	// Arriving from search, Cmd+K or a link with #zc-set-…: show that section.
	useEffect( () => {
		revealHash();
	}, [] );

	return (
		<>
			<PageHeader title={ __( 'Settings', 'zestcart' ) } description={ __( 'How your store is named, priced, measured and paid.', 'zestcart' ) } actions={ <SettingsSearch onPick={ ( e ) => choose( e.tab, e.anchor ) } /> } />
			<div className="zc-settings-tabs">
				<div className="zc-row">
					<Tabs label={ __( 'Settings sections', 'zestcart' ) } value={ tab } onChange={ choose } tabs={ TABS } />
					<ExtensionLinks section="settings" />
				</div>
			</div>
			<Suspense fallback={ <div className="zc-card"><span className="zc-skeleton" /></div> }>
			{ tab === 'payments' && <Payments /> }
			{ tab === 'shipping' && <Shipping /> }
			{ tab === 'tax' && <Tax /> }
			{ tab === 'checkout' && (
				<div className="zc-stack">
					<CartDrawer />
					<CheckoutOffers />
					<CheckoutFields />
				</div>
			) }
			{ tab === 'emails' && <Emails /> }
			{ tab === 'invoices' && <Invoices /> }
			{ tab === 'webhooks' && <Webhooks /> }
			{ tab === 'extensions' && <Extensions /> }
			</Suspense>
			{ tab === 'general' && (
				<div className="zc-stack">
					<GeneralSettings />
					<Currencies />
				</div>
			) }
		</>
	);
}

/**
 * "Find a setting" box: type a word (GST, currency, phone, refund email…) and jump to it.
 */
function SettingsSearch( { onPick } ) {
	const [ q, setQ ] = useState( '' );
	const [ active, setActive ] = useState( 0 );
	const [ open, setOpen ] = useState( false );
	const box = useRef( null );
	const results = q.trim() ? searchSettings( q ) : [];
	const pick = ( e ) => {
		onPick( e );
		setQ( '' );
		setOpen( false );
		box.current?.blur();
	};
	return (
		<div className="zc-picker zc-settings-search">
			<div className="zc-input">
				<span className="zc-input__affix"><Icon name="search" size={ 16 } /></span>
				<input
					ref={ box }
					className="zc-input__el"
					type="search"
					role="combobox"
					aria-label={ __( 'Find a setting', 'zestcart' ) }
					aria-expanded={ open && results.length > 0 }
					placeholder={ __( 'Find a setting…', 'zestcart' ) }
					value={ q }
					onChange={ ( e ) => {
						setQ( e.target.value );
						setActive( 0 );
						setOpen( true );
					} }
					onFocus={ () => setOpen( true ) }
					onBlur={ () => setTimeout( () => setOpen( false ), 150 ) }
					onKeyDown={ ( e ) => {
						if ( e.key === 'Escape' ) {
							setQ( '' );
						} else if ( results.length && ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) ) {
							e.preventDefault();
							setActive( ( a ) => ( a + ( e.key === 'ArrowDown' ? 1 : -1 ) + results.length ) % results.length );
						} else if ( results.length && e.key === 'Enter' ) {
							e.preventDefault();
							pick( results[ active ] );
						}
					} }
				/>
			</div>
			{ open && q.trim() !== '' && (
				<ul className="zc-picker__menu" role="listbox">
					{ results.length === 0 && <li className="zc-muted">{ sprintf( /* translators: %s: search text. */ __( 'No setting matches “%s”.', 'zestcart' ), q ) }</li> }
					{ results.map( ( e, i ) => (
						<li key={ e.id } role="option" aria-selected={ i === active } className={ i === active ? 'is-active' : '' } onMouseDown={ ( ev ) => { ev.preventDefault(); pick( e ); } }>
							{ e.label }
							<span className="zc-muted"> · { TABS.find( ( t ) => t.value === e.tab )?.label }</span>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}

function GeneralSettings() {
	const toast = useToast();
	const [ saved, setSaved ] = useState( window.zestcart.settings );
	const [ values, setValues ] = useState( window.zestcart.settings );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const dirty = JSON.stringify( saved ) !== JSON.stringify( values );
	const set = ( key ) => ( v ) => {
		setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
		setErrors( ( prev ) => ( { ...prev, [ key ]: undefined } ) );
	};

	const currencyOptions = window.zestcart.currencies.map( ( c ) => ( {
		value: c.code,
		label: `${ c.name } (${ c.code } ${ c.symbol })`,
	} ) );

	const save = async () => {
		setBusy( true );
		try {
			const result = await api( '/settings', { method: 'POST', data: values } );
			setSaved( result );
			setValues( result );
			window.zestcart.settings = result;
			window.zestcart.settingsSaved = true;
			toast( { title: __( 'Settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save settings', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<form
			noValidate
			style={ { paddingBottom: dirty ? 24 : 0 } }
			onSubmit={ ( e ) => {
				e.preventDefault();
				save();
			} }
		>

			<SettingsSection icon="store" id="store" title={ __( 'Store details', 'zestcart' ) } description={ __( 'Shown on invoices, emails and receipts.', 'zestcart' ) }>
				<TextInput label={ __( 'Store name', 'zestcart' ) } help={ __( 'Shown in emails, on receipts and as the sender name by default.', 'zestcart' ) } required value={ values.store_name } onChange={ set( 'store_name' ) } error={ errors.store_name } />
				<TextInput
					label={ __( 'Store email', 'zestcart' ) }
					type="email"
					value={ values.store_email }
					onChange={ set( 'store_email' ) }
					error={ errors.store_email }
					help={ __( 'Order notifications go here. Customers can reply to it.', 'zestcart' ) }
				/>
				<Select
					label={ __( 'What you sell', 'zestcart' ) }
					value={ values.store_type }
					onChange={ set( 'store_type' ) }
					options={ [
						{ value: 'physical', label: __( 'Physical products', 'zestcart' ) },
						{ value: 'digital', label: __( 'Digital products', 'zestcart' ) },
						{ value: 'services', label: __( 'Services', 'zestcart' ) },
						{ value: 'mixed', label: __( 'A mix', 'zestcart' ) },
					] }
					help={ __( 'Shapes the setup checklist. Digital products and Services also ask customers for a billing address only, in My account → Addresses. You can sell any product type either way.', 'zestcart' ) }
				/>
			</SettingsSection>

			<SettingsSection icon="globe" id="address" title={ __( 'Business address', 'zestcart' ) } description={ __( 'Where you trade from: shown on receipts, and the starting point for tax and delivery.', 'zestcart' ) }>
				<TextInput label={ __( 'Address', 'zestcart' ) } value={ values.store_address1 } onChange={ set( 'store_address1' ) } />
				<div className="zc-grid-2">
					<TextInput label={ __( 'City', 'zestcart' ) } value={ values.store_city } onChange={ set( 'store_city' ) } />
					<TextInput label={ __( 'PIN / postcode', 'zestcart' ) } value={ values.store_postcode } onChange={ set( 'store_postcode' ) } />
				</div>
				<div className="zc-grid-2">
					<Select
						label={ __( 'Country', 'zestcart' ) }
						value={ values.store_country }
						onChange={ set( 'store_country' ) }
						error={ errors.store_country }
						options={ [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...Object.entries( window.zestcart.countries || {} ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					/>
					{ window.zestcart.states?.[ values.store_country ] ? (
						<Select
							label={ __( 'State', 'zestcart' ) }
							value={ values.store_state }
							onChange={ set( 'store_state' ) }
							options={ [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...Object.entries( window.zestcart.states[ values.store_country ] ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
						/>
					) : (
						<TextInput label={ __( 'State / region', 'zestcart' ) } value={ values.store_state } onChange={ set( 'store_state' ) } />
					) }
				</div>
			</SettingsSection>

			<SettingsSection icon="globe" id="currency" title={ __( 'Currency and units', 'zestcart' ) } description={ __( 'Prices are stored exactly, in the currency’s smallest unit, so totals never drift.', 'zestcart' ) }>
				<Select label={ __( 'Currency', 'zestcart' ) } help={ __( 'Changing it later doesn’t convert prices you’ve already entered.', 'zestcart' ) } options={ currencyOptions } value={ values.currency } onChange={ set( 'currency' ) } error={ errors.currency } />
				<div className="zc-grid-2">
					<Select label={ __( 'Weight unit', 'zestcart' ) } help={ __( 'For product weights and weight-based delivery charges.', 'zestcart' ) } options={ toOptions( UNITS.weight ) } value={ values.weight_unit } onChange={ set( 'weight_unit' ) } />
					<Select label={ __( 'Dimension unit', 'zestcart' ) } help={ __( 'For product sizes (length, width, height).', 'zestcart' ) } options={ toOptions( UNITS.dimension ) } value={ values.dimension_unit } onChange={ set( 'dimension_unit' ) } />
				</div>
			</SettingsSection>

			<SettingsSection icon="orders" id="hold" title={ __( 'Checkout', 'zestcart' ) } description={ __( 'Card and wallet payments reserve stock while the customer is on the payment page.', 'zestcart' ) }>
				<TextInput
					label={ __( 'Hold stock for unpaid orders', 'zestcart' ) }
					type="number"
					min="10"
					max="1440"
					suffix="minutes"
					value={ values.hold_unpaid_minutes }
					onChange={ ( v ) => set( 'hold_unpaid_minutes' )( v === '' ? '' : Number( v ) ) }
					error={ errors.hold_unpaid_minutes }
					help={ __( 'Orders not paid by then are cancelled and their items go back on sale. 10 to 1440.', 'zestcart' ) }
				/>
				<TextInput
					label={ __( 'Cancel unpaid bank transfers after', 'zestcart' ) }
					type="number"
					min="0"
					max="60"
					suffix="days"
					value={ values.hold_bank_transfer_days }
					onChange={ ( v ) => set( 'hold_bank_transfer_days' )( v === '' ? '' : Number( v ) ) }
					error={ errors.hold_bank_transfer_days }
					help={ __( 'Bank transfer orders keep their items until you mark them paid. After this many days without payment they’re cancelled and the items go back on sale. 0 keeps them until you cancel them yourself.', 'zestcart' ) }
				/>
			</SettingsSection>

			<SettingsSection icon="box" id="order-limits" title={ __( 'Order limits', 'zestcart' ) } description={ __( 'Customers can’t check out until their order fits. Counts the items subtotal before discounts, delivery and tax. Products set to leave out of order limits don’t count. Orders you create in the dashboard aren’t limited.', 'zestcart' ) }>
				<div className="zc-grid-2">
					<MoneyInput label={ __( 'Minimum order amount', 'zestcart' ) } help={ __( 'Blank for none.', 'zestcart' ) } currency={ storeCurrency() } value={ values.order_min_amount || null } onChange={ ( v ) => set( 'order_min_amount' )( v ?? 0 ) } error={ errors.order_min_amount } />
					<MoneyInput
						label={ __( 'Maximum order amount', 'zestcart' ) }
						help={ __( 'Blank for none.', 'zestcart' ) }
						currency={ storeCurrency() }
						value={ values.order_max_amount || null }
						onChange={ ( v ) => set( 'order_max_amount' )( v ?? 0 ) }
						error={ errors.order_max_amount || ( values.order_max_amount > 0 && values.order_min_amount > values.order_max_amount ? __( 'Below the minimum, so no order could be placed.', 'zestcart' ) : undefined ) }
					/>
					<TextInput label={ __( 'Minimum items per order', 'zestcart' ) } type="number" min="0" max="9999" placeholder={ __( 'None', 'zestcart' ) } value={ values.order_min_items || '' } onChange={ ( v ) => set( 'order_min_items' )( v === '' ? 0 : Number( v ) ) } error={ errors.order_min_items } />
					<TextInput
						label={ __( 'Maximum items per order', 'zestcart' ) }
						type="number"
						min="0"
						max="9999"
						placeholder={ __( 'None', 'zestcart' ) }
						value={ values.order_max_items || '' }
						onChange={ ( v ) => set( 'order_max_items' )( v === '' ? 0 : Number( v ) ) }
						error={ errors.order_max_items || ( values.order_max_items > 0 && values.order_min_items > values.order_max_items ? __( 'Below the minimum, so no order could be placed.', 'zestcart' ) : undefined ) }
					/>
				</div>
				<p className="zc-field__help">{ __( 'Limits for one product (a minimum, a maximum, sold in packs) are on the product, under Quantity limits.', 'zestcart' ) }</p>
			</SettingsSection>

			<SettingsSection icon="customers" id="accounts" title={ __( 'Customer accounts', 'zestcart' ) } description={ __( 'Shoppers sign in on the My account page to see orders and save addresses. Accounts never open wp-admin.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Let shoppers create accounts', 'zestcart' ) }
					help={ __( 'On the My account page and as a tick box at checkout.', 'zestcart' ) }
					checked={ !! values.account_registration }
					onChange={ set( 'account_registration' ) }
				/>
				<Toggle
					label={ __( 'Allow guest checkout', 'zestcart' ) }
					help={ __( 'Off: shoppers must log in or create an account to order.', 'zestcart' ) }
					checked={ !! values.guest_checkout }
					onChange={ set( 'guest_checkout' ) }
				/>
				{ ! values.guest_checkout && ! values.account_registration && (
					<p className="zc-field__error"><Icon name="warning" size={ 14 } />{ ' ' }{ __( 'With both off, only existing customers can order.', 'zestcart' ) }</p>
				) }
			</SettingsSection>

			<SettingsSection icon="coupon" id="marketing" title={ __( 'Marketing emails', 'zestcart' ) } description={ __( 'Ask customers whether you may email them news and offers. Email add-ons such as Mailchimp and FluentCRM add the ones who agree to your list.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Ask at checkout', 'zestcart' ) }
					help={ __( 'A tick box at checkout, never ticked for the customer, and a choice in My account. When and what they agreed to is kept on the order.', 'zestcart' ) }
					checked={ !! values.marketing_opt_in }
					onChange={ set( 'marketing_opt_in' ) }
				/>
				{ values.marketing_opt_in && (
					<TextInput
						label={ __( 'Tick box text', 'zestcart' ) }
						value={ values.marketing_opt_in_label || '' }
						placeholder={ __( 'Email me news and offers', 'zestcart' ) }
						onChange={ set( 'marketing_opt_in_label' ) }
						help={ __( 'Say what they’ll get and how often, e.g. “Email me new arrivals and offers, about twice a month”.', 'zestcart' ) }
					/>
				) }
			</SettingsSection>

			<SettingsSection icon="sparkles" id="reviews" title={ __( 'Product reviews', 'zestcart' ) } description={ __( 'Customers rate products from 1 to 5 stars and write a few words. Reviews from people who bought the product are marked Verified buyer.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Let customers review products', 'zestcart' ) }
					help={ __( 'Off: no review form, and existing reviews are hidden.', 'zestcart' ) }
					checked={ !! values.reviews_enabled }
					onChange={ set( 'reviews_enabled' ) }
				/>
				{ values.reviews_enabled && (
					<>
						<Select
							label={ __( 'Who can write a review', 'zestcart' ) }
							value={ values.reviews_who }
							onChange={ set( 'reviews_who' ) }
							options={ [
								{ value: 'anyone', label: __( 'Anyone', 'zestcart' ) },
								{ value: 'buyers', label: __( 'Only customers who bought the product', 'zestcart' ) },
							] }
						/>
						<Select
							label={ __( 'Publish reviews', 'zestcart' ) }
							value={ values.reviews_approval }
							onChange={ set( 'reviews_approval' ) }
							options={ [
								{ value: 'verified', label: __( 'From verified buyers straight away; others after I approve them', 'zestcart' ) },
								{ value: 'manual', label: __( 'Only after I approve them', 'zestcart' ) },
								{ value: 'auto', label: __( 'All straight away', 'zestcart' ) },
							] }
							help={ __( 'Waiting reviews are in Products → Reviews. You get an email for each new one (Settings → Emails).', 'zestcart' ) }
						/>
					</>
				) }
			</SettingsSection>

			<SettingsSection icon="products" id="product-page" title={ __( 'Product page', 'zestcart' ) } description={ __( 'What shoppers see below a product: tabs, related products and share links. Each product can add its own tabs and pick its related products too.', 'zestcart' ) }>
				<Select
					label={ __( 'Related products', 'zestcart' ) }
					value={ String( values.product_related_count ?? 4 ) }
					onChange={ ( v ) => set( 'product_related_count' )( parseInt( v, 10 ) ) }
					options={ [
						{ value: '0', label: __( 'Don’t show', 'zestcart' ) },
						...[ 2, 3, 4, 6, 8, 12 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: number of products. */ _n( 'Show %d product', 'Show %d products', n, 'zestcart' ), n ) } ) ),
					] }
					help={ __( '“You may also like”: the products picked on a product first, then others from the same categories.', 'zestcart' ) }
					error={ errors.product_related_count }
				/>
				<fieldset className="zc-field">
					<legend className="zc-field__label">{ __( 'Share links', 'zestcart' ) }</legend>
					<div className="zc-share-choices">
						{ SHARE_NETWORKS.map( ( [ key, label ] ) => {
							const on = ( values.product_share || [] ).includes( key );
							return (
								<label key={ key } className="zc-share-choice">
									<input
										type="checkbox"
										checked={ on }
										onChange={ () => set( 'product_share' )( on ? values.product_share.filter( ( k ) => k !== key ) : SHARE_NETWORKS.map( ( [ k ] ) => k ).filter( ( k ) => k === key || ( values.product_share || [] ).includes( k ) ) ) }
									/>
									{ label }
								</label>
							);
						} ) }
					</div>
					<p className="zc-field__help">{ __( 'Untick them all to hide sharing.', 'zestcart' ) }</p>
				</fieldset>
				{ ( values.product_share || [] ).length > 0 && (
					<>
						<div className="zc-grid-3">
							<Select
								label={ __( 'Share button style', 'zestcart' ) }
								value={ values.product_share_style || 'outline' }
								onChange={ set( 'product_share_style' ) }
								options={ [
									{ value: 'outline', label: __( 'Outline (theme colours)', 'zestcart' ) },
									{ value: 'brand', label: __( 'Brand colours', 'zestcart' ) },
									{ value: 'plain', label: __( 'Icons only', 'zestcart' ) },
								] }
							/>
							<Select
								label={ __( 'Shape', 'zestcart' ) }
								value={ values.product_share_shape || 'circle' }
								onChange={ set( 'product_share_shape' ) }
								options={ [
									{ value: 'circle', label: __( 'Circle', 'zestcart' ) },
									{ value: 'square', label: __( 'Rounded square', 'zestcart' ) },
								] }
							/>
							<Select
								label={ __( 'Size', 'zestcart' ) }
								value={ values.product_share_size || 'md' }
								onChange={ set( 'product_share_size' ) }
								options={ [
									{ value: 'sm', label: __( 'Small', 'zestcart' ) },
									{ value: 'md', label: __( 'Medium', 'zestcart' ) },
									{ value: 'lg', label: __( 'Large', 'zestcart' ) },
								] }
							/>
						</div>
						<Toggle
							label={ __( 'Show “Share:” before the buttons', 'zestcart' ) }
							checked={ values.product_share_label !== false }
							onChange={ set( 'product_share_label' ) }
						/>
					</>
				) }
				<div className="zc-field">
					<span className="zc-field__label">{ __( 'Tabs on every product', 'zestcart' ) }</span>
					<p className="zc-field__help" style={ { marginTop: 0 } }>{ __( 'Shown after a product’s own tabs, e.g. Shipping & returns or Warranty.', 'zestcart' ) }</p>
					<TabsEditor storeWide value={ values.product_tabs || [] } onChange={ set( 'product_tabs' ) } />
				</div>
			</SettingsSection>

			<SettingsSection icon="tax" id="prices-tax" title={ __( 'Tax', 'zestcart' ) } description={ __( 'Whether the prices you enter already include tax. Rates themselves are in the Tax tab.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Prices include tax', 'zestcart' ) }
					help={ __( 'Turn on if the prices you enter already include tax, as is common in the EU, UK and India.', 'zestcart' ) }
					checked={ !! values.prices_include_tax }
					onChange={ set( 'prices_include_tax' ) }
				/>
			</SettingsSection>


			<SettingsSection icon="customers" id="privacy" title={ __( 'Privacy requests', 'zestcart' ) } description={ __( 'When a customer asks for their data, use WordPress’s Tools → Export Personal Data and Erase Personal Data. ZestCart adds their orders, customer record, subscriptions and saved carts.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Remove personal data from orders', 'zestcart' ) }
					help={ __( 'When you erase a customer’s data, finished orders lose names, addresses, phone, email, notes and IP address; totals, country and region stay for your tax reports. Orders still in progress are never changed. Off: orders are kept as they are. Saved carts are always erased.', 'zestcart' ) }
					checked={ !! values.privacy_erase_orders }
					onChange={ set( 'privacy_erase_orders' ) }
				/>
			</SettingsSection>

			<SettingsSection icon="delete" id="uninstall" title={ __( 'Deleting ZestCart', 'zestcart' ) } description={ __( 'What happens to your store data if you delete the ZestCart plugin from WordPress.', 'zestcart' ) }>
				<Toggle
					label={ __( 'Delete all store data when ZestCart is deleted', 'zestcart' ) }
					help={ __( 'Products, orders, customers, coupons, reviews, settings and download files are removed for good. Off: they stay in the database, so reinstalling ZestCart brings everything back. Switching ZestCart off never deletes anything.', 'zestcart' ) }
					checked={ !! values.remove_data_on_uninstall }
					onChange={ set( 'remove_data_on_uninstall' ) }
				/>
			</SettingsSection>

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg">
						<Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved changes', 'zestcart' ) }
					</span>
					<div className="zc-row">
						<Button variant="ghost" onClick={ () => { setValues( saved ); setErrors( {} ); } } disabled={ busy }>
							{ __( 'Discard', 'zestcart' ) }
						</Button>
						<Button variant="primary" type="submit" busy={ busy }>
							{ __( 'Save', 'zestcart' ) }
						</Button>
					</div>
				</div>
			) }
		</form>
	);
}
