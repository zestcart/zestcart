/**
 * Orders → Export CSV: every order with a status and between two dates (both optional).
 */
import { useState } from '@wordpress/element';
import { Button, Modal, Select, TextInput } from '../../../ui';
import exportUrl from '../../exportUrl';
import { STATUS_LABELS } from './status';
import { __ } from '@wordpress/i18n';

export default function ExportOrders( { status = 'any' } ) {
	const [ open, setOpen ] = useState( false );
	const [ values, setValues ] = useState( { status, from: '', to: '' } );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
	const invalid = values.from && values.to && values.from > values.to;

	return (
		<>
			<Button icon="download" onClick={ () => { setValues( { status, from: '', to: '' } ); setOpen( true ); } }>{ __( 'Export', 'zestcart' ) }</Button>
			<Modal
				open={ open }
				size="sm"
				title={ __( 'Export orders', 'zestcart' ) }
				onClose={ () => setOpen( false ) }
				footer={
					<>
						<Button variant="ghost" onClick={ () => setOpen( false ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="primary" icon="download" disabled={ !! invalid } href={ invalid ? undefined : exportUrl( 'orders/export', values ) } onClick={ () => setOpen( false ) }>{ __( 'Download CSV', 'zestcart' ) }</Button>
					</>
				}
			>
				<div className="zc-stack">
					<p className="zc-muted">{ __( 'One row per order, with the customer, addresses, items, totals, payment and tracking. Opens in Excel, Numbers or Google Sheets.', 'zestcart' ) }</p>
					<Select
						label={ __( 'Status', 'zestcart' ) }
						value={ values.status }
						onChange={ set( 'status' ) }
						options={ [ { value: 'any', label: __( 'All', 'zestcart' ) }, ...Object.entries( STATUS_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					/>
					<div className="zc-grid-2">
						<TextInput label={ __( 'From', 'zestcart' ) } type="date" value={ values.from } onChange={ set( 'from' ) } help={ __( 'Blank: from the first order.', 'zestcart' ) } />
						<TextInput label={ __( 'To', 'zestcart' ) } type="date" value={ values.to } onChange={ set( 'to' ) } error={ invalid ? __( 'The end must be after the start.', 'zestcart' ) : undefined } help={ __( 'Blank: up to today.', 'zestcart' ) } />
					</div>
				</div>
			</Modal>
		</>
	);
}
