/**
 * Product editor: the product's brand. Pick one the store has, or type a new name: it becomes
 * a brand when the product is saved. Empty means no brand.
 */
import { Button, Card, TextInput } from '../../../ui';
import { switchSection } from '../../route';
import { useBrands } from './brandData';
import { __ } from '@wordpress/i18n';

export default function BrandPicker( { value, onChange, error } ) {
	const list = useBrands() || [];
	const name = typeof value === 'string' ? value : value?.name || '';
	return (
		<Card
			title={ __( 'Brand', 'zestcart' ) }
			actions={ <Button variant="ghost" size="sm" onClick={ () => switchSection( 'brands' ) }>{ __( 'Manage', 'zestcart' ) }</Button> }
		>
			<TextInput
				aria-label={ __( 'Brand', 'zestcart' ) }
				placeholder={ __( 'e.g. Patagonia', 'zestcart' ) }
				help={ __( 'Who makes it. Pick one or type a new name. Each brand gets its own page in your store.', 'zestcart' ) }
				list="zc-brand-names"
				value={ name }
				error={ error }
				onChange={ onChange }
			/>
			<datalist id="zc-brand-names">
				{ list.map( ( b ) => <option key={ b.id } value={ b.name } /> ) }
			</datalist>
		</Card>
	);
}
