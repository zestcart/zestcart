/**
 * Welcome screen + setup wizard. Every step saves ordinary settings, so anything
 * here can be changed later in Settings, and leaving half-way loses nothing.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Icon, MoneyInput, Select, TextInput, Toggle, useToast } from '../../ui';
import { api } from '../api';
import './setup.css';
import { __, sprintf } from '@wordpress/i18n';

const STEPS = [
	[ 'type', __( 'What you sell', 'zestcart' ) ],
	[ 'basics', __( 'Store details', 'zestcart' ) ],
	[ 'payments', __( 'Payments', 'zestcart' ) ],
	[ 'shipping', __( 'Delivery and tax', 'zestcart' ) ],
	[ 'pages', __( 'Shop pages', 'zestcart' ) ],
	[ 'product', __( 'First product', 'zestcart' ) ],
];

const TYPES = [
	[ 'physical', 'box', __( 'Physical products', 'zestcart' ), __( 'Things you pack and deliver.', 'zestcart' ) ],
	[ 'digital', 'invoice', __( 'Digital products', 'zestcart' ), __( 'Files people download: eBooks, music, courses.', 'zestcart' ) ],
	[ 'services', 'customers', __( 'Services', 'zestcart' ), 'Bookings, consultations, classes.' ],
	[ 'mixed', 'store', 'A mix', __( 'Some of each.', 'zestcart' ) ],
];

const currencyOptions = () => window.zestcart.currencies.map( ( c ) => ( { value: c.code, label: `${ c.name } (${ c.symbol })` } ) );
const countryOptions = () => [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...Object.entries( window.zestcart.countries || {} ).map( ( [ v, l ] ) => ( { value: v, label: l } ) ) ];

function Welcome( { onGuide, onSkip, busy } ) {
	return (
		<div className="zc-welcome">
			<h1>{ __( 'Welcome to ZestCart', 'zestcart' ) }</h1>
			<p className="zc-welcome__lead">{ __( 'Let’s get your store ready to take its first order. It takes about five minutes, and you can change everything later.', 'zestcart' ) }</p>
			<div className="zc-welcome__choices">
				<button type="button" className="zc-choice zc-choice--primary" onClick={ onGuide } disabled={ busy }>
					<Icon name="sparkles" size={ 22 } />
					<strong>{ __( 'Guide me', 'zestcart' ) }</strong>
					<span>{ __( 'Six short steps: what you sell, store details, payments, delivery and tax, pages, first product.', 'zestcart' ) }</span>
				</button>
				<button type="button" className="zc-choice" onClick={ onSkip } disabled={ busy }>
					<Icon name="settings" size={ 22 } />
					<strong>{ __( 'I’ll set it up myself', 'zestcart' ) }</strong>
					<span>{ __( 'Go straight to the dashboard. A checklist there shows what’s left.', 'zestcart' ) }</span>
				</button>
			</div>
		</div>
	);
}

export default function Setup() {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ step, setStep ] = useState( null );
	const [ form, setForm ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const load = ( d ) => {
		setData( d );
		const s = d.suggestions;
		setForm( ( f ) => ( {
			store_type: s.store_type,
			store_name: s.store_name,
			store_email: s.store_email,
			store_address1: s.store_address1,
			store_city: s.store_city,
			store_state: s.store_state,
			store_postcode: s.store_postcode,
			store_country: s.store_country,
			currency: s.currency,
			weight_unit: s.weight_unit,
			dimension_unit: s.dimension_unit,
			enabled: d.gateways.filter( ( g ) => g.enabled ).map( ( g ) => g.id ),
			add_zone: ! d.has_zones,
			flat_cost: 5000,
			free_over: null,
			tax_mode: s.store_country === 'IN' ? 'gst' : 'none',
			tax_rate: '',
			tax_name: '',
			prices_include_tax: !! window.zestcart.settings.prices_include_tax,
			product_mode: 'create',
			product_name: '',
			product_price: null,
			...f,
		} ) );
	};

	useEffect( () => {
		api( '/onboarding' )
			.then( ( d ) => {
				load( d );
				const p = new URLSearchParams( window.location.search ).get( 'step' );
				setStep( d.state.status === 'new' && ! p ? 'welcome' : p || d.state.step );
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load setup', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! data || ! step ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /><span className="zc-skeleton" /></div>;
	}

	const set = ( k ) => ( v ) => {
		setForm( ( f ) => ( { ...f, [ k ]: v } ) );
		setErrors( ( e ) => ( { ...e, [ k ]: undefined } ) );
	};
	const go = ( s ) => {
		setStep( s );
		setErrors( {} );
		const url = new URL( window.location.href );
		url.searchParams.set( 'step', s );
		window.history.replaceState( {}, '', url );
		window.scrollTo( 0, 0 );
	};
	const post = async ( s, body ) => {
		setBusy( true );
		setErrors( {} );
		try {
			const d = await api( `/onboarding/${ s }`, { method: 'POST', data: body } );
			load( d );
			return d;
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Please check this step', 'zestcart' ), body: e.message, tone: 'danger' } );
			return null;
		} finally {
			setBusy( false );
		}
	};
	const toDashboard = () => {
		window.location.href = window.zestcart.urls.dashboard;
	};

	if ( step === 'welcome' ) {
		return (
			<Welcome
				busy={ busy }
				onGuide={ async () => ( await post( 'start', { mode: 'guided' } ) ) && go( 'type' ) }
				onSkip={ async () => ( await post( 'start', { mode: 'skipped' } ) ) && toDashboard() }
			/>
		);
	}

	const index = STEPS.findIndex( ( [ k ] ) => k === step );
	const ships = form.store_type !== 'digital' && form.store_type !== 'services';
	const countryName = ( window.zestcart.countries || {} )[ form.store_country ] || __( 'your country', 'zestcart' );
	const currency = window.zestcart.currencies.find( ( c ) => c.code === form.currency );

	const bodies = {
		type: () => ( {
			store_type: form.store_type,
		} ),
		basics: () => ( {
			store_name: form.store_name,
			store_email: form.store_email,
			store_address1: form.store_address1,
			store_city: form.store_city,
			store_state: form.store_state,
			store_postcode: form.store_postcode,
			store_country: form.store_country,
			currency: form.currency,
			weight_unit: form.weight_unit,
			dimension_unit: form.dimension_unit,
		} ),
		payments: () => ( { enabled: form.enabled } ),
		shipping: () => ( {
			add_zone: ships && form.add_zone,
			flat_cost: form.flat_cost || 0,
			free_over: form.free_over || null,
			prices_include_tax: form.prices_include_tax,
			tax: { mode: form.tax_mode, rate: form.tax_rate, name: form.tax_name },
		} ),
		pages: () => ( {} ),
		product: () => ( { mode: form.product_mode, name: form.product_name, price: form.product_price } ),
	};

	const next = async () => {
		const d = await post( step, bodies[ step ]() );
		if ( ! d ) {
			return;
		}
		if ( index === STEPS.length - 1 ) {
			await post( 'finish', {} );
			toast( { title: __( 'Your store is ready', 'zestcart' ), body: __( 'The checklist on the dashboard shows anything left to do.', 'zestcart' ) } );
			toDashboard();
			return;
		}
		go( STEPS[ index + 1 ][ 0 ] );
	};

	const content = {
		type: (
			<>
				<h2>{ __( 'What do you sell?', 'zestcart' ) }</h2>
				<p className="zc-muted">{ __( 'This decides which steps and product types you see first. You can sell anything later.', 'zestcart' ) }</p>
				<div className="zc-type-grid" role="radiogroup" aria-label={ __( 'What you sell', 'zestcart' ) }>
					{ TYPES.map( ( [ key, icon, title, desc ] ) => (
						<button key={ key } type="button" role="radio" aria-checked={ form.store_type === key } className={ `zc-choice ${ form.store_type === key ? 'is-selected' : '' }` } onClick={ () => set( 'store_type' )( key ) }>
							<Icon name={ icon } size={ 20 } />
							<strong>{ title }</strong>
							<span>{ desc }</span>
						</button>
					) ) }
				</div>
			</>
		),
		basics: (
			<>
				<h2>{ __( 'Store details', 'zestcart' ) }</h2>
				<p className="zc-muted">{ __( 'Shown on receipts and emails. Your address also sets where tax and delivery start from.', 'zestcart' ) }</p>
				<div className="zc-stack">
					<div className="zc-grid-2">
						<TextInput label={ __( 'Store name', 'zestcart' ) } value={ form.store_name } onChange={ set( 'store_name' ) } error={ errors.store_name } />
						<TextInput label={ __( 'Store email', 'zestcart' ) } type="email" value={ form.store_email } onChange={ set( 'store_email' ) } error={ errors.store_email } help={ __( 'Order notifications go here.', 'zestcart' ) } />
					</div>
					<TextInput label={ __( 'Business address', 'zestcart' ) } value={ form.store_address1 } onChange={ set( 'store_address1' ) } />
					<div className="zc-grid-2">
						<TextInput label={ __( 'City', 'zestcart' ) } value={ form.store_city } onChange={ set( 'store_city' ) } />
						<TextInput label={ __( 'PIN / postcode', 'zestcart' ) } value={ form.store_postcode } onChange={ set( 'store_postcode' ) } />
					</div>
					<div className="zc-grid-2">
						<Select label={ __( 'Country', 'zestcart' ) } value={ form.store_country } onChange={ set( 'store_country' ) } options={ countryOptions() } error={ errors.store_country } />
						{ window.zestcart.states?.[ form.store_country ] ? (
							<Select
								label={ __( 'State', 'zestcart' ) }
								value={ form.store_state }
								onChange={ set( 'store_state' ) }
								options={ [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...Object.entries( window.zestcart.states[ form.store_country ] ).map( ( [ v, l ] ) => ( { value: v, label: l } ) ) ] }
							/>
						) : (
							<TextInput label={ __( 'State / region', 'zestcart' ) } value={ form.store_state } onChange={ set( 'store_state' ) } />
						) }
					</div>
					<div className="zc-grid-2">
						<Select label={ __( 'Currency', 'zestcart' ) } value={ form.currency } onChange={ set( 'currency' ) } options={ currencyOptions() } error={ errors.currency } help={ __( 'Prices are stored exactly in this currency.', 'zestcart' ) } />
						<Select
							label={ __( 'Weights in', 'zestcart' ) } help={ __( 'For product weights and weight-based delivery charges.', 'zestcart' ) }
							value={ form.weight_unit }
							onChange={ set( 'weight_unit' ) }
							options={ [ [ 'kg', __( 'Kilograms', 'zestcart' ) ], [ 'g', __( 'Grams', 'zestcart' ) ], [ 'lb', __( 'Pounds', 'zestcart' ) ], [ 'oz', __( 'Ounces', 'zestcart' ) ] ].map( ( [ value, label ] ) => ( { value, label } ) ) }
						/>
					</div>
				</div>
			</>
		),
		payments: (
			<>
				<h2>{ __( 'How will customers pay?', 'zestcart' ) }</h2>
				<p className="zc-muted">{ __( 'Switch on the ones you want. Card, UPI and PayPal need your account keys: add them later in Settings → Payments, and they appear at checkout once connected.', 'zestcart' ) }</p>
				{ errors.enabled && <p className="zc-field__error"><Icon name="warning" size={ 14 } /> { errors.enabled }</p> }
				<ul className="zc-setup-list">
					{ data.gateways.map( ( g ) => (
						<li key={ g.id }>
							<div>
								<strong>{ g.title }</strong>
								<span className="zc-muted">{ g.description }</span>
							</div>
							{ g.needs_keys && ! g.configured && <Badge tone="neutral" dot={ false }>{ __( 'Add keys later', 'zestcart' ) }</Badge> }
							<Toggle
								label={ <span className="screen-reader-text">{ sprintf( /* translators: %s: g.title */ __( 'Offer %s', 'zestcart' ), g.title ) }</span> }
								checked={ form.enabled.includes( g.id ) }
								onChange={ ( on ) => set( 'enabled' )( on ? [ ...form.enabled, g.id ] : form.enabled.filter( ( x ) => x !== g.id ) ) }
							/>
						</li>
					) ) }
				</ul>
			</>
		),
		shipping: (
			<>
				<h2>{ __( 'Delivery and tax', 'zestcart' ) }</h2>
				{ ships ? (
					data.has_zones ? (
						<p className="zc-muted">{ __( 'You already have delivery zones. Change them any time in Settings → Shipping.', 'zestcart' ) }</p>
					) : (
						<div className="zc-stack">
							<Toggle label={ sprintf( /* translators: %s: countryName */ __( 'Deliver across %s', 'zestcart' ), countryName ) } help={ __( 'A starting zone you can split later (by state, city or PIN code).', 'zestcart' ) } checked={ form.add_zone } onChange={ set( 'add_zone' ) } />
							{ form.add_zone && (
								<div className="zc-grid-2">
									<MoneyInput label={ __( 'Delivery charge per order', 'zestcart' ) } help={ __( 'Charged once per order. Use 0 for free delivery.', 'zestcart' ) } currency={ currency } value={ form.flat_cost } onChange={ set( 'flat_cost' ) } />
									<MoneyInput label={ __( 'Free delivery over', 'zestcart' ) } currency={ currency } value={ form.free_over } onChange={ set( 'free_over' ) } help={ __( 'Leave blank for no free delivery.', 'zestcart' ) } />
								</div>
							) }
						</div>
					)
				) : (
					<p className="zc-muted">{ __( 'Nothing to deliver for digital products and services, so this step is just tax.', 'zestcart' ) }</p>
				) }
				<h3>{ __( 'Tax', 'zestcart' ) }</h3>
				{ data.has_rates ? (
					<p className="zc-muted">{ __( 'You already have tax rates. Change them in Settings → Tax.', 'zestcart' ) }</p>
				) : (
					<div className="zc-stack">
						<div className="zc-radio-cards" role="radiogroup" aria-label={ __( 'Tax', 'zestcart' ) }>
							{ form.store_country === 'IN' && (
								<label className={ `zc-radio-card ${ form.tax_mode === 'gst' ? 'is-selected' : '' }` }>
									<input type="radio" name="tax" checked={ form.tax_mode === 'gst' } onChange={ () => set( 'tax_mode' )( 'gst' ) } />
									<span><strong>{ __( 'GST at 18%', 'zestcart' ) }</strong><span className="zc-muted">{ sprintf( /* translators: %s: Indian state name. */ __( 'CGST + SGST in %s, IGST elsewhere in India.', 'zestcart' ), window.zestcart.states?.IN?.[ form.store_state ] || __( 'your state', 'zestcart' ) ) }</span></span>
								</label>
							) }
							<label className={ `zc-radio-card ${ form.tax_mode === 'single' ? 'is-selected' : '' }` }>
								<input type="radio" name="tax" checked={ form.tax_mode === 'single' } onChange={ () => set( 'tax_mode' )( 'single' ) } />
								<span><strong>{ sprintf( /* translators: %s: country name. */ __( 'One rate for %s', 'zestcart' ), countryName ) }</strong><span className="zc-muted">{ __( 'E.g. VAT 20%. Add more rates later.', 'zestcart' ) }</span></span>
							</label>
							<label className={ `zc-radio-card ${ form.tax_mode === 'none' ? 'is-selected' : '' }` }>
								<input type="radio" name="tax" checked={ form.tax_mode === 'none' } onChange={ () => set( 'tax_mode' )( 'none' ) } />
								<span><strong>{ __( 'I don’t charge tax', 'zestcart' ) }</strong><span className="zc-muted">{ __( 'For now. You can add rates any time.', 'zestcart' ) }</span></span>
							</label>
						</div>
						{ form.tax_mode === 'gst' && ! form.store_state && <p className="zc-field__error"><Icon name="warning" size={ 14 } />{ ' ' }{ __( 'Choose your state in Store details first: GST depends on it.', 'zestcart' ) }</p> }
						{ form.tax_mode === 'single' && (
							<div className="zc-grid-2">
								<TextInput label={ __( 'Rate', 'zestcart' ) } help={ __( 'A percentage, e.g. 20 for 20%.', 'zestcart' ) } inputMode="decimal" suffix="%" value={ form.tax_rate } onChange={ set( 'tax_rate' ) } error={ errors[ 'tax.rate' ] } />
								<TextInput label={ __( 'Name on receipts', 'zestcart' ) } help={ __( 'How the tax line is labelled at checkout and on receipts.', 'zestcart' ) } placeholder={ __( 'VAT', 'zestcart' ) } value={ form.tax_name } onChange={ set( 'tax_name' ) } />
							</div>
						) }
						{ form.tax_mode !== 'none' && (
							<Toggle label={ __( 'My prices already include tax', 'zestcart' ) } help={ __( 'Common in India, the UK and the EU. Off: tax is added at checkout.', 'zestcart' ) } checked={ form.prices_include_tax } onChange={ set( 'prices_include_tax' ) } />
						) }
					</div>
				) }
			</>
		),
		pages: (
			<>
				<h2>{ __( 'Your shop pages', 'zestcart' ) }</h2>
				<p className="zc-muted">{ __( 'ZestCart made these pages and they use your current theme. Edit them like any page; to show a cart icon in your header, add the “Mini cart” block in Appearance → Editor.', 'zestcart' ) }</p>
				<ul className="zc-setup-list">
					{ data.pages.map( ( p ) => (
						<li key={ p.key }>
							<div><strong>{ p.title }</strong><span className="zc-muted">{ p.url.replace( /^https?:\/\//, '' ) }</span></div>
							{ p.ok ? <Badge tone="success">{ __( 'Ready', 'zestcart' ) }</Badge> : <Badge tone="warning">{ __( 'Will be created', 'zestcart' ) }</Badge> }
							<Button size="sm" variant="ghost" icon="external" href={ p.url } target="_blank" rel="noreferrer">{ __( 'View', 'zestcart' ) }</Button>
						</li>
					) ) }
				</ul>
			</>
		),
		product: (
			<>
				<h2>{ __( 'Add your first product', 'zestcart' ) }</h2>
				<div className="zc-radio-cards" role="radiogroup" aria-label={ __( 'First product', 'zestcart' ) }>
					{ [
						[ 'create', __( 'Add one now', 'zestcart' ), __( 'Just a name and a price. Add photos and details later.', 'zestcart' ) ],
						[ 'sample', __( 'Load 3 sample products', 'zestcart' ), __( 'See how the shop looks first. Delete them any time.', 'zestcart' ) ],
						[ 'skip', __( 'Not now', 'zestcart' ), __( 'Add products later from Products.', 'zestcart' ) ],
					].map( ( [ key, title, desc ] ) => (
						<label key={ key } className={ `zc-radio-card ${ form.product_mode === key ? 'is-selected' : '' }` }>
							<input type="radio" name="product_mode" checked={ form.product_mode === key } onChange={ () => set( 'product_mode' )( key ) } />
							<span><strong>{ title }</strong><span className="zc-muted">{ desc }</span></span>
						</label>
					) ) }
				</div>
				{ form.product_mode === 'create' && (
					<div className="zc-grid-2" style={ { marginTop: 16 } }>
						<TextInput label={ __( 'Product name', 'zestcart' ) } value={ form.product_name } onChange={ set( 'product_name' ) } error={ errors.name } placeholder={ ships ? __( 'e.g. Handmade candle', 'zestcart' ) : __( 'e.g. Photography course', 'zestcart' ) } />
						<MoneyInput label={ __( 'Price', 'zestcart' ) } help={ __( 'What customers pay. Add photos, stock and details later in Products.', 'zestcart' ) } currency={ currency } value={ form.product_price } onChange={ set( 'product_price' ) } error={ errors.price } />
					</div>
				) }
			</>
		),
	};

	return (
		<div className="zc-setup">
			<aside className="zc-setup__steps" aria-label={ __( 'Setup steps', 'zestcart' ) }>
				<p className="zc-setup__eyebrow">{ __( 'Set up your store', 'zestcart' ) }</p>
				<ol>
					{ STEPS.map( ( [ key, label ], i ) => {
						const done = data.state.done.includes( key );
						return (
							<li key={ key }>
								<button type="button" className={ `${ key === step ? 'is-current' : '' } ${ done ? 'is-done' : '' }` } aria-current={ key === step ? 'step' : undefined } onClick={ () => go( key ) }>
									<span className="zc-setup__num">{ done ? <Icon name="check" size={ 13 } /> : i + 1 }</span>
									{ label }
								</button>
							</li>
						);
					} ) }
				</ol>
				<button type="button" className="zc-setup__later" onClick={ toDashboard }>{ __( 'Finish later', 'zestcart' ) }</button>
			</aside>
			<section className="zc-setup__panel">
				{ content[ step ] }
				<footer className="zc-setup__foot">
					{ index > 0 ? <Button variant="ghost" icon="arrow-left" onClick={ () => go( STEPS[ index - 1 ][ 0 ] ) }>{ __( 'Back', 'zestcart' ) }</Button> : <span /> }
					<div className="zc-row">
						{ index < STEPS.length - 1 && <Button variant="ghost" onClick={ () => go( STEPS[ index + 1 ][ 0 ] ) }>{ __( 'Skip this step', 'zestcart' ) }</Button> }
						<Button variant="primary" busy={ busy } onClick={ next }>{ index === STEPS.length - 1 ? __( 'Finish', 'zestcart' ) : __( 'Continue', 'zestcart' ) }</Button>
					</div>
				</footer>
			</section>
		</div>
	);
}
