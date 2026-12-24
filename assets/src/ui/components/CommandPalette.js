import { createPortal, useEffect, useMemo, useRef, useState, useSyncExternalStore } from '@wordpress/element';
import Icon from './Icon';
import { Kbd } from './Layout';
import { useDialogFocus } from './Overlay';
import { filterCommands, getCommands, subscribe } from '../commands';
import { __, sprintf } from '@wordpress/i18n';

export const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test( navigator.platform );
export const modKey = isMac ? '⌘' : __( 'Ctrl', 'zestcart' );

/**
 * Global Cmd/Ctrl+K palette. Mount once in the app shell.
 */
export default function CommandPalette( { open, onOpenChange } ) {
	const all = useSyncExternalStore( subscribe, getCommands );
	const [ query, setQuery ] = useState( '' );
	const [ active, setActive ] = useState( 0 );
	const ref = useRef( null );
	const listRef = useRef( null );

	const close = () => onOpenChange( false );
	useDialogFocus( ref, open, close );

	// Global shortcut. Capture phase + stopImmediatePropagation so that on ZestCart
	// screens our palette wins over WordPress core's own Cmd+K palette.
	useEffect( () => {
		const onKey = ( e ) => {
			if ( ( e.metaKey || e.ctrlKey ) && e.key.toLowerCase() === 'k' ) {
				e.preventDefault();
				e.stopImmediatePropagation();
				onOpenChange( ( v ) => ! v );
			}
		};
		document.addEventListener( 'keydown', onKey, true );
		return () => document.removeEventListener( 'keydown', onKey, true );
	}, [ onOpenChange ] );

	useEffect( () => {
		if ( open ) {
			setQuery( '' );
			setActive( 0 );
		}
	}, [ open ] );

	const results = useMemo( () => filterCommands( all, query ), [ all, query ] );

	useEffect( () => {
		listRef.current?.querySelector( `[data-index="${ active }"]` )?.scrollIntoView( { block: 'nearest' } );
	}, [ active ] );

	if ( ! open ) {
		return null;
	}

	const run = ( command ) => {
		close();
		command?.run();
	};

	const onKeyDown = ( e ) => {
		if ( e.key === 'ArrowDown' ) {
			e.preventDefault();
			setActive( ( i ) => Math.min( i + 1, results.length - 1 ) );
		} else if ( e.key === 'ArrowUp' ) {
			e.preventDefault();
			setActive( ( i ) => Math.max( i - 1, 0 ) );
		} else if ( e.key === 'Enter' ) {
			e.preventDefault();
			run( results[ active ] );
		}
	};

	// Group while keeping rank order.
	const groups = [];
	results.forEach( ( c, index ) => {
		let g = groups.find( ( x ) => x.name === c.group );
		if ( ! g ) {
			g = { name: c.group, items: [] };
			groups.push( g );
		}
		g.items.push( { c, index } );
	} );

	return createPortal(
		<div className="zc-root zc-overlay zc-overlay--top" onMouseDown={ ( e ) => e.target === e.currentTarget && close() }>
			<div ref={ ref } className="zc-palette" role="dialog" aria-modal="true" aria-label={ __( 'Command palette', 'zestcart' ) }>
				<div className="zc-palette__search">
					<Icon name="search" size={ 18 } />
					<input
						data-autofocus
						className="zc-palette__input"
						placeholder={ __( 'Search or jump to…', 'zestcart' ) }
						value={ query }
						onChange={ ( e ) => {
							setQuery( e.target.value );
							setActive( 0 );
						} }
						onKeyDown={ onKeyDown }
						role="combobox"
						aria-expanded="true"
						aria-controls="zc-palette-list"
						aria-activedescendant={ results[ active ] ? `zc-cmd-${ active }` : undefined }
					/>
					<Kbd>{ __( 'Esc', 'zestcart' ) }</Kbd>
				</div>
				<div className="zc-palette__list" id="zc-palette-list" role="listbox" ref={ listRef }>
					{ results.length === 0 && <p className="zc-palette__none">{ sprintf( /* translators: %s: search text. */ __( 'No matches for “%s”', 'zestcart' ), query ) }</p> }
					{ groups.map( ( g ) => (
						<div key={ g.name } role="group" aria-label={ g.name }>
							<div className="zc-palette__group">{ g.name }</div>
							{ g.items.map( ( { c, index } ) => (
								<div
									key={ c.id }
									id={ `zc-cmd-${ index }` }
									data-index={ index }
									role="option"
									aria-selected={ index === active }
									className={ `zc-palette__item ${ index === active ? 'is-active' : '' }` }
									onMouseMove={ () => setActive( index ) }
									onClick={ () => run( c ) }
								>
									<Icon name={ c.icon || 'arrow-right' } size={ 16 } />
									<span className="zc-palette__label">{ c.label }</span>
									{ c.hint && <span className="zc-palette__hint">{ c.hint }</span> }
								</div>
							) ) }
						</div>
					) ) }
				</div>
				<footer className="zc-palette__footer">
					<span><Kbd>↑</Kbd><Kbd>↓</Kbd>{ ' ' }{ __( 'to move', 'zestcart' ) }</span>
					<span><Kbd>↵</Kbd>{ ' ' }{ __( 'to open', 'zestcart' ) }</span>
					<span><Kbd>{ modKey }</Kbd><Kbd>K</Kbd>{ ' ' }{ __( 'to toggle', 'zestcart' ) }</span>
				</footer>
			</div>
		</div>,
		document.body
	);
}
