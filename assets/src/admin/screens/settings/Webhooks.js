/**
 * Settings → Webhooks: send signed JSON to another system's URL when something happens in the
 * store (an order is paid, stock runs low…). Each webhook has its own secret, a test button and
 * a log of its deliveries, with failed ones retried for about 15 hours.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Modal, Pagination, TextInput, Toggle, useToast } from '../../../ui';
import { api, timeAgo, formatDateTime } from '../../api';
import './webhooks.css';
import { __, _n, sprintf } from '@wordpress/i18n';

const GROUPS = [
	{
		label: __( 'Orders', 'zestcart' ),
		topics: [
			[ 'order.created', __( 'Order placed', 'zestcart' ) ],
			[ 'order.paid', __( 'Order paid', 'zestcart' ) ],
			[ 'order.status_changed', __( 'Order status changed', 'zestcart' ) ],
			[ 'order.refunded', __( 'Order refunded', 'zestcart' ) ],
			[ 'order.shipped', __( 'Order shipped', 'zestcart' ) ],
		],
	},
	{
		label: __( 'Products and stock', 'zestcart' ),
		topics: [
			[ 'product.saved', __( 'Product created or updated', 'zestcart' ) ],
			[ 'product.deleted', __( 'Product deleted', 'zestcart' ) ],
			[ 'stock.low', __( 'Stock running low', 'zestcart' ) ],
			[ 'stock.out', __( 'Out of stock', 'zestcart' ) ],
		],
	},
	{
		label: __( 'Customers and subscriptions', 'zestcart' ),
		topics: [
			[ 'customer.registered', __( 'Customer signed up', 'zestcart' ) ],
			[ 'subscription.activated', __( 'Subscription started', 'zestcart' ) ],
			[ 'subscription.renewed', __( 'Subscription renewed', 'zestcart' ) ],
			[ 'subscription.ended', __( 'Subscription ended', 'zestcart' ) ],
		],
	},
];
const TOPIC_LABEL = Object.fromEntries( GROUPS.flatMap( ( g ) => g.topics ) );
TOPIC_LABEL.ping = __( 'Test', 'zestcart' );

const BLANK = { name: '', url: 'https://', topics: [ 'order.paid' ], enabled: true };

function copy( text, toast ) {
	window.navigator.clipboard?.writeText( text ).then(
		() => toast( { title: __( 'Copied', 'zestcart' ) } ),
		() => toast( { title: __( 'Couldn’t copy. Select the text and copy it yourself.', 'zestcart' ), tone: 'danger' } )
	);
}

function WebhookForm( { hook, onClose, onSaved } ) {
	const toast = useToast();
	const isNew = ! hook.id;
	const [ values, setValues ] = useState( { ...BLANK, ...hook } );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ reveal, setReveal ] = useState( !! hook.fresh );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
	const toggleTopic = ( t, on ) => set( 'topics' )( on ? [ ...values.topics, t ] : values.topics.filter( ( x ) => x !== t ) );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const data = { name: values.name, url: values.url, topics: values.topics, enabled: values.enabled };
			const res = await api( isNew ? '/webhook-endpoints' : `/webhook-endpoints/${ hook.id }`, { method: isNew ? 'POST' : 'PUT', data } );
			toast( { title: isNew ? __( 'Webhook added', 'zestcart' ) : __( 'Webhook saved', 'zestcart' ) } );
			onSaved( res, isNew );
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			if ( ! e.data?.fields ) {
				toast( { title: __( 'Couldn’t save the webhook', 'zestcart' ), body: e.message, tone: 'danger' } );
			}
		}
		setBusy( false );
	};

	const roll = async () => {
		if ( ! window.confirm( __( 'Make a new secret? The old one stops working straight away, so update the receiving system too.', 'zestcart' ) ) ) { // eslint-disable-line no-alert
			return;
		}
		try {
			const res = await api( `/webhook-endpoints/${ hook.id }/secret`, { method: 'POST' } );
			setValues( ( prev ) => ( { ...prev, secret: res.secret } ) );
			setReveal( true );
			toast( { title: __( 'New secret made', 'zestcart' ) } );
			onSaved( res, false, true );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t make a new secret', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
	};

	return (
		<Modal
			open
			title={ isNew ? __( 'Add webhook', 'zestcart' ) : sprintf( /* translators: %s: webhook name. */ __( 'Edit %s', 'zestcart' ), hook.name ) }
			onClose={ onClose }
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } disabled={ busy } onClick={ save }>{ isNew ? __( 'Add webhook', 'zestcart' ) : __( 'Save', 'zestcart' ) }</Button>
				</>
			}
		>
			<form
				className="zc-stack"
				onSubmit={ ( e ) => {
					e.preventDefault();
					save();
				} }
			>
				<TextInput label={ __( 'Name', 'zestcart' ) } required autoFocus value={ values.name } onChange={ set( 'name' ) } error={ errors.name } placeholder={ __( 'e.g. Accounting', 'zestcart' ) } />
				<TextInput
					label={ __( 'Delivery URL', 'zestcart' ) }
					required
					type="url"
					value={ values.url }
					onChange={ set( 'url' ) }
					error={ errors.url }
					help={ __( 'Where to send events. It must start with https:// and be reachable from the internet.', 'zestcart' ) }
				/>
				<fieldset className="zc-webhook-topics">
					<legend className="zc-field__label">{ __( 'Events', 'zestcart' ) }</legend>
					{ GROUPS.map( ( g ) => (
						<div key={ g.label } className="zc-webhook-topics__group">
							<span className="zc-muted zc-small">{ g.label }</span>
							{ g.topics.map( ( [ t, label ] ) => (
								<label key={ t } className="zc-webhook-check">
									<input type="checkbox" checked={ values.topics.includes( t ) } onChange={ ( e ) => toggleTopic( t, e.target.checked ) } />
									<span>{ label }</span>
									<code className="zc-muted zc-small">{ t }</code>
								</label>
							) ) }
						</div>
					) ) }
					{ errors.topics && <span className="zc-field__error">{ errors.topics }</span> }
				</fieldset>
				<Toggle label={ __( 'Active', 'zestcart' ) } help={ __( 'When off, nothing is sent and nothing is queued.', 'zestcart' ) } checked={ values.enabled } onChange={ set( 'enabled' ) } />
				{ ! isNew && (
					<div className="zc-webhook-stack">
						<span className="zc-field__label">{ __( 'Signing secret', 'zestcart' ) }</span>
						<div className="zc-row">
							<code className="zc-webhook-secret">{ reveal ? values.secret : '••••••••••••••••••••••' }</code>
							<Button size="sm" variant="ghost" onClick={ () => setReveal( ! reveal ) }>{ reveal ? __( 'Hide', 'zestcart' ) : __( 'Show', 'zestcart' ) }</Button>
							<Button size="sm" variant="ghost" onClick={ () => copy( values.secret, toast ) }>{ __( 'Copy', 'zestcart' ) }</Button>
							<Button size="sm" variant="ghost" onClick={ roll }>{ __( 'New secret', 'zestcart' ) }</Button>
						</div>
						<p className="zc-muted zc-small">{ __( 'The receiving system uses it to check each request really came from your store (the X-ZestCart-Signature header).', 'zestcart' ) }</p>
					</div>
				) }
				<button type="submit" hidden />
			</form>
		</Modal>
	);
}

function StatusBadge( { status, code } ) {
	if ( status === 'delivered' ) {
		return <Badge tone="success">{ code ? sprintf( /* translators: %s: HTTP status code, e.g. 200. */ __( 'Delivered · %s', 'zestcart' ), code ) : __( 'Delivered', 'zestcart' ) }</Badge>;
	}
	if ( status === 'pending' ) {
		return <Badge tone="info">{ __( 'Waiting to retry', 'zestcart' ) }</Badge>;
	}
	return <Badge tone="danger">{ code ? sprintf( /* translators: %s: HTTP status code, e.g. 500. */ __( 'Failed · %s', 'zestcart' ), code ) : __( 'Failed', 'zestcart' ) }</Badge>;
}

function Deliveries( { hook, onClose } ) {
	const toast = useToast();
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ open, setOpen ] = useState( null );
	const load = () => api( `/webhook-endpoints/${ hook.id }/deliveries?page=${ page }` ).then( setData ).catch( () => setData( { items: [], total: 0 } ) );
	useEffect( () => {
		load();
	}, [ page ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const resend = async ( d ) => {
		try {
			await api( `/webhook-endpoints/deliveries/${ d.id }/retry`, { method: 'POST' } );
			toast( { title: __( 'Queued to send again', 'zestcart' ) } );
			load();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t queue it', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
	};

	return (
		<Modal open size="lg" title={ sprintf( /* translators: %s: webhook name. */ __( 'Deliveries: %s', 'zestcart' ), hook.name ) } onClose={ onClose } footer={ <Button variant="ghost" onClick={ onClose }>{ __( 'Close', 'zestcart' ) }</Button> }>
			{ data && data.items.length === 0 && <EmptyState icon="external" title={ __( 'Nothing sent yet', 'zestcart' ) }>{ __( 'Deliveries show here once one of its events happens. They’re kept for 30 days.', 'zestcart' ) }</EmptyState> }
			<ul className="zc-webhook-log">
				{ ( data?.items || [] ).map( ( d ) => (
					<li key={ d.id }>
						<div className="zc-webhook-log__row">
							<StatusBadge status={ d.status } code={ d.response_code } />
							<span><strong>{ TOPIC_LABEL[ d.topic ] || d.topic }</strong> <code className="zc-muted zc-small">{ d.topic }</code></span>
							<span className="zc-muted zc-small" title={ formatDateTime( d.created_at ) }>{ timeAgo( d.created_at ) }</span>
							<span className="zc-muted zc-small">{ sprintf( /* translators: %s: number of attempts. */ _n( '%s attempt', '%s attempts', d.attempts, 'zestcart' ), d.attempts ) }{ d.duration_ms ? ` · ${ d.duration_ms } ms` : '' }</span>
							<span className="zc-row">
								<Button size="sm" variant="ghost" onClick={ () => setOpen( open === d.id ? null : d.id ) }>{ open === d.id ? __( 'Hide', 'zestcart' ) : __( 'Details', 'zestcart' ) }</Button>
								{ d.status !== 'pending' && <Button size="sm" variant="ghost" onClick={ () => resend( d ) }>{ __( 'Resend', 'zestcart' ) }</Button> }
							</span>
						</div>
						{ d.next_attempt && <p className="zc-muted zc-small">{ sprintf( /* translators: %s: date and time. */ __( 'Next try: %s', 'zestcart' ), formatDateTime( d.next_attempt ) ) }</p> }
						{ open === d.id && (
							<div className="zc-webhook-stack">
								<span className="zc-field__label">{ __( 'Sent', 'zestcart' ) }</span>
								<pre className="zc-webhook-code">{ JSON.stringify( d.payload, null, 2 ) }</pre>
								<span className="zc-field__label">{ __( 'Response', 'zestcart' ) }</span>
								<pre className="zc-webhook-code">{ d.response || __( '(empty)', 'zestcart' ) }</pre>
							</div>
						) }
					</li>
				) ) }
			</ul>
			<Pagination page={ page } perPage={ 20 } total={ data?.total || 0 } onChange={ setPage } />
		</Modal>
	);
}

export default function Webhooks() {
	const toast = useToast();
	const [ list, setList ] = useState( null );
	const [ editing, setEditing ] = useState( null );
	const [ log, setLog ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const [ testing, setTesting ] = useState( null );

	const load = () => api( '/webhook-endpoints' ).then( setList ).catch( () => setList( [] ) );
	useEffect( () => {
		load();
	}, [] );

	const test = async ( w ) => {
		setTesting( w.id );
		try {
			const r = await api( `/webhook-endpoints/${ w.id }/test`, { method: 'POST' } );
			if ( r.ok ) {
				toast( { title: sprintf( /* translators: 1: HTTP status code, 2: milliseconds. */ __( 'Test delivered: %1$s in %2$s ms', 'zestcart' ), r.code, r.ms ) } );
			} else {
				toast( { title: __( 'The test didn’t get through', 'zestcart' ), body: r.error || sprintf( /* translators: %s: HTTP status code. */ __( 'The URL answered with status %s.', 'zestcart' ), r.code ), tone: 'danger' } );
			}
		} catch ( e ) {
			toast( { title: __( 'The test didn’t get through', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setTesting( null );
	};

	const remove = async () => {
		try {
			await api( `/webhook-endpoints/${ removing.id }`, { method: 'DELETE' } );
			toast( { title: sprintf( /* translators: %s: webhook name. */ __( 'Deleted %s', 'zestcart' ), removing.name ) } );
			setRemoving( null );
			load();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete the webhook', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
	};

	return (
		<Card
			id="webhooks"
			title={ __( 'Webhooks', 'zestcart' ) }
			description={ __( 'Tell other systems, like accounting, a warehouse or Zapier, when something happens in your store. Each event is sent as signed JSON to their URL.', 'zestcart' ) }
			actions={ <Button variant="primary" size="sm" icon="plus" onClick={ () => setEditing( BLANK ) }>{ __( 'Add webhook', 'zestcart' ) }</Button> }
		>
			{ list && list.length === 0 && (
				<EmptyState icon="external" title={ __( 'No webhooks yet', 'zestcart' ) }>
					{ __( 'Add one with the URL the other system gives you and the events it wants.', 'zestcart' ) }
				</EmptyState>
			) }
			<ul className="zc-webhooks">
				{ ( list || [] ).map( ( w ) => (
					<li key={ w.id } className="zc-webhooks__item">
						<div className="zc-webhooks__main">
							<div className="zc-row">
								<strong>{ w.name }</strong>
								{ w.enabled ? <Badge tone="success">{ __( 'Active', 'zestcart' ) }</Badge> : <Badge tone={ w.disabled === 'failing' ? 'danger' : 'neutral' }>{ w.disabled === 'failing' ? __( 'Turned off: kept failing', 'zestcart' ) : __( 'Off', 'zestcart' ) }</Badge> }
							</div>
							<code className="zc-muted zc-small zc-webhooks__url">{ w.url }</code>
							<span className="zc-muted zc-small">
								{ sprintf( /* translators: %s: number of events. */ _n( '%s event', '%s events', w.topics.length, 'zestcart' ), w.topics.length ) }
								{ w.last && (
									<>
										{ ' · ' }
										{ w.last.status === 'delivered'
											? sprintf( /* translators: %s: time ago, e.g. 5 minutes ago. */ __( 'Last delivered %s', 'zestcart' ), timeAgo( w.last.at ) )
											: sprintf( /* translators: %s: time ago, e.g. 5 minutes ago. */ __( 'Last delivery failed %s', 'zestcart' ), timeAgo( w.last.at ) ) }
									</>
								) }
							</span>
						</div>
						<div className="zc-row">
							<Button size="sm" variant="ghost" busy={ testing === w.id } disabled={ testing === w.id } onClick={ () => test( w ) }>{ __( 'Send test', 'zestcart' ) }</Button>
							<Button size="sm" variant="ghost" onClick={ () => setLog( w ) }>{ __( 'Deliveries', 'zestcart' ) }</Button>
							<Button size="sm" variant="ghost" icon="edit" aria-label={ sprintf( /* translators: %s: webhook name. */ __( 'Edit %s', 'zestcart' ), w.name ) } onClick={ () => setEditing( w ) } />
							<Button size="sm" variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: webhook name. */ __( 'Delete %s', 'zestcart' ), w.name ) } onClick={ () => setRemoving( w ) } />
						</div>
					</li>
				) ) }
			</ul>
			<p className="zc-muted zc-small">{ __( 'Failed deliveries are tried again after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours. A webhook that keeps failing is turned off.', 'zestcart' ) }</p>

			{ editing && (
				<WebhookForm
					key={ editing.id || 'new' }
					hook={ editing }
					onClose={ () => setEditing( null ) }
					onSaved={ ( res, isNew, stay ) => {
						load();
						if ( isNew ) {
							setEditing( { ...res, fresh: true } ); // Show the new secret straight away.
						} else if ( ! stay ) {
							setEditing( null );
						}
					} }
				/>
			) }
			{ log && <Deliveries hook={ log } onClose={ () => setLog( null ) } /> }
			<Modal
				open={ !! removing }
				size="sm"
				title={ removing ? sprintf( /* translators: %s: webhook name. */ __( 'Delete %s?', 'zestcart' ), removing.name ) : '' }
				onClose={ () => setRemoving( null ) }
				footer={
					<>
						<Button variant="ghost" onClick={ () => setRemoving( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" onClick={ remove }>{ __( 'Delete webhook', 'zestcart' ) }</Button>
					</>
				}
			>
				<p>{ __( 'Nothing more is sent to it, and its delivery log is deleted.', 'zestcart' ) }</p>
			</Modal>
		</Card>
	);
}
