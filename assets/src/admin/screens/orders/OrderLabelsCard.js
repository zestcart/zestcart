/**
 * Order sidebar: the store's own labels ("VIP", "Gift wrap"). Click a label to put it on the
 * order or take it off. Managers can edit the list. Customers never see labels.
 */
import { useState } from '@wordpress/element';
import { Badge, Button, Card, Modal, Select, TextInput, useToast } from '../../../ui';
import { api } from '../../api';
import { publishLabels, useOrderLabels } from './labelData';
import { __, sprintf } from '@wordpress/i18n';

const TONES = () => [
	{ value: 'neutral', label: __( 'Grey', 'zestcart' ) },
	{ value: 'info', label: __( 'Blue', 'zestcart' ) },
	{ value: 'success', label: __( 'Green', 'zestcart' ) },
	{ value: 'warning', label: __( 'Amber', 'zestcart' ) },
	{ value: 'danger', label: __( 'Red', 'zestcart' ) },
];

export function ManageLabels( { onClose } ) {
	const toast = useToast();
	const saved = useOrderLabels() || [];
	const [ list, setList ] = useState( saved );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			publishLabels( await api( '/order-labels', { method: 'PUT', data: { labels: list.filter( ( l ) => l.name.trim() || l.slug ) } } ) );
			toast( { title: __( 'Labels saved', 'zestcart' ) } );
			onClose();
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
		}
		setBusy( false );
	};
	return (
		<Modal
			open
			title={ __( 'Order labels', 'zestcart' ) }
			onClose={ onClose }
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
				</>
			}
		>
			<div className="zc-stack">
				<p className="zc-muted">{ __( 'Your own markers for orders, like VIP, Gift wrap or Check address. Only you and your staff see them. Deleting a label takes it off every order.', 'zestcart' ) }</p>
				{ list.map( ( l, i ) => (
					<div className="zc-row" key={ l.slug || `new-${ i }` } style={ { alignItems: 'flex-start' } }>
						<div style={ { flex: 1 } }>
							<TextInput aria-label={ __( 'Label name', 'zestcart' ) } placeholder={ __( 'e.g. VIP', 'zestcart' ) } value={ l.name } error={ errors[ `${ i }.name` ] } onChange={ ( name ) => setList( list.map( ( x, j ) => ( j === i ? { ...x, name } : x ) ) ) } />
						</div>
						<div style={ { width: 110 } }>
							<Select aria-label={ __( 'Colour', 'zestcart' ) } value={ l.tone || 'neutral' } options={ TONES() } onChange={ ( tone ) => setList( list.map( ( x, j ) => ( j === i ? { ...x, tone } : x ) ) ) } />
						</div>
						<Button variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: label name. */ __( 'Remove %s', 'zestcart' ), l.name || __( 'label', 'zestcart' ) ) } onClick={ () => setList( list.filter( ( _, j ) => j !== i ) ) } />
					</div>
				) ) }
				{ errors.labels && <p className="zc-field__error">{ errors.labels }</p> }
				<div><Button size="sm" icon="plus" onClick={ () => setList( [ ...list, { slug: '', name: '', tone: 'neutral' } ] ) }>{ __( 'Add label', 'zestcart' ) }</Button></div>
			</div>
		</Modal>
	);
}

export default function OrderLabelsCard( { order, onChange } ) {
	const toast = useToast();
	const all = useOrderLabels() || [];
	const [ managing, setManaging ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const on = ( order.labels || [] ).map( ( l ) => l.slug );
	const canManage = window.zestcart.can_manage !== false;

	const toggle = async ( slug ) => {
		setBusy( true );
		const next = on.includes( slug ) ? on.filter( ( s ) => s !== slug ) : [ ...on, slug ];
		try {
			const labels = await api( `/orders/${ order.id }/labels`, { method: 'PUT', data: { labels: next } } );
			onChange( { ...order, labels } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t change the labels', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	if ( ! all.length && ! canManage ) {
		return null;
	}
	return (
		<Card title={ __( 'Labels', 'zestcart' ) } actions={ canManage ? <Button variant="ghost" size="sm" onClick={ () => setManaging( true ) }>{ __( 'Manage', 'zestcart' ) }</Button> : null }>
			{ all.length ? (
				<div className="zc-row" style={ { flexWrap: 'wrap', gap: 6 } }>
					{ all.map( ( l ) => (
						<button key={ l.slug } type="button" className={ `zc-label-toggle${ on.includes( l.slug ) ? ' is-on' : '' }` } aria-pressed={ on.includes( l.slug ) } disabled={ busy } onClick={ () => toggle( l.slug ) }>
							<Badge tone={ on.includes( l.slug ) ? l.tone : 'neutral' } dot={ on.includes( l.slug ) }>{ l.name }</Badge>
						</button>
					) ) }
				</div>
			) : (
				<p className="zc-muted zc-small" style={ { margin: 0 } }>{ __( 'Mark orders with your own labels, like VIP or Gift wrap. Add some with Manage.', 'zestcart' ) }</p>
			) }
			{ managing && <ManageLabels onClose={ () => setManaging( false ) } /> }
		</Card>
	);
}
