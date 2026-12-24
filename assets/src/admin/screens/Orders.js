/**
 * Orders section: list ↔ order detail, plus Coupons (…&section=coupons) so the
 * menu stays at five items.
 */
import { lazy, Suspense, useEffect, useState } from '@wordpress/element';
import OrderList from './orders/OrderList';
import OrderDetail from './orders/OrderDetail';
import OrderCreate from './orders/OrderCreate';
import CouponList from './coupons/CouponList';
import CouponEditor from './coupons/CouponEditor';
import { onRouteChange, readRoute } from '../route';

// Less-used sections load on demand, keeping the Orders bundle inside its budget.
const AbandonedCarts = lazy( () => import( /* webpackChunkName: "abandoned-carts" */ './orders/AbandonedCarts' ) );
const Subscriptions = lazy( () => import( /* webpackChunkName: "subscriptions" */ './orders/Subscriptions' ) );
const loading = <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;

export default function Orders() {
	const [ route, setRoute ] = useState( readRoute );
	useEffect( () => onRouteChange( setRoute ), [] );

	if ( route.section === 'subscriptions' ) {
		return <Suspense fallback={ loading }><Subscriptions route={ route } /></Suspense>;
	}
	if ( route.section === 'abandoned' ) {
		return <Suspense fallback={ loading }><AbandonedCarts /></Suspense>;
	}
	if ( route.section === 'coupons' ) {
		if ( route.view === 'list' ) {
			return <CouponList />;
		}
		return <CouponEditor key={ route.id || 'new' } id={ route.id } />;
	}
	if ( route.view === 'new' ) {
		return <OrderCreate />;
	}
	return route.view === 'edit' ? <OrderDetail key={ route.id } id={ route.id } /> : <OrderList />;
}
