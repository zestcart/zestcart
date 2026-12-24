/**
 * Products → Categories: the category tree. Add, edit, nest, reorder and delete.
 */
import { useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, ImagePicker, Modal, PageHeader, Select, TextInput, useToast } from '../../../ui';
import RichText from '../../RichText';
import { api } from '../../api';
import { switchSection } from '../../route';
import { categoryOptions, descendantIds, refreshCategories, useCategories } from './categoryData';
import { __, _n, sprintf } from '@wordpress/i18n';
import { HeaderLinks, RowLinks } from './extraLinks';

const BLANK = { name: '', slug: '', parent_id: 0, description: '', image: null };

function CategoryForm( { category, list, onClose, onSaved } ) {
	const toast = useToast();
	const isNew = ! category.id;
	const [ values, setValues ] = useState( { ...BLANK, ...category } );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
	const exclude = isNew ? [] : descendantIds( list, category.id );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const data = {
				name: values.name,
				slug: values.slug,
				parent_id: Number( values.parent_id ) || 0,
				description: values.description,
				image_id: values.image?.id ?? null,
			};
			await api( isNew ? '/categories' : `/categories/${ category.id }`, { method: isNew ? 'POST' : 'PUT', data } );
			toast( { title: isNew ? __( 'Category added', 'zestcart' ) : __( 'Category saved', 'zestcart' ) } );
			onSaved();
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			if ( ! e.data?.fields ) {
				toast( { title: __( 'Couldn’t save the category', 'zestcart' ), body: e.message, tone: 'danger' } );
			}
		}
		setBusy( false );
	};

	return (
		<Modal
			open
			title={ isNew ? __( 'Add category', 'zestcart' ) : sprintf( /* translators: %s: category.name */ __( 'Edit %s', 'zestcart' ), category.name ) }
			onClose={ onClose }
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } disabled={ busy } onClick={ save }>{ isNew ? __( 'Add category', 'zestcart' ) : __( 'Save', 'zestcart' ) }</Button>
				</>
			}
		>
			<form
				className="zc-stack"
				onSubmit={ ( e ) => {
					e.preventDefault();
					save();
				} }
			>
				<TextInput label={ __( 'Name', 'zestcart' ) } required autoFocus value={ values.name } onChange={ set( 'name' ) } error={ errors.name } placeholder={ __( 'e.g. T-shirts', 'zestcart' ) } />
				<Select
					label={ __( 'Parent', 'zestcart' ) }
					value={ values.parent_id ? String( values.parent_id ) : '' }
					onChange={ set( 'parent_id' ) }
					error={ errors.parent_id }
					options={ categoryOptions( list, __( 'None (top level)', 'zestcart' ), exclude ) }
				/>
				<TextInput
					label={ __( 'Link', 'zestcart' ) }
					prefix="/product-category/"
					placeholder={ values.name ? values.name.toLowerCase().trim().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' ) : 'made-from-name' }
					value={ values.slug }
					onChange={ set( 'slug' ) }
					help={ __( 'Leave blank to make it from the name.', 'zestcart' ) }
				/>
				<RichText label={ __( 'Description', 'zestcart' ) } small value={ values.description } onChange={ set( 'description' ) } help={ __( 'Shown at the top of the category page.', 'zestcart' ) } />
				<div>
					<span className="zc-field__label">{ __( 'Image', 'zestcart' ) }</span>
					<ImagePicker single label={ __( 'Add category image', 'zestcart' ) } image={ values.image } onChange={ ( { image } ) => set( 'image' )( image ) } />
				</div>
				<button type="submit" hidden />
			</form>
		</Modal>
	);
}

export default function Categories() {
	const toast = useToast();
	const list = useCategories();
	const [ editing, setEditing ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const open = async ( c ) => {
		// The list has no image URL; fetch the full category for the form.
		setEditing( c.id ? await api( `/categories/${ c.id }` ) : c );
	};

	const move = async ( c, step ) => {
		const siblings = list.filter( ( s ) => s.parent_id === c.parent_id );
		const at = siblings.findIndex( ( s ) => s.id === c.id );
		const to = at + step;
		if ( to < 0 || to >= siblings.length ) {
			return;
		}
		const next = [ ...siblings ];
		next.splice( at, 1 );
		next.splice( to, 0, c );
		setBusy( true );
		try {
			await api( '/categories/order', { method: 'PUT', data: { items: next.map( ( s, i ) => ( { id: s.id, parent_id: s.parent_id, position: i } ) ) } } );
			await refreshCategories();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t move the category', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const remove = async () => {
		setBusy( true );
		try {
			await api( `/categories/${ removing.id }`, { method: 'DELETE' } );
			await refreshCategories();
			toast( { title: sprintf( /* translators: %s: removing.name */ __( 'Deleted %s', 'zestcart' ), removing.name ) } );
			setRemoving( null );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete the category', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const siblingsOf = ( c ) => list.filter( ( s ) => s.parent_id === c.parent_id );
	const hasChildren = ( c ) => list.some( ( s ) => s.parent_id === c.id );

	return (
		<>
			<PageHeader
				title={ __( 'Categories', 'zestcart' ) }
				description={ __( 'Group products so customers can browse them. Each category gets its own page in your store.', 'zestcart' ) }
				actions={
					<div className="zc-row">
						<HeaderLinks section="categories" />
						<Button variant="ghost" icon="arrow-left" onClick={ () => switchSection( null ) }>{ __( 'Products', 'zestcart' ) }</Button>
						<Button variant="primary" icon="plus" onClick={ () => open( BLANK ) }>{ __( 'Add category', 'zestcart' ) }</Button>
					</div>
				}
			/>

			<Card padded={ false }>
				{ list === null && <div className="zc-card__body"><span className="zc-skeleton" /></div> }
				{ list && list.length === 0 && (
					<EmptyState icon="products" title={ __( 'No categories yet', 'zestcart' ) } action={ <Button variant="primary" icon="plus" onClick={ () => open( BLANK ) }>{ __( 'Add category', 'zestcart' ) }</Button> }>
						{ __( 'For example Clothing, with T-shirts and Hoodies inside it.', 'zestcart' ) }
					</EmptyState>
				) }
				{ list && list.length > 0 && (
					<ul className="zc-cat-tree" aria-label={ __( 'Categories', 'zestcart' ) }>
						{ list.map( ( c ) => {
							const sib = siblingsOf( c );
							const index = sib.findIndex( ( s ) => s.id === c.id );
							return (
								<li key={ c.id } className="zc-cat-tree__row" style={ { '--zc-depth': c.depth } }>
									<button type="button" className="zc-cat-tree__name" onClick={ () => open( c ) }>
										{ c.depth > 0 && <span className="zc-cat-tree__branch" aria-hidden="true">└</span> }
										<strong>{ c.name }</strong>
										<span className="zc-muted zc-small">/{ c.slug }</span>
									</button>
									<span className="zc-cat-tree__count">
										<Badge tone={ c.active ? 'info' : 'neutral' } dot={ false }>
											{ sprintf( /* translators: %s: number of products. */ _n( '%s product', '%s products', c.count, 'zestcart' ), c.count ) }
										</Badge>
									</span>
									<span className="zc-cat-tree__actions">
										<Button variant="ghost" size="sm" icon="chevron-up" aria-label={ sprintf( /* translators: %s: c.name */ __( 'Move %s up', 'zestcart' ), c.name ) } disabled={ busy || index === 0 } onClick={ () => move( c, -1 ) } />
										<Button variant="ghost" size="sm" icon="chevron-down" aria-label={ sprintf( /* translators: %s: c.name */ __( 'Move %s down', 'zestcart' ), c.name ) } disabled={ busy || index === sib.length - 1 } onClick={ () => move( c, 1 ) } />
										<RowLinks row={ c } />
										<Button variant="ghost" size="sm" icon="edit" aria-label={ sprintf( /* translators: %s: c.name */ __( 'Edit %s', 'zestcart' ), c.name ) } onClick={ () => open( c ) } />
										<Button variant="ghost" size="sm" icon="delete" aria-label={ sprintf( /* translators: %s: c.name */ __( 'Delete %s', 'zestcart' ), c.name ) } onClick={ () => setRemoving( c ) } />
									</span>
								</li>
							);
						} ) }
					</ul>
				) }
			</Card>

			{ editing && (
				<CategoryForm
					category={ editing }
					list={ list }
					onClose={ () => setEditing( null ) }
					onSaved={ async () => {
						await refreshCategories();
						setEditing( null );
					} }
				/>
			) }

			<Modal
				open={ !! removing }
				title={ removing ? sprintf( /* translators: %s: removing.name */ __( 'Delete %s?', 'zestcart' ), removing.name ) : '' }
				onClose={ () => setRemoving( null ) }
				size="sm"
				footer={
					<>
						<Button variant="ghost" onClick={ () => setRemoving( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy } disabled={ busy } onClick={ remove }>{ __( 'Delete category', 'zestcart' ) }</Button>
					</>
				}
			>
				{ removing && (
					<p>
						{ sprintf( /* translators: %s: number of products. */ _n( 'Its %s product stays in your store, just no longer in this category.', 'Its %s products stay in your store, just no longer in this category.', removing.count, 'zestcart' ), removing.count ) }
						{ hasChildren( removing ) && __( ' Its subcategories move up a level.', 'zestcart' ) }{ ' ' }{ __( 'This can’t be undone.', 'zestcart' ) }
					</p>
				) }
			</Modal>
		</>
	);
}
