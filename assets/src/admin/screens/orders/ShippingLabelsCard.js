/**
 * Order sidebar: buy a shipping label from a courier add-on (FedEx, UPS…), download it,
 * or cancel it. Shown only when a courier that creates labels is set up. Creating a label
 * adds its tracking number as a shipment, which emails the customer (unless unticked).
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api, formatDateTime, formatMoney } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

export default function ShippingLabelsCard( { order, onChange } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ open, setOpen ] = useState( false );
	const [ method, setMethod ] = useState( 0 );
	const [ service, setService ] = useState( '' );
	const [ parcels, setParcels ] = useState( [] );
	const [ notify, setNotify ] = useState( true );
	const [ busy, setBusy ] = useState( null );

	const load = () => api( `/orders/${ order.id }/shipping-labels` ).then( setData ).catch( () => setData( { options: [], labels: [] } ) );
	// eslint-disable-next-line react-hooks/exhaustive-deps
	useEffect( () => { load(); }, [ order.id ] );

	const pick = ( option ) => {
		if ( ! option ) {
			return;
		}
		setMethod( option.method_id );
		setService( option.service );
		setParcels( ( option.parcels || [] ).map( ( p ) => ( { weight: String( p.weight ), dimensions: p.dimensions.map( String ), box: p.box } ) ) );
	};

	if ( ! data || ( ! data.options.length && ! data.labels.length ) ) {
		return null;
	}
	const option = data.options.find( ( o ) => o.method_id === method ) || data.options[ 0 ];

	const start = () => {
		pick( data.options[ 0 ] );
		setOpen( true );
	};

	const create = async () => {
		setBusy( 'create' );
		try {
			const labels = await api( `/orders/${ order.id }/shipping-labels`, {
				method: 'POST',
				data: {
					method_id: option.method_id,
					service,
					notify,
					parcels: parcels.map( ( p ) => ( { weight: parseFloat( p.weight ) || 0, dimensions: p.dimensions.map( ( d ) => parseFloat( d ) || 0 ) } ) ),
				},
			} );
			setData( { ...data, labels } );
			setOpen( false );
			toast( { title: notify ? __( 'Label created and customer emailed', 'zestcart' ) : __( 'Label created', 'zestcart' ) } );
			onChange( await api( `/orders/${ order.id }` ) );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t create the label', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( null );
	};

	const voidLabel = async ( l ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: tracking number. */ __( 'Cancel label %s with the courier? Its tracking number is removed from the order.', 'zestcart' ), l.tracking ) ) ) {
			return;
		}
		setBusy( l.id );
		try {
			const labels = await api( `/orders/${ order.id }/shipping-labels/${ l.id }`, { method: 'DELETE' } );
			setData( { ...data, labels } );
			onChange( await api( `/orders/${ order.id }` ) );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t cancel the label', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( null );
	};

	const setParcel = ( i, key, value, d ) => setParcels( ( prev ) => prev.map( ( p, n ) => {
		if ( n !== i ) {
			return p;
		}
		if ( key === 'dimensions' ) {
			const dims = [ ...p.dimensions ];
			dims[ d ] = value;
			return { ...p, dimensions: dims };
		}
		return { ...p, [ key ]: value };
	} ) );

	return (
		<Card title={ __( 'Shipping label', 'zestcart' ) } description={ data.labels.length ? undefined : __( 'Buy the courier’s label here. Its tracking number is added to the order.', 'zestcart' ) }>
			<div className="zc-stack">
				{ data.labels.map( ( l ) => (
					<div key={ l.id } className="zc-doc-row">
						<span>
							{ /* Most services already start with the courier's name ("UPS Ground"). */ }
							<strong>{ l.service && l.service.indexOf( l.carrier ) === 0 ? l.service : [ l.carrier, l.service ].filter( Boolean ).join( ' ' ) }</strong>
							<span>
								{ l.voided ? <s>{ l.tracking }</s> : l.tracking }
								{ l.voided && <> · { __( 'Cancelled', 'zestcart' ) }</> }
							</span>
							<span className="zc-muted zc-small">
								{ formatDateTime( l.created_at ) }
								{ l.cost !== null && l.currency && <> · { formatMoney( l.cost, l.currency ) }</> }
							</span>
						</span>
						{ ! l.voided && (
							<div className="zc-row">
								{ l.files.map( ( url, i ) => (
									<Button key={ url } size="sm" href={ url } target="_blank" icon="download">
										{ l.files.length > 1 ? sprintf( /* translators: %d: label file number. */ __( 'Label %d', 'zestcart' ), i + 1 ) : __( 'Label', 'zestcart' ) }
									</Button>
								) ) }
								<Button variant="ghost" size="sm" icon="delete" busy={ busy === l.id } aria-label={ sprintf( /* translators: %s: tracking number. */ __( 'Cancel label %s', 'zestcart' ), l.tracking ) } onClick={ () => voidLabel( l ) } />
							</div>
						) }
					</div>
				) ) }
				{ open && option ? (
					<form
						className="zc-stack"
						onSubmit={ ( e ) => {
							e.preventDefault();
							create();
						} }
					>
						{ data.options.length > 1 && (
							<Select
								label={ __( 'Courier', 'zestcart' ) }
								value={ String( option.method_id ) }
								onChange={ ( v ) => pick( data.options.find( ( o ) => String( o.method_id ) === v ) ) }
								options={ data.options.map( ( o ) => ( { value: String( o.method_id ), label: o.title } ) ) }
							/>
						) }
						<Select
							label={ __( 'Service', 'zestcart' ) }
							value={ service }
							onChange={ setService }
							options={ Object.entries( option.services ).map( ( [ value, label ] ) => ( { value, label } ) ) }
						/>
						{ parcels.map( ( p, i ) => (
							<fieldset key={ i } className="zc-stack zc-fieldset">
								<legend className="zc-small">
									{ p.box
										? sprintf( /* translators: 1: parcel number, 2: box name. */ __( 'Parcel %1$d · %2$s', 'zestcart' ), i + 1, p.box )
										: sprintf( /* translators: %d: parcel number. */ __( 'Parcel %d', 'zestcart' ), i + 1 ) }
								</legend>
								<TextInput
									/* translators: %s: weight unit. */
									label={ sprintf( __( 'Weight (%s)', 'zestcart' ), data.weight_unit ) }
									type="number"
									step="any"
									min="0"
									value={ p.weight }
									onChange={ ( v ) => setParcel( i, 'weight', v ) }
								/>
								<div className="zc-row">
									{ [ __( 'Length', 'zestcart' ), __( 'Width', 'zestcart' ), __( 'Height', 'zestcart' ) ].map( ( name, d ) => (
										<TextInput
											key={ name }
											label={ `${ name } (${ data.dim_unit })` }
											type="number"
											step="any"
											min="0"
											value={ p.dimensions[ d ] }
											onChange={ ( v ) => setParcel( i, 'dimensions', v, d ) }
										/>
									) ) }
								</div>
							</fieldset>
						) ) }
						<Toggle label={ __( 'Email the customer the tracking number', 'zestcart' ) } checked={ notify } onChange={ setNotify } />
						<div className="zc-row">
							<Button variant="ghost" size="sm" onClick={ () => setOpen( false ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
							<Button variant="primary" size="sm" type="submit" busy={ busy === 'create' } disabled={ ! service || ! parcels.length }>{ __( 'Buy label', 'zestcart' ) }</Button>
						</div>
					</form>
				) : (
					data.options.length > 0 && (
						<div>
							<Button size="sm" icon="plus" onClick={ start }>{ data.labels.length ? __( 'Create another label', 'zestcart' ) : __( 'Create label', 'zestcart' ) }</Button>
						</div>
					)
				) }
			</div>
		</Card>
	);
}
