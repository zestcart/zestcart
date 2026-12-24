/**
 * Product editor → Quantity limits: minimum, maximum per order and "sold in packs of",
 * with different limits per option for products with variants.
 */
import { useState } from '@wordpress/element';
import { Card, TextInput, Toggle } from '../../../ui';
import { __, sprintf } from '@wordpress/i18n';

const FIELDS = [ 'quantity_min', 'quantity_max', 'quantity_step' ];

/** '' → null, else a number (the server explains anything that isn't a whole number). */
const num = ( v ) => ( v === '' || v === null || v === undefined ? null : Number( v ) );

/**
 * @param {Object}   props
 * @param {Object}   props.values   Product editor values.
 * @param {Object}   props.errors   Field errors from the last save.
 * @param {Function} props.onChange Receives a patch of product fields.
 */
export default function QuantityCard( { values, errors, onChange } ) {
	const variants = values.type === 'variable' ? values.variants || [] : [];
	const hasOwn = variants.some( ( v ) => FIELDS.some( ( f ) => v[ f ] !== null && v[ f ] !== undefined ) );
	const [ perOption, setPerOption ] = useState( hasOwn );

	const setVariant = ( i, patch ) => onChange( { variants: variants.map( ( v, j ) => ( j === i ? { ...v, ...patch } : v ) ) } );
	const field = ( key, label, help, placeholder = '' ) => (
		<TextInput
			label={ label }
			help={ help }
			type="number"
			min="1"
			step="1"
			placeholder={ placeholder }
			value={ values[ key ] ?? '' }
			onChange={ ( v ) => onChange( { [ key ]: num( v ) } ) }
			error={ errors[ key ] }
		/>
	);

	return (
		<Card title={ __( 'Quantity limits', 'zestcart' ) } description={ __( 'How many a customer can buy in one order. Leave blank for no limit.', 'zestcart' ) }>
			<div className="zc-stack">
				<div className="zc-grid-3">
					{ field( 'quantity_min', __( 'Minimum', 'zestcart' ), __( 'Fewest they can buy.', 'zestcart' ), '1' ) }
					{ field( 'quantity_max', __( 'Maximum per order', 'zestcart' ), __( 'Most they can buy at once.', 'zestcart' ) ) }
					{ field( 'quantity_step', __( 'Sold in packs of', 'zestcart' ), __( 'Quantities go up in this step, e.g. 6 for 6, 12, 18.', 'zestcart' ), '1' ) }
				</div>
				<Toggle
					label={ __( 'Leave out of order limits', 'zestcart' ) }
					help={ __( 'Doesn’t count towards the minimum and maximum order amount and items in Settings → General → Order limits. For gift wrap, samples and the like.', 'zestcart' ) }
					checked={ !! values.order_limits_exempt }
					onChange={ ( on ) => onChange( { order_limits_exempt: on } ) }
				/>
				{ variants.length > 0 && (
					<Toggle
						label={ __( 'Different limits for some options', 'zestcart' ) }
						help={ __( 'Blank fields use the limits above.', 'zestcart' ) }
						checked={ perOption }
						onChange={ ( on ) => {
							setPerOption( on );
							if ( ! on ) {
								onChange( { variants: variants.map( ( v ) => ( { ...v, quantity_min: null, quantity_max: null, quantity_step: null } ) ) } );
							}
						} }
					/>
				) }
				{ perOption && variants.length > 0 && (
					<div className="zc-table-wrap">
						<table className="zc-table zc-variant-table">
							<thead>
								<tr>
									<th scope="col">{ __( 'Variant', 'zestcart' ) }</th>
									<th scope="col" style={ { width: 140 } }>{ __( 'Minimum', 'zestcart' ) }</th>
									<th scope="col" style={ { width: 140 } }>{ __( 'Maximum', 'zestcart' ) }</th>
									<th scope="col" style={ { width: 140 } }>{ __( 'Pack of', 'zestcart' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ variants.map( ( v, i ) => {
									const label = Object.values( v.attributes || {} ).join( ' / ' );
									return (
										<tr key={ v.id || label }>
											<td><span className="zc-variant-name">{ label }</span></td>
											{ FIELDS.map( ( key ) => (
												<td key={ key }>
													<TextInput
														aria-label={ sprintf( /* translators: 1: field, e.g. Minimum, 2: variant, e.g. M / Black. */ __( '%1$s for %2$s', 'zestcart' ), { quantity_min: __( 'Minimum', 'zestcart' ), quantity_max: __( 'Maximum', 'zestcart' ), quantity_step: __( 'Pack of', 'zestcart' ) }[ key ], label ) }
														type="number"
														min="1"
														step="1"
														placeholder={ values[ key ] === null || values[ key ] === undefined ? '' : String( values[ key ] ) }
														value={ v[ key ] ?? '' }
														onChange={ ( val ) => setVariant( i, { [ key ]: num( val ) } ) }
														error={ errors[ `variants.${ i }.${ key }` ] }
													/>
												</td>
											) ) }
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
				) }
			</div>
		</Card>
	);
}
