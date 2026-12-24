/**
 * Settings → Checkout: which built-in fields are asked, plus the store's own fields.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

const MODE_LABELS = { required: __( 'Required', 'zestcart' ), optional: __( 'Optional', 'zestcart' ), hidden: __( 'Hidden', 'zestcart' ) };
const TYPE_LABELS = { text: __( 'Short text', 'zestcart' ), textarea: __( 'Paragraph', 'zestcart' ), select: __( 'Dropdown', 'zestcart' ), checkbox: __( 'Tick box', 'zestcart' ) };
const SECTION_LABELS = { contact: __( 'Contact (after email)', 'zestcart' ), address: __( 'Address (after the address)', 'zestcart' ), additional: __( 'Additional information', 'zestcart' ) };
const toOptions = ( map ) => Object.entries( map ).map( ( [ value, label ] ) => ( { value, label } ) );
const blank = () => ( { key: '', label: '', type: 'text', required: false, section: 'additional', help: '', options: [], in_email: true } );

export default function CheckoutFields() {
	const toast = useToast();
	const [ coreFields, setCoreFields ] = useState( [] );
	const [ saved, setSaved ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ open, setOpen ] = useState( null );

	const load = ( d ) => {
		setCoreFields( d.core_fields );
		const v = { core: d.core, custom: d.custom };
		setSaved( v );
		setValues( v );
	};
	useEffect( () => {
		api( '/checkout-fields' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load checkout fields', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	const dirty = useMemo( () => values && JSON.stringify( values ) !== JSON.stringify( saved ), [ values, saved ] );
	if ( ! values ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const setCustom = ( i, patch ) => setValues( ( v ) => ( { ...v, custom: v.custom.map( ( f, j ) => ( j === i ? { ...f, ...patch } : f ) ) } ) );
	const move = ( i, dir ) =>
		setValues( ( v ) => {
			const list = [ ...v.custom ];
			const [ f ] = list.splice( i, 1 );
			list.splice( i + dir, 0, f );
			setOpen( i + dir );
			return { ...v, custom: list };
		} );
	const err = ( i, f ) => errors[ `custom.${ i }.${ f }` ];

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			load( await api( '/checkout-fields', { method: 'PUT', data: values } ) );
			toast( { title: __( 'Checkout fields saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			const first = Object.keys( e?.data?.fields || {} ).find( ( k ) => k.startsWith( 'custom.' ) );
			if ( first ) {
				setOpen( Number( first.split( '.' )[ 1 ] ) );
			}
			toast( { title: __( 'Couldn’t save checkout fields', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="zc-stack" style={ { paddingBottom: dirty ? 24 : 0 } }>
			<Card id="checkout-core" title={ __( 'Built-in fields', 'zestcart' ) } description={ __( 'Name, street address, city, postcode, country and email are always asked: delivery and payment need them.', 'zestcart' ) }>
				<div className="zc-field-modes">
					{ coreFields.map( ( f ) => (
						<div key={ f.key } className="zc-field-modes__row">
							<span>{ f.label }</span>
							<Select
								aria-label={ `${ f.label }: ${ f.modes.map( ( m ) => MODE_LABELS[ m ].toLowerCase() ).join( ", " ) }` }
								value={ values.core[ f.key ] }
								onChange={ ( mode ) => setValues( ( v ) => ( { ...v, core: { ...v.core, [ f.key ]: mode } } ) ) }
								options={ f.modes.map( ( m ) => ( { value: m, label: MODE_LABELS[ m ] } ) ) }
							/>
						</div>
					) ) }
				</div>
			</Card>

			<Card
				id="checkout-custom"
				title={ __( 'Your fields', 'zestcart' ) }
				description={ __( 'Ask anything else you need: a GST number, a gift message, delivery instructions, a terms tick box. Answers are saved on the order.', 'zestcart' ) }
				padded={ false }
				actions={ <Button size="sm" icon="plus" onClick={ () => { setValues( ( v ) => ( { ...v, custom: [ ...v.custom, blank() ] } ) ); setOpen( values.custom.length ); } }>{ __( 'Add field', 'zestcart' ) }</Button> }
			>
				{ values.custom.length === 0 ? (
					<EmptyState icon="invoice" title={ __( 'No custom fields', 'zestcart' ) }>{ __( 'Add a field and it appears at checkout straight away after saving.', 'zestcart' ) }</EmptyState>
				) : (
					<ul className="zc-custom-fields">
						{ values.custom.map( ( f, i ) => (
							<li key={ i } className={ open === i ? 'is-open' : '' }>
								<div className="zc-custom-fields__head">
									<button type="button" className="zc-custom-fields__toggle" aria-expanded={ open === i } onClick={ () => setOpen( open === i ? null : i ) }>
										<Icon name={ open === i ? 'chevron-down' : 'chevron-right' } size={ 16 } />
										<strong>{ f.label || __( 'New field', 'zestcart' ) }</strong>
										<span className="zc-muted">{ TYPE_LABELS[ f.type ] } · { SECTION_LABELS[ f.section ].split( ' (' )[ 0 ] }</span>
										{ f.required && <Badge tone="neutral" dot={ false }>{ __( 'Required', 'zestcart' ) }</Badge> }
										{ Object.keys( errors ).some( ( k ) => k.startsWith( `custom.${ i }.` ) ) && <Badge tone="danger" dot={ false }>{ __( 'Fix', 'zestcart' ) }</Badge> }
									</button>
									<Button size="sm" variant="ghost" icon="chevron-up" aria-label={ __( 'Move up', 'zestcart' ) } disabled={ i === 0 } onClick={ () => move( i, -1 ) } />
									<Button size="sm" variant="ghost" icon="chevron-down" aria-label={ __( 'Move down', 'zestcart' ) } disabled={ i === values.custom.length - 1 } onClick={ () => move( i, 1 ) } />
									<Button size="sm" variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: f.label || 'field' */ __( 'Remove %s', 'zestcart' ), f.label || 'field' ) } onClick={ () => { setValues( ( v ) => ( { ...v, custom: v.custom.filter( ( _, j ) => j !== i ) } ) ); setOpen( null ); } } />
								</div>
								{ open === i && (
									<div className="zc-custom-fields__body zc-stack">
										<div className="zc-grid-2">
											<TextInput label={ __( 'Label', 'zestcart' ) } value={ f.label } error={ err( i, 'label' ) || err( i, 'key' ) } onChange={ ( label ) => setCustom( i, { label } ) } placeholder={ __( 'e.g. GST number', 'zestcart' ) } />
											<Select label={ __( 'Type', 'zestcart' ) } value={ f.type } onChange={ ( type ) => setCustom( i, { type } ) } options={ toOptions( TYPE_LABELS ) } />
										</div>
										<div className="zc-grid-2">
											<Select label={ __( 'Where', 'zestcart' ) } help={ __( 'Where the field appears on the checkout page.', 'zestcart' ) } value={ f.section } onChange={ ( section ) => setCustom( i, { section } ) } options={ toOptions( SECTION_LABELS ) } />
											<TextInput label={ __( 'Help text', 'zestcart' ) } help={ __( 'A short hint shown under the field.', 'zestcart' ) } value={ f.help } onChange={ ( help ) => setCustom( i, { help } ) } placeholder={ __( 'Optional hint under the field', 'zestcart' ) } />
										</div>
										{ f.type === 'select' && (
											<TextInput
												label={ __( 'Choices', 'zestcart' ) }
												value={ ( f.options || [] ).join( ', ' ) }
												error={ err( i, 'options' ) }
												onChange={ ( v ) => setCustom( i, { options: v.split( ',' ).map( ( o ) => o.trimStart() ) } ) }
												help={ __( 'Separate with commas, e.g. Morning, Afternoon, Evening.', 'zestcart' ) }
											/>
										) }
										<Toggle label={ __( 'Required', 'zestcart' ) } checked={ !! f.required } onChange={ ( required ) => setCustom( i, { required } ) } help={ f.type === 'checkbox' ? __( 'The shopper must tick it to order (e.g. terms).', 'zestcart' ) : undefined } />
										<Toggle label={ __( 'Show in the customer’s emails', 'zestcart' ) } checked={ f.in_email !== false } onChange={ ( in_email ) => setCustom( i, { in_email } ) } help={ __( 'Always shown to you in the admin and store emails.', 'zestcart' ) } />
									</div>
								) }
							</li>
						) ) }
					</ul>
				) }
			</Card>

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg"><Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved checkout changes', 'zestcart' ) }</span>
					<div className="zc-row">
						<Button variant="ghost" disabled={ busy } onClick={ () => { setValues( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				</div>
			) }
		</div>
	);
}
