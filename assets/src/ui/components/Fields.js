/**
 * Form fields. Every field is wrapped in <Field>, which owns the label, help
 * text and error message so they look and behave the same everywhere.
 */
import { useId, useState, useEffect } from '@wordpress/element';
import Icon from './Icon';

export function Field( { label, help, error, required, children, id, inline = false } ) {
	const autoId = useId();
	const fieldId = id || `zc-field-${ autoId }`;
	const helpId = help ? `${ fieldId }-help` : undefined;
	const errorId = error ? `${ fieldId }-error` : undefined;
	const describedBy = [ errorId, helpId ].filter( Boolean ).join( ' ' ) || undefined;

	return (
		<div className={ `zc-field ${ inline ? 'zc-field--inline' : '' } ${ error ? 'has-error' : '' }` }>
			{ label && (
				<label className="zc-field__label" htmlFor={ fieldId }>
					{ label }
					{ required && <span className="zc-field__required" aria-hidden="true"> *</span> }
				</label>
			) }
			<div className="zc-field__control">
				{ children( { id: fieldId, 'aria-describedby': describedBy, 'aria-invalid': error ? true : undefined } ) }
			</div>
			{ error && (
				<p className="zc-field__error" id={ errorId }>
					<Icon name="warning" size={ 14 } />
					{ error }
				</p>
			) }
			{ help && ! error && (
				<p className="zc-field__help" id={ helpId }>
					{ help }
				</p>
			) }
		</div>
	);
}

export function TextInput( { label, help, error, required, value, onChange, prefix, suffix, ...rest } ) {
	return (
		<Field label={ label } help={ help } error={ error } required={ required }>
			{ ( a11y ) => (
				<div className="zc-input">
					{ prefix && <span className="zc-input__affix">{ prefix }</span> }
					<input
						className="zc-input__el"
						value={ value ?? '' }
						onChange={ ( e ) => onChange?.( e.target.value ) }
						required={ required }
						{ ...a11y }
						{ ...rest }
					/>
					{ suffix && <span className="zc-input__affix">{ suffix }</span> }
				</div>
			) }
		</Field>
	);
}

export function Textarea( { label, help, error, required, value, onChange, rows = 4, ...rest } ) {
	return (
		<Field label={ label } help={ help } error={ error } required={ required }>
			{ ( a11y ) => (
				<div className="zc-input zc-input--textarea">
					<textarea
						className="zc-input__el"
						rows={ rows }
						value={ value ?? '' }
						onChange={ ( e ) => onChange?.( e.target.value ) }
						{ ...a11y }
						{ ...rest }
					/>
				</div>
			) }
		</Field>
	);
}

/**
 * Select.
 *
 * @param {Object} props
 * @param {Array<{value: string, label: string}>} props.options
 */
export function Select( { label, help, error, required, value, onChange, options = [], ...rest } ) {
	return (
		<Field label={ label } help={ help } error={ error } required={ required }>
			{ ( a11y ) => (
				<div className="zc-input zc-input--select">
					<select
						className="zc-input__el"
						value={ value ?? '' }
						onChange={ ( e ) => onChange?.( e.target.value ) }
						{ ...a11y }
						{ ...rest }
					>
						{ options.map( ( o ) => (
							<option key={ o.value } value={ o.value }>
								{ o.label }
							</option>
						) ) }
					</select>
					<Icon name="chevron-down" size={ 16 } className="zc-input__chevron" />
				</div>
			) }
		</Field>
	);
}

/**
 * Money input. Value is an integer in the currency's minor unit (cents),
 * matching how ZestCart stores money. Shows and accepts major units.
 *
 * @param {Object} props
 * @param {number|null} props.value     Minor units.
 * @param {Object}      props.currency  { code, symbol, decimals }.
 */
export function MoneyInput( { label, help, error, required, value, onChange, currency, showCode = true, ...rest } ) {
	const decimals = currency?.decimals ?? 2;
	const factor = 10 ** decimals;
	const format = ( minor ) => ( minor === null || minor === undefined || minor === '' ? '' : ( minor / factor ).toFixed( decimals ) );
	const [ text, setText ] = useState( format( value ) );

	useEffect( () => {
		setText( format( value ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ value, decimals ] );

	const commit = () => {
		const cleaned = text.replace( /[^0-9.\-]/g, '' );
		if ( cleaned === '' ) {
			onChange?.( null );
			return;
		}
		const minor = Math.round( parseFloat( cleaned ) * factor );
		if ( Number.isNaN( minor ) ) {
			setText( format( value ) );
			return;
		}
		onChange?.( minor );
		setText( format( minor ) );
	};

	return (
		<Field label={ label } help={ help } error={ error } required={ required }>
			{ ( a11y ) => (
				<div className="zc-input">
					<span className="zc-input__affix">{ currency?.symbol ?? '$' }</span>
					<input
						className="zc-input__el zc-input__el--numeric"
						inputMode="decimal"
						value={ text }
						placeholder={ ( 0 ).toFixed( decimals ) }
						onChange={ ( e ) => setText( e.target.value ) }
						onFocus={ ( e ) => e.target.select() }
						onBlur={ commit }
						{ ...a11y }
						{ ...rest }
					/>
					{ showCode && <span className="zc-input__affix zc-input__affix--muted">{ currency?.code }</span> }
				</div>
			) }
		</Field>
	);
}

/**
 * Toggle switch with a label and optional description beside it.
 */
export function Toggle( { label, help, checked, onChange, disabled } ) {
	const id = `zc-toggle-${ useId() }`;
	return (
		<div className="zc-toggle-row">
			<button
				type="button"
				role="switch"
				id={ id }
				aria-checked={ !! checked }
				className={ `zc-toggle ${ checked ? 'is-on' : '' }` }
				onClick={ () => onChange?.( ! checked ) }
				disabled={ disabled }
				aria-describedby={ help ? `${ id }-help` : undefined }
			>
				<span className="zc-toggle__thumb" />
			</button>
			<div className="zc-toggle-row__text">
				<label htmlFor={ id } className="zc-toggle-row__label">
					{ label }
				</label>
				{ help && (
					<p className="zc-field__help" id={ `${ id }-help` }>
						{ help }
					</p>
				) }
			</div>
		</div>
	);
}
