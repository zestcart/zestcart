/**
 * Products → Tags: every tag with its product count. Rename, describe, delete, and merge
 * tags that mean the same thing ("T-shirt" and "Tshirt").
 */
import { useState } from '@wordpress/element';
import { Badge, Button, Card, DataTable, EmptyState, Icon, Modal, PageHeader, Select, TextInput, useToast } from '../../../ui';
import RichText from '../../RichText';
import { api } from '../../api';
import { switchSection } from '../../route';
import { refreshTags, useTags } from './tagData';
import { __, _n, sprintf } from '@wordpress/i18n';
import { HeaderLinks, RowLinks } from './extraLinks';

const BLANK = { name: '', slug: '', description: '' };

function TagForm( { tag, onClose, onSaved } ) {
	const toast = useToast();
	const isNew = ! tag.id;
	const [ values, setValues ] = useState( { ...BLANK, ...tag } );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const set = ( key ) => ( v ) => setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const data = { name: values.name, slug: values.slug, description: values.description };
			await api( isNew ? '/tags' : `/tags/${ tag.id }`, { method: isNew ? 'POST' : 'PUT', data } );
			toast( { title: isNew ? __( 'Tag added', 'zestcart' ) : __( 'Tag saved', 'zestcart' ) } );
			onSaved();
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			if ( ! e.data?.fields ) {
				toast( { title: __( 'Couldn’t save the tag', 'zestcart' ), body: e.message, tone: 'danger' } );
			}
		}
		setBusy( false );
	};

	return (
		<Modal
			open
			title={ isNew ? __( 'Add tag', 'zestcart' ) : sprintf( /* translators: %s: tag name. */ __( 'Edit %s', 'zestcart' ), tag.name ) }
			onClose={ onClose }
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'zestcart' ) }</Button>
					<Button variant="primary" busy={ busy } disabled={ busy } onClick={ save }>{ isNew ? __( 'Add tag', 'zestcart' ) : __( 'Save', 'zestcart' ) }</Button>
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
				<TextInput label={ __( 'Name', 'zestcart' ) } required autoFocus value={ values.name } onChange={ set( 'name' ) } error={ errors.name } placeholder={ __( 'e.g. Summer', 'zestcart' ) } />
				<TextInput
					label={ __( 'Link', 'zestcart' ) }
					prefix="/product-tag/"
					placeholder={ values.name ? values.name.toLowerCase().trim().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' ) : 'made-from-name' }
					value={ values.slug }
					onChange={ set( 'slug' ) }
					help={ __( 'Leave blank to make it from the name.', 'zestcart' ) }
				/>
				<RichText label={ __( 'Description', 'zestcart' ) } small value={ values.description } onChange={ set( 'description' ) } help={ __( 'Shown at the top of the tag’s page.', 'zestcart' ) } />
				<button type="submit" hidden />
			</form>
		</Modal>
	);
}

export default function Tags() {
	const toast = useToast();
	const list = useTags();
	const [ filter, setFilter ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ editing, setEditing ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const [ merging, setMerging ] = useState( false );
	const [ into, setInto ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const q = filter.trim().toLowerCase();
	const shown = ( list || [] ).filter( ( t ) => ! q || t.name.toLowerCase().includes( q ) || t.slug.includes( q ) );
	const picked = ( list || [] ).filter( ( t ) => selected.includes( t.id ) );
	const toggle = ( id ) => setSelected( ( prev ) => ( prev.includes( id ) ? prev.filter( ( x ) => x !== id ) : [ ...prev, id ] ) );

	const remove = async () => {
		setBusy( true );
		try {
			await api( `/tags/${ removing.id }`, { method: 'DELETE' } );
			await refreshTags();
			setSelected( ( prev ) => prev.filter( ( x ) => x !== removing.id ) );
			toast( { title: sprintf( /* translators: %s: tag name. */ __( 'Deleted %s', 'zestcart' ), removing.name ) } );
			setRemoving( null );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete the tag', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const openMerge = () => {
		// Keep the tag with the most products by default.
		const top = [ ...picked ].sort( ( a, b ) => b.count - a.count )[ 0 ];
		setInto( String( top.id ) );
		setMerging( true );
	};

	const merge = async () => {
		setBusy( true );
		try {
			const keep = Number( into );
			await api( '/tags/merge', { method: 'POST', data: { from: selected.filter( ( id ) => id !== keep ), into: keep } } );
			await refreshTags();
			const kept = picked.find( ( t ) => t.id === keep );
			toast( { title: sprintf( /* translators: %s: tag name. */ __( 'Merged into %s', 'zestcart' ), kept?.name || '' ) } );
			setSelected( [] );
			setMerging( false );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t merge the tags', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const columns = [
		{
			key: 'select',
			label: <span className="screen-reader-text">{ __( 'Select', 'zestcart' ) }</span>,
			width: '40px',
			render: ( t ) => (
				<input
					type="checkbox"
					aria-label={ sprintf( /* translators: %s: tag name. */ __( 'Select %s', 'zestcart' ), t.name ) }
					checked={ selected.includes( t.id ) }
					onClick={ ( e ) => e.stopPropagation() }
					onChange={ () => toggle( t.id ) }
				/>
			),
		},
		{
			key: 'name',
			label: __( 'Tag', 'zestcart' ),
			render: ( t ) => (
				<span>
					<strong>{ t.name }</strong> <span className="zc-muted zc-small">/{ t.slug }</span>
				</span>
			),
		},
		{
			key: 'count',
			label: __( 'Products', 'zestcart' ),
			render: ( t ) => (
				<Badge tone={ t.active ? 'info' : 'neutral' } dot={ false }>
					{ sprintf( /* translators: %s: number of products. */ _n( '%s product', '%s products', t.count, 'zestcart' ), t.count ) }
				</Badge>
			),
		},
		{
			key: 'actions',
			label: <span className="screen-reader-text">{ __( 'Actions', 'zestcart' ) }</span>,
			align: 'right',
			render: ( t ) => (
				<span className="zc-row" style={ { justifyContent: 'flex-end' } } onClick={ ( e ) => e.stopPropagation() } role="presentation">
					<Button variant="ghost" size="sm" icon="external" aria-label={ sprintf( /* translators: %s: tag name. */ __( 'View %s in your store', 'zestcart' ), t.name ) } href={ t.url } target="_blank" />
					<RowLinks row={ t } />
					<Button variant="ghost" size="sm" icon="edit" aria-label={ sprintf( /* translators: %s: tag name. */ __( 'Edit %s', 'zestcart' ), t.name ) } onClick={ () => setEditing( t ) } />
					<Button variant="ghost" size="sm" icon="delete" aria-label={ sprintf( /* translators: %s: tag name. */ __( 'Delete %s', 'zestcart' ), t.name ) } onClick={ () => setRemoving( t ) } />
				</span>
			),
		},
	];

	return (
		<>
			<PageHeader
				title={ __( 'Tags', 'zestcart' ) }
				description={ __( 'Words that link related products, like Summer or Gift idea. Add them in each product; each tag gets its own page in your store.', 'zestcart' ) }
				actions={
					<div className="zc-row">
						<HeaderLinks section="tags" />
						<Button variant="ghost" icon="arrow-left" onClick={ () => switchSection( null ) }>{ __( 'Products', 'zestcart' ) }</Button>
						<Button variant="primary" icon="plus" onClick={ () => setEditing( BLANK ) }>{ __( 'Add tag', 'zestcart' ) }</Button>
					</div>
				}
			/>

			{ list && list.length === 0 ? (
				<Card>
					<EmptyState icon="products" title={ __( 'No tags yet', 'zestcart' ) } action={ <Button variant="primary" icon="plus" onClick={ () => setEditing( BLANK ) }>{ __( 'Add tag', 'zestcart' ) }</Button> }>
						{ __( 'Add tags while editing a product, or here. For example Summer, Bestseller or Gift idea.', 'zestcart' ) }
					</EmptyState>
				</Card>
			) : (
				<>
					<div className="zc-toolbar">
						<div className="zc-row">
							{ selected.length > 0 && (
								<>
									<span className="zc-muted">{ sprintf( /* translators: %s: number of tags. */ _n( '%s selected', '%s selected', selected.length, 'zestcart' ), selected.length ) }</span>
									<Button size="sm" disabled={ selected.length < 2 } onClick={ openMerge }>{ __( 'Merge…', 'zestcart' ) }</Button>
									<Button size="sm" variant="ghost" onClick={ () => setSelected( [] ) }>{ __( 'Clear', 'zestcart' ) }</Button>
								</>
							) }
						</div>
						<div className="zc-toolbar__search">
							<TextInput aria-label={ __( 'Search tags', 'zestcart' ) } type="search" placeholder={ __( 'Search tags', 'zestcart' ) } prefix={ <Icon name="search" size={ 16 } /> } value={ filter } onChange={ setFilter } />
						</div>
					</div>
					<DataTable
						columns={ columns }
						rows={ shown }
						loading={ list === null }
						onRowClick={ ( t ) => setEditing( t ) }
						empty={ <EmptyState icon="search" title={ __( 'No tags match', 'zestcart' ) }>{ sprintf( /* translators: %s: search text. */ __( 'Nothing found for “%s”.', 'zestcart' ), filter ) }</EmptyState> }
					/>
				</>
			) }

			{ editing && (
				<TagForm
					tag={ editing }
					onClose={ () => setEditing( null ) }
					onSaved={ async () => {
						await refreshTags();
						setEditing( null );
					} }
				/>
			) }

			<Modal
				open={ !! removing }
				title={ removing ? sprintf( /* translators: %s: tag name. */ __( 'Delete %s?', 'zestcart' ), removing.name ) : '' }
				onClose={ () => setRemoving( null ) }
				size="sm"
				footer={
					<>
						<Button variant="ghost" onClick={ () => setRemoving( null ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy } disabled={ busy } onClick={ remove }>{ __( 'Delete tag', 'zestcart' ) }</Button>
					</>
				}
			>
				{ removing && (
					<p>
						{ sprintf( /* translators: %s: number of products. */ _n( 'Its %s product stays in your store, just without this tag.', 'Its %s products stay in your store, just without this tag.', removing.count, 'zestcart' ), removing.count ) }{ ' ' }
						{ __( 'This can’t be undone.', 'zestcart' ) }
					</p>
				) }
			</Modal>

			<Modal
				open={ merging }
				title={ __( 'Merge tags', 'zestcart' ) }
				onClose={ () => setMerging( false ) }
				size="sm"
				footer={
					<>
						<Button variant="ghost" onClick={ () => setMerging( false ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } disabled={ busy || ! into } onClick={ merge }>{ __( 'Merge', 'zestcart' ) }</Button>
					</>
				}
			>
				<div className="zc-stack">
					<p>{ __( 'Products with any of these tags get the one you keep. The others are deleted.', 'zestcart' ) }</p>
					<Select
						label={ __( 'Keep', 'zestcart' ) }
						value={ into }
						onChange={ setInto }
						options={ picked.map( ( t ) => ( { value: String( t.id ), label: sprintf( /* translators: 1: tag name, 2: number of products. */ _n( '%1$s (%2$s product)', '%1$s (%2$s products)', t.count, 'zestcart' ), t.name, t.count ) } ) ) }
					/>
				</div>
			</Modal>
		</>
	);
}
