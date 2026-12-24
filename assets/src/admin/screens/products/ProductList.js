import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, DataTable, EmptyState, Icon, PageHeader, Pagination, Select, Tabs, TextInput, useToast } from '../../../ui';
import { navigate, switchSection } from '../../route';
import { categoryOptions, useCategories } from './categoryData';
import { useTags } from './tagData';
import { ExtensionLinks } from '../../Slots';
import { STATUS_LABELS, STATUS_TONES, TYPE_LABELS, priceLabel, stockBadge } from './format';
import { __, _n, sprintf } from '@wordpress/i18n';

const PER_PAGE = 20;

export default function ProductList() {
	const toast = useToast();
	const [ status, setStatus ] = useState( 'any' );
	const [ search, setSearch ] = useState( '' );
	const [ category, setCategory ] = useState( '' );
	const categories = useCategories();
	const [ tag, setTag ] = useState( '' );
	const tags = useTags();
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( { items: [], counts: null, total: 0 } );
	const [ loading, setLoading ] = useState( true );
	const request = useRef( 0 );

	// Debounce typing.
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
		const params = new URLSearchParams( { status, search: query, category, tag, page: String( page ), per_page: String( PER_PAGE ) } );
		apiFetch( { path: `/zestcart/v1/products?${ params }`, parse: false } )
			.then( async ( res ) => {
				const body = await res.json();
				if ( id === request.current ) {
					setData( { items: body.items, counts: body.counts, total: Number( res.headers.get( 'X-WP-Total' ) ) } );
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load products', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => id === request.current && setLoading( false ) );
	}, [ status, query, category, tag, page, toast ] );

	const counts = data.counts || {};
	const catalogueEmpty = data.counts && counts.any === 0 && counts.archived === 0;

	const columns = [
		{
			key: 'name',
			label: __( 'Product', 'zestcart' ),
			render: ( p ) => (
				<div className="zc-product-cell">
					<span className="zc-product-cell__thumb">
						{ p.image ? <img src={ p.image.url } alt="" /> : <Icon name="image" size={ 16 } /> }
					</span>
					<span>
						<span className="zc-product-cell__name">{ p.name }</span>
						<span className="zc-product-cell__meta">
							{ p.type === 'variable' ? sprintf( /* translators: %s: number of variants. */ _n( '%s variant', '%s variants', p.variant_count, 'zestcart' ), p.variant_count ) : TYPE_LABELS[ p.type ] }
							{ p.subscription?.enabled && __( ' · Subscription', 'zestcart' ) }
							{ p.visibility === 'hidden' && __( ' · Hidden (link only)', 'zestcart' ) }
						</span>
					</span>
				</div>
			),
		},
		{ key: 'sku', label: __( 'SKU', 'zestcart' ), render: ( p ) => p.sku || <span className="zc-muted">—</span> },
		...( categories && categories.length
			? [ { key: 'categories', label: __( 'Category', 'zestcart' ), render: ( p ) => ( p.categories?.length ? <span className="zc-cell-clip" title={ p.categories.map( ( c ) => c.path ).join( ', ' ) }>{ p.categories.map( ( c ) => c.name ).join( ', ' ) }</span> : <span className="zc-muted">—</span> ) } ]
			: [] ),
		{ key: 'stock', label: __( 'Stock', 'zestcart' ), render: stockBadge },
		{ key: 'status', label: __( 'Status', 'zestcart' ), render: ( p ) => <Badge tone={ STATUS_TONES[ p.status ] }>{ STATUS_LABELS[ p.status ] }</Badge> },
		{ key: 'price', label: __( 'Price', 'zestcart' ), align: 'right', render: priceLabel },
	];

	return (
		<>
			<PageHeader
				title={ __( 'Products', 'zestcart' ) }
				description={ __( 'Your catalogue: physical, digital and variable products.', 'zestcart' ) }
				actions={
					<div className="zc-row">
						<ExtensionLinks section="products" />
						<Button icon="products" onClick={ () => switchSection( 'categories' ) }>{ __( 'Categories', 'zestcart' ) }</Button>
						<Button onClick={ () => switchSection( 'tags' ) }>{ __( 'Tags', 'zestcart' ) }</Button>
						<Button onClick={ () => switchSection( 'brands' ) }>{ __( 'Brands', 'zestcart' ) }</Button>
						<Button onClick={ () => switchSection( 'options' ) }>{ __( 'Options', 'zestcart' ) }</Button>
						<Button icon="box" onClick={ () => switchSection( 'stock' ) }>{ __( 'Stock', 'zestcart' ) }</Button>
						<Button icon="sparkles" onClick={ () => switchSection( 'reviews' ) }>{ __( 'Reviews', 'zestcart' ) }</Button>
						<Button variant="primary" icon="plus" onClick={ () => navigate( { view: 'new' } ) }>
							{ __( 'Add product', 'zestcart' ) }
						</Button>
					</div>
				}
			/>

			{ catalogueEmpty ? (
				<div className="zc-card">
					<EmptyState
						icon="products"
						title={ __( 'Add your first product', 'zestcart' ) }
						action={
							<Button variant="primary" icon="plus" onClick={ () => navigate( { view: 'new' } ) }>
								{ __( 'Add product', 'zestcart' ) }
							</Button>
						}
					>
						{ __( 'Start with one product. You can add sizes, colours and stock tracking as you go.', 'zestcart' ) }
					</EmptyState>
				</div>
			) : (
				<>
					<div className="zc-toolbar">
						<Tabs
							label={ __( 'Product status', 'zestcart' ) }
							value={ status }
							onChange={ ( v ) => {
								setStatus( v );
								setPage( 1 );
							} }
							tabs={ [
								{ value: 'any', label: __( 'All', 'zestcart' ), count: counts.any },
								{ value: 'active', label: __( 'Active', 'zestcart' ), count: counts.active },
								{ value: 'draft', label: __( 'Draft', 'zestcart' ), count: counts.draft },
								{ value: 'archived', label: __( 'Archived', 'zestcart' ), count: counts.archived },
							] }
						/>
						{ categories && categories.length > 0 && (
							<div className="zc-toolbar__filter">
								<Select
									aria-label={ __( 'Filter by category', 'zestcart' ) }
									value={ category }
									onChange={ ( v ) => {
										setCategory( v );
										setPage( 1 );
									} }
									options={ categoryOptions( categories, __( 'All categories', 'zestcart' ) ) }
								/>
							</div>
						) }
						{ tags && tags.length > 0 && (
							<div className="zc-toolbar__filter">
								<Select
									aria-label={ __( 'Filter by tag', 'zestcart' ) }
									value={ tag }
									onChange={ ( v ) => {
										setTag( v );
										setPage( 1 );
									} }
									options={ [ { value: '', label: __( 'All tags', 'zestcart' ) } ].concat( tags.map( ( t ) => ( { value: String( t.id ), label: t.name } ) ) ) }
								/>
							</div>
						) }
						<div className="zc-toolbar__search">
							<TextInput
								aria-label={ __( 'Search products', 'zestcart' ) }
								type="search"
								placeholder={ __( 'Search by name or SKU', 'zestcart' ) }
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
						onRowClick={ ( p ) => navigate( { view: 'edit', id: p.id } ) }
						empty={
							<EmptyState icon="search" title={ __( 'No products match', 'zestcart' ) }>
								{ query ? sprintf( /* translators: %s: query */ __( 'Nothing found for “%s”. Try another name or SKU.', 'zestcart' ), query ) : category || tag ? __( 'No products match these filters.', 'zestcart' ) : __( 'No products have this status.', 'zestcart' ) }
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
