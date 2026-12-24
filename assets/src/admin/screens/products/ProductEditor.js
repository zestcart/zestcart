import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	Badge,
	Button,
	Card,
	EmptyState,
	Icon,
	ImagePicker,
	Modal,
	MoneyInput,
	Select,
	TextInput,
	Toggle,
	useToast,
} from '../../../ui';
import { api } from '../../api';
import { navigate } from '../../route';
import VariantsEditor from './VariantsEditor';
import DownloadsCard from './DownloadsCard';
import SubscriptionCard from './SubscriptionCard';
import QuantityCard from './QuantityCard';
import CategoryPicker from './CategoryPicker';
import TagPicker from './TagPicker';
import BrandPicker from './BrandPicker';
import { refreshBrands } from './brandData';
import { refreshTags } from './tagData';
import RichText from '../../RichText';
import TabsEditor from './TabsEditor';
import ProductPicker from '../coupons/ProductPicker';
import { Slot } from '../../Slots';
import { STATUS_LABELS, STATUS_TONES, TYPE_LABELS, currency } from './format';
import { __, _n, sprintf } from '@wordpress/i18n';

const BLANK = {
	type: 'simple',
	digital: false,
	status: 'draft',
	visibility: 'visible',
	shipping_class: '',
	name: '',
	slug: '',
	sku: '',
	description: '',
	short_description: '',
	price: null,
	compare_at_price: null,
	cost_price: null,
	manage_stock: false,
	stock_quantity: null,
	stock_status: 'in_stock',
	allow_backorders: false,
	low_stock_threshold: null,
	quantity_min: null,
	quantity_max: null,
	quantity_step: null,
	order_limits_exempt: false,
	tax_class: 'standard',
	weight: null,
	length: null,
	width: null,
	height: null,
	external_url: '',
	image: null,
	gallery: [],
	category_ids: [],
	tags: [],
	brand: '',
	options: [],
	variants: [],
	downloads: { files: [], limit: null, expiry_days: null },
	subscription: { enabled: false, interval: 1, period: 'month', trial_days: 0, signup_fee: null, length: null },
	tabs: [],
	related: [],
};

const TYPE_HELP = {
	simple: __( 'A physical item you ship.', 'zestcart' ),
	variable: __( 'Comes in options like size or colour, each with its own price and stock.', 'zestcart' ),
	digital: __( 'A file or licence. No shipping.', 'zestcart' ),
	external: __( 'Sold on another site. Links out instead of adding to cart.', 'zestcart' ),
};

/**
 * API product → editor state.
 *
 * @param {Object} p
 */
function fromApi( p ) {
	return {
		...BLANK,
		...p,
		sku: p.sku || '',
		external_url: p.external_url || '',
		image: p.image,
		gallery: p.gallery || [],
		// Tags by name: what the editor shows and sends back.
		tags: ( p.tags || [] ).map( ( t ) => t.name ),
		// The brand by name; a new name becomes a brand on save.
		brand: p.brand?.name || '',
		options: p.options || [],
		variants: ( p.variants || [] ).map( ( v ) => ( { ...v, sku: v.sku || '' } ) ),
		tabs: p.tabs || [],
		// Picked related products as { id, name } for the picker; sent back as related_ids.
		related: p.related || [],
	};
}

/**
 * Editor state → API payload.
 *
 * @param {Object} s
 */
function toApi( s ) {
	const { image, gallery, id, created_at: c, updated_at: u, categories, brand_id: b, related, ...rest } = s; // eslint-disable-line no-unused-vars
	return {
		...rest,
		category_ids: [ ...( rest.category_ids || [] ) ].sort( ( x, y ) => x - y ),
		image_id: image?.id ?? null,
		gallery_ids: gallery.map( ( g ) => g.id ),
		// Tabs with a title and content; half-filled ones are dropped on save.
		tabs: ( rest.tabs || [] ).filter( ( t ) => ( t.title || '' ).trim() && ( t.content || '' ).trim() ),
		related_ids: ( related || [] ).map( ( r ) => r.id ),
	};
}

/** Help under the cost field: who sees it, and the margin at the current price. */
function costHelp( price, cost ) {
	const base = __( 'What one costs you. Customers never see it; the Profit report uses it.', 'zestcart' );
	if ( ! price || cost === null || cost === undefined ) {
		return base;
	}
	return `${ base } ${ sprintf( /* translators: %s: profit margin, as a percentage. */ __( 'Margin at this price: %s%%.', 'zestcart' ), Math.round( ( ( price - cost ) / price ) * 100 ) ) }`;
}

export default function ProductEditor( { id } ) {
	const toast = useToast();
	const isNew = ! id;
	const [ saved, setSaved ] = useState( isNew ? BLANK : null );
	const [ values, setValues ] = useState( isNew ? BLANK : null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ loadError, setLoadError ] = useState( null );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const [ panels, setPanels ] = useState( [] );
	const [ shippingClasses, setShippingClasses ] = useState( [] );
	useEffect( () => {
		api( '/shipping-classes' ).then( setShippingClasses ).catch( () => {} );
	}, [] );
	const loadPanels = () => api( `/products/${ id }` ).then( ( p ) => setPanels( p.panels || [] ) );
	const money = currency();
	const units = window.zestcart.settings;

	useEffect( () => {
		if ( isNew ) {
			return;
		}
		api( `/products/${ id }` )
			.then( ( { panels: extra, ...p } ) => {
				setPanels( extra || [] );
				const state = fromApi( p );
				setSaved( state );
				setValues( state );
			} )
			.catch( ( e ) => setLoadError( e.message ) );
	}, [ id, isNew ] );

	const dirty = useMemo( () => values && JSON.stringify( toApi( values ) ) !== JSON.stringify( toApi( saved ) ), [ values, saved ] );

	// Warn before leaving with unsaved changes.
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( e ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	if ( loadError ) {
		return (
			<div className="zc-card">
				<EmptyState icon="warning" title={ __( 'Product not found', 'zestcart' ) } action={ <Button onClick={ () => navigate( { view: 'list' } ) }>{ __( 'Back to products', 'zestcart' ) }</Button> }>
					{ loadError }
				</EmptyState>
			</div>
		);
	}
	if ( ! values ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /><span className="zc-skeleton" /></div>;
	}

	const set = ( key ) => ( v ) => {
		setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
		setErrors( ( prev ) => ( { ...prev, [ key ]: undefined } ) );
	};
	const num = ( v ) => ( v === '' || v === null ? null : v );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const result = await api( isNew ? '/products' : `/products/${ id }`, { method: isNew ? 'POST' : 'PUT', data: toApi( values ) } );
			const state = fromApi( result );
			setSaved( state );
			setValues( state );
			// New tag names became tags: refresh the shared list for suggestions and the Tags screen.
			if ( values.tags.some( ( t ) => ! saved?.tags?.includes( t ) ) ) {
				refreshTags();
			}
			if ( values.brand && values.brand !== saved?.brand ) {
				refreshBrands();
			}
			toast( { title: isNew ? __( 'Product created', 'zestcart' ) : __( 'Product saved', 'zestcart' ) } );
			if ( isNew ) {
				navigate( { view: 'edit', id: result.id }, true );
			}
		} catch ( e ) {
			const fields = e?.data?.fields || {};
			setErrors( fields );
			const n = Object.keys( fields ).length;
			toast( { title: __( 'Couldn’t save product', 'zestcart' ), body: n ? sprintf( /* translators: %s: number of fields. */ _n( '%s field needs fixing.', '%s fields need fixing.', n, 'zestcart' ), n ) : e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	const remove = async () => {
		setBusy( true );
		try {
			await api( `/products/${ id }`, { method: 'DELETE' } );
			setSaved( values ); // Clear dirty so we can leave.
			toast( { title: __( 'Product deleted', 'zestcart' ) } );
			navigate( { view: 'list' } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete product', 'zestcart' ), body: e.message, tone: 'danger' } );
			setBusy( false );
		}
	};

	const back = () => {
		// eslint-disable-next-line no-alert
		if ( ! dirty || window.confirm( __( 'Leave without saving? Your changes will be lost.', 'zestcart' ) ) ) {
			navigate( { view: 'list' } );
		}
	};

	const { type } = values;
	// Products with variants can be delivered as downloads (software tiers, ebook formats…).
	const downloadable = type === 'digital' || ( type === 'variable' && values.digital );
	const ships = type === 'simple' || ( type === 'variable' && ! values.digital );
	const hasStock = type === 'simple' || type === 'digital';

	return (
		<form
			noValidate
			style={ { paddingBottom: dirty ? 24 : 0 } }
			onSubmit={ ( e ) => {
				e.preventDefault();
				save();
			} }
		>
			<header className="zc-editor-head">
				<button type="button" className="zc-back" onClick={ back } aria-label={ __( 'Back to products', 'zestcart' ) }>
					<Icon name="arrow-left" size={ 18 } />
				</button>
				<div className="zc-editor-head__title">
					<h1>{ isNew ? __( 'New product', 'zestcart' ) : saved.name || __( 'Untitled product', 'zestcart' ) }</h1>
					{ ! isNew && <Badge tone={ STATUS_TONES[ saved.status ] }>{ STATUS_LABELS[ saved.status ] }</Badge> }
				</div>
				<div className="zc-row">
					{ ! isNew && saved.url && saved.status !== 'archived' && (
						<Button variant="secondary" icon="external" href={ saved.url } target="_blank" rel="noopener">
							{ saved.status === 'draft' ? __( 'Preview', 'zestcart' ) : __( 'View product', 'zestcart' ) }
						</Button>
					) }
					{ ! isNew && (
						<Button variant="ghost" icon="delete" onClick={ () => setConfirmDelete( true ) }>
							{ __( 'Delete', 'zestcart' ) }
						</Button>
					) }
					<Button variant="primary" type="submit" busy={ busy } disabled={ ! dirty && ! isNew }>
						{ isNew ? __( 'Create product', 'zestcart' ) : __( 'Save', 'zestcart' ) }
					</Button>
				</div>
			</header>

			<div className="zc-editor">
				<div className="zc-editor__main">
					<Card>
						<div className="zc-stack">
							<TextInput label={ __( 'Name', 'zestcart' ) } required value={ values.name } onChange={ set( 'name' ) } error={ errors.name } placeholder={ __( 'e.g. Trail Runner Socks', 'zestcart' ) } />
							<RichText
								label={ __( 'Short description', 'zestcart' ) }
								small
								value={ values.short_description }
								onChange={ set( 'short_description' ) }
								help={ __( 'One or two lines shown next to the price.', 'zestcart' ) }
							/>
							<RichText label={ __( 'Description', 'zestcart' ) } value={ values.description } onChange={ set( 'description' ) } error={ errors.description } />
						</div>
					</Card>

					<Card title={ __( 'Media', 'zestcart' ) }>
						<ImagePicker image={ values.image } gallery={ values.gallery } onChange={ ( m ) => setValues( ( prev ) => ( { ...prev, ...m } ) ) } />
					</Card>

					{ type !== 'variable' && (
						<Card title={ __( 'Pricing', 'zestcart' ) }>
							<div className="zc-stack">
								<div className="zc-grid-2">
									<MoneyInput label={ __( 'Price', 'zestcart' ) } help={ __( 'What customers pay. Whether it includes tax is set in Settings → General.', 'zestcart' ) } required currency={ money } value={ values.price } onChange={ set( 'price' ) } error={ errors.price } />
									<MoneyInput
										label={ __( 'Compare-at price', 'zestcart' ) }
										currency={ money }
										value={ values.compare_at_price }
										onChange={ set( 'compare_at_price' ) }
										error={ errors.compare_at_price }
										help={ __( 'Shown struck through to mark a sale.', 'zestcart' ) }
									/>
								</div>
								<div className="zc-grid-2">
									<MoneyInput
										label={ __( 'Cost price', 'zestcart' ) }
										currency={ money }
										value={ values.cost_price }
										onChange={ set( 'cost_price' ) }
										error={ errors.cost_price }
										help={ costHelp( values.price, values.cost_price ) }
									/>
								</div>
								{ type === 'external' && (
									<TextInput
										label={ __( 'Product link', 'zestcart' ) }
										required
										type="url"
										placeholder="https://"
										value={ values.external_url }
										onChange={ set( 'external_url' ) }
										error={ errors.external_url }
										help={ __( 'Where the Buy button sends customers.', 'zestcart' ) }
									/>
								) }
							</div>
						</Card>
					) }

					{ type !== 'external' && (
						<SubscriptionCard
							value={ values.subscription }
							price={ type === 'variable' ? values.variants?.[ 0 ]?.price : values.price }
							currency={ money }
							errors={ errors }
							onChange={ set( 'subscription' ) }
						/>
					) }

					{ downloadable && (
						<DownloadsCard
							variants={ type === 'variable' ? ( values.variants || [] ).map( ( v ) => Object.values( v.attributes || {} ).join( ' / ' ) ).filter( Boolean ) : [] }
							value={ values.downloads }
							errors={ errors }
							onChange={ ( next ) =>
								setValues( ( prev ) => ( { ...prev, downloads: typeof next === 'function' ? next( prev ) : next } ) )
							}
						/>
					) }

					{ hasStock && (
						<Card
							title={ __( 'Inventory', 'zestcart' ) }
							actions={ id ? <Button size="sm" variant="ghost" href={ `${ window.zestcart.urls.products }&section=stock&tab=history&product=${ id }` }>{ __( 'Stock history', 'zestcart' ) }</Button> : null }
						>
							<div className="zc-stack">
								<TextInput label={ __( 'SKU', 'zestcart' ) } value={ values.sku } onChange={ set( 'sku' ) } error={ errors.sku } help={ __( 'Your own code for this product. Must be unique.', 'zestcart' ) } />
								<Toggle
									label={ __( 'Track stock', 'zestcart' ) }
									help={ __( 'Stock goes down with each sale.', 'zestcart' ) }
									checked={ values.manage_stock }
									onChange={ ( on ) => setValues( ( prev ) => ( { ...prev, manage_stock: on, stock_quantity: on ? prev.stock_quantity ?? 0 : prev.stock_quantity } ) ) }
								/>
								{ values.manage_stock ? (
									<>
										<div className="zc-grid-2">
											<TextInput
												label={ __( 'Quantity', 'zestcart' ) } help={ __( 'Units in stock now. Each sale takes them off; cancellations put them back.', 'zestcart' ) }
												type="number"
												min="0"
												value={ values.stock_quantity ?? 0 }
												onChange={ ( v ) => set( 'stock_quantity' )( v === '' ? 0 : Number( v ) ) }
												error={ errors.stock_quantity }
											/>
											<TextInput
												label={ __( 'Low stock alert at', 'zestcart' ) } help={ __( 'You get a Low stock email when stock falls to this. Blank: 5.', 'zestcart' ) }
												type="number"
												min="0"
												placeholder="5"
												value={ values.low_stock_threshold ?? '' }
												onChange={ ( v ) => set( 'low_stock_threshold' )( v === '' ? null : Number( v ) ) }
												error={ errors.low_stock_threshold }
											/>
										</div>
										<Toggle
											label={ __( 'Keep selling when out of stock', 'zestcart' ) }
											help={ __( 'Orders are accepted as backorders.', 'zestcart' ) }
											checked={ values.allow_backorders }
											onChange={ set( 'allow_backorders' ) }
										/>
									</>
								) : (
									<Select
										label={ __( 'Availability', 'zestcart' ) }
										value={ values.stock_status }
										onChange={ set( 'stock_status' ) }
										options={ [
											{ value: 'in_stock', label: __( 'In stock', 'zestcart' ) },
											{ value: 'out_of_stock', label: __( 'Out of stock', 'zestcart' ) },
											{ value: 'backorder', label: __( 'On backorder', 'zestcart' ) },
										] }
									/>
								) }
							</div>
						</Card>
					) }

					{ type === 'variable' && (
						<VariantsEditor
							options={ values.options }
							variants={ values.variants }
							errors={ errors }
							currency={ money }
							onChange={ ( patch ) => {
								setValues( ( prev ) => ( { ...prev, ...patch } ) );
								setErrors( {} );
							} }
						/>
					) }

					{ type !== 'external' && (
						<QuantityCard
							values={ values }
							errors={ errors }
							onChange={ ( patch ) => setValues( ( prev ) => ( { ...prev, ...patch } ) ) }
						/>
					) }

					{ ships && (
						<Card title={ __( 'Shipping', 'zestcart' ) } description={ __( 'Used to work out shipping rates.', 'zestcart' ) }>
							<div className="zc-shipping-grid">
								<TextInput label={ __( 'Weight', 'zestcart' ) } help={ __( 'For weight-based delivery charges.', 'zestcart' ) } type="number" min="0" step="any" suffix={ units.weight_unit } value={ values.weight ?? '' } onChange={ ( v ) => set( 'weight' )( num( v ) ) } error={ errors.weight } />
								<TextInput label={ __( 'Length', 'zestcart' ) } type="number" min="0" step="any" suffix={ units.dimension_unit } value={ values.length ?? '' } onChange={ ( v ) => set( 'length' )( num( v ) ) } error={ errors.length } />
								<TextInput label={ __( 'Width', 'zestcart' ) } type="number" min="0" step="any" suffix={ units.dimension_unit } value={ values.width ?? '' } onChange={ ( v ) => set( 'width' )( num( v ) ) } error={ errors.width } />
								<TextInput label={ __( 'Height', 'zestcart' ) } type="number" min="0" step="any" suffix={ units.dimension_unit } value={ values.height ?? '' } onChange={ ( v ) => set( 'height' )( num( v ) ) } error={ errors.height } />
							</div>
							{ shippingClasses.length > 0 && (
								<div style={ { marginTop: 16, maxWidth: 320 } }>
									<Select
										label={ __( 'Shipping class', 'zestcart' ) }
										value={ values.shipping_class || '' }
										onChange={ set( 'shipping_class' ) }
										options={ [ { value: '', label: __( 'None', 'zestcart' ) }, ...shippingClasses.map( ( c ) => ( { value: c.slug, label: c.name } ) ) ] }
										help={ __( 'Flat rate delivery can charge extra per item of a class. Set it in Settings → Shipping.', 'zestcart' ) }
									/>
								</div>
							) }
						</Card>
					) }

					<Card
						title={ __( 'Product page tabs', 'zestcart' ) }
						description={ __( 'Extra tabs under this product, after Description and Additional information. Tabs for every product are in Settings → General → Product page.', 'zestcart' ) }
					>
						<TabsEditor value={ values.tabs } onChange={ set( 'tabs' ) } />
					</Card>

					<Card title={ __( 'Related products', 'zestcart' ) } description={ __( 'Shown first under “You may also like”. The rest comes from the same categories.', 'zestcart' ) }>
						<ProductPicker
							label={ __( 'Products to suggest', 'zestcart' ) }
							value={ ( values.related || [] ).filter( ( r ) => r.id !== values.id ) }
							onChange={ ( list ) => set( 'related' )( list.slice( 0, 12 ) ) }
							help={ __( 'Up to 12, in this order.', 'zestcart' ) }
						/>
					</Card>
				</div>

				<aside className="zc-editor__side">
					<Card title={ __( 'Product type', 'zestcart' ) } className="zc-editor__type">
						<div className="zc-stack">
							<Select
								aria-label={ __( 'Product type', 'zestcart' ) }
								value={ type }
								onChange={ set( 'type' ) }
								options={ Object.entries( TYPE_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ) }
								help={ TYPE_HELP[ type ] }
							/>
							{ type === 'variable' && (
								<Toggle
									label={ __( 'Delivered as a download', 'zestcart' ) }
									help={ __( 'No shipping: buyers get files instead. Each file can go to every option or only some.', 'zestcart' ) }
									checked={ !! values.digital }
									onChange={ set( 'digital' ) }
								/>
							) }
						</div>
					</Card>

					<Card title={ __( 'Status', 'zestcart' ) }>
						<Select
							aria-label={ __( 'Status', 'zestcart' ) }
							value={ values.status }
							onChange={ set( 'status' ) }
							error={ errors.status }
							options={ [
								{ value: 'draft', label: __( 'Draft — hidden from the store', 'zestcart' ) },
								{ value: 'active', label: __( 'Active — on sale', 'zestcart' ) },
								{ value: 'archived', label: __( 'Archived — kept for records', 'zestcart' ) },
							] }
						/>
						{ values.status === 'active' && (
							<div style={ { marginTop: 12 } }>
								<Select
									label={ __( 'Visibility', 'zestcart' ) }
									value={ values.visibility || 'visible' }
									onChange={ set( 'visibility' ) }
									options={ [
										{ value: 'visible', label: __( 'Shown in the shop', 'zestcart' ) },
										{ value: 'hidden', label: __( 'Hidden — link only', 'zestcart' ) },
									] }
									help={ values.visibility === 'hidden' ? __( 'Not listed in the shop, categories or tags, and not shown to search engines. Anyone with the link can still buy it: share it in emails, invoices or private offers.', 'zestcart' ) : undefined }
								/>
							</div>
						) }
					</Card>

					<CategoryPicker value={ values.category_ids || [] } onChange={ set( 'category_ids' ) } />

					<BrandPicker value={ values.brand } onChange={ set( 'brand' ) } error={ errors.brand } />
					<TagPicker value={ values.tags || [] } onChange={ set( 'tags' ) } error={ errors.tags } />


					{ type !== 'external' && (
						<Card title={ __( 'Tax', 'zestcart' ) }>
							<Select
								aria-label={ __( 'Tax class', 'zestcart' ) }
								value={ values.tax_class || 'standard' }
								onChange={ set( 'tax_class' ) }
								options={ [
									{ value: 'standard', label: __( 'Standard rate', 'zestcart' ) },
									{ value: 'reduced', label: __( 'Reduced rate', 'zestcart' ) },
									{ value: 'zero', label: __( 'Zero rate (no tax)', 'zestcart' ) },
								] }
								help={ __( 'Which tax rates apply. Set the rates in Settings → Tax.', 'zestcart' ) }
							/>
						</Card>
					) }

					<Card title={ __( 'Link', 'zestcart' ) }>
						<TextInput
							aria-label={ __( 'URL handle', 'zestcart' ) }
							prefix="/product/"
							placeholder={ values.name ? values.name.toLowerCase().trim().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' ) : 'made-from-name' }
							value={ values.slug }
							onChange={ set( 'slug' ) }
							help={ __( 'Leave blank to make it from the name.', 'zestcart' ) }
						/>
					</Card>
					{ ! isNew && <Slot name="product.sidebar" panels={ panels } context={ { product: saved } } onChanged={ loadPanels } /> }
				</aside>
			</div>

			{ dirty && ! isNew && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg">
						<Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved changes', 'zestcart' ) }
					</span>
					<div className="zc-row">
						<Button variant="ghost" onClick={ () => { setValues( saved ); setErrors( {} ); } } disabled={ busy }>
							{ __( 'Discard', 'zestcart' ) }
						</Button>
						<Button variant="primary" type="submit" busy={ busy }>
							{ __( 'Save', 'zestcart' ) }
						</Button>
					</div>
				</div>
			) }

			<Modal
				open={ confirmDelete }
				title={ __( 'Delete this product?', 'zestcart' ) }
				size="sm"
				onClose={ () => setConfirmDelete( false ) }
				footer={
					<>
						<Button onClick={ () => setConfirmDelete( false ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy } onClick={ remove }>
							{ __( 'Delete permanently', 'zestcart' ) }
						</Button>
					</>
				}
			>
				{ values.variants.length ? sprintf( /* translators: 1: product name, 2: number of variants. */ _n( '“%1$s” and its %2$s variant will be removed. Past orders keep their copy. To hide it but keep it, set Status to Archived instead.', '“%1$s” and its %2$s variants will be removed. Past orders keep their copy. To hide it but keep it, set Status to Archived instead.', values.variants.length, 'zestcart' ), saved.name, values.variants.length ) : sprintf( /* translators: %s: product name. */ __( '“%s” will be removed. Past orders keep their copy. To hide it but keep it, set Status to Archived instead.', 'zestcart' ), saved.name ) }
			</Modal>
		</form>
	);
}
