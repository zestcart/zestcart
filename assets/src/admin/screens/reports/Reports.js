/**
 * Dashboard → Reports: sales over time, products, customers and tax for a date range,
 * each downloadable as CSV. Amounts are in the store currency (orders in other
 * currencies count at the rate they were placed at).
 *
 * The report, range and interval live in the URL, so a report can be bookmarked or shared.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Badge, Button, Card, DataTable, EmptyState, Icon, Select, Stat, Tabs, TextInput, useToast } from '../../../ui';
import { api, formatMoney, locale, timeAgo } from '../../api';
import ColumnChart from './ColumnChart';
import './reports.css';
import { __, _n, sprintf } from '@wordpress/i18n';

const TYPES = [
	{ value: 'sales', label: __( 'Sales', 'zestcart' ) },
	{ value: 'products', label: __( 'Products', 'zestcart' ) },
	{ value: 'profit', label: __( 'Profit', 'zestcart' ) },
	{ value: 'customers', label: __( 'Customers', 'zestcart' ) },
	{ value: 'tax', label: __( 'Tax', 'zestcart' ) },
];

const RANGES = [
	{ value: '7d', label: __( 'Last 7 days', 'zestcart' ) },
	{ value: '30d', label: __( 'Last 30 days', 'zestcart' ) },
	{ value: '90d', label: __( 'Last 90 days', 'zestcart' ) },
	{ value: 'month', label: __( 'This month', 'zestcart' ) },
	{ value: 'last-month', label: __( 'Last month', 'zestcart' ) },
	{ value: 'year', label: __( 'This year', 'zestcart' ) },
	{ value: '12m', label: __( 'Last 12 months', 'zestcart' ) },
	{ value: 'custom', label: __( 'Custom dates', 'zestcart' ) },
];

const ymd = ( d ) => `${ d.getFullYear() }-${ String( d.getMonth() + 1 ).padStart( 2, '0' ) }-${ String( d.getDate() ).padStart( 2, '0' ) }`;

/** A preset → [from, to] (the shopper's local calendar; the server re-checks). */
function presetDates( preset ) {
	const today = new Date();
	const ago = ( n ) => new Date( today.getFullYear(), today.getMonth(), today.getDate() - n );
	switch ( preset ) {
		case '7d':
			return [ ymd( ago( 6 ) ), ymd( today ) ];
		case '90d':
			return [ ymd( ago( 89 ) ), ymd( today ) ];
		case 'month':
			return [ ymd( new Date( today.getFullYear(), today.getMonth(), 1 ) ), ymd( today ) ];
		case 'last-month':
			return [ ymd( new Date( today.getFullYear(), today.getMonth() - 1, 1 ) ), ymd( new Date( today.getFullYear(), today.getMonth(), 0 ) ) ];
		case 'year':
			return [ ymd( new Date( today.getFullYear(), 0, 1 ) ), ymd( today ) ];
		case '12m':
			return [ ymd( new Date( today.getFullYear() - 1, today.getMonth(), today.getDate() + 1 ) ), ymd( today ) ];
		default:
			return [ ymd( ago( 29 ) ), ymd( today ) ];
	}
}

function readState() {
	const p = new URLSearchParams( window.location.search );
	const preset = RANGES.some( ( r ) => r.value === p.get( 'range' ) ) ? p.get( 'range' ) : '30d';
	const [ from, to ] = preset === 'custom' ? [ p.get( 'from' ) || presetDates( '30d' )[ 0 ], p.get( 'to' ) || ymd( new Date() ) ] : presetDates( preset );
	return {
		type: TYPES.some( ( t ) => t.value === p.get( 'report' ) ) ? p.get( 'report' ) : 'sales',
		preset,
		from,
		to,
		interval: [ 'day', 'week', 'month' ].includes( p.get( 'interval' ) ) ? p.get( 'interval' ) : '',
	};
}

function writeState( s ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'report', s.type );
	url.searchParams.set( 'range', s.preset );
	[ 'from', 'to', 'interval' ].forEach( ( k ) => url.searchParams.delete( k ) );
	if ( s.preset === 'custom' ) {
		url.searchParams.set( 'from', s.from );
		url.searchParams.set( 'to', s.to );
	}
	if ( s.interval ) {
		url.searchParams.set( 'interval', s.interval );
	}
	window.history.replaceState( {}, '', url );
}

const fmtDate = ( iso, opts ) => new Date( `${ iso }T00:00:00` ).toLocaleDateString( locale(), opts );

function bucketLabel( iso, interval, long = false ) {
	if ( interval === 'month' ) {
		return fmtDate( iso, { month: long ? 'long' : 'short', year: 'numeric' } );
	}
	const d = fmtDate( iso, { day: 'numeric', month: 'short', ...( long ? { year: 'numeric' } : {} ) } );
	return interval === 'week' && long ? sprintf( /* translators: %s: d */ __( 'Week of %s', 'zestcart' ), d ) : d;
}

/** "▲ 12% vs previous 30 days", coloured by whether up is good. */
function Delta( { now, before, days, upIsGood = true } ) {
	if ( ! before ) {
		return <span className="zc-muted">{ now ? __( 'Nothing in the previous period', 'zestcart' ) : sprintf( /* translators: %s: days */ __( 'vs previous %s days', 'zestcart' ), days ) }</span>;
	}
	const pct = Math.round( ( ( now - before ) / Math.abs( before ) ) * 100 );
	if ( pct === 0 ) {
		return <span className="zc-muted">{ sprintf( /* translators: %s: number of days. */ _n( 'No change vs previous %s day', 'No change vs previous %s days', days, 'zestcart' ), days ) }</span>;
	}
	const good = pct > 0 === upIsGood;
	return (
		<span className={ good ? 'zc-delta is-good' : 'zc-delta is-bad' }>
			<Icon name={ pct > 0 ? 'chevron-up' : 'chevron-down' } size={ 12 } /> { Math.abs( pct ) }% <span className="zc-muted">{ sprintf( /* translators: %s: number of days. */ _n( 'vs previous %s day', 'vs previous %s days', days, 'zestcart' ), days ) }</span>
		</span>
	);
}

function compactMoney( minor, code ) {
	const c = window.zestcart.currencies.find( ( x ) => x.code === code );
	const value = minor / 10 ** ( c?.decimals ?? 2 );
	try {
		return new Intl.NumberFormat( locale(), { style: 'currency', currency: code, notation: 'compact', maximumFractionDigits: 1 } ).format( value );
	} catch ( e ) {
		return String( Math.round( value ) );
	}
}

function SalesReport( { data } ) {
	const code = data.currency;
	const money = ( v ) => formatMoney( v, code );
	const t = data.totals;
	const p = data.previous;
	const days = data.range.days;
	const interval = data.range.interval;
	const hasSales = t.orders > 0;
	const chartTitle = { day: __( 'Net sales by day', 'zestcart' ), week: __( 'Net sales by week', 'zestcart' ), month: __( 'Net sales by month', 'zestcart' ) }[ interval ];

	const columns = [
		{ key: 'date', label: { day: __( 'Day', 'zestcart' ), week: __( 'Week', 'zestcart' ), month: __( 'Month', 'zestcart' ) }[ interval ], render: ( r ) => bucketLabel( r.date, interval, true ) },
		{ key: 'orders', label: __( 'Orders', 'zestcart' ), align: 'right' },
		{ key: 'gross', label: __( 'Gross sales', 'zestcart' ), align: 'right', render: ( r ) => money( r.gross ) },
		{ key: 'discounts', label: __( 'Discounts', 'zestcart' ), align: 'right', render: ( r ) => ( r.discounts ? `−${ money( r.discounts ) }` : '—' ) },
		{ key: 'refunds', label: __( 'Refunds', 'zestcart' ), align: 'right', render: ( r ) => ( r.refunds ? `−${ money( r.refunds ) }` : '—' ) },
		{ key: 'net', label: __( 'Net sales', 'zestcart' ), align: 'right', render: ( r ) => <strong>{ money( r.net ) }</strong> },
		{ key: 'shipping', label: __( 'Delivery', 'zestcart' ), align: 'right', render: ( r ) => money( r.shipping ) },
		{ key: 'tax', label: __( 'Tax', 'zestcart' ), align: 'right', render: ( r ) => money( r.tax ) },
		{ key: 'total', label: __( 'Total', 'zestcart' ), align: 'right', render: ( r ) => money( r.total ) },
	];
	const rows = [ ...data.rows ].reverse().map( ( r ) => ( { ...r, id: r.date } ) );
	rows.push( { id: 'total', date: '', orders: t.orders, gross: t.gross, discounts: t.discounts, refunds: t.refunds, net: t.net, shipping: t.shipping, tax: t.tax, total: t.total, isTotal: true } );
	const tableColumns = columns.map( ( c ) => ( c.key === 'date' ? { ...c, render: ( r ) => ( r.isTotal ? <strong>{ __( 'Total', 'zestcart' ) }</strong> : c.render( r ) ) } : c ) );

	return (
		<div className="zc-stack">
			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Net sales', 'zestcart' ) } icon="sales" value={ money( t.net ) } hint={ <Delta now={ t.net } before={ p.net } days={ days } /> } />
				<Stat label={ __( 'Orders', 'zestcart' ) } icon="orders" value={ t.orders.toLocaleString( locale() ) } hint={ <Delta now={ t.orders } before={ p.orders } days={ days } /> } />
				<Stat label={ __( 'Average order', 'zestcart' ) } icon="invoice" value={ money( t.average ) } hint={ <Delta now={ t.average } before={ p.average } days={ days } /> } />
				<Stat label={ __( 'Items sold', 'zestcart' ) } icon="box" value={ t.items.toLocaleString( locale() ) } hint={ <Delta now={ t.items } before={ p.items } days={ days } /> } />
			</div>
			<Card title={ chartTitle } description={ __( 'Product sales after discounts and refunds, excluding tax and delivery.', 'zestcart' ) }>
				{ hasSales ? (
					<ColumnChart
						rows={ data.rows }
						title={ chartTitle }
						value={ ( r ) => r.net }
						label={ ( r ) => bucketLabel( r.date, interval ) }
						format={ money }
						axis={ ( v ) => compactMoney( v, code ) }
						detail={ ( r ) => `${ bucketLabel( r.date, interval, true ) } · ${ sprintf( /* translators: %s: number of orders. */ _n( '%s order', '%s orders', r.orders, 'zestcart' ), r.orders ) }` }
					/>
				) : (
					<EmptyState icon="sales" title={ __( 'No sales in these dates', 'zestcart' ) }>{ __( 'Paid and on-hold orders show here, by the day they were placed.', 'zestcart' ) }</EmptyState>
				) }
			</Card>
			{ hasSales && <div className="zc-report-table"><DataTable columns={ tableColumns } rows={ rows } /></div> }
		</div>
	);
}

function ProductsReport( { data } ) {
	const money = ( v ) => formatMoney( v, data.currency );
	const columns = [
		{
			key: 'name',
			label: __( 'Product', 'zestcart' ),
			render: ( r ) => (
				<span>
					{ r.product_id ? <a href={ `${ window.zestcart.urls.products }&id=${ r.product_id }` }>{ r.name }</a> : r.name }
					{ r.sku && <span className="zc-muted"> · { r.sku }</span> }
				</span>
			),
		},
		{ key: 'units', label: __( 'Units sold', 'zestcart' ), align: 'right' },
		{ key: 'orders', label: __( 'Orders', 'zestcart' ), align: 'right' },
		{ key: 'net', label: __( 'Net sales', 'zestcart' ), align: 'right', render: ( r ) => <strong>{ money( r.net ) }</strong> },
		{
			key: 'share',
			label: __( 'Share of sales', 'zestcart' ),
			width: '22%',
			render: ( r ) => (
				<span className="zc-share">
					<span className="zc-share__track" aria-hidden="true"><span style={ { width: `${ Math.max( 0, Math.min( 100, r.share ) ) }%` } } /></span>
					<span className="zc-share__value">{ r.share }%</span>
				</span>
			),
		},
	];
	return (
		<div className="zc-stack">
			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Net sales', 'zestcart' ) } icon="sales" value={ money( data.totals.net ) } hint={ __( 'From these products', 'zestcart' ) } />
				<Stat label={ __( 'Units sold', 'zestcart' ) } icon="box" value={ data.totals.units.toLocaleString( locale() ) } />
				<Stat label={ __( 'Products sold', 'zestcart' ) } icon="products" value={ data.totals.products.toLocaleString( locale() ) } hint={ __( 'With at least one sale', 'zestcart' ) } />
				<Stat label={ __( 'Best seller', 'zestcart' ) } icon="check" value={ data.rows[ 0 ]?.name || '—' } hint={ data.rows[ 0 ] ? `${ data.rows[ 0 ].units } sold` : '' } />
			</div>
			<div className="zc-report-table">
				<DataTable
					columns={ columns }
					rows={ data.rows.map( ( r, i ) => ( { ...r, id: r.product_id ?? `x${ i }` } ) ) }
					empty={ <EmptyState icon="products" title={ __( 'No products sold in these dates', 'zestcart' ) } /> }
				/>
			</div>
			{ data.totals.products > data.rows.length && <p className="zc-muted">{ sprintf( /* translators: 1: rows shown, 2: all products. */ __( 'Showing the top %1$s of %2$s. Download CSV for all of them.', 'zestcart' ), data.rows.length, data.totals.products ) }</p> }
		</div>
	);
}

function ProfitReport( { data } ) {
	const money = ( v ) => formatMoney( v, data.currency );
	const t = data.totals;
	const pct = ( v ) => ( v === null || v === undefined ? '—' : `${ v }%` );
	const columns = [
		{
			key: 'name',
			label: __( 'Product', 'zestcart' ),
			render: ( r ) => (
				<span>
					{ r.product_id ? <a href={ `${ window.zestcart.urls.products }&id=${ r.product_id }` }>{ r.name }</a> : r.name }
					{ r.sku && <span className="zc-muted"> · { r.sku }</span> }
					{ r.uncosted > 0 && (
						<span className="zc-muted zc-profit-note">
							{ r.has_cost
								? sprintf( /* translators: %s: number of units sold. */ _n( '%s unit sold without a cost price isn’t counted', '%s units sold without a cost price aren’t counted', r.uncosted, 'zestcart' ), r.uncosted )
								: __( 'No cost price when sold', 'zestcart' ) }
						</span>
					) }
				</span>
			),
		},
		{ key: 'units', label: __( 'Units sold', 'zestcart' ), align: 'right' },
		{ key: 'net', label: __( 'Net sales', 'zestcart' ), align: 'right', render: ( r ) => ( r.has_cost ? money( r.net ) : '—' ) },
		{ key: 'cost', label: __( 'Cost', 'zestcart' ), align: 'right', render: ( r ) => ( r.has_cost ? money( r.cost ) : '—' ) },
		{ key: 'profit', label: __( 'Profit', 'zestcart' ), align: 'right', render: ( r ) => ( r.profit === null ? '—' : <strong className={ r.profit < 0 ? 'zc-profit-loss' : undefined }>{ money( r.profit ) }</strong> ) },
		{ key: 'margin', label: __( 'Margin', 'zestcart' ), align: 'right', render: ( r ) => pct( r.margin ) },
	];
	return (
		<div className="zc-stack">
			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Profit', 'zestcart' ) } icon="sales" value={ money( t.profit ) } hint={ __( 'Net sales minus cost', 'zestcart' ) } />
				<Stat label={ __( 'Margin', 'zestcart' ) } icon="check" value={ pct( t.margin ) } hint={ __( 'Profit as a share of net sales', 'zestcart' ) } />
				<Stat label={ __( 'Net sales', 'zestcart' ) } icon="invoice" value={ money( t.net ) } hint={ __( 'Of items with a cost price', 'zestcart' ) } />
				<Stat label={ __( 'Cost of goods', 'zestcart' ) } icon="box" value={ money( t.cost ) } />
			</div>
			{ t.uncosted > 0 && (
				<div className="zc-callout zc-callout--warning">
					<Icon name="warning" size={ 16 } />
					<p>
					{ sprintf(
						/* translators: 1: number of units, 2: amount of sales. */
						_n( '%1$s unit sold (%2$s of sales) had no cost price, so it’s left out of profit. Add cost prices to your products to include future sales.', '%1$s units sold (%2$s of sales) had no cost price, so they’re left out of profit. Add cost prices to your products to include future sales.', t.uncosted, 'zestcart' ),
						t.uncosted.toLocaleString( locale() ),
						money( t.uncosted_net )
					) }
					</p>
				</div>
			) }
			<div className="zc-report-table">
				<DataTable
					columns={ columns }
					rows={ data.rows.map( ( r, i ) => ( { ...r, id: r.product_id ?? `x${ i }` } ) ) }
					empty={ <EmptyState icon="sales" title={ __( 'No products sold in these dates', 'zestcart' ) }>{ __( 'Add a cost price to each product (or variant) and profit shows here for orders placed after that.', 'zestcart' ) }</EmptyState> }
				/>
			</div>
			{ t.products > data.rows.length && <p className="zc-muted">{ sprintf( /* translators: 1: rows shown, 2: all products. */ __( 'Showing the top %1$s of %2$s. Download CSV for all of them.', 'zestcart' ), data.rows.length, t.products ) }</p> }
			<p className="zc-muted"><Icon name="info" size={ 14 } />{ ' ' }{ __( 'Each sale uses the cost price the product had when it was ordered. Partial refunds aren’t taken off; delivery, payment fees and tax aren’t part of it.', 'zestcart' ) }</p>
		</div>
	);
}

function CustomersReport( { data } ) {
	const money = ( v ) => formatMoney( v, data.currency );
	const t = data.totals;
	const columns = [
		{
			key: 'name',
			label: __( 'Customer', 'zestcart' ),
			render: ( r ) => (
				<span>
					{ r.customer_id ? <a href={ `${ window.zestcart.urls.customers }&id=${ r.customer_id }` }>{ r.name || r.email }</a> : r.name || r.email }
					{ r.name && <span className="zc-muted"> · { r.email }</span> }
				</span>
			),
		},
		{ key: 'orders', label: __( 'Orders', 'zestcart' ), align: 'right' },
		{ key: 'spent', label: __( 'Spent', 'zestcart' ), align: 'right', render: ( r ) => <strong>{ money( r.spent ) }</strong> },
		{ key: 'new', label: '', render: ( r ) => ( r.new ? <Badge tone="info">{ __( 'New', 'zestcart' ) }</Badge> : <Badge tone="neutral">{ __( 'Returning', 'zestcart' ) }</Badge> ) },
		{ key: 'last_at', label: __( 'Last order', 'zestcart' ), render: ( r ) => timeAgo( r.last_at ) },
	];
	return (
		<div className="zc-stack">
			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Customers', 'zestcart' ) } icon="customers" value={ t.customers.toLocaleString( locale() ) } hint={ __( 'Who ordered in these dates', 'zestcart' ) } />
				<Stat label={ __( 'New', 'zestcart' ) } icon="sparkles" value={ t.new.toLocaleString( locale() ) } hint={ __( 'First order ever', 'zestcart' ) } />
				<Stat label={ __( 'Returning', 'zestcart' ) } icon="check" value={ t.returning.toLocaleString( locale() ) } hint={ t.customers ? sprintf( /* translators: %s: Math.round( ( t.returning / t.customers  */ __( '%s%% of customers', 'zestcart' ), Math.round( ( t.returning / t.customers ) * 100 ) ) : '' } />
				<Stat label={ __( 'Orders per customer', 'zestcart' ) } icon="orders" value={ t.customers ? ( t.orders / t.customers ).toFixed( 1 ) : '—' } />
			</div>
			<div className="zc-report-table"><DataTable columns={ columns } rows={ data.rows.map( ( r ) => ( { ...r, id: r.email } ) ) } empty={ <EmptyState icon="customers" title={ __( 'No customers ordered in these dates', 'zestcart' ) } /> } /></div>
			{ t.customers > data.rows.length && <p className="zc-muted">{ sprintf( /* translators: %s: rows shown. */ __( 'Showing the top %s by spend. Download CSV for everyone.', 'zestcart' ), data.rows.length ) }</p> }
		</div>
	);
}

function TaxReport( { data } ) {
	const money = ( v ) => formatMoney( v, data.currency );
	const columns = [
		{ key: 'name', label: __( 'Tax', 'zestcart' ), render: ( r ) => <strong>{ r.name }</strong> },
		{ key: 'rate', label: __( 'Rate', 'zestcart' ), align: 'right', render: ( r ) => ( r.rate === null ? '—' : `${ r.rate }%` ) },
		{ key: 'orders', label: __( 'Orders', 'zestcart' ), align: 'right' },
		{ key: 'amount', label: __( 'Collected', 'zestcart' ), align: 'right', render: ( r ) => money( r.amount ) },
	];
	return (
		<div className="zc-stack">
			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Tax collected', 'zestcart' ) } icon="tax" value={ money( data.totals.tax ) } hint={ __( 'On orders placed in these dates', 'zestcart' ) } />
				<Stat label={ __( 'Orders with tax', 'zestcart' ) } icon="orders" value={ data.totals.orders.toLocaleString( locale() ) } />
			</div>
			<div className="zc-report-table"><DataTable columns={ columns } rows={ data.rows.map( ( r ) => ( { ...r, id: `${ r.name }|${ r.rate }` } ) ) } empty={ <EmptyState icon="tax" title={ __( 'No tax collected in these dates', 'zestcart' ) } /> } /></div>
			<p className="zc-muted"><Icon name="info" size={ 14 } />{ ' ' }{ __( 'For filing, check against your accountant’s rules: refunds aren’t taken off here, and amounts in other currencies are converted at each order’s rate.', 'zestcart' ) }</p>
		</div>
	);
}

export default function Reports() {
	const toast = useToast();
	const [ s, setS ] = useState( readState );
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );

	const query = useMemo( () => {
		const q = new URLSearchParams( { from: s.from, to: s.to } );
		if ( s.interval && s.type === 'sales' ) {
			q.set( 'interval', s.interval );
		}
		return q.toString();
	}, [ s ] );

	useEffect( () => {
		writeState( s );
		let live = true;
		setLoading( true );
		api( `/reports/${ s.type }?${ query }` )
			.then( ( d ) => live && setData( d ) )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load the report', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => live && setLoading( false ) );
		return () => {
			live = false;
		};
	}, [ s, query, toast ] );

	const update = ( patch ) => setS( ( o ) => ( { ...o, ...patch } ) );
	const setPreset = ( preset ) => {
		if ( preset === 'custom' ) {
			update( { preset } );
		} else {
			const [ from, to ] = presetDates( preset );
			update( { preset, from, to } );
		}
	};
	const nonce = apiFetch.nonceMiddleware?.nonce || window.wpApiSettings?.nonce || '';
	const csvUrl = `${ window.zestcart.restUrl }reports/${ s.type }/export?${ query }&_wpnonce=${ encodeURIComponent( nonce ) }`;
	const shown = data && data.range && ! loading;

	return (
		<div className="zc-stack">
			<div className="zc-report-bar">
				<Tabs tabs={ TYPES } value={ s.type } onChange={ ( type ) => update( { type } ) } label={ __( 'Report', 'zestcart' ) } />
				<div className="zc-report-bar__filters">
					<Select aria-label={ __( 'Dates', 'zestcart' ) } value={ s.preset } onChange={ setPreset } options={ RANGES } />
					{ s.preset === 'custom' && (
						<>
							<TextInput aria-label={ __( 'From', 'zestcart' ) } type="date" value={ s.from } max={ s.to } onChange={ ( from ) => from && update( { from } ) } />
							<TextInput aria-label={ __( 'To', 'zestcart' ) } type="date" value={ s.to } min={ s.from } onChange={ ( to ) => to && update( { to } ) } />
						</>
					) }
					{ s.type === 'sales' && (
						<Select
							aria-label={ __( 'Group by', 'zestcart' ) }
							value={ s.interval }
							onChange={ ( interval ) => update( { interval } ) }
							options={ [ { value: '', label: __( 'Group automatically', 'zestcart' ) }, { value: 'day', label: __( 'By day', 'zestcart' ) }, { value: 'week', label: __( 'By week', 'zestcart' ) }, { value: 'month', label: __( 'By month', 'zestcart' ) } ] }
						/>
					) }
					<Button size="sm" variant="secondary" href={ csvUrl }>{ __( 'Download CSV', 'zestcart' ) }</Button>
				</div>
			</div>
			{ shown && (
				<p className="zc-muted zc-report-range">
					{ fmtDate( data.range.from, { day: 'numeric', month: 'short', year: 'numeric' } ) } – { fmtDate( data.range.to, { day: 'numeric', month: 'short', year: 'numeric' } ) }
					{ ' · ' }{ sprintf( /* translators: %s: currency code. */ __( 'Amounts in %s; orders that are paid, on hold or completed.', 'zestcart' ), data.currency ) }
				</p>
			) }
			{ ! shown && <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }
			{ shown && s.type === 'sales' && data.rows && data.previous && <SalesReport data={ data } /> }
			{ shown && s.type === 'products' && data.totals?.units !== undefined && <ProductsReport data={ data } /> }
			{ shown && s.type === 'profit' && data.totals?.cost !== undefined && <ProfitReport data={ data } /> }
			{ shown && s.type === 'customers' && data.totals?.customers !== undefined && <CustomersReport data={ data } /> }
			{ shown && s.type === 'tax' && data.totals?.tax !== undefined && <TaxReport data={ data } /> }
		</div>
	);
}
