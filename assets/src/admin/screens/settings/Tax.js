/**
 * Settings → Tax: rate table. For each priority the most specific matching
 * row applies; priorities stack (that's how CGST + SGST vs IGST works).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Card, EmptyState, Icon, Modal, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import { __ } from '@wordpress/i18n';

const blank = () => ( { country: '', state: '', postcode: '', rate: '', name: '', tax_class: 'standard', priority: 1, compound: false, applies_to_shipping: true } );

export default function Tax() {
	const toast = useToast();
	const [ classes, setClasses ] = useState( {} );
	const [ saved, setSaved ] = useState( null );
	const [ rows, setRows ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ gst, setGst ] = useState( null ); // Store state code while the preset dialog is open.
	const [ gstin, setGstin ] = useState( null );
	const [ gstSaved, setGstSaved ] = useState( null );
	const [ gstError, setGstError ] = useState( '' );
	const [ gstBusy, setGstBusy ] = useState( false );

	const load = ( d ) => {
		const r = d.rates.map( ( { id, ...rest } ) => rest ); // eslint-disable-line no-unused-vars
		setClasses( d.classes );
		setSaved( r );
		setRows( r );
		if ( d.gst ) {
			setGstSaved( d.gst );
			setGstin( d.gst.gstin );
		}
	};
	useEffect( () => {
		api( '/tax' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load tax rates', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	const dirty = useMemo( () => rows && JSON.stringify( rows ) !== JSON.stringify( saved ), [ rows, saved ] );
	if ( ! rows ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const set = ( i, patch ) => {
		setRows( ( r ) => r.map( ( row, j ) => ( j === i ? { ...row, ...patch } : row ) ) );
		setErrors( ( e ) => Object.fromEntries( Object.entries( e ).filter( ( [ k ] ) => ! k.startsWith( `${ i }.` ) ) ) );
	};

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			load( await api( '/tax', { method: 'PUT', data: { rates: rows } } ) );
			toast( { title: __( 'Tax rates saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save tax rates', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	const saveGstin = async () => {
		setGstBusy( true );
		setGstError( '' );
		try {
			const d = await api( '/tax', { method: 'PUT', data: { gstin } } );
			setGstSaved( d.gst );
			setGstin( d.gst.gstin );
			toast( { title: d.gst.active ? __( 'GST is on', 'zestcart' ) : __( 'GSTIN saved', 'zestcart' ) } );
		} catch ( e ) {
			setGstError( e?.data?.fields?.gstin || e.message );
		} finally {
			setGstBusy( false );
		}
	};

	const addGst = () => {
		setRows( ( r ) => [
			...r,
			{ ...blank(), country: 'IN', state: gst, rate: 9, name: 'CGST', priority: 1 },
			{ ...blank(), country: 'IN', state: gst, rate: 9, name: 'SGST', priority: 2 },
			{ ...blank(), country: 'IN', rate: 18, name: 'IGST', priority: 1 },
		] );
		setGst( null );
	};

	const classOptions = Object.entries( classes ).map( ( [ value, label ] ) => ( { value, label } ) );
	const err = ( i, f ) => errors[ `${ i }.${ f }` ];

	return (
		<div className="zc-stack" style={ { paddingBottom: dirty ? 24 : 0 } }>
			<p className="zc-muted">
				{ __( 'Whether prices include tax is set under General. Rates match the delivery address (billing address for digital-only orders). For each priority the most specific row applies — postcode, then state, then country, then “any” — and priorities add up.', 'zestcart' ) }
			</p>

			{ window.zestcart.settings.store_country === 'IN' && gstSaved && (
				<Card
					id="india-gst"
					title={ __( 'India GST', 'zestcart' ) }
					description={ __( 'Only GST-registered businesses may charge GST. Enter your GSTIN and customers billed in India pay 18% GST on top: CGST + SGST in your state, IGST elsewhere in India. It shows as its own lines at checkout, on orders, invoices and renewals. Leave it empty if you aren’t registered: no GST is charged.', 'zestcart' ) }
					actions={ gstin !== gstSaved.gstin && <Button size="sm" variant="primary" busy={ gstBusy } onClick={ saveGstin }>{ __( 'Save', 'zestcart' ) }</Button> }
				>
					<div className="zc-stack">
						<TextInput
							label={ __( 'GSTIN', 'zestcart' ) }
							value={ gstin || '' }
							maxLength={ 15 }
							placeholder="27ABCDE1234F1Z5"
							error={ gstError }
							onChange={ ( v ) => { setGstin( v.toUpperCase().replace( /\s+/g, '' ) ); setGstError( '' ); } }
							help={ gstSaved.active ? __( 'GST is on. Rates for India you add below are used instead of the standard 18%.', 'zestcart' ) : __( 'GST is off.', 'zestcart' ) }
						/>
					</div>
				</Card>
			) }

			<Card id="tax-rates" padded={ false } title={ __( 'Tax rates', 'zestcart' ) } actions={ <Button size="sm" icon="globe" onClick={ () => setGst( window.zestcart.settings.store_state || 'MH' ) }>{ __( 'Add India GST', 'zestcart' ) }</Button> }>
				{ rows.length === 0 ? (
					<EmptyState icon="tax" title={ __( 'No tax rates', 'zestcart' ) }>
						{ __( 'Without rates no tax is charged. Add a rate, or use “Add India GST” for CGST, SGST and IGST at 18%.', 'zestcart' ) }
					</EmptyState>
				) : (
					<div className="zc-table-wrap zc-table-wrap--flush">
						<table className="zc-table zc-tax-table">
							<thead>
								<tr>
									<th>{ __( 'Country', 'zestcart' ) }</th>
									<th>{ __( 'State', 'zestcart' ) }</th>
									<th>{ __( 'Postcode', 'zestcart' ) }</th>
									<th>{ __( 'Rate %', 'zestcart' ) }</th>
									<th>{ __( 'Name', 'zestcart' ) }</th>
									<th>{ __( 'Class', 'zestcart' ) }</th>
									<th>{ __( 'Priority', 'zestcart' ) }</th>
									<th>{ __( 'Compound', 'zestcart' ) }</th>
									<th>{ __( 'Shipping', 'zestcart' ) }</th>
									<th aria-label={ __( 'Actions', 'zestcart' ) } />
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( r, i ) => (
									<tr key={ i }>
										<td><TextInput aria-label={ __( 'Country code', 'zestcart' ) } placeholder={ __( 'Any', 'zestcart' ) } maxLength={ 2 } value={ r.country } error={ err( i, 'country' ) } onChange={ ( v ) => set( i, { country: v.toUpperCase() } ) } /></td>
										<td><TextInput aria-label={ __( 'State', 'zestcart' ) } placeholder={ __( 'Any', 'zestcart' ) } value={ r.state } onChange={ ( state ) => set( i, { state } ) } /></td>
										<td><TextInput aria-label={ __( 'Postcode', 'zestcart' ) } placeholder={ __( 'Any', 'zestcart' ) } value={ r.postcode } onChange={ ( postcode ) => set( i, { postcode } ) } /></td>
										<td><TextInput aria-label={ __( 'Rate percent', 'zestcart' ) } inputMode="decimal" value={ r.rate } error={ err( i, 'rate' ) } onChange={ ( rate ) => set( i, { rate } ) } /></td>
										<td><TextInput aria-label={ __( 'Name', 'zestcart' ) } placeholder={ __( 'GST', 'zestcart' ) } value={ r.name } onChange={ ( name ) => set( i, { name } ) } /></td>
										<td><Select aria-label={ __( 'Tax class', 'zestcart' ) } value={ r.tax_class } options={ classOptions } onChange={ ( tax_class ) => set( i, { tax_class } ) } /></td>
										<td><TextInput aria-label={ __( 'Priority', 'zestcart' ) } type="number" min="1" max="9" value={ r.priority } onChange={ ( v ) => set( i, { priority: Number( v ) || 1 } ) } /></td>
										<td><input type="checkbox" aria-label={ __( 'Compound', 'zestcart' ) } checked={ !! r.compound } onChange={ ( e ) => set( i, { compound: e.target.checked } ) } /></td>
										<td><input type="checkbox" aria-label={ __( 'Applies to shipping', 'zestcart' ) } checked={ !! r.applies_to_shipping } onChange={ ( e ) => set( i, { applies_to_shipping: e.target.checked } ) } /></td>
										<td><Button size="sm" variant="ghost" icon="delete" aria-label={ __( 'Remove rate', 'zestcart' ) } onClick={ () => setRows( ( x ) => x.filter( ( _, j ) => j !== i ) ) } /></td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) }
				<div style={ { padding: '12px 20px' } }>
					<Button icon="plus" onClick={ () => setRows( ( r ) => [ ...r, blank() ] ) }>{ __( 'Add rate', 'zestcart' ) }</Button>
				</div>
			</Card>

			<Modal
				open={ null !== gst }
				title={ __( 'Add India GST (18%)', 'zestcart' ) }
				size="sm"
				onClose={ () => setGst( null ) }
				footer={
					<>
						<Button onClick={ () => setGst( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="primary" onClick={ addGst }>{ __( 'Add 3 rates', 'zestcart' ) }</Button>
					</>
				}
			>
				<div className="zc-stack">
					<p>{ __( 'Adds CGST 9% + SGST 9% for orders inside your state, and IGST 18% for the rest of India. Edit the rates afterwards for 5%, 12% or 28% products.', 'zestcart' ) }</p>
					<Select
						label={ __( 'Your business’s state', 'zestcart' ) }
						value={ gst ?? ( window.zestcart.settings.store_state || 'MH' ) }
						onChange={ setGst }
						options={ Object.entries( window.zestcart.states?.IN || {} ).map( ( [ value, label ] ) => ( { value, label } ) ) }
					/>
				</div>
			</Modal>

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg"><Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved tax changes', 'zestcart' ) }</span>
					<div className="zc-row">
						<Button variant="ghost" disabled={ busy } onClick={ () => { setRows( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				</div>
			) }
		</div>
	);
}
