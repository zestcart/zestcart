/**
 * Token input (option values) and image picker (WordPress media library).
 */
import { useRef, useState } from '@wordpress/element';
import Icon from './Icon';
import { Field } from './Fields';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Free-text tokens: Enter or comma adds, Backspace on empty removes the last.
 *
 * @param {Object}        props
 * @param {Array<string>} props.value
 * @param {Function}      props.onChange
 * @param {Array<string>} props.suggestions Offered while typing (the browser's own list), so the same token isn't spelt two ways.
 */
export function TokenInput( { label, help, error, value = [], onChange, suggestions = null, placeholder = __( 'Type and press Enter', 'zestcart' ), ...rest } ) {
	const [ draft, setDraft ] = useState( '' );
	const listId = useRef( `zc-tokens-${ Math.random().toString( 36 ).slice( 2 ) }` ).current;
	const chosen = new Set( value.map( ( v ) => v.toLowerCase() ) );
	const offered = suggestions ? suggestions.filter( ( s ) => ! chosen.has( s.toLowerCase() ) ) : [];

	const add = ( raw ) => {
		const parts = raw
			.split( ',' )
			.map( ( s ) => s.trim() )
			.filter( Boolean );
		const next = [ ...value ];
		parts.forEach( ( p ) => {
			if ( ! next.some( ( v ) => v.toLowerCase() === p.toLowerCase() ) ) {
				next.push( p );
			}
		} );
		if ( next.length !== value.length ) {
			onChange( next );
		}
		setDraft( '' );
	};

	return (
		<Field label={ label } help={ help } error={ error }>
			{ ( a11y ) => (
				<div className="zc-input zc-tokens">
					{ value.map( ( v ) => (
						<span key={ v } className="zc-token">
							{ v }
							<button type="button" aria-label={ sprintf( /* translators: %s: v */ __( 'Remove %s', 'zestcart' ), v ) } onClick={ () => onChange( value.filter( ( x ) => x !== v ) ) }>
								<Icon name="close" size={ 12 } />
							</button>
						</span>
					) ) }
					<input
						className="zc-input__el zc-tokens__input"
						value={ draft }
						placeholder={ value.length ? '' : placeholder }
						list={ offered.length ? listId : undefined }
						onChange={ ( e ) => {
							const v = e.target.value;
							// Picking from the suggestion list adds it straight away.
							if ( v.includes( ',' ) || ( e.nativeEvent?.inputType === 'insertReplacementText' || ( ! e.nativeEvent?.inputType && offered.includes( v ) ) ) ) {
								add( v );
							} else {
								setDraft( v );
							}
						} }
						onKeyDown={ ( e ) => {
							if ( e.key === 'Enter' ) {
								e.preventDefault();
								add( draft );
							} else if ( e.key === 'Backspace' && ! draft && value.length ) {
								onChange( value.slice( 0, -1 ) );
							}
						} }
						onBlur={ () => draft && add( draft ) }
						{ ...a11y }
						{ ...rest }
					/>
					{ offered.length > 0 && (
						<datalist id={ listId }>
							{ offered.map( ( s ) => <option key={ s } value={ s } /> ) }
						</datalist>
					) }
				</div>
			) }
		</Field>
	);
}

/**
 * Opens the WordPress media library.
 *
 * @param {Object}   opts
 * @param {boolean}  opts.multiple
 * @param {string}   opts.title
 * @param {Function} opts.onSelect Receives [{ id, url }].
 */
function openMedia( { multiple, title, onSelect } ) {
	if ( ! window.wp?.media ) {
		return;
	}
	const frame = window.wp.media( {
		title,
		multiple: multiple ? 'add' : false,
		library: { type: 'image' },
		button: { text: multiple ? __( 'Add to gallery', 'zestcart' ) : __( 'Use this image', 'zestcart' ) },
	} );
	frame.on( 'select', () => {
		const picked = frame
			.state()
			.get( 'selection' )
			.toJSON()
			.map( ( a ) => ( { id: a.id, url: a.sizes?.medium?.url || a.sizes?.thumbnail?.url || a.url, alt: a.alt || '' } ) );
		onSelect( picked );
	} );
	frame.open();
}

/**
 * Main image + gallery.
 *
 * @param {Object}   props
 * @param {?Object}  props.image    { id, url } or null.
 * @param {Array}    props.gallery  [{ id, url }].
 * @param {Function} props.onChange ( { image, gallery } ).
 * @param {boolean}  props.single   One image, no gallery (e.g. a category image).
 * @param {string}   props.label    Text on the empty picker.
 */
export function ImagePicker( { image, gallery = [], onChange, single = false, label = __( 'Add product image', 'zestcart' ) } ) {
	const dragFrom = useRef( null );

	const pickMain = () =>
		openMedia( {
			title: single ? label : __( 'Product image', 'zestcart' ),
			onSelect: ( [ picked ] ) => onChange( { image: picked, gallery } ),
		} );

	const addGallery = () =>
		openMedia( {
			title: __( 'Gallery images', 'zestcart' ),
			multiple: true,
			onSelect: ( picked ) => {
				const ids = new Set( gallery.map( ( g ) => g.id ) );
				onChange( { image, gallery: [ ...gallery, ...picked.filter( ( p ) => ! ids.has( p.id ) && p.id !== image?.id ) ] } );
			},
		} );

	const move = ( from, to ) => {
		if ( from === null || from === to ) {
			return;
		}
		const next = [ ...gallery ];
		const [ item ] = next.splice( from, 1 );
		next.splice( to, 0, item );
		onChange( { image, gallery: next } );
	};

	return (
		<div className="zc-media">
			{ image ? (
				<div className="zc-media__main">
					<img src={ image.url } alt={ image.alt || '' } />
					<div className="zc-media__actions">
						<button type="button" className="zc-media__btn" onClick={ pickMain }>
							<Icon name="edit" size={ 14 } />{ ' ' }{ __( 'Replace', 'zestcart' ) }
						</button>
						<button type="button" className="zc-media__btn" aria-label={ __( 'Remove image', 'zestcart' ) } onClick={ () => onChange( { image: null, gallery } ) }>
							<Icon name="delete" size={ 14 } />
						</button>
					</div>
				</div>
			) : (
				<button type="button" className="zc-media__drop" onClick={ pickMain }>
					<Icon name="image" size={ 24 } />
					<strong>{ label }</strong>
					<span>{ __( 'JPG, PNG or WebP from your media library', 'zestcart' ) }</span>
				</button>
			) }

			{ ! single && <div className="zc-media__gallery">
				{ gallery.map( ( g, i ) => (
					<div
						key={ g.id }
						className="zc-media__thumb"
						draggable
						onDragStart={ () => ( dragFrom.current = i ) }
						onDragOver={ ( e ) => e.preventDefault() }
						onDrop={ () => move( dragFrom.current, i ) }
						title={ __( 'Drag to reorder', 'zestcart' ) }
					>
						<img src={ g.url } alt={ g.alt || '' } />
						<button
							type="button"
							className="zc-media__thumb-remove"
							aria-label={ __( 'Remove from gallery', 'zestcart' ) }
							onClick={ () => onChange( { image, gallery: gallery.filter( ( x ) => x.id !== g.id ) } ) }
						>
							<Icon name="close" size={ 12 } />
						</button>
					</div>
				) ) }
				<button type="button" className="zc-media__thumb zc-media__thumb--add" onClick={ addGallery } aria-label={ __( 'Add gallery images', 'zestcart' ) }>
					<Icon name="plus" size={ 18 } />
				</button>
			</div> }
		</div>
	);
}
