/**
 * Products → Brands: every brand with its logo and product count. Add, rename, describe and
 * delete brands; products pick their brand in the editor.
 */
import { useState } from '@wordpress/element';
import { Badge, Button, Card, DataTable, EmptyState, Icon, ImagePicker, Modal, PageHeader, TextInput, useToast } from '../../../ui';
import RichText from '../../RichText';
import { api } from '../../api';
import { switchSection } from '../../route';
import { refreshBrands, useBrands } from './brandData';
import { __, _n, sprintf } from '@wordpress/i18n';
import { HeaderLinks, RowLinks } from './extraLinks';

const BLANK = { name: '', slug: '', description: '', image: null };

function BrandForm( { brand, onClose, onSaved } ) {
	const toast = useToast();
	const isNew = ! brand.id;
	const [ values, setValues ] = useState( { ...BLANK, ...brand } );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const data = { name: values.name, slug: values.slug, description: values.description, image_id: values.image?.id ?? null };
			await api( isNew ? '/brands' : `/brands/${ brand.id }`, { method: isNew ? 'POST' : 'PUT', data } );
			toast( { title: isNew ? __( 'Brand added', 'zestcart' ) : __( 'Brand saved', 'zestcart' ) } );
			onSaved();
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			if ( ! e.data?.fields ) {
				toast( { title: __( 'Couldn’t save the brand', 'zestcart' ), body: e.message, tone: 'danger' } );
			}
		}
		setBusy( false );
	};

	return (
		<Modal
			open
			title={ isNew ? __( 'Add brand', 'zestcart' ) : sprintf( /* translators: %s: brand name. */ __( 'Edit %s', 'zestcart' ), brand.name ) }
			onClose={ onClose }
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } disabled={ busy } onClick={ save }>{ isNew ? __( 'Add brand', 'zestcart' ) : __( 'Save', 'zestcart' ) }</Button>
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
				<TextInput label={ __( 'Name', 'zestcart' ) } required autoFocus value={ values.name } onChange={ set( 'name' ) } error={ errors.name } placeholder={ __( 'e.g. Patagonia', 'zestcart' ) } />
				<TextInput
					label={ __( 'Link', 'zestcart' ) }
					prefix="/brand/"
					placeholder={ values.name ? values.name.toLowerCase().trim().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' ) : 'made-from-name' }
					value={ values.slug }
					onChange={ set( 'slug' ) }
					help={ __( 'Leave blank to make it from the name.', 'zestcart' ) }
				/>
				<div>
					<span className="zc-field__label">{ __( 'Logo', 'zestcart' ) }</span>
					<ImagePicker single label={ __( 'Add logo', 'zestcart' ) } image={ values.image } onChange={ ( { image } ) => set( 'image' )( image ) } />
				</div>
				<RichText label={ __( 'Description', 'zestcart' ) } small value={ values.description } onChange={ set( 'description' ) } help={ __( 'Shown at the top of the brand’s page.', 'zestcart' ) } />
				<button type="submit" hidden />
			</form>
		</Modal>
	);
}

export default function Brands() {
	const toast = useToast();
	const list = useBrands();
	const [ filter, setFilter ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const q = filter.trim().toLowerCase();
	const shown = ( list || [] ).filter( ( b ) => ! q || b.name.toLowerCase().includes( q ) || b.slug.includes( q ) );

	const remove = async () => {
		setBusy( true );
		try {
			await api( `/brands/${ removing.id }`, { method: 'DELETE' } );
			await refreshBrands();
			toast( { title: sprintf( /* translators: %s: brand name. */ __( 'Deleted %s', 'zestcart' ), removing.name ) } );
			setRemoving( null );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete the brand', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const columns = [
		{
			key: 'name',
			label: __( 'Brand', 'zestcart' ),
			render: ( b ) => (
				<span className="zc-brand-row">
					<span className="zc-brand-thumb" aria-hidden="true">{ b.image ? <img src={ b.image.url } alt="" /> : b.name.charAt( 0 ).toUpperCase() }</span>
					<span>
						<strong>{ b.name }</strong> <span className="zc-muted zc-small">/{ b.slug }</span>
					</span>
				</span>
			),
		},
		{
			key: 'count',
			label: __( 'Products', 'zestcart' ),
			render: ( b ) => (
				<Badge tone={ b.active ? 'info' : 'neutral' } dot={ false }>
					{ sprintf( /* translators: %s: number of products. */ _n( '%s product', '%s products', b.count, 'zestcart' ), b.count ) }
				</Badge>
			),
		},
		{
			key: 'actions',
			label: <span className="screen-reader-text">{ __( 'Actions', 'zestcart' ) }</span>,
			align: 'right',
			render: ( b ) => (
				<span className="zc-row" style={ { justifyContent: 'flex-end' } } onClick={ ( e ) => e.stopPropagation() } role="presentation">
					<Button variant="ghost" size="sm" icon="external" aria-label={ sprintf( /* translators: %s: brand name. */ __( 'View %s in your store', 'zestcart' ), b.name ) } href={ b.url } target="_blank" />
					<RowLinks row={ b } />
					<Button variant="ghost" size="sm" icon="edit" aria-label={ sprintf( /* translators: %s: brand name. */ __( 'Edit %s', 'zestcart' ), b.name ) } onClick={ () => setEditing( b ) } />
					<Button variant="ghost" size="sm" icon="delete" aria-label={ sprintf( /* translators: %s: brand name. */ __( 'Delete %s', 'zestcart' ), b.name ) } onClick={ () => setRemoving( b ) } />
				</span>
			),
		},
	];

	return (
		<>
			<PageHeader
				title={ __( 'Brands', 'zestcart' ) }
				description={ __( 'Who makes your products. Pick a brand in each product; each brand gets its own page in your store, with its logo.', 'zestcart' ) }
				actions={
					<div className="zc-row">
						<HeaderLinks section="brands" />
						<Button variant="ghost" icon="arrow-left" onClick={ () => switchSection( null ) }>{ __( 'Products', 'zestcart' ) }</Button>
						<Button variant="primary" icon="plus" onClick={ () => setEditing( BLANK ) }>{ __( 'Add brand', 'zestcart' ) }</Button>
					</div>
				}
			/>

			{ list && list.length === 0 ? (
				<Card>
					<EmptyState icon="products" title={ __( 'No brands yet', 'zestcart' ) } action={ <Button variant="primary" icon="plus" onClick={ () => setEditing( BLANK ) }>{ __( 'Add brand', 'zestcart' ) }</Button> }>
						{ __( 'Add brands here, or type one in a product’s Brand field.', 'zestcart' ) }
					</EmptyState>
				</Card>
			) : (
				<>
					<div className="zc-toolbar">
						<div />
						<div className="zc-toolbar__search">
							<TextInput aria-label={ __( 'Search brands', 'zestcart' ) } type="search" placeholder={ __( 'Search brands', 'zestcart' ) } prefix={ <Icon name="search" size={ 16 } /> } value={ filter } onChange={ setFilter } />
						</div>
					</div>
					<DataTable
						columns={ columns }
						rows={ shown }
						loading={ list === null }
						onRowClick={ ( b ) => setEditing( b ) }
						empty={ <EmptyState icon="search" title={ __( 'No brands match', 'zestcart' ) }>{ sprintf( /* translators: %s: search text. */ __( 'Nothing found for “%s”.', 'zestcart' ), filter ) }</EmptyState> }
					/>
				</>
			) }

			{ editing && (
				<BrandForm
					brand={ editing }
					onClose={ () => setEditing( null ) }
					onSaved={ async () => {
						await refreshBrands();
						setEditing( null );
					} }
				/>
			) }

			<Modal
				open={ !! removing }
				title={ removing ? sprintf( /* translators: %s: brand name. */ __( 'Delete %s?', 'zestcart' ), removing.name ) : '' }
				onClose={ () => setRemoving( null ) }
				size="sm"
				footer={
					<>
						<Button variant="ghost" onClick={ () => setRemoving( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy } disabled={ busy } onClick={ remove }>{ __( 'Delete brand', 'zestcart' ) }</Button>
					</>
				}
			>
				{ removing && (
					<p>
						{ sprintf( /* translators: %s: number of products. */ _n( 'Its %s product stays in your store, just without a brand.', 'Its %s products stay in your store, just without a brand.', removing.count, 'zestcart' ), removing.count ) }{ ' ' }
						{ __( 'This can’t be undone.', 'zestcart' ) }
					</p>
				) }
			</Modal>
		</>
	);
}
