/**
 * Edits a list of product page tabs: [{ title, content (HTML), physical_only? }].
 * Used on a product (its own tabs) and in Settings (tabs on every product).
 */
import { Button, TextInput, Toggle } from '../../../ui';
import RichText from '../../RichText';
import { __, sprintf } from '@wordpress/i18n';
import './tabs-editor.css';

export const MAX_TABS = 6;

/**
 * @param {Object}   props
 * @param {Array}    props.value     Tabs.
 * @param {Function} props.onChange  Receives the new list.
 * @param {boolean}  props.storeWide Show "Physical products only" on each tab.
 */
export default function TabsEditor( { value = [], onChange, storeWide = false } ) {
	const tabs = Array.isArray( value ) ? value : [];
	const update = ( i, patch ) => onChange( tabs.map( ( t, n ) => ( n === i ? { ...t, ...patch } : t ) ) );
	const move = ( i, by ) => {
		const next = [ ...tabs ];
		const [ tab ] = next.splice( i, 1 );
		next.splice( i + by, 0, tab );
		onChange( next );
	};

	return (
		<div className="zc-tabs-editor">
			{ tabs.map( ( tab, i ) => (
				<fieldset key={ i } className="zc-tabs-editor__item">
					<legend className="screen-reader-text">{ sprintf( /* translators: %d: tab number. */ __( 'Tab %d', 'zestcart' ), i + 1 ) }</legend>
					<div className="zc-tabs-editor__head">
						<TextInput
							label={ __( 'Tab title', 'zestcart' ) }
							value={ tab.title || '' }
							maxLength={ 60 }
							placeholder={ storeWide ? __( 'e.g. Shipping & returns', 'zestcart' ) : __( 'e.g. Size & fit', 'zestcart' ) }
							onChange={ ( title ) => update( i, { title } ) }
						/>
						<div className="zc-tabs-editor__tools">
							<Button size="sm" variant="ghost" icon="chevron-up" aria-label={ __( 'Move up', 'zestcart' ) } disabled={ i === 0 } onClick={ () => move( i, -1 ) } />
							<Button size="sm" variant="ghost" icon="chevron-down" aria-label={ __( 'Move down', 'zestcart' ) } disabled={ i === tabs.length - 1 } onClick={ () => move( i, 1 ) } />
							<Button size="sm" variant="ghost" icon="delete" aria-label={ __( 'Remove tab', 'zestcart' ) } onClick={ () => onChange( tabs.filter( ( _, n ) => n !== i ) ) } />
						</div>
					</div>
					<RichText label={ __( 'Content', 'zestcart' ) } small height={ 140 } value={ tab.content || '' } onChange={ ( content ) => update( i, { content } ) } />
					{ storeWide && (
						<Toggle
							label={ __( 'Physical products only', 'zestcart' ) }
							help={ __( 'Leave it off digital products and services, e.g. for shipping and returns.', 'zestcart' ) }
							checked={ !! tab.physical_only }
							onChange={ ( physical_only ) => update( i, { physical_only } ) } // eslint-disable-line camelcase
						/>
					) }
				</fieldset>
			) ) }
			{ tabs.length < MAX_TABS && (
				<div>
					<Button icon="plus" onClick={ () => onChange( [ ...tabs, { title: '', content: '', ...( storeWide ? { physical_only: false } : {} ) } ] ) }>
						{ __( 'Add a tab', 'zestcart' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
