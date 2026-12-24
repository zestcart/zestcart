/**
 * Settings → Checkout → Slide-out cart.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, TextInput, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import ProductPicker from '../coupons/ProductPicker';
import { __ } from '@wordpress/i18n';

export default function CartDrawer() {
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ v, setV ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const load = ( d ) => {
		const x = { enabled: d.enabled, open_on_add: d.open_on_add, free_bar: d.free_bar, bump_text: d.bump_text, bump: d.bump_product ? [ d.bump_product ] : [] };
		setSaved( x );
		setV( x );
	};
	useEffect( () => {
		api( '/cart-drawer' ).then( load ).catch( ( e ) => toast( { title: __( 'Couldn’t load cart settings', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );

	if ( ! v ) {
		return null;
	}
	const set = ( k ) => ( x ) => {
		setV( ( o ) => ( { ...o, [ k ]: x } ) );
		setErrors( {} );
	};
	const dirty = JSON.stringify( v ) !== JSON.stringify( saved );

	const save = async () => {
		setBusy( true );
		try {
			const { bump, ...rest } = v;
			load( await api( '/cart-drawer', { method: 'PUT', data: { ...rest, bump_product_id: bump.length ? bump[ bump.length - 1 ].id : 0 } } ) );
			toast( { title: __( 'Cart settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card
			id="cart-drawer"
			title={ __( 'Slide-out cart', 'zestcart' ) }
			description={ __( 'The cart icon in your header opens the cart over the page, so shoppers keep browsing.', 'zestcart' ) }
			actions={ dirty && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }
		>
			<div className="zc-stack">
				<Toggle label={ __( 'Open the cart in a slide-out panel', 'zestcart' ) } help={ __( 'Off: the cart icon goes to the Cart page.', 'zestcart' ) } checked={ v.enabled } onChange={ set( 'enabled' ) } />
				{ v.enabled && (
					<>
						<Toggle label={ __( 'Open it when something is added', 'zestcart' ) } help={ __( 'Shows what was added, with Checkout one tap away.', 'zestcart' ) } checked={ v.open_on_add } onChange={ set( 'open_on_add' ) } />
						<Toggle label={ __( 'Show the free-delivery bar', 'zestcart' ) } help={ __( '“Add ₹X more for free delivery”, from your Free delivery minimum in Shipping.', 'zestcart' ) } checked={ v.free_bar } onChange={ set( 'free_bar' ) } />
						<ProductPicker
							label={ __( 'Suggest a product', 'zestcart' ) }
							help={ errors.bump_product_id || __( 'Offered with a one-click Add button while it isn’t in the cart. Pick a product without options. Leave empty for none.', 'zestcart' ) }
							value={ v.bump.slice( -1 ) }
							onChange={ ( list ) => set( 'bump' )( list.slice( -1 ) ) }
						/>
						{ v.bump.length > 0 && <TextInput label={ __( 'Heading', 'zestcart' ) } value={ v.bump_text } onChange={ set( 'bump_text' ) } help={ __( 'E.g. “Goes well with” or “Customers also buy”.', 'zestcart' ) } /> }
					</>
				) }
			</div>
		</Card>
	);
}
