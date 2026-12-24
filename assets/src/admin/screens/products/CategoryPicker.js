/**
 * Product editor: which categories the product is in. A checkbox tree, a filter for long
 * lists, and a quick "New category" so owners don't have to leave the product.
 */
import { useState } from '@wordpress/element';
import { Button, Card, Icon, TextInput, useToast } from '../../../ui';
import { api } from '../../api';
import { switchSection } from '../../route';
import { refreshCategories, useCategories } from './categoryData';
import { __ } from '@wordpress/i18n';

export default function CategoryPicker( { value = [], onChange } ) {
	const toast = useToast();
	const list = useCategories();
	const [ filter, setFilter ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const toggle = ( id ) => onChange( value.includes( id ) ? value.filter( ( v ) => v !== id ) : [ ...value, id ] );
	const q = filter.trim().toLowerCase();
	const shown = ( list || [] ).filter( ( c ) => ! q || c.path.join( ' ' ).toLowerCase().includes( q ) );

	const create = async () => {
		if ( ! name.trim() ) {
			return;
		}
		setBusy( true );
		try {
			const cat = await api( '/categories', { method: 'POST', data: { name: name.trim() } } );
			await refreshCategories();
			onChange( [ ...value, cat.id ] );
			setName( '' );
			setAdding( false );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t add the category', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	return (
		<Card
			title={ __( 'Categories', 'zestcart' ) }
			actions={ <Button variant="ghost" size="sm" onClick={ () => switchSection( 'categories' ) }>{ __( 'Manage', 'zestcart' ) }</Button> }
		>
			<div className="zc-stack">
				{ list === null && <span className="zc-skeleton" /> }
				{ list && list.length > 10 && (
					<TextInput aria-label={ __( 'Filter categories', 'zestcart' ) } type="search" placeholder={ __( 'Filter', 'zestcart' ) } prefix={ <Icon name="search" size={ 14 } /> } value={ filter } onChange={ setFilter } />
				) }
				{ list && list.length === 0 && ! adding && <p className="zc-muted zc-small">{ __( 'No categories yet. Group products so customers can browse them.', 'zestcart' ) }</p> }
				{ shown.length > 0 && (
					<ul className="zc-cat-checks" aria-label={ __( 'Categories', 'zestcart' ) }>
						{ shown.map( ( c ) => (
							<li key={ c.id } style={ { '--zc-depth': q ? 0 : c.depth } }>
								<label>
									<input type="checkbox" checked={ value.includes( c.id ) } onChange={ () => toggle( c.id ) } />
									<span>{ q ? c.path.join( ' › ' ) : c.name }</span>
								</label>
							</li>
						) ) }
					</ul>
				) }
				{ adding ? (
					<div className="zc-cat-add">
						<TextInput
							aria-label={ __( 'New category name', 'zestcart' ) }
							placeholder={ __( 'Category name', 'zestcart' ) }
							value={ name }
							autoFocus
							onChange={ setName }
							onKeyDown={ ( e ) => {
								if ( e.key === 'Enter' ) {
									e.preventDefault();
									create();
								} else if ( e.key === 'Escape' ) {
									setAdding( false );
								}
							} }
						/>
						<Button size="sm" variant="primary" busy={ busy } disabled={ busy || ! name.trim() } onClick={ create }>{ __( 'Add', 'zestcart' ) }</Button>
					</div>
				) : (
					<Button variant="ghost" size="sm" icon="plus" onClick={ () => setAdding( true ) }>{ __( 'New category', 'zestcart' ) }</Button>
				) }
			</div>
		</Card>
	);
}
