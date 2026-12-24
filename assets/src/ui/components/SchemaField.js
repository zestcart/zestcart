/**
 * Draws a field from a server-declared definition, so add-ons get native
 * ZestCart UI without shipping any admin code.
 *
 * Definition: { key, type: 'text'|'password'|'textarea'|'toggle'|'select'|'money'|'number'|'email'|'url', label, help, placeholder, options, min, max, required }
 * `money` values are integers in the currency's minor unit.
 */
import { MoneyInput, Select, Textarea, TextInput, Toggle } from './Fields';
import { __ } from '@wordpress/i18n';

/**
 * @param {Object}   props
 * @param {Object}   props.field    Definition.
 * @param {*}        props.value    Current value.
 * @param {boolean}  [props.saved]  For passwords: a value is already stored.
 * @param {string}   [props.error]
 * @param {Function} props.onChange
 */
export default function SchemaField( { field, value, saved, error, onChange } ) {
	const common = { label: field.label, help: field.help || undefined, error, required: field.required, placeholder: field.placeholder || undefined };

	switch ( field.type ) {
		case 'toggle':
			return <Toggle label={ field.label } help={ field.help || undefined } checked={ !! value } onChange={ onChange } />;
		case 'money': {
			const code = window.zestcart?.settings?.currency;
			const currency = ( window.zestcart?.currencies || [] ).find( ( c ) => c.code === code );
			return <MoneyInput { ...common } currency={ currency } value={ value ?? null } onChange={ onChange } />;
		}
		case 'textarea':
			return <Textarea { ...common } rows={ 4 } value={ value ?? '' } onChange={ onChange } />;
		case 'select':
			return (
				<Select
					{ ...common }
					value={ value ?? '' }
					onChange={ onChange }
					options={ Object.entries( field.options || {} ).map( ( [ v, l ] ) => ( { value: v, label: l } ) ) }
				/>
			);
		case 'password':
			return (
				<TextInput
					{ ...common }
					type="password"
					autoComplete="new-password"
					placeholder={ saved ? __( '•••••••• saved — type to replace', 'zestcart' ) : '' }
					value={ value ?? '' }
					onChange={ onChange }
				/>
			);
		case 'number':
			return (
				<TextInput
					{ ...common }
					type="number"
					min={ field.min ?? undefined }
					max={ field.max ?? undefined }
					step="any"
					value={ value ?? '' }
					onChange={ ( v ) => onChange( v === '' ? null : Number( v ) ) }
				/>
			);
		case 'email':
		case 'url':
			return <TextInput { ...common } type={ field.type } value={ value ?? '' } onChange={ onChange } />;
		default:
			return <TextInput { ...common } value={ value ?? '' } onChange={ onChange } />;
	}
}
