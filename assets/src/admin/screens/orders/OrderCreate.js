/**
 * Create an order in the admin: phone, WhatsApp and in-person sales, or a
 * custom quote the customer pays online through a payment link.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Card, Field, Icon, MoneyInput, Select, Textarea, TextInput, Toggle, useToast } from '../../../ui';
import { api, formatMoney } from '../../api';
import { navigate } from '../../route';
import { currency, currencyCode } from '../products/format';
import { __, sprintf } from '@wordpress/i18n';

const STATUS_OPTIONS = [
	{ value: 'pending', label: __( 'Pending payment — customer pays online', 'zestcart' ) },
	{ value: 'processing', label: __( 'Processing — paid, to be fulfilled', 'zestcart' ) },
	{ value: 'on-hold', label: __( 'On hold — waiting for a bank transfer', 'zestcart' ) },
	{ value: 'completed', label: __( 'Completed — paid and handed over', 'zestcart' ) },
];

const ADDRESS = { first_name: '', last_name: '', company: '', line1: '', line2: '', city: '', state: '', postcode: '', country: '', phone: '' };

/** Search-as-you-type list. */
function Finder( { label, placeholder, search, render, onPick } ) {
	const [ text, setText ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	const [ open, setOpen ] = useState( false );
	const [ active, setActive ] = useState( 0 );
	const req = useRef( 0 );

	useEffect( () => {
		const q = text.trim();
		if ( ! q ) {
			setResults( [] );
			return undefined;
		}
		const id = ++req.current;
		const t = setTimeout( () => {
			search( q ).then( ( list ) => id === req.current && ( setResults( list ), setActive( 0 ) ) ).catch( () => setResults( [] ) );
		}, 200 );
		return () => clearTimeout( t );
	}, [ text, search ] );

	const pick = ( item ) => {
		onPick( item );
		setText( '' );
		setResults( [] );
	};

	return (
		<Field label={ label }>
			{ ( a11y ) => (
				<div className="zc-picker">
					<div className="zc-input">
						<span className="zc-input__affix"><Icon name="search" size={ 16 } /></span>
						<input
							className="zc-input__el"
							role="combobox"
							aria-expanded={ open && results.length > 0 }
							placeholder={ placeholder }
							value={ text }
							onChange={ ( e ) => setText( e.target.value ) }
							onFocus={ () => setOpen( true ) }
							onBlur={ () => setTimeout( () => setOpen( false ), 150 ) }
							onKeyDown={ ( e ) => {
								if ( ! results.length ) {
									return;
								}
								if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
									e.preventDefault();
									setActive( ( a ) => ( a + ( e.key === 'ArrowDown' ? 1 : -1 ) + results.length ) % results.length );
								} else if ( e.key === 'Enter' ) {
									e.preventDefault();
									pick( results[ active ] );
								}
							} }
							{ ...a11y }
						/>
					</div>
					{ open && results.length > 0 && (
						<ul className="zc-picker__menu" role="listbox">
							{ results.map( ( r, i ) => (
								<li key={ r.id } role="option" aria-selected={ i === active } className={ i === active ? 'is-active' : '' } onMouseDown={ ( e ) => { e.preventDefault(); pick( r ); } }>
									{ render( r ) }
								</li>
							) ) }
						</ul>
					) }
				</div>
			) }
		</Field>
	);
}

function AddressFields( { prefix, value, onChange, errors, full } ) {
	const set = ( k ) => ( v ) => onChange( { ...value, [ k ]: v } );
	const err = ( k ) => errors[ `${ prefix }.${ k }` ];
	const countries = Object.entries( window.zestcart.countries || {} ).map( ( [ v, l ] ) => ( { value: v, label: l } ) );
	return (
		<div className="zc-stack">
			<div className="zc-grid-2">
				<TextInput label={ __( 'First name', 'zestcart' ) } value={ value.first_name } onChange={ set( 'first_name' ) } error={ err( 'first_name' ) } />
				<TextInput label={ __( 'Last name', 'zestcart' ) } value={ value.last_name } onChange={ set( 'last_name' ) } error={ err( 'last_name' ) } />
			</div>
			{ full && (
				<>
					<TextInput label={ __( 'Address', 'zestcart' ) } value={ value.line1 } onChange={ set( 'line1' ) } error={ err( 'line1' ) } />
					<TextInput label={ __( 'Apartment, suite, etc.', 'zestcart' ) } value={ value.line2 } onChange={ set( 'line2' ) } />
					<div className="zc-grid-2">
						<TextInput label={ __( 'City', 'zestcart' ) } value={ value.city } onChange={ set( 'city' ) } error={ err( 'city' ) } />
						<TextInput label={ __( 'PIN / postcode', 'zestcart' ) } value={ value.postcode } onChange={ set( 'postcode' ) } error={ err( 'postcode' ) } />
					</div>
					<TextInput label={ __( 'State / region', 'zestcart' ) } value={ value.state } onChange={ set( 'state' ) } />
				</>
			) }
			<Select label={ __( 'Country / region', 'zestcart' ) } value={ value.country } onChange={ set( 'country' ) } error={ err( 'country' ) } options={ [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...countries ] } />
			{ prefix === 'billing' && <TextInput label={ __( 'Phone', 'zestcart' ) } type="tel" value={ value.phone } onChange={ set( 'phone' ) } /> }
		</div>
	);
}

export default function OrderCreate() {
	const toast = useToast();
	const money = currency();
	const code = currencyCode();
	const defaultCountry = { INR: 'IN', USD: 'US', GBP: 'GB', AED: 'AE', AUD: 'AU', CAD: 'CA' }[ code ] || '';
	const [ items, setItems ] = useState( [] ); // { key, product_id, variant_id, name, type, variants, quantity, unit_price, list_price }
	const [ email, setEmail ] = useState( '' );
	const [ billing, setBilling ] = useState( { ...ADDRESS, country: defaultCountry } );
	const [ shipSame, setShipSame ] = useState( true );
	const [ shippingAddress, setShippingAddress ] = useState( { ...ADDRESS, country: defaultCountry } );
	const [ shipping, setShipping ] = useState( { label: __( 'Delivery', 'zestcart' ), cost: 0 } );
	const [ discount, setDiscount ] = useState( 0 );
	const [ applyTax, setApplyTax ] = useState( true );
	const [ status, setStatus ] = useState( 'pending' );
	const [ method, setMethod ] = useState( 'manual' );
	const [ sendLink, setSendLink ] = useState( true );
	const [ note, setNote ] = useState( '' );
	const [ quote, setQuote ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ gateways, setGateways ] = useState( [] );

	useEffect( () => {
		api( '/payment-gateways' ).then( ( list ) => setGateways( list.filter( ( g ) => g.enabled ) ) ).catch( () => {} );
	}, [] );

	const needsShipping = items.some( ( i ) => ! i.digital && i.type !== 'digital' );
	const payload = () => ( {
		email,
		billing,
		ship_to_billing: shipSame,
		shipping_address: shipSame ? null : shippingAddress,
		items: items.map( ( i ) => ( { product_id: i.product_id, variant_id: i.variant_id, quantity: i.quantity, unit_price: i.unit_price } ) ),
		shipping: needsShipping ? shipping : { label: '', cost: 0 },
		discount: discount || 0,
		apply_tax: applyTax,
		status,
		payment_method: status === 'pending' ? '' : method,
		send_payment_link: status === 'pending' && sendLink,
		customer_note: note,
	} );

	// Live totals.
	const body = JSON.stringify( payload() );
	useEffect( () => {
		if ( ! items.length ) {
			setQuote( null );
			return undefined;
		}
		const t = setTimeout( () => {
			api( '/orders/quote', { method: 'POST', data: JSON.parse( body ) } ).then( setQuote ).catch( () => {} );
		}, 300 );
		return () => clearTimeout( t );
	}, [ body, items.length ] );

	const searchProducts = ( q ) =>
		api( `/products?${ new URLSearchParams( { search: q, per_page: '8', status: 'active' } ) }` ).then( ( b ) => ( b.items || b ).filter( ( p ) => p.type !== 'external' ) );
	const searchCustomers = ( q ) => api( `/customers?${ new URLSearchParams( { search: q, per_page: '8' } ) }` ).then( ( b ) => b.items || b );

	const addProduct = async ( p ) => {
		let variants = [];
		if ( p.type === 'variable' ) {
			const full = await api( `/products/${ p.id }` );
			variants = full.variants;
		}
		// Start with the first option that can be sold.
		const first = variants.find( ( v ) => v.stock_status !== 'out_of_stock' ) || variants[ 0 ];
		setItems( ( list ) => [
			...list,
			{
				key: `${ p.id }-${ Date.now() }`,
				product_id: p.id,
				variant_id: first ? first.id : null,
				name: p.name,
				type: p.type,
				digital: !! p.digital,
				variants,
				quantity: 1,
				unit_price: first ? first.price : p.price_min ?? p.price,
				list_price: first ? first.price : p.price_min ?? p.price,
			},
		] );
	};

	const pickCustomer = ( c ) => {
		setEmail( c.email );
		const b = { ...ADDRESS, country: defaultCountry, first_name: c.first_name, last_name: c.last_name, phone: c.phone, ...( c.billing || {} ) };
		setBilling( b );
		if ( c.shipping && c.shipping.line1 ) {
			setShippingAddress( { ...ADDRESS, ...c.shipping } );
			setShipSame( false );
		}
	};

	const setItem = ( key, patch ) => setItems( ( list ) => list.map( ( i ) => ( i.key === key ? { ...i, ...patch } : i ) ) );
	const lineError = ( idx, f ) => ( quote?.errors || {} )[ `items.${ idx }${ f ? `.${ f }` : '' }` ] || errors[ `items.${ idx }${ f ? `.${ f }` : '' }` ];

	const create = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const r = await api( '/orders', { method: 'POST', data: payload() } );
			toast( { title: sprintf( /* translators: %s: r.number */ __( 'Order #%s created', 'zestcart' ), r.number ), body: r.pay_url && sendLink ? __( 'Payment link emailed to the customer.', 'zestcart' ) : undefined } );
			navigate( { view: 'edit', id: r.id } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t create the order', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	const totals = quote?.totals;
	return (
		<div style={ { paddingBottom: 24 } }>
			<header className="zc-editor-head">
				<button type="button" className="zc-back" onClick={ () => navigate( { view: 'list' } ) } aria-label={ __( 'Back to orders', 'zestcart' ) }>
					<Icon name="arrow-left" size={ 18 } />
				</button>
				<div className="zc-editor-head__title"><h1>{ __( 'New order', 'zestcart' ) }</h1></div>
				<div className="zc-row">
					<Button variant="primary" busy={ busy } disabled={ ! items.length } onClick={ create }>{ __( 'Create order', 'zestcart' ) }</Button>
				</div>
			</header>

			<div className="zc-editor">
				<div className="zc-editor__main">
					<Card title={ __( 'Products', 'zestcart' ) } padded={ false }>
						<div className="zc-card__body">
							<Finder
								label={ __( 'Add a product', 'zestcart' ) }
								placeholder={ __( 'Search by name or SKU', 'zestcart' ) }
								search={ searchProducts }
								onPick={ addProduct }
								render={ ( p ) => (
									<>
										{ p.name }
										<span className="zc-muted"> · { p.price_min !== null && p.price_min !== undefined ? formatMoney( p.price_min, code ) : '—' }{ p.sku ? ` · ${ p.sku }` : '' }</span>
									</>
								) }
							/>
							{ errors.items && <p className="zc-field__error">{ errors.items }</p> }
						</div>
						{ items.length > 0 && (
							<div className="zc-table-wrap zc-table-wrap--flush">
								<table className="zc-table zc-create-items">
									<thead>
										<tr><th>{ __( 'Product', 'zestcart' ) }</th><th style={ { width: 96 } }>{ __( 'Qty', 'zestcart' ) }</th><th style={ { width: 170 } }>{ __( 'Price each', 'zestcart' ) }</th><th style={ { textAlign: 'end' } }>{ __( 'Total', 'zestcart' ) }</th><th aria-label={ __( 'Remove', 'zestcart' ) } /></tr>
									</thead>
									<tbody>
										{ items.map( ( i, idx ) => (
											<tr key={ i.key }>
												<td>
													<strong>{ i.name }</strong>
													{ i.variants.length > 0 && (
														<Select
															aria-label={ __( 'Option', 'zestcart' ) }
															value={ String( i.variant_id ) }
															onChange={ ( v ) => {
																const variant = i.variants.find( ( x ) => String( x.id ) === v );
																setItem( i.key, { variant_id: variant.id, unit_price: variant.price, list_price: variant.price } );
															} }
															options={ i.variants.map( ( v ) => ( { value: String( v.id ), label: Object.values( v.attributes ).join( ' / ' ) } ) ) }
														/>
													) }
													{ lineError( idx ) && <p className="zc-field__error">{ lineError( idx ) }</p> }
												</td>
												<td><TextInput aria-label={ __( 'Quantity', 'zestcart' ) } type="number" min="1" value={ i.quantity } error={ lineError( idx, 'quantity' ) } onChange={ ( v ) => setItem( i.key, { quantity: Math.max( 1, Number( v ) || 1 ) } ) } /></td>
												<td>
													<MoneyInput aria-label={ __( 'Price each', 'zestcart' ) } currency={ money } showCode={ false } value={ i.unit_price } error={ lineError( idx, 'unit_price' ) } onChange={ ( v ) => setItem( i.key, { unit_price: v ?? i.list_price } ) } />
													{ i.unit_price !== i.list_price && <span className="zc-muted zc-small">{ sprintf( /* translators: %s: the product's usual price. */ __( 'Catalogue %s', 'zestcart' ), formatMoney( i.list_price, code ) ) }</span> }
												</td>
												<td style={ { textAlign: 'end' } }><strong>{ formatMoney( ( i.unit_price || 0 ) * i.quantity, code ) }</strong></td>
												<td><Button size="sm" variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: i.name */ __( 'Remove %s', 'zestcart' ), i.name ) } onClick={ () => setItems( ( l ) => l.filter( ( x ) => x.key !== i.key ) ) } /></td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
						) }
					</Card>

					<Card title={ __( 'Delivery, discount and tax', 'zestcart' ) }>
						<div className="zc-stack">
							{ needsShipping && (
								<div className="zc-grid-2">
									<TextInput label={ __( 'Delivery method', 'zestcart' ) } value={ shipping.label } onChange={ ( label ) => setShipping( ( s ) => ( { ...s, label } ) ) } help={ __( 'Shown to the customer, e.g. “Courier” or “Store pickup”.', 'zestcart' ) } />
									<MoneyInput label={ __( 'Delivery cost', 'zestcart' ) } help={ __( 'Use 0 for free delivery.', 'zestcart' ) } currency={ money } value={ shipping.cost } onChange={ ( cost ) => setShipping( ( s ) => ( { ...s, cost: cost ?? 0 } ) ) } />
								</div>
							) }
							<MoneyInput label={ __( 'Discount', 'zestcart' ) } currency={ money } value={ discount } onChange={ ( v ) => setDiscount( v ?? 0 ) } error={ ( quote?.errors || {} ).discount } help={ __( 'Taken off the products before tax.', 'zestcart' ) } />
							<Toggle label={ __( 'Add tax', 'zestcart' ) } help={ __( 'Uses your tax rates and the delivery address, like checkout.', 'zestcart' ) } checked={ applyTax } onChange={ setApplyTax } />
						</div>
					</Card>

					<Card title={ __( 'Note', 'zestcart' ) }>
						<Textarea aria-label={ __( 'Customer note', 'zestcart' ) } rows={ 2 } value={ note } onChange={ setNote } placeholder={ __( 'Shown on the order, e.g. “Gift wrap please”', 'zestcart' ) } />
					</Card>
				</div>

				<aside className="zc-editor__side">
					<Card title={ __( 'Customer', 'zestcart' ) }>
						<div className="zc-stack">
							<Finder label={ __( 'Find a customer', 'zestcart' ) } placeholder={ __( 'Name, email or phone', 'zestcart' ) } search={ searchCustomers } onPick={ pickCustomer } render={ ( c ) => <>{ `${ c.first_name } ${ c.last_name }`.trim() || c.email }<span className="zc-muted"> · { c.email }</span></> } />
							<TextInput label={ __( 'Email', 'zestcart' ) } type="email" value={ email } onChange={ setEmail } error={ errors.email } help={ __( 'Order emails go here.', 'zestcart' ) } />
						</div>
					</Card>

					<Card title={ needsShipping ? __( 'Address', 'zestcart' ) : __( 'Billing details', 'zestcart' ) }>
						<div className="zc-stack">
							<AddressFields prefix="billing" value={ billing } onChange={ setBilling } errors={ errors } full={ needsShipping } />
							{ needsShipping && <Toggle label={ __( 'Deliver to this address', 'zestcart' ) } help={ __( 'Turn off to enter a different delivery address.', 'zestcart' ) } checked={ shipSame } onChange={ setShipSame } /> }
							{ needsShipping && ! shipSame && <AddressFields prefix="shipping_address" value={ shippingAddress } onChange={ setShippingAddress } errors={ errors } full /> }
						</div>
					</Card>

					<Card title={ __( 'Payment', 'zestcart' ) }>
						<div className="zc-stack">
							<Select aria-label={ __( 'Status', 'zestcart' ) } value={ status } onChange={ setStatus } options={ STATUS_OPTIONS } error={ errors.status } />
							{ status === 'pending' ? (
								<Toggle label={ __( 'Email the payment link', 'zestcart' ) } help={ __( 'The customer gets the order with a Pay now button. You can also copy the link from the order.', 'zestcart' ) } checked={ sendLink } onChange={ setSendLink } />
							) : (
								<Select
									label={ __( 'Paid with', 'zestcart' ) } help={ __( 'Recorded on the order. No money is taken here.', 'zestcart' ) }
									value={ method }
									onChange={ setMethod }
									error={ errors.payment_method }
									options={ [ { value: 'manual', label: __( 'Other / in person', 'zestcart' ) }, ...gateways.map( ( g ) => ( { value: g.id, label: g.title } ) ) ] }
								/>
							) }
						</div>
					</Card>

					<Card title={ __( 'Summary', 'zestcart' ) }>
						{ ! totals ? (
							<p className="zc-muted">{ __( 'Add products to see the total.', 'zestcart' ) }</p>
						) : (
							<dl className="zc-totals">
								<div><dt>{ __( 'Subtotal', 'zestcart' ) }</dt><dd>{ formatMoney( totals.subtotal, code ) }</dd></div>
								{ totals.discount > 0 && <div><dt>{ __( 'Discount', 'zestcart' ) }</dt><dd>−{ formatMoney( totals.discount, code ) }</dd></div> }
								{ needsShipping && <div><dt>{ shipping.label || __( 'Delivery', 'zestcart' ) }</dt><dd>{ totals.shipping ? formatMoney( totals.shipping, code ) : __( 'Free', 'zestcart' ) }</dd></div> }
								{ ( quote.tax_lines || [] ).map( ( t ) => (
									<div key={ t.name + t.rate }><dt>{ t.name } ({ Number( t.rate ) }%)</dt><dd>{ formatMoney( t.amount, code ) }</dd></div>
								) ) }
								<div className="zc-totals__grand"><dt>{ __( 'Total', 'zestcart' ) }</dt><dd>{ formatMoney( totals.total, code ) }</dd></div>
								{ quote.inclusive && totals.tax > 0 && <p className="zc-muted zc-small">{ sprintf( /* translators: %s: tax amount. */ __( 'Includes %s tax.', 'zestcart' ), formatMoney( totals.tax, code ) ) }</p> }
							</dl>
						) }
					</Card>
				</aside>
			</div>
		</div>
	);
}
