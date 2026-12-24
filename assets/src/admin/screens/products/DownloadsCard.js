/**
 * Files a digital product delivers, with an optional download limit and expiry.
 * Files upload straight away; they're attached when the product is saved.
 */
import { useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Card, EmptyState, Icon, TextInput, useToast } from '../../../ui';
import { __, _n, sprintf } from '@wordpress/i18n';

const size = ( bytes ) => {
	if ( bytes >= 1048576 ) {
		return `${ ( bytes / 1048576 ).toFixed( 1 ) } MB`;
	}
	return `${ Math.max( 1, Math.round( bytes / 1024 ) ) } KB`;
};

/** Which options get a file: every option (nothing chosen), or the ones picked. */
function FileOptions( { file, variants, onChange } ) {
	const chosen = ( file.variants || [] ).filter( ( v ) => variants.includes( v ) );
	const toggle = ( label ) => onChange( chosen.includes( label ) ? chosen.filter( ( v ) => v !== label ) : [ ...chosen, label ] );
	return (
		<div className="zc-file-options" role="group" aria-label={ sprintf( /* translators: %s: file name. */ __( 'Options that get %s', 'zestcart' ), file.name ) }>
			<span className="zc-muted zc-small">{ chosen.length ? __( 'Only for:', 'zestcart' ) : __( 'For every option. Or only for:', 'zestcart' ) }</span>
			{ variants.map( ( label ) => (
				<button key={ label } type="button" className={ `zc-option-chip${ chosen.includes( label ) ? ' is-on' : '' }` } aria-pressed={ chosen.includes( label ) } onClick={ () => toggle( label ) }>
					{ label }
				</button>
			) ) }
		</div>
	);
}

export default function DownloadsCard( { value, onChange, errors, variants = [] } ) {
	const toast = useToast();
	const input = useRef( null );
	const [ uploading, setUploading ] = useState( 0 );
	const d = value || { files: [], limit: null, expiry_days: null };
	const set = ( patch ) => onChange( { ...d, ...patch } );

	const upload = async ( list ) => {
		const files = Array.from( list || [] );
		setUploading( ( n ) => n + files.length );
		const added = [];
		for ( const file of files ) {
			const body = new window.FormData();
			body.append( 'file', file );
			try {
				added.push( await apiFetch( { path: `${ window.zestcart?.restPath || '/zestcart/v1' }/products/files`, method: 'POST', body } ) );
			} catch ( e ) {
				toast( { title: sprintf( /* translators: %s: file.name */ __( 'Couldn’t upload %s', 'zestcart' ), file.name ), body: e.message, tone: 'danger' } );
			} finally {
				setUploading( ( n ) => n - 1 );
			}
		}
		if ( added.length ) {
			// Read the latest value: several files may finish one after another.
			onChange( ( prev ) => {
				const cur = prev?.downloads || d;
				return { ...cur, files: [ ...cur.files, ...added ] };
			} );
		}
		if ( input.current ) {
			input.current.value = '';
		}
	};

	return (
		<Card
			title={ __( 'Downloads', 'zestcart' ) }
			description={ __( 'Buyers get a private link to each file once the order is paid: on the confirmation page, in their email and in My account.', 'zestcart' ) }
			actions={
				<Button size="sm" icon="plus" busy={ uploading > 0 } onClick={ () => input.current?.click() }>
					{ __( 'Upload files', 'zestcart' ) }
				</Button>
			}
		>
			<input ref={ input } type="file" multiple hidden onChange={ ( e ) => upload( e.target.files ) } />
			<div className="zc-stack">
				{ d.files.length === 0 ? (
					<EmptyState icon="box" title={ __( 'No files yet', 'zestcart' ) }>
						{ __( 'Upload the PDF, ZIP, audio or video buyers should receive. Files are kept private and never appear in the media library.', 'zestcart' ) }
					</EmptyState>
				) : (
					<ul className="zc-files">
						{ d.files.map( ( f, i ) => (
							<li key={ f.id }>
								<Icon name="invoice" size={ 16 } />
								<TextInput
									aria-label={ __( 'File name shown to buyers', 'zestcart' ) }
									value={ f.name }
									error={ errors[ `downloads.files.${ i }` ] }
									onChange={ ( name ) => set( { files: d.files.map( ( x, j ) => ( j === i ? { ...x, name } : x ) ) } ) }
								/>
								<span className="zc-muted">{ size( f.size ) }</span>
								<Button size="sm" variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: f.name */ __( 'Remove %s', 'zestcart' ), f.name ) } onClick={ () => set( { files: d.files.filter( ( _, j ) => j !== i ) } ) } />
								{ variants.length > 1 && (
									<FileOptions
										file={ f }
										variants={ variants }
										onChange={ ( chosen ) => set( { files: d.files.map( ( x, j ) => ( j === i ? { ...x, variants: chosen } : x ) ) } ) }
									/>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ uploading > 0 && <p className="zc-muted"><Icon name="spinner" size={ 14 } />{ ' ' }{ sprintf( /* translators: %s: number of files. */ _n( 'Uploading %s file…', 'Uploading %s files…', uploading, 'zestcart' ), uploading ) }</p> }
				<div className="zc-grid-2">
					<TextInput
						label={ __( 'Downloads per purchase', 'zestcart' ) }
						type="number"
						min="1"
						placeholder={ __( 'Unlimited', 'zestcart' ) }
						value={ d.limit ?? '' }
						error={ errors[ 'downloads.limit' ] }
						onChange={ ( v ) => set( { limit: v === '' ? null : Number( v ) } ) }
						help={ __( 'Per file, multiplied by the quantity bought.', 'zestcart' ) }
					/>
					<TextInput
						label={ __( 'Link expires after', 'zestcart' ) } help={ __( 'Counted from when the order is paid. Blank: never.', 'zestcart' ) }
						type="number"
						min="1"
						suffix="days"
						placeholder={ __( 'Never', 'zestcart' ) }
						value={ d.expiry_days ?? '' }
						error={ errors[ 'downloads.expiry_days' ] }
						onChange={ ( v ) => set( { expiry_days: v === '' ? null : Number( v ) } ) }
					/>
				</div>
			</div>
		</Card>
	);
}
