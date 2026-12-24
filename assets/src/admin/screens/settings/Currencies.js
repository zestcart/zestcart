/**
 * Settings → General → Other currencies: what shoppers can switch to, at what rate.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, Icon, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api, formatMoney, timeAgo } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

const ROUNDING = [
	{ value: 'none', label: __( 'Exact', 'zestcart' ) },
	{ value: 'whole', label: __( 'Round up to a whole number', 'zestcart' ) },
	{ value: 'nine', label: __( 'End in .99', 'zestcart' ) },
	{ value: 'nine_whole', label: __( 'Whole number ending in 9', 'zestcart' ) },
];
const pick = ( d ) => ( { enabled: d.enabled, geo: d.geo, geo_database: d.geo_database || '', currencies: d.currencies.map( ( { code, auto, rate, markup, rounding } ) => ( { code, auto, rate, markup, rounding } ) ) } );

/** What 1,000 in the store currency shows as (before rounding), to sanity-check a rate. */
function example( base, row, live ) {
	if ( ! live || live.effective_rate <= 0 ) {
		return null;
	}
	const amount = 1000 * live.effective_rate;
	const decimals = ( window.zestcart.currencies.find( ( c ) => c.code === row.code )?.decimals ) ?? 2;
	return `${ formatMoney( 1000 * 10 ** ( window.zestcart.currencies.find( ( c ) => c.code === base )?.decimals ?? 2 ), base ) } ≈ ${ formatMoney( Math.round( amount * 10 ** decimals ), row.code ) }`;
}

/** Where visitors' countries come from, in words. */
function geoHelp( data ) {
	const intro = __( 'On their first visit, shoppers see prices in their country’s currency when it’s in this list. They can still switch, and their choice is kept.', 'zestcart' );
	if ( data.geo_source === 'header' ) {
		return `${ intro } ${ __( 'Countries come from your CDN’s country header.', 'zestcart' ) }`;
	}
	if ( data.geo_found ) {
		/* translators: %s: file path. */
		return `${ intro } ${ sprintf( __( 'Countries come from the database at %s.', 'zestcart' ), data.geo_found ) }`;
	}
	return `${ intro } ${ __( 'No way to tell countries was found yet: use a CDN that sends a country header (such as Cloudflare), or put a free GeoLite2 country database on the server.', 'zestcart' ) }`;
}

export default function Currencies() {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ v, setV ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ fetching, setFetching ] = useState( false );

	const load = ( d ) => {
		setData( d );
		setV( pick( d ) );
	};
	useEffect( () => {
		api( '/currencies' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load currencies', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	if ( ! v ) {
		return null;
	}
	const base = data.base;
	const dirty = JSON.stringify( v ) !== JSON.stringify( pick( data ) );
	const setRow = ( i, patch ) => {
		setV( ( o ) => ( { ...o, currencies: o.currencies.map( ( c, j ) => ( j === i ? { ...c, ...patch } : c ) ) } ) );
		setErrors( {} );
	};
	const used = v.currencies.map( ( c ) => c.code );
	const add = () => {
		const next = data.options.find( ( o ) => o.value !== base && ! used.includes( o.value ) );
		if ( next ) {
			setV( ( o ) => ( { ...o, currencies: [ ...o.currencies, { code: next.value, auto: true, rate: 0, markup: 0, rounding: 'none' } ] } ) );
		}
	};

	const save = async () => {
		setBusy( true );
		try {
			load( await api( '/currencies', { method: 'PUT', data: v } ) );
			toast( { title: __( 'Currencies saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};
	const refresh = async () => {
		setFetching( true );
		try {
			load( await api( '/currencies/refresh', { method: 'POST' } ) );
			toast( { title: __( 'Rates updated', 'zestcart' ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t update rates', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setFetching( false );
		}
	};
	const anyAuto = v.currencies.some( ( c ) => c.auto );

	return (
		<Card
			id="currencies"
			title={ __( 'Other currencies', 'zestcart' ) }
			description={ sprintf( /* translators: %s: base */ __( 'Shoppers can see prices and pay in these. You keep setting prices, delivery costs and coupons in %s; they’re converted for the shopper.', 'zestcart' ), base ) }
			actions={ dirty && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }
		>
			<div className="zc-stack">
				<Toggle label={ __( 'Let shoppers choose a currency', 'zestcart' ) } help={ __( 'Add the Currency switcher block to your header or footer so they can pick one.', 'zestcart' ) } checked={ v.enabled } onChange={ ( enabled ) => setV( ( o ) => ( { ...o, enabled } ) ) } />
				{ v.enabled && (
					<>
						<Toggle
							label={ __( 'Show visitors their own currency', 'zestcart' ) }
							help={ geoHelp( data ) }
							checked={ !! v.geo }
							onChange={ ( geo ) => setV( ( o ) => ( { ...o, geo } ) ) }
						/>
						{ v.geo && ( data.geo_source !== 'header' || v.geo_database ) && (
							<TextInput
								label={ __( 'Country database (optional)', 'zestcart' ) }
								value={ v.geo_database }
								error={ errors.geo_database }
								placeholder={ data.geo_found || '/usr/share/GeoIP/GeoLite2-Country.mmdb' }
								onChange={ ( geo_database ) => { setV( ( o ) => ( { ...o, geo_database } ) ); setErrors( {} ); } }
								help={ __( 'Full path to a GeoLite2, GeoIP2 or DB-IP country .mmdb file on this server. Leave empty to look in the usual places.', 'zestcart' ) }
							/>
						) }
						{ v.currencies.length === 0 && <p className="zc-muted">{ __( 'No other currencies yet.', 'zestcart' ) }</p> }
						{ v.currencies.map( ( c, i ) => {
							const live = data.currencies.find( ( x ) => x.code === c.code );
							const err = ( k ) => errors[ `currencies.${ i }.${ k }` ];
							const preview = example( base, c, live );
							return (
								<div key={ i } className={ `zc-ship-method ${ Object.keys( errors ).some( ( k ) => k.startsWith( `currencies.${ i }.` ) ) ? 'has-error' : '' }` }>
									<div className="zc-ship-method__body zc-stack">
										<div className="zc-grid-3">
											<Select
												label={ __( 'Currency', 'zestcart' ) }
												value={ c.code }
												error={ err( 'code' ) }
												onChange={ ( code ) => setRow( i, { code } ) }
												options={ data.options.filter( ( o ) => o.value !== base && ( o.value === c.code || ! used.includes( o.value ) ) ) }
											/>
											<Select
												label={ __( 'Exchange rate', 'zestcart' ) }
												value={ c.auto ? 'auto' : 'fixed' }
												onChange={ ( x ) => setRow( i, { auto: x === 'auto' } ) }
												options={ [ { value: 'auto', label: __( 'Automatic, updated daily', 'zestcart' ) }, { value: 'fixed', label: __( 'Fixed, set by you', 'zestcart' ) } ] }
											/>
											{ c.auto ? (
												<TextInput
													label={ __( 'If the update fails', 'zestcart' ) }
													type="number"
													min="0"
													step="any"
													prefix={ `1 ${ base } =` }
													suffix={ c.code }
													value={ c.rate || '' }
													error={ err( 'rate' ) }
													onChange={ ( x ) => setRow( i, { rate: x === '' ? 0 : Number( x ) } ) }
													help={ __( 'Optional. Used until a rate has been fetched.', 'zestcart' ) }
												/>
											) : (
												<TextInput
													label={ `1 ${ base } =` }
													type="number"
													min="0"
													step="any"
													suffix={ c.code }
													value={ c.rate || '' }
													error={ err( 'rate' ) }
													onChange={ ( x ) => setRow( i, { rate: x === '' ? 0 : Number( x ) } ) }
												/>
											) }
										</div>
										<div className="zc-grid-3">
											{ c.auto ? (
												<TextInput
													label={ __( 'Add on top', 'zestcart' ) }
													type="number"
													min="0"
													max="50"
													step="0.1"
													suffix="%"
													value={ c.markup }
													error={ err( 'markup' ) }
													onChange={ ( x ) => setRow( i, { markup: x === '' ? 0 : Number( x ) } ) }
													help={ __( 'Covers card conversion fees.', 'zestcart' ) }
												/>
											) : <span /> }
											<Select label={ __( 'Prices', 'zestcart' ) } value={ c.rounding } onChange={ ( rounding ) => setRow( i, { rounding } ) } options={ ROUNDING } help={ __( 'Rounding for product prices only.', 'zestcart' ) } />
											<div className="zc-field">
												<span className="zc-field__label">{ __( 'Now', 'zestcart' ) }</span>
												<p className="zc-muted" style={ { margin: '0.45rem 0 0' } }>
													{ preview || ( c.auto ? __( 'Save to fetch the rate.', 'zestcart' ) : __( 'Save to use this rate.', 'zestcart' ) ) }
												</p>
											</div>
										</div>
										<div className="zc-row" style={ { justifyContent: 'flex-end' } }>
											<Button size="sm" variant="ghost" icon="delete" onClick={ () => setV( ( o ) => ( { ...o, currencies: o.currencies.filter( ( _, j ) => j !== i ) } ) ) }>{ __( 'Remove', 'zestcart' ) }</Button>
										</div>
									</div>
								</div>
							);
						} ) }
						{ used.length < data.options.length - 1 && (
							<div><Button size="sm" variant="secondary" icon="plus" onClick={ add }>{ __( 'Add currency', 'zestcart' ) }</Button></div>
						) }
						{ anyAuto && (
							<div className="zc-row" style={ { justifyContent: 'space-between' } }>
								<span className="zc-muted">
									{ data.rates.updated_at ? sprintf( /* translators: %s: timeAgo( data.rates.updated_at ) */ __( 'Rates updated %s. ', 'zestcart' ), timeAgo( data.rates.updated_at ) ) : __( 'Rates not fetched yet. ', 'zestcart' ) }
									<a href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer">{ __( 'Rates by Exchange Rate API', 'zestcart' ) }</a>
								</span>
								<Button size="sm" variant="ghost" busy={ fetching } disabled={ dirty } onClick={ refresh }>{ __( 'Update now', 'zestcart' ) }</Button>
							</div>
						) }
						{ data.rates.error && anyAuto && (
							<p className="zc-field__error"><Icon name="warning" size={ 14 } /> { data.rates.error }</p>
						) }
						<p className="zc-muted">
							<Badge tone="info">{ __( 'Good to know', 'zestcart' ) }</Badge>{ ' ' }{ sprintf( /* translators: %s: store currency code. */ __( 'Orders are charged in the shopper’s currency and keep the rate they were placed at; your dashboard adds them up in %s. Payment methods that can’t take a currency (PayPal takes about 25) are hidden for it.', 'zestcart' ), base ) }
						</p>
					</>
				) }
			</div>
		</Card>
	);
}
