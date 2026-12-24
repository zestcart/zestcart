import Icon from './Icon';
import {  } from '@wordpress/i18n';

/**
 * Button.
 *
 * @param {Object}  props
 * @param {'primary'|'secondary'|'ghost'|'danger'} [props.variant]
 * @param {'sm'|'md'} [props.size]
 * @param {string}  [props.icon]      Icon name before the label.
 * @param {boolean} [props.busy]      Shows a spinner and disables the button.
 * @param {string}  [props.href]      Renders a link styled as a button.
 */
export default function Button( {
	variant = 'secondary',
	size = 'md',
	icon,
	busy = false,
	href,
	className = '',
	children,
	disabled,
	type = 'button',
	...rest
} ) {
	const classes = [
		'zc-button',
		`zc-button--${ variant }`,
		`zc-button--${ size }`,
		! children ? 'zc-button--icon-only' : '',
		className,
	]
		.filter( Boolean )
		.join( ' ' );

	const content = (
		<>
			{ busy ? (
				<Icon name="spinner" className="zc-spin" size={ 16 } />
			) : (
				icon && <Icon name={ icon } size={ 16 } />
			) }
			{ children && <span>{ children }</span> }
		</>
	);

	if ( href && ! disabled ) {
		return (
			<a className={ classes } href={ href } { ...rest }>
				{ content }
			</a>
		);
	}

	return (
		<button
			type={ type }
			className={ classes }
			disabled={ disabled || busy }
			aria-busy={ busy || undefined }
			{ ...rest }
		>
			{ content }
		</button>
	);
}
