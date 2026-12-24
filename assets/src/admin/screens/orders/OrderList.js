import { lazy, Suspense, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, DataTable, EmptyState, Icon, PageHeader, Pagination, Select, Tabs, TextInput, useToast } from '../../../ui';
import { formatMoney, timeAgo } from '../../api';
import { navigate } from '../../route';
import { STATUS_LABELS, STATUS_TONES } from './status';
import SectionSwitch from './SectionSwitch';
import { useOrderLabels } from './labelData';
import { __, sprintf } from '@wordpress/i18n';

const ExportOrders = lazy( () => import( /* webpackChunkName: "order-export" */ './ExportOrders' ) );

const PER_PAGE = 20;
const TABS = [ 'any', 'processing', 'on-hold', 'pending', 'completed', 'cancelled', 'refunded', 'failed' ];

export default function OrderList() {
	const toast = useToast();
	const initialSearch = new URLSearchParams( window.location.search ).get( 'search' ) || '';
	const [ status, setStatus ] = useState( () => {
		const s = new URLSearchParams( window.location.search ).get( 'status' );
		return TABS.includes( s ) ? s : 'any';
	} );
	const [ search, setSearch ] = useState( initialSearch );
	const [ query, setQuery ] = useState( initialSearch );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( { items: [], counts: null, total: 0 } );
	const [ loading, setLoading ] = useState( true );
	const request = useRef( 0 );
	const [ label, setLabel ] = useState( '' );
	const allLabels = useOrderLabels() || [];

	useEffect( () => {
		const t = setTimeout( () => {
			setQuery( search.trim() );
			setPage( 1 );
		}, 250 );
		return () => clearTimeout( t );
	}, [ search ] );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		const params = new URLSearchParams( { status, search: query, label, page: String( page ), per_page: String( PER_PAGE ) } );
		apiFetch( { path: `/zestcart/v1/orders?${ params }`, parse: false } )
			.then( async ( res ) => {
				const body = await res.json();
				if ( id === request.current ) {
					setData( { items: body.items, counts: body.counts, total: Number( res.headers.get( 'X-WP-Total' ) ) } );
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load orders', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => id === request.current && setLoading( false ) );
	}, [ status, query, label, page, toast ] );

	const counts = data.counts || {};
	const noOrdersYet = data.counts && counts.any === 0;

	const columns = [
		{ key: 'number', label: __( 'Order', 'zestcart' ), width: '110px', render: ( o ) => (
			<span>
				<strong>#{ o.number }</strong>
				{ o.labels?.length > 0 && <span className="zc-row" style={ { gap: 4, flexWrap: 'wrap', marginTop: 4 } }>{ o.labels.map( ( l ) => <Badge key={ l.slug } tone={ l.tone } dot={ false }>{ l.name }</Badge> ) }</span> }
			</span>
		) },
		{ key: 'date', label: __( 'Date', 'zestcart' ), render: ( o ) => <span title={ o.created_at }>{ timeAgo( o.created_at ) }</span> },
		{
			key: 'customer',
			label: __( 'Customer', 'zestcart' ),
			render: ( o ) => (
				<span>
					<span className="zc-product-cell__name">{ o.customer || o.email }</span>
					{ o.customer && <span className="zc-product-cell__meta">{ o.email }</span> }
				</span>
			),
		},
		{ key: 'payment', label: __( 'Payment', 'zestcart' ), render: ( o ) => <span className="zc-muted-strong">{ o.payment_method_title }</span> },
		{ key: 'items', label: __( 'Items', 'zestcart' ), align: 'right', render: ( o ) => o.item_count },
		{ key: 'status', label: __( 'Status', 'zestcart' ), render: ( o ) => <Badge tone={ STATUS_TONES[ o.status ] }>{ o.status_label }</Badge> },
		{ key: 'total', label: __( 'Total', 'zestcart' ), align: 'right', render: ( o ) => <strong>{ formatMoney( o.total, o.currency ) }</strong> },
	];

	return (
		<>
			<PageHeader title={ __( 'Orders', 'zestcart' ) } description={ __( 'Every sale, its payment and where it is in fulfilment.', 'zestcart' ) } actions={
					<>
						<SectionSwitch value="orders" />
						{ window.zestcart.can_manage !== false && <Suspense fallback={ null }><ExportOrders status={ status } /></Suspense> }
						{ window.zestcart.can_manage !== false && <Button variant="primary" icon="plus" onClick={ () => navigate( { view: 'new' } ) }>{ __( 'Create order', 'zestcart' ) }</Button> }
					</>
				} />

			{ noOrdersYet ? (
				<div className="zc-card">
					<EmptyState icon="orders" title={ __( 'No orders yet', 'zestcart' ) }>
						{ __( 'Orders appear here the moment your store makes a sale, newest first.', 'zestcart' ) }
					</EmptyState>
				</div>
			) : (
				<>
					<div className="zc-toolbar">
						<Tabs
							label={ __( 'Order status', 'zestcart' ) }
							value={ status }
							onChange={ ( v ) => {
								setStatus( v );
								setPage( 1 );
							} }
							tabs={ TABS.filter( ( t ) => t === 'any' || t === status || counts[ t ] > 0 || [ 'processing', 'completed' ].includes( t ) ).map( ( t ) => ( {
								value: t,
								label: t === 'any' ? __( 'All', 'zestcart' ) : STATUS_LABELS[ t ],
								count: counts[ t ],
							} ) ) }
						/>
						{ allLabels.length > 0 && (
							<div className="zc-toolbar__filter">
								<Select
									aria-label={ __( 'Filter by label', 'zestcart' ) }
									value={ label }
									onChange={ ( v ) => { setLabel( v ); setPage( 1 ); } }
									options={ [ { value: '', label: __( 'All labels', 'zestcart' ) }, ...allLabels.map( ( l ) => ( { value: l.slug, label: l.name } ) ) ] }
								/>
							</div>
						) }
						<div className="zc-toolbar__search">
							<TextInput
								aria-label={ __( 'Search orders', 'zestcart' ) }
								type="search"
								placeholder={ __( 'Order number, name or email', 'zestcart' ) }
								prefix={ <Icon name="search" size={ 16 } /> }
								value={ search }
								onChange={ setSearch }
							/>
						</div>
					</div>

					<DataTable
						columns={ columns }
						rows={ data.items }
						loading={ loading && ! data.items.length }
						onRowClick={ ( o ) => navigate( { view: 'edit', id: o.id } ) }
						empty={
							<EmptyState icon="search" title={ __( 'No orders match', 'zestcart' ) }>
								{ query ? sprintf( /* translators: %s: query */ __( 'Nothing found for “%s”.', 'zestcart' ), query ) : __( 'No orders have this status.', 'zestcart' ) }
							</EmptyState>
						}
					/>
					<div className="zc-table-foot">
						<Pagination page={ page } perPage={ PER_PAGE } total={ data.total } onChange={ setPage } />
					</div>
				</>
			) }
		</>
	);
}
