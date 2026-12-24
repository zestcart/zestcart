/**
 * Modal and toasts.
 */
import {
	createContext,
	createPortal,
	useCallback,
	useContext,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import Icon from './Icon';
import Button from './Button';
import { __ } from '@wordpress/i18n';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * Keeps keyboard focus inside `ref` while open and returns it on close.
 *
 * @param {Object}   ref
 * @param {boolean}  open
 * @param {Function} onClose
 */
export function useDialogFocus( ref, open, onClose ) {
	// Callers usually pass a new onClose function every render. Keep the latest one in a ref
	// so the effect only runs when the dialog opens or closes; re-running it on every render
	// moves focus, which blurs inputs, which updates state, which renders again (a loop).
	const closeRef = useRef( onClose );
	closeRef.current = onClose;

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const previous = document.activeElement;
		const node = ref.current;
		// Start where the user will type: an explicit autofocus, else the first field, else the first control.
		const first =
			node?.querySelector( '[data-autofocus]' ) ||
			node?.querySelector( 'input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled])' ) ||
			node?.querySelector( FOCUSABLE );
		first?.focus();

		const onKey = ( e ) => {
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				closeRef.current?.();
				return;
			}
			if ( e.key !== 'Tab' || ! node ) {
				return;
			}
			const items = [ ...node.querySelectorAll( FOCUSABLE ) ];
			if ( ! items.length ) {
				return;
			}
			const firstEl = items[ 0 ];
			const lastEl = items[ items.length - 1 ];
			if ( e.shiftKey && document.activeElement === firstEl ) {
				e.preventDefault();
				lastEl.focus();
			} else if ( ! e.shiftKey && document.activeElement === lastEl ) {
				e.preventDefault();
				firstEl.focus();
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			previous?.focus?.();
		};
	}, [ open, ref ] );
}

export function Modal( { open, title, onClose, children, footer, size = 'md' } ) {
	const ref = useRef( null );
	useDialogFocus( ref, open, onClose );
	if ( ! open ) {
		return null;
	}
	return createPortal(
		<div className="zc-root zc-overlay" onMouseDown={ ( e ) => e.target === e.currentTarget && onClose?.() }>
			<div
				ref={ ref }
				className={ `zc-modal zc-modal--${ size }` }
				role="dialog"
				aria-modal="true"
				aria-labelledby="zc-modal-title"
			>
				<header className="zc-modal__header">
					<h2 id="zc-modal-title" className="zc-modal__title">
						{ title }
					</h2>
					<Button variant="ghost" size="sm" icon="close" aria-label={ __( 'Close', 'zestcart' ) } onClick={ onClose } />
				</header>
				<div className="zc-modal__body">{ children }</div>
				{ footer && <footer className="zc-modal__footer">{ footer }</footer> }
			</div>
		</div>,
		document.body
	);
}

const ToastContext = createContext( () => {} );

/**
 * Toast provider. Wrap the app once; call `useToast()( { title, tone } )` anywhere.
 */
export function ToastProvider( { children } ) {
	const [ toasts, setToasts ] = useState( [] );

	const toast = useCallback( ( { title, body, tone = 'success', timeout = 4000 } ) => {
		const id = Math.random().toString( 36 ).slice( 2 );
		setToasts( ( t ) => [ ...t, { id, title, body, tone } ] );
		if ( timeout ) {
			setTimeout( () => setToasts( ( t ) => t.filter( ( x ) => x.id !== id ) ), timeout );
		}
	}, [] );

	const dismiss = ( id ) => setToasts( ( t ) => t.filter( ( x ) => x.id !== id ) );

	return (
		<ToastContext.Provider value={ toast }>
			{ children }
			<div className="zc-toasts" role="status" aria-live="polite">
				{ toasts.map( ( t ) => (
					<div key={ t.id } className={ `zc-toast zc-toast--${ t.tone }` }>
						<Icon name={ t.tone === 'danger' ? 'warning' : t.tone === 'info' ? 'info' : 'check' } size={ 16 } />
						<div className="zc-toast__text">
							<strong>{ t.title }</strong>
							{ t.body && <span>{ t.body }</span> }
						</div>
						<button type="button" className="zc-toast__close" onClick={ () => dismiss( t.id ) } aria-label={ __( 'Dismiss', 'zestcart' ) }>
							<Icon name="close" size={ 14 } />
						</button>
					</div>
				) ) }
			</div>
		</ToastContext.Provider>
	);
}

export const useToast = () => useContext( ToastContext );
