/**
 * Settings → Invoices: numbering, your tax details, and what customers receive.
 */
import { createInterpolateElement, useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Card, Icon, Select, TextInput, Textarea, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import { __, _n, sprintf } from '@wordpress/i18n';

const FIELDS = [ 'enabled', 'issue_on', 'prefix', 'padding', 'tax_id_label', 'tax_id', 'customer_tax_field', 'notes', 'attach', 'paper', 'next_number' ];
const pick = ( d ) => Object.fromEntries( FIELDS.map( ( k ) => [ k, d[ k ] ] ) );

export default function Invoices() {
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ customFields, setCustomFields ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const load = ( d ) => {
		setCustomFields( d.custom_fields );
		setSaved( pick( d ) );
		setValues( pick( d ) );
	};
	useEffect( () => {
		api( '/invoices/settings' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load invoice settings', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	const dirty = useMemo( () => values && JSON.stringify( values ) !== JSON.stringify( saved ), [ values, saved ] );
	if ( ! values ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}
	const set = ( k ) => ( v ) => {
		setValues( ( x ) => ( { ...x, [ k ]: v } ) );
		setErrors( ( e ) => ( { ...e, [ k ]: undefined } ) );
	};
	const example = `${ values.prefix }${ String( values.next_number || 1 ).padStart( Number( values.padding ) || 1, '0' ) }`;

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const data = { ...values };
			if ( Number( data.next_number ) === Number( saved.next_number ) ) {
				delete data.next_number; // Only send it when changed: numbers can't go backwards.
			}
			load( await api( '/invoices/settings', { method: 'PUT', data } ) );
			toast( { title: __( 'Invoice settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save invoice settings', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="zc-stack" style={ { paddingBottom: dirty ? 24 : 0 } }>
			<Card id="invoices" title={ __( 'Invoices', 'zestcart' ) } description={ __( 'Every paid order gets a PDF invoice with its own number. Customers get it by email and in My account; you download it, and a packing slip, from the order.', 'zestcart' ) }>
				<div className="zc-stack">
					<Toggle label={ __( 'Create invoices', 'zestcart' ) } checked={ values.enabled } onChange={ set( 'enabled' ) } help={ __( 'Off: no new invoices are numbered. You can still create one by hand from an order.', 'zestcart' ) } />
					<Select
						label={ __( 'Create the invoice when', 'zestcart' ) }
						value={ values.issue_on }
						onChange={ set( 'issue_on' ) }
						options={ [
							{ value: 'paid', label: __( 'The order is paid', 'zestcart' ) },
							{ value: 'completed', label: __( 'You mark the order complete', 'zestcart' ) },
						] }
						help={ __( 'Cash on delivery orders count as paid when you complete them.', 'zestcart' ) }
					/>
					<div className="zc-grid-2">
						<TextInput label={ __( 'Number prefix', 'zestcart' ) } value={ values.prefix } onChange={ set( 'prefix' ) } error={ errors.prefix } help={ __( 'E.g. INV- or 2026-27/. Up to 20 characters.', 'zestcart' ) } />
						<TextInput label={ __( 'Next number', 'zestcart' ) } type="number" min="1" value={ values.next_number } onChange={ ( v ) => set( 'next_number' )( Number( v ) || '' ) } error={ errors.next_number } help={ sprintf( /* translators: %s: example */ __( 'Next invoice: %s. Can only go up, so numbers are never reused.', 'zestcart' ), example ) } />
					</div>
					<Select
						label={ __( 'Digits', 'zestcart' ) }
						value={ String( values.padding ) }
						onChange={ ( v ) => set( 'padding' )( Number( v ) ) }
						options={ [ 1, 3, 4, 5, 6 ].map( ( n ) => ( { value: String( n ), label: n === 1 ? __( 'No padding (1, 2, 3)', 'zestcart' ) : sprintf( /* translators: 1: number of digits, 2: example such as 001. */ _n( '%1$s digit (%2$s)', '%1$s digits (%2$s)', n, 'zestcart' ), n, '1'.padStart( n, '0' ) ) } ) ) }
					/>
				</div>
			</Card>

			<Card id="invoice-tax" title={ __( 'Your tax details', 'zestcart' ) } description={ __( 'Printed on every invoice. In India, an invoice with your GSTIN is titled “Tax invoice”.', 'zestcart' ) }>
				<div className="zc-stack">
					<div className="zc-grid-2">
						<TextInput label={ __( 'Label', 'zestcart' ) } value={ values.tax_id_label } onChange={ set( 'tax_id_label' ) } help={ __( 'E.g. GSTIN, VAT number, ABN.', 'zestcart' ) } />
						<TextInput label={ __( 'Your number', 'zestcart' ) } value={ values.tax_id } onChange={ set( 'tax_id' ) } help={ __( 'Leave blank if you aren’t registered.', 'zestcart' ) } />
					</div>
					<Select
						label={ __( 'Customer’s tax number comes from', 'zestcart' ) }
						value={ values.customer_tax_field }
						onChange={ set( 'customer_tax_field' ) }
						options={ [ { value: '', label: __( 'Don’t show one', 'zestcart' ) }, ...customFields.map( ( f ) => ( { value: f.value, label: sprintf( /* translators: %s: f.label */ __( 'Checkout field: %s', 'zestcart' ), f.label ) } ) ) ] }
						help={ customFields.length ? __( 'Business customers enter it at checkout; it’s printed under Bill to.', 'zestcart' ) : __( 'Add a field like “GST number” in Settings → Checkout to collect it.', 'zestcart' ) }
					/>
				</div>
			</Card>

			<Card id="invoice-delivery" title={ __( 'Sending and layout', 'zestcart' ) }>
				<div className="zc-stack">
					<Toggle label={ __( 'Attach the invoice to customer emails', 'zestcart' ) } checked={ values.attach } onChange={ set( 'attach' ) } help={ __( 'Order confirmation, Payment received and Order complete, once the invoice exists.', 'zestcart' ) } />
					<Select label={ __( 'Paper size', 'zestcart' ) } value={ values.paper } onChange={ set( 'paper' ) } options={ [ { value: 'A4', label: 'A4' }, { value: 'Letter', label: __( 'US Letter', 'zestcart' ) } ] } />
					<Textarea label={ __( 'Note at the bottom', 'zestcart' ) } rows={ 3 } value={ values.notes } onChange={ set( 'notes' ) } help={ __( 'E.g. return policy, bank details or “Thank you for your business”.', 'zestcart' ) } />
					<p className="zc-muted">
						<Icon name="appearance" size={ 14 } />{ ' ' }{ createInterpolateElement( sprintf( /* translators: 1: file in ZestCart, 2: where to copy it in the theme. */ __( 'Want a different design? Copy <code>%1$s</code> to <code>%2$s</code> and edit it.', 'zestcart' ), 'templates/documents/invoice.php', 'your-theme/zestcart/documents/invoice.php' ), { code: <code /> } ) }
					</p>
				</div>
			</Card>

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg"><Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved invoice changes', 'zestcart' ) }</span>
					<div className="zc-row">
						<Button variant="ghost" disabled={ busy } onClick={ () => { setValues( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				</div>
			) }
		</div>
	);
}
