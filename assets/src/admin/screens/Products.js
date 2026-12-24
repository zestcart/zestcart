/**
 * Products section: list ↔ editor, plus Categories (…&section=categories), Tags (…&section=tags), Brands (…&section=brands),
 * saved Options for variants (…&section=options), Stock (…&section=stock) and Reviews (…&section=reviews).
 */
import { lazy, Suspense, useEffect, useState } from '@wordpress/element';
import ProductList from './products/ProductList';
import ProductEditor from './products/ProductEditor';
import { onRouteChange, readRoute } from '../route';
import './products/catalog.css';

const Categories = lazy( () => import( /* webpackChunkName: "categories" */ './products/Categories' ) );
const Brands = lazy( () => import( /* webpackChunkName: "brands" */ './products/Brands' ) );
const Tags = lazy( () => import( /* webpackChunkName: "tags" */ './products/Tags' ) );
const SavedOptions = lazy( () => import( /* webpackChunkName: "saved-options" */ './products/SavedOptions' ) );
const Stock = lazy( () => import( /* webpackChunkName: "stock" */ './products/Stock' ) );
const Reviews = lazy( () => import( /* webpackChunkName: "reviews" */ './products/Reviews' ) );

export default function Products() {
	const [ route, setRoute ] = useState( readRoute );
	useEffect( () => onRouteChange( setRoute ), [] );

	if ( route.section === 'stock' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><Stock /></Suspense>;
	}
	if ( route.section === 'reviews' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><Reviews /></Suspense>;
	}
	if ( route.section === 'brands' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><Brands /></Suspense>;
	}
	if ( route.section === 'tags' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><Tags /></Suspense>;
	}
	if ( route.section === 'options' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><SavedOptions /></Suspense>;
	}
	if ( route.section === 'categories' ) {
		return <Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }><Categories /></Suspense>;
	}
	if ( route.view === 'list' ) {
		return <ProductList />;
	}
	// Key forces a fresh editor when switching between products.
	return <ProductEditor key={ route.id || 'new' } id={ route.id } />;
}
