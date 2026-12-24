/**
 * Block editor previews for the storefront blocks. Each block is rendered by
 * the server (the same HTML shoppers see), so the editor needs no copies of
 * the markup. Settings come from block.json.
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Disabled, PanelBody, RangeControl, SelectControl, ToggleControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import ServerSideRender from '@wordpress/server-side-render';
import { __ } from '@wordpress/i18n';

const preview = ( name ) =>
	function Edit( { attributes } ) {
		return (
			<div { ...useBlockProps() }>
				<Disabled>
					<ServerSideRender block={ name } attributes={ attributes } />
				</Disabled>
			</div>
		);
	};

// Categories for the grid's category setting (store managers can read them).
function useCategoryOptions() {
	const [ options, setOptions ] = useState( [] );
	useEffect( () => {
		apiFetch( { path: '/zestcart/v1/categories' } )
			.then( ( list ) => setOptions( list.map( ( c ) => ( { value: c.slug, label: `${ '— '.repeat( c.depth ) }${ c.name }` } ) ) ) )
			.catch( () => setOptions( [] ) );
	}, [] );
	return options;
}

// Tags (or brands) for the grid's tag and brand settings.
function useTagOptions( path = '/zestcart/v1/tags' ) {
	const [ options, setOptions ] = useState( [] );
	useEffect( () => {
		apiFetch( { path } )
			.then( ( list ) => setOptions( list.map( ( t ) => ( { value: t.slug, label: t.name } ) ) ) )
			.catch( () => setOptions( [] ) );
	}, [ path ] );
	return options;
}

registerBlockType( 'zestcart/product-grid', {
	edit( props ) {
		const { attributes, setAttributes } = props;
		const Preview = preview( 'zestcart/product-grid' );
		const categories = useCategoryOptions();
		const tags = useTagOptions();
		const brands = useTagOptions( '/zestcart/v1/brands' );
		return (
			<>
				<InspectorControls>
					<PanelBody title={ __( 'Layout', 'zestcart' ) }>
						<RangeControl label={ __( 'Columns', 'zestcart' ) } min={ 1 } max={ 6 } value={ attributes.columns } onChange={ ( columns ) => setAttributes( { columns } ) } />
						<RangeControl label={ __( 'Products per page', 'zestcart' ) } min={ 1 } max={ 48 } value={ attributes.perPage } onChange={ ( perPage ) => setAttributes( { perPage } ) } />
						<SelectControl
							label={ __( 'Order by', 'zestcart' ) }
							value={ attributes.orderBy }
							options={ [
								{ value: 'created_at', label: __( 'Newest first', 'zestcart' ) },
								{ value: 'name', label: __( 'Name', 'zestcart' ) },
								{ value: 'price', label: __( 'Price', 'zestcart' ) },
							] }
							onChange={ ( orderBy ) => setAttributes( { orderBy } ) }
						/>
					</PanelBody>
					<PanelBody title={ __( 'Products', 'zestcart' ) }>
						<SelectControl
							label={ __( 'Category', 'zestcart' ) }
							value={ attributes.category }
							options={ [ { value: '', label: __( 'All products', 'zestcart' ) } ].concat( categories ) }
							onChange={ ( category ) => setAttributes( { category } ) }
							help={ __( 'Includes its subcategories.', 'zestcart' ) }
						/>
						{ tags.length > 0 && (
							<SelectControl
								label={ __( 'Tag', 'zestcart' ) }
								value={ attributes.tag }
								options={ [ { value: '', label: __( 'Any tag', 'zestcart' ) } ].concat( tags ) }
								onChange={ ( tag ) => setAttributes( { tag } ) }
								help={ __( 'Only products with this tag.', 'zestcart' ) }
							/>
						) }
						{ brands.length > 0 && (
							<SelectControl
								label={ __( 'Brand', 'zestcart' ) }
								value={ attributes.brand }
								options={ [ { value: '', label: __( 'Any brand', 'zestcart' ) } ].concat( brands ) }
								onChange={ ( brand ) => setAttributes( { brand } ) }
								help={ __( 'Only products from this brand.', 'zestcart' ) }
							/>
						) }
						<ToggleControl
							label={ __( 'Show category links', 'zestcart' ) }
							help={ __( 'Links to the categories one level down, above the products.', 'zestcart' ) }
							checked={ attributes.showCategories }
							onChange={ ( showCategories ) => setAttributes( { showCategories } ) }
						/>
					</PanelBody>
				</InspectorControls>
				<Preview { ...props } />
			</>
		);
	},
} );

[ 'zestcart/product', 'zestcart/category', 'zestcart/cart', 'zestcart/checkout', 'zestcart/mini-cart', 'zestcart/account', 'zestcart/currency-switcher' ].forEach( ( name ) => registerBlockType( name, { edit: preview( name ) } ) );
