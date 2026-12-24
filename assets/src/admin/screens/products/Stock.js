/**
 * Products → Stock: every tracked product and variant on one page. Type new numbers (or
 * amounts to add or take away) in as many rows as you like and save them together. The
 * History tab lists every change: sales, returns, edits and updates made here.
 *
 * Opened at …&section=stock (&tab=history&product=ID for one product's history).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Badge, Button, DataTable, EmptyState, PageHeader, Pagination, Select, Tabs, TextInput, useToast } from '../../../ui';
import { api, timeAgo, formatDateTime } from '../../api';
import { switchSection } from '../../route';
import { __, _n, sprintf } from '@wordpress/i18n';

const PER_PAGE = 50;
const rowKey = ( r ) => `${ r.product_id }:${ r.variant_id || 0 }`;

function readParams() {
	const p = new URLSearchParams( window.location.search );
	return { tab: p.get( 'tab' ) === 'history' ? 'history' : 'levels', product: Number( p.get( 'product' ) ) || 0 };
}

function writeParams( tab, product ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	if ( product ) {
		url.searchParams.set( 'product', product );
	} else {
		url.searchParams.delete( 'product' );
	}
	window.history.replaceState( {}, '', url );
}

function StatusBadge( { row } ) {
	if ( row.quantity <= 0 ) {
		return row.backorders ? <Badge tone="info">{ __( 'Backorder', 'zestcart' ) }</Badge> : <Badge tone="danger">{ __( 'Out of stock', 'zestcart' ) }</Badge>;
	}
	if ( row.quantity <= row.threshold ) {
		return <Badge tone="warning">{ __( 'Low', 'zestcart' ) }</Badge>;
	}
	return <Badge tone="success">{ __( 'In stock', 'zestcart' ) }</Badge>;
}

function productCell( r ) {
	return (
		<span>
			<a href={ `${ window.zestcart.urls.products }&id=${ r.product_id }` }>{ r.name || `#${ r.product_id }` }</a>
			{ r.variant_label && <span> · { r.variant_label }</span> }
			{ r.sku && <span className="zc-muted"> · { r.sku }</span> }
		</span>
	);
}

/** What a typed value does to a row: the new number, or null when nothing changes. */
function target( row, raw, mode ) {
	if ( raw === undefined || raw === '' || ! /^-?\d+$/.test( String( raw ).trim() ) ) {
		return null;
	}
	const n = Number( raw );
	const next = mode === 'add' ? row.quantity + n : n;
	return next === row.quantity ? null : next;
}

function Levels() {
	const toast = useToast();
	const [ search, setSearch ] = useState( '' );
	const [ filter, setFilter ] = useState( 'all' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ mode, setMode ] = useState( 'set' );
	const [ edits, setEdits ] = useState( {} );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const load = useCallback( () => {
		const q = new URLSearchParams( { filter, page: String( page ) } );
		if ( search.trim() ) {
			q.set( 'search', search.trim() );
		}
		return api( `/stock?${ q }` )
			.then( setData )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load stock', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ search, filter, page, toast ] );

	useEffect( () => {
		const t = setTimeout( load, search ? 250 : 0 );
		return () => clearTimeout( t );
	}, [ load, search ] );

	const rows = data?.items || [];
	const changes = rows.map( ( r ) => ( { r, next: target( r, edits[ rowKey( r ) ], mode ) } ) ).filter( ( c ) => c.next !== null );
	const invalid = rows.some( ( r ) => {
		const raw = edits[ rowKey( r ) ];
		return raw !== undefined && raw !== '' && ( ! /^-?\d+$/.test( String( raw ).trim() ) || ( mode === 'set' && Number( raw ) < 0 ) );
	} );
	const dirty = Object.values( edits ).some( ( v ) => v !== '' && v !== undefined );

	// Leaving the page (or filter) with unsaved numbers would lose them.
	const guard = ( fn ) => ( ...args ) => {
		if ( dirty && ! window.confirm( __( 'Discard the stock changes you haven’t saved?', 'zestcart' ) ) ) { // eslint-disable-line no-alert
			return;
		}
		setEdits( {} );
		fn( ...args );
	};

	const save = async () => {
		setBusy( true );
		try {
			const res = await api( '/stock', {
				method: 'POST',
				data: {
					note,
					changes: changes.map( ( { r } ) => ( { product_id: r.product_id, variant_id: r.variant_id, mode, quantity: Number( edits[ rowKey( r ) ] ) } ) ),
				},
			} );
			toast( { title: sprintf( /* translators: %s: number of products or variants. */ _n( 'Stock updated for %s item', 'Stock updated for %s items', res.updated, 'zestcart' ), res.updated ) } );
			setEdits( {} );
			setNote( '' );
			await load();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t save stock', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const columns = [
		{ key: 'name', label: __( 'Product', 'zestcart' ), render: productCell },
		{ key: 'status', label: __( 'Status', 'zestcart' ), render: ( r ) => <StatusBadge row={ r } /> },
		{ key: 'quantity', label: __( 'In stock', 'zestcart' ), align: 'right', render: ( r ) => <strong>{ r.quantity }</strong> },
		{
			key: 'edit',
			label: mode === 'add' ? __( 'Add or remove', 'zestcart' ) : __( 'New stock', 'zestcart' ),
			width: 220,
			render: ( r ) => {
				const raw = edits[ rowKey( r ) ] ?? '';
				const next = target( r, raw, mode );
				const label = r.variant_label ? `${ r.name } · ${ r.variant_label }` : r.name;
				return (
					<div className="zc-stock-edit">
						<TextInput
							aria-label={ sprintf( /* translators: %s: product name, with the variant if any. */ __( 'Stock for %s', 'zestcart' ), label ) }
							inputMode="numeric"
							placeholder={ mode === 'add' ? '+0' : String( r.quantity ) }
							value={ raw }
							onChange={ ( v ) => setEdits( ( prev ) => ( { ...prev, [ rowKey( r ) ]: v } ) ) }
						/>
						{ mode === 'add' && next !== null && <span className="zc-muted">→ { next }</span> }
					</div>
				);
			},
		},
	];

	return (
		<div className="zc-stack">
			<div className="zc-stock-bar">
				<TextInput aria-label={ __( 'Search products', 'zestcart' ) } type="search" placeholder={ __( 'Search by name or SKU', 'zestcart' ) } value={ search } onChange={ guard( ( v ) => {
					setSearch( v );
					setPage( 1 );
				} ) } />
				<Select
					aria-label={ __( 'Show', 'zestcart' ) }
					value={ filter }
					onChange={ guard( ( v ) => {
						setFilter( v );
						setPage( 1 );
					} ) }
					options={ [ { value: 'all', label: __( 'All tracked stock', 'zestcart' ) }, { value: 'low', label: __( 'Low or out of stock', 'zestcart' ) }, { value: 'out', label: __( 'Out of stock', 'zestcart' ) } ] }
				/>
				<Select
					aria-label={ __( 'How to change stock', 'zestcart' ) }
					value={ mode }
					onChange={ guard( setMode ) }
					options={ [ { value: 'set', label: __( 'Type the new stock', 'zestcart' ) }, { value: 'add', label: __( 'Add or remove units', 'zestcart' ) } ] }
				/>
			</div>
			<div>
				<DataTable
					columns={ columns }
					rows={ rows.map( ( r ) => ( { ...r, id: rowKey( r ) } ) ) }
					empty={
						data && (
							<EmptyState icon="box" title={ search || filter !== 'all' ? __( 'Nothing matches', 'zestcart' ) : __( 'No stock is tracked yet', 'zestcart' ) }>
								{ __( 'Turn on Track stock in a product (or its variants) to count units and manage them here.', 'zestcart' ) }
							</EmptyState>
						)
					}
				/>
				<Pagination page={ page } perPage={ PER_PAGE } total={ data?.total || 0 } onChange={ guard( setPage ) } />
			</div>
			{ dirty && (
				<div className="zc-stock-save" role="region" aria-label={ __( 'Unsaved stock changes', 'zestcart' ) }>
					<span>
						{ invalid
							? ( mode === 'set' ? __( 'Use whole numbers of 0 or more.', 'zestcart' ) : __( 'Use whole numbers, like 5 or -2.', 'zestcart' ) )
							: sprintf( /* translators: %s: number of rows changed. */ _n( '%s change', '%s changes', changes.length, 'zestcart' ), changes.length ) }
					</span>
					<TextInput aria-label={ __( 'Reason (optional)', 'zestcart' ) } placeholder={ __( 'Reason (optional), e.g. Delivery from supplier', 'zestcart' ) } value={ note } onChange={ setNote } />
					<Button variant="ghost" onClick={ () => setEdits( {} ) }>{ __( 'Discard', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } disabled={ busy || invalid || ! changes.length } onClick={ save }>{ __( 'Save stock', 'zestcart' ) }</Button>
				</div>
			) }
		</div>
	);
}

function reasonText( r ) {
	const order = r.order_number ? `#${ r.order_number }` : '';
	switch ( r.reason ) {
		case 'order':
			return sprintf( /* translators: %s: order number, e.g. #1042. */ __( 'Sold in order %s', 'zestcart' ), order );
		case 'returned':
			return sprintf( /* translators: %s: order number, e.g. #1042. */ __( 'Back from order %s', 'zestcart' ), order );
		case 'adjust':
			return __( 'Stock update', 'zestcart' );
		case 'edit':
			return __( 'Product edited', 'zestcart' );
		default:
			return __( 'Other', 'zestcart' );
	}
}

const RETURN_NOTES = {
	cancelled: __( 'Cancelled', 'zestcart' ),
	refunded: __( 'Refunded', 'zestcart' ),
	failed: __( 'Payment failed', 'zestcart' ),
};

function History( { product, onClearProduct } ) {
	const toast = useToast();
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );

	useEffect( () => {
		const q = new URLSearchParams( { page: String( page ) } );
		if ( product ) {
			q.set( 'product_id', String( product ) );
		}
		api( `/stock/history?${ q }` )
			.then( setData )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load the history', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ product, page, toast ] );

	const columns = [
		{ key: 'created_at', label: __( 'When', 'zestcart' ), render: ( r ) => <span title={ formatDateTime( r.created_at ) }>{ timeAgo( r.created_at ) }</span> },
		{ key: 'name', label: __( 'Product', 'zestcart' ), render: productCell },
		{ key: 'change', label: __( 'Change', 'zestcart' ), align: 'right', render: ( r ) => <strong className={ r.change < 0 ? 'zc-stock-down' : 'zc-stock-up' }>{ r.change > 0 ? `+${ r.change }` : `−${ Math.abs( r.change ) }` }</strong> },
		{ key: 'after', label: __( 'Stock after', 'zestcart' ), align: 'right', render: ( r ) => r.after ?? '—' },
		{
			key: 'reason',
			label: __( 'Why', 'zestcart' ),
			render: ( r ) => (
				<span>
					{ r.order_id ? <a href={ `${ window.zestcart.urls.orders }&id=${ r.order_id }` }>{ reasonText( r ) }</a> : reasonText( r ) }
					{ r.note && <span className="zc-muted"> · { r.reason === 'returned' ? RETURN_NOTES[ r.note ] || r.note : r.note }</span> }
				</span>
			),
		},
		{ key: 'user', label: __( 'By', 'zestcart' ), render: ( r ) => r.user || ( r.reason === 'order' ? __( 'Customer', 'zestcart' ) : '—' ) },
	];

	return (
		<div className="zc-stack">
			{ product > 0 && (
				<p className="zc-row">
					<span>{ sprintf( /* translators: %s: product name. */ __( 'Showing %s only.', 'zestcart' ), data?.items?.[ 0 ]?.name || `#${ product }` ) }</span>
					<Button size="sm" variant="ghost" onClick={ onClearProduct }>{ __( 'Show all products', 'zestcart' ) }</Button>
				</p>
			) }
			<div>
				<DataTable
					columns={ columns }
					rows={ ( data?.items || [] ).map( ( r ) => ( { ...r } ) ) }
					empty={ data && <EmptyState icon="box" title={ __( 'No stock changes yet', 'zestcart' ) }>{ __( 'Sales, returns and stock updates of tracked products show here.', 'zestcart' ) }</EmptyState> }
				/>
				<Pagination page={ page } perPage={ PER_PAGE } total={ data?.total || 0 } onChange={ setPage } />
			</div>
		</div>
	);
}

export default function Stock() {
	const [ { tab, product }, setState ] = useState( readParams );
	useEffect( () => writeParams( tab, product ), [ tab, product ] );

	return (
		<>
			<PageHeader
				title={ __( 'Stock', 'zestcart' ) }
				description={ __( 'Update stock for many products at once, and see every change: sales, returns and edits.', 'zestcart' ) }
				actions={ <Button variant="ghost" icon="arrow-left" onClick={ () => switchSection( null ) }>{ __( 'Products', 'zestcart' ) }</Button> }
			/>
			<div className="zc-stack">
				<Tabs
					label={ __( 'Stock', 'zestcart' ) }
					tabs={ [ { value: 'levels', label: __( 'Stock levels', 'zestcart' ) }, { value: 'history', label: __( 'History', 'zestcart' ) } ] }
					value={ tab }
					onChange={ ( t ) => setState( { tab: t, product: t === 'history' ? product : 0 } ) }
				/>
				{ tab === 'levels' ? <Levels /> : <History product={ product } onClearProduct={ () => setState( { tab, product: 0 } ) } /> }
			</div>
		</>
	);
}
