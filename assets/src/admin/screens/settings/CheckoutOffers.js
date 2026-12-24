/**
 * Settings → Checkout → Checkout offers: an extra product offered at checkout, optionally at a
 * discount, when the cart matches a rule. Checked from the top; shoppers see the first match.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, MoneyInput, Select, TextInput, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import ProductPicker from '../coupons/ProductPicker';
import { categoryOptions, useCategories } from '../products/categoryData';
import { currency } from '../products/format';
import { __, sprintf } from '@wordpress/i18n';

const blank = () => ( { id: '', enabled: true, product: null, discount: 0, headline: '', when: 'any', targets: [], ids: [], amount: null } );

export default function CheckoutOffers() {
	const toast = useToast();
	const cats = useCategories() || [];
	const [ saved, setSaved ] = useState( null );
	const [ list, setList ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const load = ( l ) => {
		setSaved( l );
		setList( l );
	};
	useEffect( () => {
		api( '/checkout-offers' ).then( load ).catch( () => load( [] ) );
	}, [] );
	if ( saved === null ) {
		return null;
	}
	const dirty = JSON.stringify( list ) !== JSON.stringify( saved );
	const set = ( i, patch ) => setList( list.map( ( o, j ) => ( j === i ? { ...o, ...patch } : o ) ) );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const offers = list.map( ( o ) => ( {
				id: o.id,
				enabled: o.enabled,
				product_id: o.product?.id || 0,
				discount: Number( o.discount ) || 0,
				headline: o.headline,
				when: o.when,
				ids: o.when === 'products' ? o.targets.map( ( t ) => t.id ) : o.ids,
				amount: o.amount,
			} ) );
			load( await api( '/checkout-offers', { method: 'PUT', data: { offers } } ) );
			toast( { title: __( 'Checkout offers saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			toast( { title: __( 'Couldn’t save the checkout offers', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	return (
		<Card
			id="checkout-offers"
			title={ __( 'Checkout offers', 'zestcart' ) }
			description={ __( 'Offer one more product on the checkout page, optionally at a discount, when the cart matches a rule. Offers are checked from the top; shoppers see the first that matches.', 'zestcart' ) }
			actions={ dirty && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }
		>
			<div className="zc-stack">
				{ list.map( ( o, i ) => (
					<div key={ o.id || `new-${ i }` } className="zc-offer-rule">
						<div className="zc-row" style={ { justifyContent: 'space-between' } }>
							<Toggle label={ sprintf( /* translators: %d: offer number. */ __( 'Offer %d', 'zestcart' ), i + 1 ) } checked={ o.enabled } onChange={ ( enabled ) => set( i, { enabled } ) } />
							<Button variant="ghost" size="sm" icon="delete" aria-label={ sprintf( /* translators: %d: offer number. */ __( 'Remove offer %d', 'zestcart' ), i + 1 ) } onClick={ () => setList( list.filter( ( _, j ) => j !== i ) ) } />
						</div>
						<ProductPicker
							label={ __( 'Product to offer', 'zestcart' ) }
							help={ errors[ `${ i }.product_id` ] || __( 'A product without options, so it can be added in one click.', 'zestcart' ) }
							value={ o.product ? [ o.product ] : [] }
							onChange={ ( l ) => set( i, { product: l.length ? l[ l.length - 1 ] : null } ) }
						/>
						<div className="zc-grid-2">
							<TextInput label={ __( 'Discount', 'zestcart' ) } type="number" min="0" max="90" suffix="%" value={ o.discount } error={ errors[ `${ i }.discount` ] } onChange={ ( discount ) => set( i, { discount } ) } help={ __( '0 for the normal price.', 'zestcart' ) } />
							<TextInput label={ __( 'Headline', 'zestcart' ) } placeholder={ __( 'Add this to your order?', 'zestcart' ) } value={ o.headline } onChange={ ( headline ) => set( i, { headline } ) } />
						</div>
						<Select
							label={ __( 'Show it when', 'zestcart' ) }
							value={ o.when }
							onChange={ ( when ) => set( i, { when } ) }
							options={ [
								{ value: 'any', label: __( 'The cart has anything in it', 'zestcart' ) },
								{ value: 'products', label: __( 'The cart has one of these products', 'zestcart' ) },
								{ value: 'categories', label: __( 'The cart has a product from these categories', 'zestcart' ) },
								{ value: 'min_subtotal', label: __( 'The cart is worth at least', 'zestcart' ) },
							] }
						/>
						{ o.when === 'products' && <ProductPicker label={ __( 'Products', 'zestcart' ) } help={ errors[ `${ i }.ids` ] } value={ o.targets } onChange={ ( targets ) => set( i, { targets } ) } /> }
						{ o.when === 'categories' && (
							<Select
								label={ __( 'Category', 'zestcart' ) }
								help={ errors[ `${ i }.ids` ] || __( 'Includes its subcategories.', 'zestcart' ) }
								value={ o.ids[ 0 ] ? String( o.ids[ 0 ] ) : '' }
								onChange={ ( v ) => set( i, { ids: v ? [ Number( v ) ] : [] } ) }
								options={ categoryOptions( cats, __( 'Choose…', 'zestcart' ) ) }
							/>
						) }
						{ o.when === 'min_subtotal' && <MoneyInput label={ __( 'Cart subtotal', 'zestcart' ) } currency={ currency() } value={ o.amount } error={ errors[ `${ i }.amount` ] } onChange={ ( amount ) => set( i, { amount } ) } /> }
					</div>
				) ) }
				{ errors.offers && <p className="zc-field__error">{ errors.offers }</p> }
				<div><Button size="sm" icon="plus" onClick={ () => setList( [ ...list, blank() ] ) }>{ __( 'Add offer', 'zestcart' ) }</Button></div>
			</div>
		</Card>
	);
}
