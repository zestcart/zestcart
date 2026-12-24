/**
 * Choose products by searching the catalog. Value: [{ id, name }].
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Field, Icon } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

export default function ProductPicker( { label, help, value = [], onChange } ) {
	const [ text, setText ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	const [ open, setOpen ] = useState( false );
	const [ active, setActive ] = useState( 0 );
	const request = useRef( 0 );

	useEffect( () => {
		const q = text.trim();
		if ( ! q ) {
			setResults( [] );
			return undefined;
		}
		const id = ++request.current;
		const t = setTimeout( () => {
			api( `/products?${ new URLSearchParams( { search: q, per_page: '8' } ) }` )
				.then( ( body ) => {
					if ( id === request.current ) {
						setResults( ( body.items || body ).filter( ( p ) => ! value.some( ( v ) => v.id === p.id ) ) );
						setActive( 0 );
					}
				} )
				.catch( () => setResults( [] ) );
		}, 200 );
		return () => clearTimeout( t );
	}, [ text, value ] );

	const pick = ( p ) => {
		onChange( [ ...value, { id: p.id, name: p.name } ] );
		setText( '' );
		setResults( [] );
	};

	const onKeyDown = ( e ) => {
		if ( ! results.length ) {
			return;
		}
		if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
			e.preventDefault();
			setActive( ( a ) => ( a + ( e.key === 'ArrowDown' ? 1 : -1 ) + results.length ) % results.length );
		} else if ( e.key === 'Enter' ) {
			e.preventDefault();
			pick( results[ active ] );
		} else if ( e.key === 'Escape' ) {
			setResults( [] );
		}
	};

	return (
		<Field label={ label } help={ help }>
			{ ( a11y ) => (
				<div className="zc-picker">
					<div className="zc-input zc-tokens">
						{ value.map( ( p ) => (
							<span key={ p.id } className="zc-token">
								{ p.name }
								<button type="button" aria-label={ sprintf( /* translators: %s: p.name */ __( 'Remove %s', 'zestcart' ), p.name ) } onClick={ () => onChange( value.filter( ( x ) => x.id !== p.id ) ) }>
									<Icon name="close" size={ 12 } />
								</button>
							</span>
						) ) }
						<input
							className="zc-input__el zc-tokens__input"
							role="combobox"
							aria-expanded={ open && results.length > 0 }
							aria-autocomplete="list"
							placeholder={ value.length ? '' : __( 'Search products', 'zestcart' ) }
							value={ text }
							onChange={ ( e ) => setText( e.target.value ) }
							onFocus={ () => setOpen( true ) }
							onBlur={ () => setTimeout( () => setOpen( false ), 150 ) }
							onKeyDown={ onKeyDown }
							{ ...a11y }
						/>
					</div>
					{ open && results.length > 0 && (
						<ul className="zc-picker__menu" role="listbox">
							{ results.map( ( p, i ) => (
								<li
									key={ p.id }
									role="option"
									aria-selected={ i === active }
									className={ i === active ? 'is-active' : '' }
									onMouseDown={ ( e ) => {
										e.preventDefault();
										pick( p );
									} }
								>
									{ p.name }
									{ p.sku && <span className="zc-muted"> · { p.sku }</span> }
								</li>
							) ) }
						</ul>
					) }
				</div>
			) }
		</Field>
	);
}
