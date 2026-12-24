import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, DataTable, EmptyState, Icon, PageHeader, Pagination, TextInput, useToast } from '../../../ui';
import { navigate } from '../../route';
import SectionSwitch from '../orders/SectionSwitch';
import { STATE_LABELS, STATE_TONES, discountLabel, expiryLabel, usesLabel } from './format';
import { __, sprintf } from '@wordpress/i18n';

const PER_PAGE = 20;

export default function CouponList() {
	const toast = useToast();
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( { items: [], total: 0 } );
	const [ loading, setLoading ] = useState( true );
	const [ everLoaded, setEverLoaded ] = useState( null ); // Total with no search, to tell "none yet" from "no matches".
	const request = useRef( 0 );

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
		apiFetch( { path: `/zestcart/v1/coupons?${ params }`, parse: false } )
			.then( async ( res ) => {
				const items = await res.json();
				if ( id === request.current ) {
					const total = Number( res.headers.get( 'X-WP-Total' ) );
					setData( { items, total } );
					if ( ! query ) {
						setEverLoaded( total );
					}
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load coupons', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => id === request.current && setLoading( false ) );
	}, [ query, page, toast ] );

	const columns = [
		{
			key: 'code',
			label: __( 'Code', 'zestcart' ),
			render: ( c ) => (
				<span>
					<span className="zc-product-cell__name zc-mono">{ c.code }</span>
					{ c.description && <span className="zc-product-cell__meta">{ c.description }</span> }
				</span>
			),
		},
		{ key: 'discount', label: __( 'Discount', 'zestcart' ), render: ( c ) => discountLabel( c ) },
		{ key: 'uses', label: __( 'Used', 'zestcart' ), align: 'right', render: ( c ) => usesLabel( c ) },
		{ key: 'expires', label: __( 'Ends', 'zestcart' ), render: ( c ) => <span className="zc-muted-strong">{ expiryLabel( c ) }</span> },
		{ key: 'state', label: __( 'Status', 'zestcart' ), render: ( c ) => <Badge tone={ STATE_TONES[ c.state ] }>{ STATE_LABELS[ c.state ] }</Badge> },
	];

	const add = <Button variant="primary" icon="plus" onClick={ () => navigate( { view: 'new' } ) }>{ __( 'Add coupon', 'zestcart' ) }</Button>;

	return (
		<>
			<PageHeader
				title={ __( 'Coupons', 'zestcart' ) }
				description={ __( 'Discount codes shoppers enter in the cart or at checkout.', 'zestcart' ) }
				actions={
					<>
						<SectionSwitch value="coupons" />
						{ add }
					</>
				}
			/>

			{ everLoaded === 0 ? (
				<div className="zc-card">
					<EmptyState icon="coupon" title={ __( 'No coupons yet', 'zestcart' ) } action={ add }>
						{ __( 'Create a code for a percentage or fixed amount off, free delivery, or both — with optional dates, limits and products.', 'zestcart' ) }
					</EmptyState>
				</div>
			) : (
				<>
					<div className="zc-toolbar">
						<div className="zc-toolbar__search">
							<TextInput aria-label={ __( 'Search coupons', 'zestcart' ) } placeholder={ __( 'Search codes', 'zestcart' ) } prefix={ <Icon name="search" size={ 16 } /> } value={ search } onChange={ setSearch } />
						</div>
					</div>
					<DataTable
						columns={ columns }
						rows={ data.items }
						loading={ loading && ! data.items.length }
						onRowClick={ ( c ) => navigate( { view: 'edit', id: c.id } ) }
						empty={ <EmptyState icon="search" title={ __( 'No coupons match', 'zestcart' ) }>{ sprintf( /* translators: %s: query */ __( 'Nothing found for “%s”.', 'zestcart' ), query ) }</EmptyState> }
					/>
					<div className="zc-table-foot">
						<Pagination page={ page } perPage={ PER_PAGE } total={ data.total } onChange={ setPage } />
					</div>
				</>
			) }
		</>
	);
}
