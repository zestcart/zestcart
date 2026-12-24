/**
 * Settings → Shipping: zones (checked top to bottom), each with regions and
 * delivery methods, plus "Everywhere else". Method settings are drawn from the
 * fields each method type declares, like payment gateways.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Badge, Button, Card, Icon, SchemaField, Select, TextInput, Toggle, TokenInput, useToast } from '../../../ui';
import { api, formatMoney } from '../../api';
import { __, _n, sprintf } from '@wordpress/i18n';
import ShippingClasses from './ShippingClasses';

const blankZone = () => ( { id: 0, name: '', countries: [], states: [], postcodes: [], methods: [] } );

function MethodEditor( { method, type, errors, path, onChange, onRemove } ) {
	const [ open, setOpen ] = useState( ! method.id );
	const set = ( patch ) => onChange( { ...method, ...patch } );
	const cost = method.settings?.cost ?? null;
	const services = type?.live ? ( type.fields || [] ).filter( ( f ) => f.key.startsWith( 'service_' ) && false !== ( method.settings?.[ f.key ] ?? f.default ) ).length : 0;
	const summary = type?.live
		? sprintf( /* translators: %d: number of courier services switched on. */ _n( 'Live rates · %d service', 'Live rates · %d services', services, 'zestcart' ), services )
		: method.type === 'free_shipping'
		? method.settings?.min_amount ? sprintf( /* translators: %s: formatMoney( method.settings.min_amount, */ __( 'Free over %s', 'zestcart' ), formatMoney( method.settings.min_amount, window.zestcart.settings.currency ) ) : __( 'Free', 'zestcart' )
		: cost ? formatMoney( cost, window.zestcart.settings.currency ) : __( 'Free', 'zestcart' );
	const hasError = Object.keys( errors ).some( ( k ) => k.startsWith( path ) );

	return (
		<div className={ `zc-ship-method ${ hasError ? 'has-error' : '' }` }>
			<div className="zc-ship-method__row">
				<Toggle label={ method.enabled ? __( 'On', 'zestcart' ) : __( 'Off', 'zestcart' ) } checked={ method.enabled } onChange={ ( enabled ) => set( { enabled } ) } />
				<button type="button" className="zc-ship-method__title" onClick={ () => setOpen( ! open ) } aria-expanded={ open }>
					<strong>{ method.title || type?.title }</strong>
					<span className="zc-muted">{ type?.title } · { summary }</span>
				</button>
				<Button size="sm" variant="ghost" icon={ open ? 'chevron-down' : 'edit' } aria-label={ open ? __( 'Close', 'zestcart' ) : __( 'Edit', 'zestcart' ) } onClick={ () => setOpen( ! open ) } />
				<Button size="sm" variant="ghost" icon="delete" aria-label={ __( 'Remove method', 'zestcart' ) } onClick={ onRemove } />
			</div>
			{ open && (
				<div className="zc-ship-method__body zc-stack">
					<TextInput label={ __( 'Name shown at checkout', 'zestcart' ) } help={ __( 'What shoppers see, e.g. “Standard delivery (2–4 days)”.', 'zestcart' ) } placeholder={ type?.title } value={ method.title } onChange={ ( title ) => set( { title } ) } />
					{ ( type?.fields || [] ).map( ( f ) => (
						<SchemaField
							key={ f.key }
							field={ f }
							value={ method.settings?.[ f.key ] }
							error={ errors[ `${ path }.settings.${ f.key }` ] }
							onChange={ ( v ) => set( { settings: { ...method.settings, [ f.key ]: v } } ) }
						/>
					) ) }
				</div>
			) }
		</div>
	);
}

function MethodsList( { methods, types, errors, path, onChange } ) {
	const [ adding, setAdding ] = useState( '' );
	const typeOf = ( id ) => types.find( ( t ) => t.id === id );
	return (
		<div className="zc-stack">
			{ methods.length === 0 && <p className="zc-muted">{ __( 'No delivery methods. Customers here can’t check out physical products.', 'zestcart' ) }</p> }
			{ methods.map( ( m, i ) => (
				<MethodEditor
					key={ m.id || `new-${ i }` }
					method={ m }
					type={ typeOf( m.type ) }
					errors={ errors }
					path={ `${ path }.methods.${ i }` }
					onChange={ ( next ) => onChange( methods.map( ( x, j ) => ( j === i ? next : x ) ) ) }
					onRemove={ () => onChange( methods.filter( ( _, j ) => j !== i ) ) }
				/>
			) ) }
			<div className="zc-row">
				<div style={ { minWidth: 220 } }>
					<Select
						aria-label={ __( 'Add a delivery method', 'zestcart' ) }
						value={ adding }
						onChange={ setAdding }
						options={ [ { value: '', label: __( 'Add a delivery method…', 'zestcart' ) }, ...types.map( ( t ) => ( { value: t.id, label: t.title } ) ) ] }
					/>
				</div>
				<Button
					icon="plus"
					disabled={ ! adding }
					onClick={ () => {
						// Start from each field's default (a courier's services start switched on).
						const defaults = Object.fromEntries( ( typeOf( adding )?.fields || [] ).filter( ( f ) => f.default !== undefined ).map( ( f ) => [ f.key, f.default ] ) );
						onChange( [ ...methods, { id: 0, type: adding, title: '', enabled: true, settings: defaults } ] );
						setAdding( '' );
					} }
				>
					{ __( 'Add', 'zestcart' ) }
				</Button>
			</div>
		</div>
	);
}

function Regions( { zone, data, errors, path, onChange } ) {
	const [ country, setCountry ] = useState( '' );
	const [ stateCountry, setStateCountry ] = useState( 'IN' );
	const [ state, setState ] = useState( '' );
	const countryName = ( c ) => data.countries[ c ] || c;
	const stateName = ( s ) => {
		const [ c, code ] = s.split( ':' );
		return `${ data.states[ c ]?.[ code ] || code }, ${ countryName( c ) }`;
	};
	const countryOptions = Object.entries( data.countries ).map( ( [ value, label ] ) => ( { value, label } ) );

	return (
		<div className="zc-stack">
			<div className="zc-chips">
				{ zone.countries.map( ( c ) => (
					<span key={ c } className="zc-token">
						{ countryName( c ) }
						<button type="button" aria-label={ sprintf( /* translators: %s: countryName( c ) */ __( 'Remove %s', 'zestcart' ), countryName( c ) ) } onClick={ () => onChange( { countries: zone.countries.filter( ( x ) => x !== c ) } ) }>
							<Icon name="close" size={ 12 } />
						</button>
					</span>
				) ) }
				{ zone.states.map( ( s ) => (
					<span key={ s } className="zc-token">
						{ stateName( s ) }
						<button type="button" aria-label={ sprintf( /* translators: %s: stateName( s ) */ __( 'Remove %s', 'zestcart' ), stateName( s ) ) } onClick={ () => onChange( { states: zone.states.filter( ( x ) => x !== s ) } ) }>
							<Icon name="close" size={ 12 } />
						</button>
					</span>
				) ) }
				{ ! zone.countries.length && ! zone.states.length && <span className="zc-muted">{ __( 'No countries or states yet.', 'zestcart' ) }</span> }
			</div>
			<div className="zc-grid-2">
				<div className="zc-row zc-row--nowrap">
					<div className="zc-grow">
						<Select aria-label={ __( 'Add a whole country', 'zestcart' ) } value={ country } onChange={ setCountry } options={ [ { value: '', label: __( 'Add a whole country…', 'zestcart' ) }, ...countryOptions ] } />
					</div>
					<Button
						icon="plus"
						disabled={ ! country }
						onClick={ () => {
							onChange( { countries: [ ...new Set( [ ...zone.countries, country ] ) ] } );
							setCountry( '' );
						} }
					>
						{ __( 'Add', 'zestcart' ) }
					</Button>
				</div>
				<div className="zc-row zc-row--nowrap">
					<div className="zc-grow">
						<Select
							aria-label={ __( 'Country for state', 'zestcart' ) }
							value={ stateCountry }
							onChange={ ( v ) => {
								setStateCountry( v );
								setState( '' );
							} }
							options={ Object.keys( data.states ).map( ( c ) => ( { value: c, label: countryName( c ) } ) ) }
						/>
					</div>
					<div className="zc-grow">
						<Select
							aria-label={ __( 'Add a state', 'zestcart' ) }
							value={ state }
							onChange={ setState }
							options={ [ { value: '', label: __( 'Add a state…', 'zestcart' ) }, ...Object.entries( data.states[ stateCountry ] || {} ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
						/>
					</div>
					<Button
						icon="plus"
						disabled={ ! state }
						onClick={ () => {
							onChange( { states: [ ...new Set( [ ...zone.states, `${ stateCountry }:${ state }` ] ) ] } );
							setState( '' );
						} }
					>
						{ __( 'Add', 'zestcart' ) }
					</Button>
				</div>
			</div>
			<TokenInput
				label={ __( 'Limit to postcodes (optional)', 'zestcart' ) }
				placeholder="411001, 411*, 411000...411099"
				help={ __( 'Exact codes, a prefix with * or a range with …  Leave empty to cover the whole country or state.', 'zestcart' ) }
				value={ zone.postcodes }
				onChange={ ( postcodes ) => onChange( { postcodes } ) }
			/>
			{ errors[ `${ path }.regions` ] && <p className="zc-field__error"><Icon name="warning" size={ 14 } /> { errors[ `${ path }.regions` ] }</p> }
		</div>
	);
}

export default function Shipping() {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ saved, setSaved ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const load = ( d ) => {
		const config = { zones: d.zones, other: { methods: d.other.methods } };
		setData( d );
		setSaved( config );
		setDraft( config );
	};
	useEffect( () => {
		api( '/shipping' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load shipping', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	const dirty = useMemo( () => draft && JSON.stringify( draft ) !== JSON.stringify( saved ), [ draft, saved ] );
	if ( ! draft ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const setZone = ( i, patch ) => setDraft( ( d ) => ( { ...d, zones: d.zones.map( ( z, j ) => ( j === i ? { ...z, ...patch } : z ) ) } ) );
	const move = ( i, by ) =>
		setDraft( ( d ) => {
			const zones = [ ...d.zones ];
			const [ z ] = zones.splice( i, 1 );
			zones.splice( i + by, 0, z );
			return { ...d, zones };
		} );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			load( await api( '/shipping', { method: 'PUT', data: draft } ) );
			toast( { title: __( 'Shipping saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save shipping', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="zc-stack" style={ { paddingBottom: dirty ? 24 : 0 } }>
			<p className="zc-muted">{ __( 'Zones are checked from the top. A customer gets the delivery methods of the first zone their address matches.', 'zestcart' ) }</p>

			{ draft.zones.map( ( zone, i ) => (
				<Card
					key={ zone.id || `new-${ i }` }
					title={ zone.name || __( 'New zone', 'zestcart' ) }
					actions={
						<div className="zc-row">
							<Badge tone="neutral" dot={ false }>{ sprintf( /* translators: %d: position in the list of zones checked, 1 first. */ __( 'Checked #%d', 'zestcart' ), i + 1 ) }</Badge>
							<Button size="sm" variant="ghost" icon="chevron-down" aria-label={ __( 'Move up', 'zestcart' ) } style={ { transform: 'rotate(180deg)' } } disabled={ i === 0 } onClick={ () => move( i, -1 ) } />
							<Button size="sm" variant="ghost" icon="chevron-down" aria-label={ __( 'Move down', 'zestcart' ) } disabled={ i === draft.zones.length - 1 } onClick={ () => move( i, 1 ) } />
							<Button size="sm" variant="ghost" icon="delete" aria-label={ __( 'Delete zone', 'zestcart' ) } onClick={ () => setDraft( ( d ) => ( { ...d, zones: d.zones.filter( ( _, j ) => j !== i ) } ) ) } />
						</div>
					}
				>
					<div className="zc-stack">
						<TextInput label={ __( 'Zone name', 'zestcart' ) } help={ __( 'For you only. Shoppers don’t see it.', 'zestcart' ) } placeholder={ __( 'e.g. Pune, India, Europe', 'zestcart' ) } value={ zone.name } error={ errors[ `zones.${ i }.name` ] } onChange={ ( name ) => setZone( i, { name } ) } />
						<div>
							<div className="zc-field__label" style={ { marginBottom: 8 } }>{ __( 'Regions', 'zestcart' ) }</div>
							<Regions zone={ zone } data={ data } errors={ errors } path={ `zones.${ i }` } onChange={ ( patch ) => setZone( i, patch ) } />
						</div>
						<div>
							<div className="zc-field__label" style={ { marginBottom: 8 } }>{ __( 'Delivery methods', 'zestcart' ) }</div>
							<MethodsList methods={ zone.methods } types={ data.types } errors={ errors } path={ `zones.${ i }` } onChange={ ( methods ) => setZone( i, { methods } ) } />
						</div>
					</div>
				</Card>
			) ) }

			<div>
				<Button icon="plus" onClick={ () => setDraft( ( d ) => ( { ...d, zones: [ ...d.zones, blankZone() ] } ) ) }>
					{ __( 'Add zone', 'zestcart' ) }
				</Button>
			</div>

			<Card id="shipping-other" title={ __( 'Everywhere else', 'zestcart' ) } description={ __( 'Addresses no zone above covers. Leave empty to not deliver there.', 'zestcart' ) }>
				<MethodsList
					methods={ draft.other.methods }
					types={ data.types }
					errors={ errors }
					path="other"
					onChange={ ( methods ) => setDraft( ( d ) => ( { ...d, other: { methods } } ) ) }
				/>
			</Card>

			{ /* New classes add Flat rate fields: reload the method types, keeping unsaved zone edits. */ }
			<ShippingClasses onSaved={ () => api( '/shipping' ).then( setData ).catch( () => {} ) } />

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg"><Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved shipping changes', 'zestcart' ) }</span>
					<div className="zc-row">
						<Button variant="ghost" disabled={ busy } onClick={ () => { setDraft( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				</div>
			) }
		</div>
	);
}
