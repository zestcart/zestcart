/**
 * Product editor: the product's tags. Type a tag and press Enter; tags already used in the
 * store are suggested so the same tag isn't spelt two ways. New names become new tags on save.
 */
import { Button, Card, TokenInput } from '../../../ui';
import { switchSection } from '../../route';
import { useTags } from './tagData';
import { __ } from '@wordpress/i18n';

export default function TagPicker( { value = [], onChange, error } ) {
	const list = useTags();
	return (
		<Card
			title={ __( 'Tags', 'zestcart' ) }
			actions={ <Button variant="ghost" size="sm" onClick={ () => switchSection( 'tags' ) }>{ __( 'Manage', 'zestcart' ) }</Button> }
		>
			<TokenInput
				aria-label={ __( 'Tags', 'zestcart' ) }
				placeholder={ __( 'e.g. Summer, Gift idea', 'zestcart' ) }
				help={ __( 'Words that help customers find related products. Each tag gets its own page in your store.', 'zestcart' ) }
				value={ value }
				error={ error }
				suggestions={ ( list || [] ).map( ( t ) => t.name ) }
				onChange={ onChange }
			/>
		</Card>
	);
}
