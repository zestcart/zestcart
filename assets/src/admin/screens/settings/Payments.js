/**
 * Settings → Payments. Every gateway, built in or from an add-on, is drawn
 * from the fields it declares.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, SchemaField, useToast } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

function GatewayCard( { gateway, onSaved } ) {
	const toast = useToast();
	const [ open, setOpen ] = useState( false );
	const [ values, setValues ] = useState( gateway.values );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => setValues( gateway.values ), [ gateway ] );

	const dirty = JSON.stringify( values ) !== JSON.stringify( gateway.values );

	const save = async ( patch = values ) => {
		setBusy( true );
		setErrors( {} );
		try {
			const updated = await api( `/payment-gateways/${ gateway.id }`, { method: 'POST', data: patch } );
			onSaved( updated );
			toast( { title: `${ updated.title } saved` } );
			return true;
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			setOpen( true );
			toast( { title: sprintf( /* translators: %s: gateway.title */ __( 'Couldn’t save %s', 'zestcart' ), gateway.title ), body: e.message, tone: 'danger' } );
			return false;
		} finally {
			setBusy( false );
		}
	};

	const status = gateway.enabled ? (
		<Badge tone="success">{ __( 'On', 'zestcart' ) }</Badge>
	) : gateway.values.enabled && ! gateway.configured ? (
		<Badge tone="warning">{ __( 'Needs setup', 'zestcart' ) }</Badge>
	) : (
		<Badge tone="neutral">{ __( 'Off', 'zestcart' ) }</Badge>
	);

	return (
		<section className={ `zc-gateway ${ open ? 'is-open' : '' }` } id={ `zc-set-gateway-${ gateway.id }` }>
			<header className="zc-gateway__head">
				<span className="zc-gateway__icon">
					<Icon name={ gateway.builtin ? 'payments' : 'market' } size={ 18 } />
				</span>
				<div className="zc-gateway__title">
					<strong>{ gateway.title }</strong>
					<span>{ gateway.description }</span>
				</div>
				<div className="zc-gateway__tags">
					{ ! gateway.builtin && <Badge tone="brand" dot={ false }>{ __( 'Add-on', 'zestcart' ) }</Badge> }
					{ gateway.supports.includes( 'refunds' ) && <Badge tone="neutral" dot={ false }>{ __( 'Refunds', 'zestcart' ) }</Badge> }
					{ gateway.enabled && gateway.test_mode && <Badge tone="warning" dot={ false }>{ __( 'Test mode', 'zestcart' ) }</Badge> }
					{ status }
				</div>
				<Button size="sm" icon={ open ? 'chevron-down' : 'settings' } onClick={ () => setOpen( ! open ) } aria-expanded={ open }>
					{ open ? __( 'Close', 'zestcart' ) : __( 'Manage', 'zestcart' ) }
				</Button>
			</header>
			{ open && (
				<div className="zc-gateway__body">
					<div className="zc-stack">
						{ gateway.fields.map( ( f ) => (
							<SchemaField
								key={ f.key }
								field={ f }
								value={ values[ f.key ] }
								saved={ values[ `${ f.key }__saved` ] }
								error={ errors[ f.key ] }
								onChange={ ( v ) => {
									setValues( ( prev ) => ( { ...prev, [ f.key ]: v } ) );
									setErrors( ( prev ) => ( { ...prev, [ f.key ]: undefined } ) );
								} }
							/>
						) ) }
						{ gateway.supports.includes( 'webhooks' ) && (
							<div className="zc-callout">
								<Icon name="info" size={ 16 } />
								<div>
									<strong>{ __( 'Webhook URL', 'zestcart' ) }</strong>
									<p>{ sprintf( /* translators: %s: payment provider name. */ __( 'Paste this into your %s dashboard so payments are confirmed even if the shopper closes the page.', 'zestcart' ), gateway.title ) }</p>
									<code>{ `${ window.zestcart.restUrl }webhooks/${ gateway.id }` }</code>
								</div>
							</div>
						) }
					</div>
					<footer className="zc-gateway__foot">
						<Button variant="ghost" disabled={ ! dirty || busy } onClick={ () => { setValues( gateway.values ); setErrors( {} ); } }>
							{ __( 'Discard', 'zestcart' ) }
						</Button>
						<Button variant="primary" disabled={ ! dirty } busy={ busy } onClick={ () => save() }>
							{ __( 'Save', 'zestcart' ) }
						</Button>
					</footer>
				</div>
			) }
		</section>
	);
}

export default function Payments() {
	const [ gateways, setGateways ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		api( '/payment-gateways' ).then( setGateways ).catch( ( e ) => setError( e.message ) );
	}, [] );

	if ( error ) {
		return <p className="zc-field__error"><Icon name="warning" size={ 14 } /> { error }</p>;
	}
	if ( ! gateways ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const anyOn = gateways.some( ( g ) => g.enabled );
	const replace = ( updated ) => {
		setGateways( ( list ) => list.map( ( g ) => ( g.id === updated.id ? updated : g ) ) );
		window.zestcart.paymentsReady = true;
	};

	return (
		<div className="zc-stack">
			{ ! anyOn && (
				<div className="zc-callout zc-callout--warning">
					<Icon name="warning" size={ 16 } />
					<div>
						<strong>{ __( 'No payment method is on', 'zestcart' ) }</strong>
						<p>{ __( 'Customers can’t check out until you turn one on.', 'zestcart' ) }</p>
					</div>
				</div>
			) }
			<div className="zc-gateways">
				{ gateways.map( ( g ) => (
					<GatewayCard key={ g.id } gateway={ g } onSaved={ replace } />
				) ) }
			</div>
			<Card padded={ false }>
				<EmptyState icon="market" title={ __( 'More ways to get paid', 'zestcart' ) }>
					{ __( 'Other gateways install as add-ons and appear here automatically, with the same settings screen.', 'zestcart' ) }
				</EmptyState>
			</Card>
		</div>
	);
}
