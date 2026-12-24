import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, DataTable, EmptyState, Icon, PageHeader, Pagination, TextInput, useToast } from '../../ui';
import { formatMoney, timeAgo } from '../api';
import { ExtensionLinks } from '../Slots';
import exportUrl from '../exportUrl';
import { __, _n, sprintf } from '@wordpress/i18n';

const PER_PAGE = 20;

export default function Customers() {
	const toast = useToast();
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( { items: [], total: null } );
	const [ loading, setLoading ] = useState( true );
	const request = useRef( 0 );
	const currency = window.zestcart.settings.currency;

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
		const params = new URLSearchParams( { search: query, page: String( page ), per_page: String( PER_PAGE ) } );
		apiFetch( { path: `/zestcart/v1/customers?${ params }`, parse: false } )
			.then( async ( res ) => {
				const body = await res.json();
				if ( id === request.current ) {
					setData( { items: body.items, total: Number( res.headers.get( 'X-WP-Total' ) ) } );
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load customers', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => id === request.current && setLoading( false ) );
	}, [ query, page, toast ] );

	const columns = [
		{
			key: 'name',
			label: __( 'Customer', 'zestcart' ),
			render: ( c ) => (
				<span>
					<span className="zc-product-cell__name">{ `${ c.first_name } ${ c.last_name }`.trim() || c.email }</span>
					<span className="zc-product-cell__meta">{ c.email }</span>
				</span>
			),
		},
		{
			key: 'account',
			label: __( 'Type', 'zestcart' ),
			render: ( c ) => (
				<span className="zc-row">
					<Badge tone={ c.has_account ? 'brand' : 'neutral' } dot={ false }>{ c.has_account ? __( 'Account', 'zestcart' ) : __( 'Guest', 'zestcart' ) }</Badge>
					{ c.marketing && <span title={ __( 'Agreed to marketing emails', 'zestcart' ) }><Badge tone="success" dot={ false }>{ __( 'Subscribed', 'zestcart' ) }</Badge></span> }
				</span>
			),
		},
		{ key: 'orders', label: __( 'Orders', 'zestcart' ), align: 'right', render: ( c ) => c.order_count },
		{ key: 'spent', label: __( 'Total spent', 'zestcart' ), align: 'right', render: ( c ) => <strong>{ formatMoney( c.total_spent, currency ) }</strong> },
		{ key: 'last', label: __( 'Last order', 'zestcart' ), align: 'right', render: ( c ) => timeAgo( c.last_order_at ) },
	];

	const noneYet = ! query && data.total === 0;

	return (
		<>
			<PageHeader title={ __( 'Customers', 'zestcart' ) } description={ __( 'Everyone who has ordered from you, guest or account holder.', 'zestcart' ) } actions={ <div className="zc-row"><ExtensionLinks section="customers" /><Button icon="download" href={ exportUrl( 'customers/export' ) }>{ __( 'Export CSV', 'zestcart' ) }</Button></div> } />
			{ noneYet ? (
				<div className="zc-card">
					<EmptyState icon="customers" title={ __( 'No customers yet', 'zestcart' ) }>
						{ __( 'Customers are added automatically when they place their first order, as a guest or with an account.', 'zestcart' ) }
					</EmptyState>
				</div>
			) : (
				<>
					<div className="zc-toolbar">
						<span className="zc-muted">{ data.total !== null && sprintf( /* translators: %s: number of customers. */ _n( '%s customer', '%s customers', data.total, 'zestcart' ), data.total ) }</span>
						<div className="zc-toolbar__search">
							<TextInput
								aria-label={ __( 'Search customers', 'zestcart' ) }
								type="search"
								placeholder={ __( 'Name, email or phone', 'zestcart' ) }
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
						onRowClick={ ( c ) => ( window.location.href = `${ window.zestcart.urls.orders }&search=${ encodeURIComponent( c.email ) }` ) }
						empty={
							<EmptyState icon="search" title={ __( 'No customers match', 'zestcart' ) }>
								{ sprintf( /* translators: %s: search text. */ __( 'Nothing found for “%s”.', 'zestcart' ), query ) }
							</EmptyState>
						}
					/>
					<div className="zc-table-foot">
						<Pagination page={ page } perPage={ PER_PAGE } total={ data.total || 0 } onChange={ setPage } />
					</div>
				</>
			) }
		</>
	);
}
