/**
 * Order sidebar: shipments with their tracking links, and a form to add one. Adding a
 * shipment emails the customer (unless unticked) and doesn't change the order's status.
 */
import { useState } from '@wordpress/element';
import { Button, Card, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api, formatDateTime } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

const BLANK = { carrier: '', carrier_name: '', number: '', url: '', notify: true };

export default function ShipmentsCard( { order, onChange } ) {
	const toast = useToast();
	const list = order.shipments || [];
	const [ adding, setAdding ] = useState( false );
	const [ values, setValues ] = useState( BLANK );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( null );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );

	const add = async () => {
		setBusy( 'add' );
		setErrors( {} );
		try {
			onChange( await api( `/orders/${ order.id }/shipments`, { method: 'POST', data: values } ) );
			toast( { title: values.notify ? __( 'Shipment added and customer emailed', 'zestcart' ) : __( 'Shipment added', 'zestcart' ) } );
			setValues( BLANK );
			setAdding( false );
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			if ( ! e.data?.fields ) {
				toast( { title: __( 'Couldn’t add the shipment', 'zestcart' ), body: e.message, tone: 'danger' } );
			}
		}
		setBusy( null );
	};

	const remove = async ( s ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: tracking number. */ __( 'Remove tracking number %s? The customer isn’t told.', 'zestcart' ), s.number ) ) ) {
			return;
		}
		setBusy( s.id );
		try {
			onChange( await api( `/orders/${ order.id }/shipments/${ s.id }`, { method: 'DELETE' } ) );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t remove the shipment', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( null );
	};

	const carriers = Object.entries( order.carriers || {} ).map( ( [ value, label ] ) => ( { value, label } ) );

	return (
		<Card title={ __( 'Shipment', 'zestcart' ) } description={ list.length ? undefined : __( 'Add the tracking number when you send the order. The customer gets an email with a Track button.', 'zestcart' ) }>
			<div className="zc-stack">
				{ list.map( ( s ) => (
					<div key={ s.id } className="zc-doc-row">
						<span>
							<strong>{ s.carrier_name }</strong>
							<br />
							{ s.url ? <a href={ s.url } target="_blank" rel="noopener noreferrer">{ s.number }</a> : s.number }
							<br />
							<span className="zc-muted zc-small">{ formatDateTime( s.shipped_at ) }</span>
						</span>
						<Button variant="ghost" size="sm" icon="delete" busy={ busy === s.id } aria-label={ sprintf( /* translators: %s: tracking number. */ __( 'Remove %s', 'zestcart' ), s.number ) } onClick={ () => remove( s ) } />
					</div>
				) ) }
				{ adding ? (
					<form
						className="zc-stack"
						onSubmit={ ( e ) => {
							e.preventDefault();
							add();
						} }
					>
						<Select
							label={ __( 'Carrier', 'zestcart' ) }
							value={ values.carrier }
							onChange={ set( 'carrier' ) }
							error={ errors.carrier }
							options={ [ { value: '', label: __( 'Choose…', 'zestcart' ) }, ...carriers, { value: 'other', label: __( 'Other', 'zestcart' ) } ] }
						/>
						{ values.carrier === 'other' && (
							<>
								<TextInput label={ __( 'Carrier name', 'zestcart' ) } value={ values.carrier_name } onChange={ set( 'carrier_name' ) } error={ errors.carrier_name } />
								<TextInput label={ __( 'Tracking link (optional)', 'zestcart' ) } type="url" placeholder="https://" value={ values.url } onChange={ set( 'url' ) } error={ errors.url } />
							</>
						) }
						<TextInput label={ __( 'Tracking number', 'zestcart' ) } value={ values.number } onChange={ set( 'number' ) } error={ errors.number } />
						<Toggle label={ __( 'Email the customer', 'zestcart' ) } checked={ values.notify } onChange={ set( 'notify' ) } />
						<div className="zc-row">
							<Button variant="ghost" size="sm" onClick={ () => { setAdding( false ); setErrors( {} ); } }>{ __( 'Cancel', 'zestcart' ) }</Button>
							<Button variant="primary" size="sm" type="submit" busy={ busy === 'add' }>{ __( 'Add shipment', 'zestcart' ) }</Button>
						</div>
					</form>
				) : (
					<div>
						<Button size="sm" icon="plus" onClick={ () => setAdding( true ) }>{ list.length ? __( 'Add another shipment', 'zestcart' ) : __( 'Add tracking', 'zestcart' ) }</Button>
					</div>
				) }
			</div>
		</Card>
	);
}
