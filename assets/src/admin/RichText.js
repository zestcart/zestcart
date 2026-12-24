/**
 * Rich text editor: WordPress's own classic editor (TinyMCE with Visual and Code tabs), the one
 * store owners know from posts. WordPress loads it (wp_enqueue_editor on the Products screen),
 * so it adds nothing to the admin bundle. Where it isn't loaded, a plain text box stands in.
 *
 * The value is HTML. WordPress's editor keeps paragraphs as blank lines (like post content),
 * and the store turns them back into paragraphs when it shows the text.
 */
import { useEffect, useId, useRef } from '@wordpress/element';
import { Field, Textarea } from '../ui';

// Toolbars: headings, bold, lists, alignment and links; the small one for short text and dialogs.
const FULL = 'formatselect,bold,italic,underline,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,hr,undo,redo';
const SMALL = 'bold,italic,bullist,numlist,undo,redo';

const editorApi = () => ( window.wp?.editor?.initialize && window.tinymce ? window.wp.editor : null );

/**
 * @param {Object}   props
 * @param {string}   props.label
 * @param {string}   props.help
 * @param {string}   props.error
 * @param {string}   props.value    HTML.
 * @param {Function} props.onChange Receives HTML.
 * @param {boolean}  props.small    Short text (no headings or links, no Add Media), and safe inside a dialog.
 * @param {number}   props.height   Editing area height in pixels.
 */
export default function RichText( { label, help, error, value = '', onChange, small = false, height } ) {
	const id = `zc-rich-${ useId().replace( /[^a-zA-Z0-9_-]/g, '' ) }`;
	const editor = editorApi();
	const changeRef = useRef( onChange );
	changeRef.current = onChange;
	// What the editor last reported or was given, so outside changes (Discard) can be told apart.
	const last = useRef( value );
	// The value from outside, and how the editor shows it: the editor tidies the HTML it's given
	// (spacing, paragraphs), so its output only counts as a change once it differs from that.
	const external = useRef( value );
	const baseline = useRef( null );

	useEffect( () => {
		if ( ! editor ) {
			return undefined;
		}
		const report = () => {
			if ( baseline.current === null ) {
				return; // Still starting up.
			}
			const html = editor.getContent( id );
			// Back to the untouched text: report the original, not the editor's tidied copy.
			const next = html === baseline.current ? external.current : html;
			if ( next !== last.current ) {
				last.current = next;
				changeRef.current?.( next );
			}
		};

		editor.initialize( id, {
			tinymce: {
				wpautop: true,
				toolbar1: small ? SMALL : FULL,
				toolbar2: '',
				height: height || ( small ? 110 : 280 ),
				block_formats: 'Paragraph=p;Heading 2=h2;Heading 3=h3;Heading 4=h4',
				// The admin's font in the editing area, not the browser's default serif.
				content_style: 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;font-size:14px;line-height:1.6;margin:10px 12px}h2{font-size:1.4em}h3{font-size:1.2em}h4{font-size:1.05em}',
				setup( ed ) {
					ed.on( 'init', () => {
						baseline.current = editor.getContent( id );
					} );
					ed.on( [ 'input', 'change', 'undo', 'redo', 'ExecCommand', 'keyup' ].join( ' ' ), report );
				},
			},
			quicktags: small ? { buttons: 'strong,em,ul,ol,li' } : true,
			mediaButtons: ! small && !! window.wp?.media,
		} );

		// The Code tab edits the textarea directly.
		const textarea = document.getElementById( id );
		textarea?.addEventListener( 'input', report );
		return () => {
			textarea?.removeEventListener( 'input', report );
			editor.remove( id );
		};
		// The editor is set up once; later value changes are handled below.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ editor, id, small ] );

	// A new value from outside (Discard, or a fresh product): put it in the editor.
	useEffect( () => {
		if ( ! editor || value === last.current ) {
			return;
		}
		last.current = value;
		external.current = value;
		const mce = window.tinymce.get( id );
		const textarea = document.getElementById( id );
		if ( textarea ) {
			textarea.value = value;
		}
		if ( mce && ! mce.isHidden() ) {
			mce.setContent( window.switchEditors ? window.switchEditors.wpautop( value ) : value );
		}
		baseline.current = editor.getContent( id );
	}, [ editor, id, value ] );

	if ( ! editor ) {
		return <Textarea label={ label } help={ help } error={ error } rows={ small ? 3 : 8 } value={ value } onChange={ onChange } />;
	}

	return (
		<Field label={ label } help={ help } error={ error } id={ id }>
			{ ( a11y ) => (
				<div className={ `zc-rich${ small ? ' zc-rich--small' : '' }` }>
					<textarea className="wp-editor-area" defaultValue={ value } rows={ small ? 4 : 12 } { ...a11y } />
				</div>
			) }
		</Field>
	);
}
