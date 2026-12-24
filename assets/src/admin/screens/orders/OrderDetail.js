import { lazy, Suspense, useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, Modal, MoneyInput, Textarea, Toggle, useToast } from '../../../ui';
import { api, formatDateTime, formatMoney, locale, timeAgo } from '../../api';
import { navigate } from '../../route';
import { Slot } from '../../Slots';
// Sidebar cards load on their own, keeping the orders screen small.
const ShipmentsCard = lazy( () => import( /* webpackChunkName: "order-shipments" */ './ShipmentsCard' ) );
const ShippingLabelsCard = lazy( () => import( /* webpackChunkName: "order-shipments" */ './ShippingLabelsCard' ) );
const OrderLabelsCard = lazy( () => import( /* webpackChunkName: "order-labels" */ './OrderLabelsCard' ) );
import { ACTIONS, STATUS_TONES } from './status';
import { __, _n, sprintf } from '@wordpress/i18n';

function Address( { address } ) {
	if ( ! address ) {
		return <p className="zc-muted">{ __( 'None', 'zestcart' ) }</p>;
	}
	const lines = [
		`${ address.first_name } ${ address.last_name }`.trim(),
		address.company,
		address.line1,
		address.line2,
		[ address.city, address.state, address.postcode ].filter( Boolean ).join( ', ' ),
		address.country,
		address.phone,
	].filter( Boolean );
	return (
		<address className="zc-address">
			{ lines.map( ( l, i ) => (
				<span key={ i }>{ l }</span>
			) ) }
		</address>
	);
}

const sameAddress = ( a, b ) => a && b && [ 'first_name', 'last_name', 'line1', 'line2', 'city', 'state', 'postcode', 'country' ].every( ( k ) => a[ k ] === b[ k ] );

export default function OrderDetail( { id } ) {
	const toast = useToast();
	const [ order, setOrder ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );
	const [ busy, setBusy ] = useState( null );
	const [ confirm, setConfirm ] = useState( null );
	const [ note, setNote ] = useState( '' );
	const [ toCustomer, setToCustomer ] = useState( false );
	const [ refund, setRefund ] = useState( null ); // { amount, reason, viaGateway } while the dialog is open.

	useEffect( () => {
		api( `/orders/${ id }` ).then( setOrder ).catch( ( e ) => setLoadError( e.message ) );
	}, [ id ] );

	if ( loadError ) {
		return (
			<div className="zc-card">
				<EmptyState icon="warning" title={ __( 'Order not found', 'zestcart' ) } action={ <Button onClick={ () => navigate( { view: 'list' } ) }>{ __( 'Back to orders', 'zestcart' ) }</Button> }>
					{ loadError }
				</EmptyState>
			</div>
		);
	}
	if ( ! order ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /><span className="zc-skeleton" /></div>;
	}

	const money = ( v ) => formatMoney( v, order.currency );

	const changeStatus = async ( status ) => {
		setBusy( status );
		setConfirm( null );
		try {
			const updated = await api( `/orders/${ id }/status`, { method: 'POST', data: { status } } );
			setOrder( updated );
			toast( { title: sprintf( /* translators: %1$s: order.number, %2$s: updated.status_label.toLowerCase() */ __( 'Order #%1$s is now %2$s', 'zestcart' ), order.number, updated.status_label.toLowerCase() ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t update the order', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( null );
		}
	};

	const addNote = async () => {
		setBusy( 'note' );
		try {
			const updated = await api( `/orders/${ id }/notes`, { method: 'POST', data: { content: note, is_customer_note: toCustomer } } );
			setOrder( updated );
			setNote( '' );
			setToCustomer( false );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t add the note', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( null );
		}
	};

	const sendLink = async () => {
		setBusy( 'link' );
		try {
			const r = await api( `/orders/${ id }/payment-link`, { method: 'POST' } );
			toast( { title: sprintf( /* translators: %s: r.sent_to */ __( 'Payment link emailed to %s', 'zestcart' ), r.sent_to ) } );
			setOrder( await api( `/orders/${ id }` ) );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t send the payment link', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( null );
		}
	};

	const createInvoice = async () => {
		setBusy( 'invoice' );
		try {
			setOrder( await api( `/orders/${ id }/invoice`, { method: 'POST' } ) );
			toast( { title: __( 'Invoice created', 'zestcart' ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t create the invoice', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( null );
		}
	};

	const copyLink = async () => {
		try {
			await window.navigator.clipboard.writeText( order.pay_url );
			toast( { title: __( 'Payment link copied', 'zestcart' ) } );
		} catch ( e ) {
			window.prompt( __( 'Copy the payment link', 'zestcart' ), order.pay_url ); // eslint-disable-line no-alert
		}
	};

	const remaining = order.total - order.refunded_total;
	const currency = window.zestcart.currencies.find( ( c ) => c.code === order.currency );

	const submitRefund = async () => {
		setBusy( 'refund' );
		try {
			const updated = await api( `/orders/${ id }/refunds`, {
				method: 'POST',
				data: { amount: refund.amount, reason: refund.reason, via_gateway: refund.viaGateway },
			} );
			setOrder( updated );
			setRefund( null );
			toast( { title: sprintf( /* translators: %s: money( refund.amount ) */ __( 'Refunded %s', 'zestcart' ), money( refund.amount ) ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t refund', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( null );
		}
	};

	// Refunds go through the refund dialog (any amount), not a plain status change.
	const next = order.next_statuses.filter( ( s ) => s !== 'refunded' );
	const primary = next.find( ( s ) => ACTIONS[ s ]?.primary && ACTIONS[ s ].label( order.status ) );
	const secondary = next.filter( ( s ) => s !== primary && ACTIONS[ s ] && ACTIONS[ s ].label( order.status ) );
	const run = ( s ) => ( ACTIONS[ s ].confirm ? setConfirm( s ) : changeStatus( s ) );

	const name = order.billing ? `${ order.billing.first_name } ${ order.billing.last_name }`.trim() : '';
	const isPaid = !! order.paid_at;

	return (
		<>
			<header className="zc-editor-head">
				<button type="button" className="zc-back" onClick={ () => navigate( { view: 'list' } ) } aria-label={ __( 'Back to orders', 'zestcart' ) }>
					<Icon name="arrow-left" size={ 18 } />
				</button>
				<div className="zc-editor-head__title">
					<h1>{ sprintf( /* translators: %s: order number. */ __( 'Order #%s', 'zestcart' ), order.number ) }</h1>
					<Badge tone={ STATUS_TONES[ order.status ] }>{ order.status_label }</Badge>
					<span className="zc-editor-head__meta">{ formatDateTime( order.created_at ) }</span>
				</div>
				<div className="zc-row">
					{ order.can_refund && (
						<Button variant="ghost" icon="sales" disabled={ !! busy } onClick={ () => setRefund( { amount: remaining, reason: '', viaGateway: order.gateway_refunds } ) }>
							{ __( 'Refund', 'zestcart' ) }
						</Button>
					) }
					{ secondary.map( ( s ) => (
						<Button key={ s } variant="ghost" icon={ ACTIONS[ s ].icon } busy={ busy === s } disabled={ !! busy } onClick={ () => run( s ) }>
							{ ACTIONS[ s ].label( order.status ) }
						</Button>
					) ) }
					{ primary && (
						<Button variant="primary" icon={ ACTIONS[ primary ].icon } busy={ busy === primary } disabled={ !! busy } onClick={ () => run( primary ) }>
							{ ACTIONS[ primary ].label( order.status ) }
						</Button>
					) }
				</div>
			</header>

			<div className="zc-editor">
				<div className="zc-editor__main">
					<Card title={ __( 'Items', 'zestcart' ) } padded={ false }>
						<ul className="zc-order-items">
							{ order.items.map( ( item ) => (
								<li key={ item.id }>
									<span className="zc-product-cell__thumb">
										{ item.image ? <img src={ item.image } alt="" /> : <Icon name="image" size={ 16 } /> }
									</span>
									<span className="zc-order-items__name">
										<span className="zc-product-cell__name">{ item.name }</span>
										<span className="zc-product-cell__meta">
											{ [ item.variant_label, item.sku && `SKU ${ item.sku }` ].filter( Boolean ).join( ' · ' ) }
										</span>
									</span>
									<span className="zc-order-items__qty">
										{ money( item.unit_price ) } × { item.quantity }
									</span>
									<span className="zc-order-items__total">{ money( item.subtotal ?? item.total ) }</span>
								</li>
							) ) }
						</ul>
						<dl className="zc-totals">
							<div>
								<dt>{ __( 'Subtotal', 'zestcart' ) }</dt>
								<dd>{ money( order.subtotal ) }</dd>
							</div>
							{ order.discount_total > 0 && (
								<div>
									<dt>
										{ __( 'Discount', 'zestcart' ) }
										{ ( order.coupons || [] ).length > 0 && (
											<>
												{ ' · ' }
												{ order.coupons.map( ( c, i ) => (
													<span key={ c.code }>
														{ i > 0 && ', ' }
														<a className="zc-mono" href={ `?page=zestcart-orders&section=coupons&id=${ c.id }` }>{ c.code }</a>
													</span>
												) ) }
											</>
										) }
										{ ( order.automatic_discounts || [] ).length > 0 && ` · ${ order.automatic_discounts.map( ( d ) => d.label ).join( ', ' ) }` }
									</dt>
									<dd>−{ money( order.discount_total ) }</dd>
								</div>
							) }
							{ order.shipping && (
								<div>
									<dt>{ __( 'Shipping', 'zestcart' ) }{ order.shipping_method ? ` · ${ order.shipping_method }` : '' }</dt>
									<dd>{ order.shipping_total ? money( order.shipping_total ) : __( 'Free', 'zestcart' ) }</dd>
								</div>
							) }
							{ ( order.tax_lines || [] ).map( ( t ) => (
								<div key={ t.name + t.rate }>
									<dt>{ t.name } ({ t.rate }%)</dt>
									<dd>{ money( t.amount ) }</dd>
								</div>
							) ) }
							{ order.tax_total > 0 && ! ( order.tax_lines || [] ).length && (
								<div>
									<dt>{ __( 'Tax', 'zestcart' ) }</dt>
									<dd>{ money( order.tax_total ) }</dd>
								</div>
							) }
							<div className="zc-totals__grand">
								<dt>{ __( 'Total', 'zestcart' ) }</dt>
								<dd>{ money( order.total ) }</dd>
							</div>
							{ order.currency !== window.zestcart.settings.currency && (
								<div className="zc-muted">
									<dt>{ sprintf( /* translators: %s: currency code. */ __( 'In %s', 'zestcart' ), window.zestcart.settings.currency ) }</dt>
									<dd title={ sprintf( /* translators: %1$s: window.zestcart.settings.currency, %2$s: Number( order.exchange_rate ).toFixed( 4, %3$s: order.currency */ __( '1 %1$s = %2$s %3$s when ordered', 'zestcart' ), window.zestcart.settings.currency, Number( order.exchange_rate ).toFixed( 4 ), order.currency ) }>≈ { formatMoney( order.base_total, window.zestcart.settings.currency ) }</dd>
								</div>
							) }
							{ order.refunded_total > 0 && (
								<div className="zc-totals__refund">
									<dt>{ __( 'Refunded', 'zestcart' ) }</dt>
									<dd>−{ money( order.refunded_total ) }</dd>
								</div>
							) }
						</dl>
					</Card>

					{ ( order.fields || [] ).length > 0 && (
						<Card title={ __( 'Additional details', 'zestcart' ) }>
							<dl className="zc-totals zc-totals--plain">
								{ order.fields.map( ( f ) => (
									<div key={ f.key }><dt>{ f.label }</dt><dd>{ f.value }</dd></div>
								) ) }
							</dl>
						</Card>
					) }

					{ ( order.downloads || [] ).length > 0 && (
						<Card title={ __( 'Downloads', 'zestcart' ) } padded={ false }>
							<ul className="zc-order-items">
								{ order.downloads.map( ( d ) => (
									<li key={ d.id }>
										<span className="zc-product-cell__thumb"><Icon name="invoice" size={ 16 } /></span>
										<span className="zc-order-items__name">
											<span className="zc-product-cell__name">{ d.name }</span>
											<span className="zc-product-cell__meta">
												{ [ d.expires_at ? sprintf( /* translators: %s: new Date( d.expires_at ).toLocaleDateStr */ __( 'Link works until %s', 'zestcart' ), new Date( d.expires_at ).toLocaleDateString( locale() ) ) : __( 'Link never expires', 'zestcart' ) ].join( '' ) }
											</span>
										</span>
										<span className="zc-order-items__qty">
											{ d.limit === null ? sprintf( /* translators: %s: number of downloads. */ _n( '%s download', '%s downloads', d.count, 'zestcart' ), d.count ) : sprintf( /* translators: 1: downloads used, 2: downloads allowed. */ _n( '%1$s of %2$s download', '%1$s of %2$s downloads', d.limit, 'zestcart' ), d.count, d.limit ) }
										</span>
										<span className="zc-order-items__total">
											{ d.available ? <Badge tone="success">{ __( 'Active', 'zestcart' ) }</Badge> : <Badge tone="neutral">{ __( 'Ended', 'zestcart' ) }</Badge> }
										</span>
									</li>
								) ) }
							</ul>
						</Card>
					) }

					<Card title={ __( 'Timeline', 'zestcart' ) }>
						<div className="zc-stack">
							<div className="zc-note-form">
								<Textarea aria-label={ __( 'Add a note', 'zestcart' ) } rows={ 2 } placeholder={ __( 'Add a note about this order…', 'zestcart' ) } value={ note } onChange={ setNote } />
								<div className="zc-note-form__actions">
									<Toggle label={ __( 'Send to customer', 'zestcart' ) } help={ __( 'Emails the note to the customer.', 'zestcart' ) } checked={ toCustomer } onChange={ setToCustomer } />
									<Button size="sm" disabled={ ! note.trim() } busy={ busy === 'note' } onClick={ addNote }>
										{ __( 'Add note', 'zestcart' ) }
									</Button>
								</div>
							</div>
							<ol className="zc-timeline">
								{ order.notes.map( ( n ) => (
									<li key={ n.id } className={ n.is_customer_note ? 'is-customer' : '' }>
										<span className="zc-timeline__dot" />
										<div>
											<p className="zc-timeline__text">{ n.content }</p>
											<p className="zc-timeline__meta">
												{ n.author || __( 'ZestCart', 'zestcart' ) } · <span title={ formatDateTime( n.created_at ) }>{ timeAgo( n.created_at ) }</span>
												{ n.is_customer_note && (
													<>
														{ ' ' }
														<Badge tone="brand" dot={ false }>
															{ __( 'To customer', 'zestcart' ) }
														</Badge>
													</>
												) }
											</p>
										</div>
									</li>
								) ) }
							</ol>
						</div>
					</Card>
				</div>

				<aside className="zc-editor__side">
					{ order.pay_url && (
						<Card title={ __( 'Waiting for payment', 'zestcart' ) } description={ __( 'The customer can pay online with this link: by card, UPI or any payment method you’ve switched on.', 'zestcart' ) }>
							<div className="zc-row">
								<Button size="sm" icon="external" onClick={ copyLink }>{ __( 'Copy link', 'zestcart' ) }</Button>
								<Button size="sm" variant="primary" icon="arrow-right" busy={ busy === 'link' } onClick={ sendLink }>{ __( 'Email link', 'zestcart' ) }</Button>
							</div>
						</Card>
					) }
					<Suspense fallback={ null }><OrderLabelsCard order={ order } onChange={ setOrder } /></Suspense>
					{ ( order.shipments?.length > 0 || [ 'processing', 'on-hold', 'completed' ].includes( order.status ) ) && <Suspense fallback={ null }><ShipmentsCard order={ order } onChange={ setOrder } /></Suspense> }
					{ order.shipping && [ 'processing', 'on-hold', 'completed' ].includes( order.status ) && <Suspense fallback={ null }><ShippingLabelsCard order={ order } onChange={ setOrder } /></Suspense> }
					{ ( order.subscriptions?.renews || order.subscriptions?.started?.length > 0 ) && (
						<Card title={ __( 'Subscription', 'zestcart' ) }>
							<p style={ { margin: 0 } }>
								{ order.subscriptions.renews ? __( 'Renewal of ', 'zestcart' ) : __( 'Started ', 'zestcart' ) }
								{ ( order.subscriptions.renews ? [ order.subscriptions.renews ] : order.subscriptions.started ).map( ( sid, i ) => (
									<span key={ sid }>
										{ i > 0 && ', ' }
										<a href={ `${ window.zestcart.urls.orders }&section=subscriptions&id=${ sid }` }>{ sprintf( /* translators: %s: subscription number. */ __( 'subscription #%s', 'zestcart' ), sid ) }</a>
									</span>
								) ) }
							</p>
						</Card>
					) }
					{ order.documents && (
						<Card title={ __( 'Documents', 'zestcart' ) }>
							<div className="zc-stack">
								{ order.invoice ? (
									<div className="zc-doc-row">
										<Icon name="invoice" size={ 16 } />
										<span>
											<strong>{ sprintf( /* translators: %s: invoice number. */ __( 'Invoice %s', 'zestcart' ), order.invoice.number ) }</strong>
											<span className="zc-muted zc-small">{ formatDateTime( order.invoice.date ) }</span>
										</span>
										<Button size="sm" icon="arrow-right" href={ order.documents.invoice }>{ __( 'Download', 'zestcart' ) }</Button>
									</div>
								) : (
									<div className="zc-doc-row">
										<Icon name="invoice" size={ 16 } />
										<span className="zc-muted">{ [ 'processing', 'completed', 'on-hold' ].includes( order.status ) ? __( 'No invoice yet.', 'zestcart' ) : __( 'An invoice is created once the order is paid.', 'zestcart' ) }</span>
										{ [ 'processing', 'completed', 'on-hold' ].includes( order.status ) && (
											<Button size="sm" busy={ busy === 'invoice' } onClick={ createInvoice }>{ __( 'Create invoice', 'zestcart' ) }</Button>
										) }
									</div>
								) }
								<div className="zc-doc-row">
									<Icon name="box" size={ 16 } />
									<span>{ __( 'Packing slip', 'zestcart' ) }</span>
									<Button size="sm" variant="ghost" icon="external" href={ order.documents.packing_slip } target="_blank" rel="noreferrer">{ __( 'Print', 'zestcart' ) }</Button>
								</div>
							</div>
						</Card>
					) }
					<Card title={ __( 'Customer', 'zestcart' ) }>
						<div className="zc-side-list">
							<strong>{ name || order.email }</strong>
							<a href={ `mailto:${ order.email }` }>{ order.email }</a>
							{ order.billing?.phone && <a href={ `tel:${ order.billing.phone.replace( /\s+/g, '' ) }` }>{ order.billing.phone }</a> }
							<a href={ `${ window.zestcart.urls.orders }&search=${ encodeURIComponent( order.email ) }` } className="zc-side-list__more">
								{ __( 'All orders from this customer', 'zestcart' ) }{ ' ' }<Icon name="arrow-right" size={ 14 } />
							</a>
						</div>
					</Card>

					{ order.customer_note && (
						<Card title={ __( 'Customer’s note', 'zestcart' ) }>
							<p className="zc-customer-note">{ order.customer_note }</p>
						</Card>
					) }

					<Card title={ __( 'Shipping address', 'zestcart' ) }>
						<Address address={ order.shipping } />
					</Card>

					{ order.billing && ! sameAddress( order.billing, order.shipping ) && (
						<Card title={ __( 'Billing address', 'zestcart' ) }>
							<Address address={ order.billing } />
						</Card>
					) }

					<Card title={ __( 'Payment', 'zestcart' ) }>
						<div className="zc-side-list">
							<strong>{ order.payment_method_title }</strong>
							<span>
								<Badge tone={ isPaid ? 'success' : 'warning' }>{ isPaid ? sprintf( /* translators: %s: timeAgo( order.paid_at ) */ __( 'Paid %s', 'zestcart' ), timeAgo( order.paid_at ) ) : __( 'Not paid yet', 'zestcart' ) }</Badge>
							</span>
							{ order.payment_instructions && <p className="zc-field__help zc-pre">{ order.payment_instructions }</p> }
						</div>
					</Card>
					<Slot name="order.sidebar" panels={ order.panels } context={ { order } } onChanged={ () => api( `/orders/${ id }` ).then( setOrder ) } />
				</aside>
			</div>

			<Modal
				open={ !! refund }
				title={ sprintf( /* translators: %s: order.number */ __( 'Refund order #%s', 'zestcart' ), order.number ) }
				size="sm"
				onClose={ () => setRefund( null ) }
				footer={
					<>
						<Button onClick={ () => setRefund( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button
							variant="danger"
							busy={ busy === 'refund' }
							disabled={ ! refund || ! refund.amount || refund.amount > remaining }
							onClick={ submitRefund }
						>
							{ refund ? sprintf( /* translators: %s: money( refund.amount || 0 ) */ __( 'Refund %s', 'zestcart' ), money( refund.amount || 0 ) ) : __( 'Refund', 'zestcart' ) }
						</Button>
					</>
				}
			>
				{ refund && (
					<div className="zc-stack">
						<MoneyInput
							label={ __( 'Amount', 'zestcart' ) }
							currency={ currency }
							value={ refund.amount }
							onChange={ ( amount ) => setRefund( ( r ) => ( { ...r, amount } ) ) }
							error={ refund.amount > remaining ? sprintf( /* translators: %s: money( remaining ) */ __( 'You can refund up to %s.', 'zestcart' ), money( remaining ) ) : undefined }
							help={ sprintf( /* translators: %s: money( remaining ) */ __( 'Up to %s. Refunding it all marks the order Refunded and puts items back in stock.', 'zestcart' ), money( remaining ) ) }
						/>
						<Textarea label={ __( 'Reason', 'zestcart' ) } rows={ 2 } value={ refund.reason } onChange={ ( reason ) => setRefund( ( r ) => ( { ...r, reason } ) ) } placeholder={ __( 'E.g. Item returned', 'zestcart' ) } help={ __( 'Shown to the customer in the Refund email.', 'zestcart' ) } />
						{ order.gateway_refunds ? (
							<Toggle
								label={ sprintf( /* translators: %s: order.payment_method_title */ __( 'Send the money back through %s', 'zestcart' ), order.payment_method_title ) }
								help={ __( 'Turn off if you’ve already refunded outside ZestCart and only want to record it.', 'zestcart' ) }
								checked={ refund.viaGateway }
								onChange={ ( viaGateway ) => setRefund( ( r ) => ( { ...r, viaGateway } ) ) }
							/>
						) : (
							<p className="zc-field__help">
								{ sprintf( /* translators: %s: payment method name. */ __( '%s can’t send refunds automatically. Pay the customer back yourself; this records the refund.', 'zestcart' ), order.payment_method_title ) }
							</p>
						) }
					</div>
				) }
			</Modal>

			<Modal
				open={ !! confirm }
				title={ confirm ? ACTIONS[ confirm ].confirm.title : '' }
				size="sm"
				onClose={ () => setConfirm( null ) }
				footer={
					<>
						<Button onClick={ () => setConfirm( null ) }>{ __( 'Keep order', 'zestcart' ) }</Button>
						<Button variant="danger" onClick={ () => changeStatus( confirm ) }>
							{ confirm ? ACTIONS[ confirm ].confirm.button : '' }
						</Button>
					</>
				}
			>
				{ confirm ? ACTIONS[ confirm ].confirm.body : '' }
			</Modal>
		</>
	);
}
