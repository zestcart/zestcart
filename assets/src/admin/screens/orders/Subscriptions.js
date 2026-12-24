/**
 * Orders → Subscriptions: every subscription, one subscription's schedule and payments,
 * and what subscribers may change themselves.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, DataTable, EmptyState, Icon, Modal, PageHeader, Pagination, Select, Tabs, TextInput, Toggle, useToast } from '../../../ui';
import { api, formatMoney, locale, timeAgo } from '../../api';
import { navigate } from '../../route';
import { STATUS_LABELS as ORDER_LABELS, STATUS_TONES as ORDER_TONES } from './status';
import SectionSwitch from './SectionSwitch';
import { __, sprintf } from '@wordpress/i18n';

export const SUB_LABELS = {
	pending: __( 'Awaiting first payment', 'zestcart' ),
	active: __( 'Active', 'zestcart' ),
	'on-hold': __( 'Payment due', 'zestcart' ),
	paused: __( 'Paused', 'zestcart' ),
	cancelled: __( 'Cancelled', 'zestcart' ),
	expired: __( 'Ended', 'zestcart' ),
};
const SUB_TONES = { pending: 'neutral', active: 'success', 'on-hold': 'warning', paused: 'info', cancelled: 'danger', expired: 'neutral' };

const fmtDate = ( iso ) => ( iso ? new Date( iso ).toLocaleDateString( locale(), { day: 'numeric', month: 'short', year: 'numeric' } ) : '—' );

function StatusBadge( { sub } ) {
	if ( sub.status === 'active' && sub.cancel_at_period_end ) {
		return <Badge tone="warning">{ sprintf( /* translators: %s: date. */ __( 'Cancels %s', 'zestcart' ), fmtDate( sub.next_payment_at ) ) }</Badge>;
	}
	if ( sub.status === 'active' && sub.trial_end_at && sub.payments === 0 ) {
		return <Badge tone="info">{ __( 'Free trial', 'zestcart' ) }</Badge>;
	}
	return <Badge tone={ SUB_TONES[ sub.status ] }>{ SUB_LABELS[ sub.status ] }</Badge>;
}

function Settings() {
	const toast = useToast();
	const [ v, setV ] = useState( null );
	const [ saved, setSaved ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		api( '/subscriptions/settings' ).then( ( d ) => {
			setV( d );
			setSaved( d );
		} );
	}, [] );
	if ( ! v ) {
		return null;
	}
	const set = ( k ) => ( x ) => setV( ( o ) => ( { ...o, [ k ]: x } ) );
	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const d = await api( '/subscriptions/settings', { method: 'PUT', data: v } );
			setV( d );
			setSaved( d );
			toast( { title: __( 'Subscription settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};
	return (
		<Card
			id="subscription-settings"
			title={ __( 'Settings', 'zestcart' ) }
			description={ __( 'Renewals are charged on schedule with the amounts fixed at sign-up. Customers get a payment link by email.', 'zestcart' ) }
			actions={ JSON.stringify( v ) !== JSON.stringify( saved ) && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }
		>
			<div className="zc-stack">
				<Toggle label={ __( 'Customers can pause and resume', 'zestcart' ) } help={ __( 'From My account. Nothing is charged while paused.', 'zestcart' ) } checked={ v.customer_pause } onChange={ set( 'customer_pause' ) } />
				<Toggle label={ __( 'Customers can switch plans', 'zestcart' ) } help={ __( 'Between the variants of the product, like Basic and Pro. The difference for the rest of the period is added to (or taken off) the next payment.', 'zestcart' ) } checked={ v.customer_switch !== false } onChange={ set( 'customer_switch' ) } />
				<Toggle label={ __( 'Customers can cancel', 'zestcart' ) } help={ __( 'It stays active until the end of the period they paid for.', 'zestcart' ) } checked={ v.customer_cancel } onChange={ set( 'customer_cancel' ) } />
				{ v.customer_cancel && (
					<Toggle
						label={ __( 'Offer a discount when customers cancel', 'zestcart' ) }
						help={ __( 'Clicking Cancel in My account first offers money off their next payments, or a pause. Each subscription gets the offer once.', 'zestcart' ) }
						checked={ !! v.saver_enabled }
						onChange={ set( 'saver_enabled' ) }
					/>
				) }
				{ v.customer_cancel && v.saver_enabled && (
					<div className="zc-grid-2">
						<TextInput label={ __( 'Discount', 'zestcart' ) } type="number" min="1" max="90" suffix="%" value={ v.saver_percent ?? 20 } onChange={ ( x ) => set( 'saver_percent' )( Number( x ) ) } error={ errors.saver_percent } />
						<TextInput label={ __( 'For the next', 'zestcart' ) } type="number" min="1" max="12" suffix={ __( 'payments', 'zestcart' ) } value={ v.saver_payments ?? 3 } onChange={ ( x ) => set( 'saver_payments' )( Number( x ) ) } error={ errors.saver_payments } />
					</div>
				) }
				<div className="zc-grid-2">
					<TextInput label={ __( 'Remind before each payment', 'zestcart' ) } type="number" min="0" max="30" suffix="days" value={ v.reminder_days } onChange={ ( x ) => set( 'reminder_days' )( Number( x ) ) } error={ errors.reminder_days } help={ __( 'Also before a free trial ends. 0: no reminder.', 'zestcart' ) } />
					<TextInput label={ __( 'Cancel unpaid renewals after', 'zestcart' ) } type="number" min="1" max="60" suffix="days" value={ v.grace_days } onChange={ ( x ) => set( 'grace_days' )( Number( x ) ) } error={ errors.grace_days } help={ __( 'Counted from the payment date.', 'zestcart' ) } />
				</div>
				<p className="zc-muted"><Icon name="invoice" size={ 14 } />{ ' ' }{ __( 'Edit the wording in Settings → Emails (Subscription renewal due, payment reminder, cancelled).', 'zestcart' ) }</p>
			</div>
		</Card>
	);
}

function SubscriptionList() {
	const toast = useToast();
	const [ status, setStatus ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );

	useEffect( () => {
		const t = setTimeout( () => setQuery( search ), 250 );
		return () => clearTimeout( t );
	}, [ search ] );
	useEffect( () => {
		api( `/subscriptions?${ new URLSearchParams( { status, search: query, page: String( page ) } ) }` )
			.then( setData )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load subscriptions', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ status, query, page, toast ] );

	const counts = data?.counts || {};
	const all = Object.values( counts ).reduce( ( a, b ) => a + b, 0 );
	const tabs = [ { value: '', label: __( 'All', 'zestcart' ), count: all }, ...[ 'active', 'on-hold', 'paused', 'pending', 'cancelled', 'expired' ].map( ( s ) => ( { value: s, label: SUB_LABELS[ s ], count: counts[ s ] || 0 } ) ) ];
	const columns = [
		{ key: 'id', label: __( 'Subscription', 'zestcart' ), render: ( s ) => <span className="zc-product-cell__name">#{ s.id } · { s.name }{ s.variant_label ? <span className="zc-muted"> · { s.variant_label }</span> : null }</span> },
		{ key: 'email', label: __( 'Customer', 'zestcart' ), render: ( s ) => s.billing?.first_name ? `${ s.billing.first_name } ${ s.billing.last_name || '' }` : s.email },
		{ key: 'status', label: __( 'Status', 'zestcart' ), render: ( s ) => <StatusBadge sub={ s } /> },
		{ key: 'amount', label: __( 'Amount', 'zestcart' ), render: ( s ) => s.summary },
		{ key: 'card', label: __( 'Pays with', 'zestcart' ), render: ( s ) => s.card || <span className="zc-muted">{ __( 'Link', 'zestcart' ) }</span> },
		{ key: 'next', label: __( 'Next payment', 'zestcart' ), render: ( s ) => ( s.status === 'active' && ! s.cancel_at_period_end ? fmtDate( s.next_payment_at || s.end_at ) : '—' ) },
	];

	return (
		<>
			<PageHeader title={ __( 'Subscriptions', 'zestcart' ) } description={ __( 'Customers who pay on a schedule. Make a product a subscription in its editor.', 'zestcart' ) } actions={ <SectionSwitch value="subscriptions" /> } />
			<div className="zc-stack">
				{ data && all === 0 ? (
					<div className="zc-card">
						<EmptyState icon="orders" title={ __( 'No subscriptions yet', 'zestcart' ) }>
							{ __( 'Turn on “Sell as a subscription” on a product. When customers buy it, their subscriptions appear here and renew on schedule.', 'zestcart' ) }
						</EmptyState>
					</div>
				) : (
					<>
						<div className="zc-toolbar">
							<Tabs tabs={ tabs } value={ status } onChange={ ( s ) => { setStatus( s ); setPage( 1 ); } } label={ __( 'Status', 'zestcart' ) } />
							<TextInput aria-label={ __( 'Search subscriptions', 'zestcart' ) } placeholder={ __( 'Search email, product or #', 'zestcart' ) } value={ search } onChange={ ( x ) => { setSearch( x ); setPage( 1 ); } } />
						</div>
						<DataTable columns={ columns } rows={ data?.items || [] } loading={ ! data } onRowClick={ ( s ) => navigate( { view: 'edit', id: s.id } ) } empty={ <EmptyState icon="orders" title={ __( 'Nothing here', 'zestcart' ) } /> } />
						{ data && data.total > 20 && <div className="zc-table-foot"><Pagination page={ page } perPage={ 20 } total={ data.total } onChange={ setPage } /></div> }
					</>
				) }
				<Settings />
			</div>
		</>
	);
}

function SubscriptionDetail( { id } ) {
	const toast = useToast();
	const [ sub, setSub ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ dateOpen, setDateOpen ] = useState( false );
	const [ date, setDate ] = useState( '' );
	const [ confirm, setConfirm ] = useState( null );

	useEffect( () => {
		api( `/subscriptions/${ id }` ).then( setSub ).catch( ( e ) => toast( { title: __( 'Couldn’t load the subscription', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ id, toast ] );

	if ( ! sub ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}
	const money = ( v ) => formatMoney( v, sub.currency );
	const run = async ( action, data = {}, done = __( 'Saved', 'zestcart' ) ) => {
		setBusy( action );
		try {
			setSub( await api( `/subscriptions/${ id }/${ action }`, { method: 'POST', data } ) );
			toast( { title: done } );
			setDateOpen( false );
			setConfirm( null );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t do that', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( '' );
		}
	};
	const switchPlan = async ( variantId ) => {
		setBusy( 'switch' );
		try {
			await api( `/subscriptions/${ id }/switch`, { method: 'POST', data: { variant_id: Number( variantId ) } } );
			setSub( await api( `/subscriptions/${ id }` ) );
			toast( { title: __( 'Plan changed', 'zestcart' ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t change the plan', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( '' );
		}
	};
	const r = sub.recurring || {};
	const live = [ 'active', 'paused', 'on-hold', 'pending' ].includes( sub.status );

	return (
		<>
			<header className="zc-editor-head">
				<button type="button" className="zc-back" onClick={ () => navigate( { view: 'list' } ) } aria-label={ __( 'Back to subscriptions', 'zestcart' ) }>
					<Icon name="arrow-left" size={ 18 } />
				</button>
				<div className="zc-editor-head__title">
					<h1>{ sprintf( /* translators: %s: subscription number. */ __( 'Subscription #%s', 'zestcart' ), sub.id ) }</h1>
					<StatusBadge sub={ sub } />
				</div>
				<div className="zc-row">
					{ sub.status === 'active' && ! sub.cancel_at_period_end && <Button variant="ghost" busy={ busy === 'pause' } onClick={ () => run( 'pause', {}, __( 'Paused', 'zestcart' ) ) }>{ __( 'Pause', 'zestcart' ) }</Button> }
					{ sub.status === 'paused' && <Button busy={ busy === 'resume' } onClick={ () => run( 'resume', {}, __( 'Resumed', 'zestcart' ) ) }>{ __( 'Resume', 'zestcart' ) }</Button> }
					{ sub.status === 'active' && sub.cancel_at_period_end && <Button busy={ busy === 'keep' } onClick={ () => run( 'keep', {}, __( 'No longer cancelling', 'zestcart' ) ) }>{ __( 'Don’t cancel', 'zestcart' ) }</Button> }
					{ live && <Button variant="ghost" icon="delete" onClick={ () => setConfirm( 'cancel' ) }>{ __( 'Cancel…', 'zestcart' ) }</Button> }
				</div>
			</header>

			<div className="zc-editor">
				<div className="zc-editor__main">
					<Card title={ sub.name } description={ sub.variant_label || undefined }>
						<dl className="zc-totals">
							<div><dt>{ __( 'Plan', 'zestcart' ) }</dt><dd>{ sub.summary }</dd></div>
							<div><dt>{ __( 'Quantity', 'zestcart' ) }</dt><dd>{ sub.quantity } × { money( sub.price ) }</dd></div>
							<div><dt>{ __( 'Delivery each time', 'zestcart' ) }</dt><dd>{ r.shipping ? `${ money( r.shipping ) } · ${ r.shipping_method }` : '—' }</dd></div>
							<div><dt>{ __( 'Tax each time', 'zestcart' ) }</dt><dd>{ money( r.tax || 0 ) }</dd></div>
							<div className="zc-totals__grand"><dt>{ __( 'Each renewal', 'zestcart' ) }</dt><dd>{ money( sub.recurring_total ) }</dd></div>
						</dl>
						<p className="zc-muted" style={ { marginTop: 12 } }>{ __( 'Amounts are fixed from sign-up; changing the product’s price doesn’t change existing subscriptions.', 'zestcart' ) }</p>
					</Card>

					<Card title={ __( 'Payments', 'zestcart' ) } padded={ false }>
						{ sub.orders.length === 0 ? (
							<div style={ { padding: 20 } } className="zc-muted">{ __( 'No orders yet.', 'zestcart' ) }</div>
						) : (
							<DataTable
								columns={ [
									{ key: 'number', label: __( 'Order', 'zestcart' ), render: ( o ) => <a href={ `${ window.zestcart.urls.orders }&id=${ o.id }` }>#{ o.number }</a> },
									{ key: 'role', label: '', render: ( o ) => ( { parent: __( 'First order', 'zestcart' ), switch: __( 'Plan change', 'zestcart' ) }[ o.role ] || __( 'Renewal', 'zestcart' ) ) },
									{ key: 'created_at', label: __( 'Date', 'zestcart' ), render: ( o ) => fmtDate( o.created_at ) },
									{ key: 'status', label: __( 'Status', 'zestcart' ), render: ( o ) => <Badge tone={ ORDER_TONES[ o.status ] }>{ ORDER_LABELS[ o.status ] || o.status }</Badge> },
									{ key: 'total', label: __( 'Total', 'zestcart' ), align: 'right', render: ( o ) => formatMoney( o.total, o.currency ) },
								] }
								rows={ sub.orders }
							/>
						) }
					</Card>

					<Card title={ __( 'Timeline', 'zestcart' ) }>
						<ol className="zc-timeline">
							{ sub.notes.map( ( n ) => (
								<li key={ n.id }>
									<span className="zc-timeline__dot" />
									<div>
										<p className="zc-timeline__text">{ n.note }</p>
										<p className="zc-timeline__meta">{ n.author } · { timeAgo( n.created_at ) }</p>
									</div>
								</li>
							) ) }
						</ol>
					</Card>
				</div>

				<aside className="zc-editor__side">
					<Card title={ __( 'Schedule', 'zestcart' ) }>
						<dl className="zc-totals zc-totals--plain">
							<div><dt>{ __( 'Started', 'zestcart' ) }</dt><dd>{ fmtDate( sub.created_at ) }</dd></div>
							{ sub.trial_end_at && <div><dt>{ __( 'Trial ends', 'zestcart' ) }</dt><dd>{ fmtDate( sub.trial_end_at ) }</dd></div> }
							<div><dt>{ sub.cancel_at_period_end ? __( 'Cancels on', 'zestcart' ) : __( 'Next payment', 'zestcart' ) }</dt><dd>{ fmtDate( sub.next_payment_at ) }</dd></div>
							{ sub.end_at && <div><dt>{ __( 'Ends', 'zestcart' ) }</dt><dd>{ fmtDate( sub.end_at ) }</dd></div> }
							<div><dt>{ __( 'Payments made', 'zestcart' ) }</dt><dd>{ sub.payments }{ sub.plan.length ? ` of ${ sub.plan.length }` : '' }</dd></div>
							<div><dt>{ __( 'Pays with', 'zestcart' ) }</dt><dd>{ sub.card ? sprintf( /* translators: %s: sub.card */ __( '%s (automatic)', 'zestcart' ), sub.card ) : __( 'Payment link by email', 'zestcart' ) }</dd></div>
							{ sub.retry_at && sub.status === 'on-hold' && <div><dt>{ __( 'Next card retry', 'zestcart' ) }</dt><dd>{ fmtDate( sub.retry_at ) }</dd></div> }
							{ sub.cancelled_at && <div><dt>{ __( 'Ended', 'zestcart' ) }</dt><dd>{ fmtDate( sub.cancelled_at ) }</dd></div> }
						</dl>
						{ [ 'active', 'paused' ].includes( sub.status ) && (
							<div className="zc-row" style={ { marginTop: 12 } }>
								<Button size="sm" variant="secondary" onClick={ () => setDateOpen( true ) }>{ __( 'Change date', 'zestcart' ) }</Button>
								{ sub.status === 'active' && <Button size="sm" variant="ghost" busy={ busy === 'renew-now' } onClick={ () => run( 'renew-now', {}, __( 'Renewal order created', 'zestcart' ) ) }>{ __( 'Renew now', 'zestcart' ) }</Button> }
							</div>
						) }
						{ sub.switch_options?.length > 0 && (
							<div style={ { marginTop: 12, maxWidth: 420 } }>
								<Select
									label={ __( 'Change plan', 'zestcart' ) }
									value=""
									disabled={ busy === 'switch' }
									onChange={ ( v ) => v && switchPlan( v ) }
									help={ __( 'The new price applies from the next payment, with the difference for the rest of this period added or taken off.', 'zestcart' ) }
									options={ [ { value: '', label: __( 'Choose a plan…', 'zestcart' ) }, ...sub.switch_options.map( ( o ) => ( { value: String( o.variant_id ), label: `${ o.label } — ${ formatMoney( o.price, sub.currency ) }${ o.adjustment ? ` (${ o.adjustment > 0 ? '+' : '−' }${ formatMoney( Math.abs( o.adjustment ), sub.currency ) })` : '' }` } ) ) ] }
								/>
							</div>
						) }
					</Card>
					<Card title={ __( 'Customer', 'zestcart' ) }>
						<p style={ { margin: 0 } }>
							{ sub.customer_id ? <a href={ `${ window.zestcart.urls.customers }&id=${ sub.customer_id }` }>{ `${ sub.billing.first_name || '' } ${ sub.billing.last_name || '' }`.trim() || sub.email }</a> : sub.email }
						</p>
						<p className="zc-muted" style={ { margin: '4px 0 0' } }>{ sub.email }</p>
						{ sub.shipping && (
							<p className="zc-muted" style={ { margin: '12px 0 0' } }>
								{ sprintf( /* translators: %s: address. */ __( 'Delivers to %s', 'zestcart' ), [ sub.shipping.line1, sub.shipping.city, sub.shipping.postcode, sub.shipping.country ].filter( Boolean ).join( ', ' ) ) }
							</p>
						) }
					</Card>
				</aside>
			</div>

			<Modal open={ dateOpen } title={ __( 'Change the next payment date', 'zestcart' ) } onClose={ () => setDateOpen( false ) } footer={ <><Button variant="ghost" onClick={ () => setDateOpen( false ) }>{ __( 'Close', 'zestcart' ) }</Button><Button variant="primary" busy={ busy === 'next-payment' } disabled={ ! date } onClick={ () => run( 'next-payment', { date }, __( 'Date changed', 'zestcart' ) ) }>{ __( 'Save date', 'zestcart' ) }</Button></> }>
				<TextInput label={ __( 'Next payment', 'zestcart' ) } type="date" value={ date } onChange={ setDate } help={ __( 'Later payments follow on from this date.', 'zestcart' ) } />
			</Modal>
			<Modal
				open={ confirm === 'cancel' }
				title={ __( 'Cancel this subscription?', 'zestcart' ) }
				onClose={ () => setConfirm( null ) }
				footer={
					<>
						<Button variant="ghost" onClick={ () => setConfirm( null ) }>{ __( 'Keep it', 'zestcart' ) }</Button>
						{ sub.status === 'active' && ! sub.cancel_at_period_end && sub.next_payment_at && <Button busy={ busy === 'cancel-at-period-end' } onClick={ () => run( 'cancel-at-period-end', {}, __( 'Will cancel at the end of the period', 'zestcart' ) ) }>{ sprintf( /* translators: %s: date. */ __( 'At period end (%s)', 'zestcart' ), fmtDate( sub.next_payment_at ) ) }</Button> }
						<Button variant="danger" busy={ busy === 'cancel' } onClick={ () => run( 'cancel', {}, __( 'Cancelled', 'zestcart' ) ) }>{ __( 'Cancel now', 'zestcart' ) }</Button>
					</>
				}
			>
				<p>{ __( 'No more payments will be taken. The customer gets an email. A renewal order still waiting for payment is cancelled too.', 'zestcart' ) }</p>
			</Modal>
		</>
	);
}

export default function Subscriptions( { route } ) {
	return route.view === 'edit' ? <SubscriptionDetail key={ route.id } id={ route.id } /> : <SubscriptionList />;
}
