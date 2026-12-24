/**
 * Options (Size, Colour…) and the variant grid generated from them.
 *
 * Every combination of option values is one variant. Existing variants keep
 * their id, price, SKU and stock when options change, matched by attributes.
 */
import { useState } from '@wordpress/element';
import { Button, Card, Icon, MoneyInput, TextInput, Toggle, TokenInput, useToast } from '../../../ui';
import { switchSection } from '../../route';
import { saveSavedOptions, useSavedOptions } from './savedOptionsData';
import { __, _n, sprintf } from '@wordpress/i18n';

const MAX_OPTIONS = 3;
const MAX_VARIANTS = 100;

const usableOptions = ( options ) => options.filter( ( o ) => o.name.trim() && o.values.length ).map( ( o ) => ( { ...o, name: o.name.trim() } ) );

/**
 * Identity of a variant by option *position*, so renaming "Size" to "Sizes"
 * keeps every variant's price, SKU and stock.
 *
 * @param {Object} attrs   { Size: 'M', Colour: 'Black' }
 * @param {Array}  options Options the attrs were built from.
 */
export const attrKey = ( attrs, options ) => options.map( ( o, i ) => `${ i }=${ attrs[ o.name.trim() ] ?? '' }` ).join( '|' );

/**
 * Every combination of option values, in option order.
 *
 * @param {Array} options [{ name, values }]
 */
export function combinations( options ) {
	const usable = usableOptions( options );
	if ( ! usable.length ) {
		return [];
	}
	return usable.reduce(
		( acc, opt ) => acc.flatMap( ( partial ) => opt.values.map( ( v ) => ( { ...partial, [ opt.name ]: v } ) ) ),
		[ {} ]
	);
}

/**
 * Rebuilds the variant list for new options, keeping data for combinations that still exist.
 *
 * @param {Array} nextOptions
 * @param {Array} prevOptions Options the previous variants were built from.
 * @param {Array} previous    Current variants.
 */
export function syncVariants( nextOptions, prevOptions, previous ) {
	const prevUsable = usableOptions( prevOptions );
	const nextUsable = usableOptions( nextOptions );
	const byKey = new Map( previous.map( ( v ) => [ attrKey( v.attributes, prevUsable ), v ] ) );
	const template = previous[ previous.length - 1 ];
	const claimed = new Set();
	return combinations( nextUsable )
		.slice( 0, MAX_VARIANTS )
		.map( ( attributes ) => {
			const existing = byKey.get( attrKey( attributes, nextUsable ) );
			if ( existing ) {
				return { ...existing, attributes };
			}
			// A new option was added: inherit from the variant this one grew out of
			// (e.g. "M" → "M / Black"). The first child keeps its id.
			if ( prevUsable.length && nextUsable.length > prevUsable.length ) {
				const parent = byKey.get( attrKey( attributes, nextUsable.slice( 0, prevUsable.length ) ) );
				if ( parent ) {
					const first = ! claimed.has( parent );
					claimed.add( parent );
					return { ...parent, id: first ? parent.id : 0, sku: first ? parent.sku : '', attributes };
				}
			}
			return {
				id: 0,
				attributes,
				sku: '',
				price: template?.price ?? null,
				compare_at_price: null,
				cost_price: template?.cost_price ?? null,
				manage_stock: template?.manage_stock ?? false,
				stock_quantity: template?.manage_stock ? 0 : null,
				stock_status: 'in_stock',
			};
		} );
}

export default function VariantsEditor( { options, variants, onChange, errors, currency } ) {
	const [ bulkPrice, setBulkPrice ] = useState( null );
	const [ savingRow, setSavingRow ] = useState( null );
	const toast = useToast();
	const saved = useSavedOptions() || [];
	const savedByName = ( name ) => saved.find( ( s ) => s.name.toLowerCase() === name.trim().toLowerCase() );
	const used = new Set( options.map( ( o ) => o.name.trim().toLowerCase() ) );
	const unused = saved.filter( ( s ) => ! used.has( s.name.toLowerCase() ) );

	// Keeps an option for reuse on other products (Products → Options).
	const saveForReuse = async ( opt, i ) => {
		setSavingRow( i );
		try {
			await saveSavedOptions( [ ...saved, { name: opt.name.trim(), values: opt.values } ] );
			toast( { title: sprintf( /* translators: %s: option name. */ __( '%s saved for other products', 'zestcart' ), opt.name.trim() ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t save the option', 'zestcart' ), body: Object.values( e.data?.fields || {} )[ 0 ] || e.message, tone: 'danger' } );
		}
		setSavingRow( null );
	};

	const setOptions = ( next ) => onChange( { options: next, variants: syncVariants( next, options, variants ) } );
	const setVariant = ( i, patch ) => onChange( { options, variants: variants.map( ( v, j ) => ( j === i ? { ...v, ...patch } : v ) ) } );
	const allTracked = variants.length > 0 && variants.every( ( v ) => v.manage_stock );
	const total = combinations( options ).length;

	return (
		<>
			<Card title={ __( 'Options', 'zestcart' ) } description={ __( 'What customers choose between, like Size or Colour. Up to 3.', 'zestcart' ) }>
				<div className="zc-stack">
					{ options.map( ( opt, i ) => (
						<div className="zc-option-row" key={ i }>
							<div className="zc-option-row__name">
								<TextInput
									label={ i === 0 ? __( 'Option name', 'zestcart' ) : undefined }
									aria-label={ __( 'Option name', 'zestcart' ) } help={ __( 'E.g. Size or Colour. Each value becomes part of a variant.', 'zestcart' ) }
									placeholder={ __( 'Size', 'zestcart' ) }
									value={ opt.name }
									error={ errors[ `options.${ i }.name` ] }
									onChange={ ( name ) => setOptions( options.map( ( o, j ) => ( j === i ? { ...o, name } : o ) ) ) }
								/>
							</div>
							<div className="zc-option-row__values">
								<TokenInput
									label={ i === 0 ? __( 'Values', 'zestcart' ) : undefined }
									aria-label={ sprintf( /* translators: %s: option name. */ __( '%s values', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) }
									placeholder="S, M, L"
									value={ opt.values }
									suggestions={ savedByName( opt.name )?.values }
									error={ errors[ `options.${ i }.values` ] }
									onChange={ ( values ) => setOptions( options.map( ( o, j ) => ( j === i ? { ...o, values } : o ) ) ) }
								/>
							</div>
							<Button
								variant="ghost"
								icon="delete"
								aria-label={ sprintf( /* translators: %s: option name. */ __( 'Remove %s', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) }
								className={ i === 0 ? 'zc-option-row__remove--first' : '' }
								onClick={ () => setOptions( options.filter( ( _, j ) => j !== i ) ) }
							/>
							{ opt.name.trim() && opt.values.length > 0 && saved && ! savedByName( opt.name ) && (
								<div className="zc-option-row__save">
									<Button variant="ghost" size="sm" icon="plus" busy={ savingRow === i } disabled={ savingRow !== null } onClick={ () => saveForReuse( opt, i ) }>
										{ sprintf( /* translators: %s: option name. */ __( 'Save %s for other products', 'zestcart' ), opt.name.trim() ) }
									</Button>
								</div>
							) }
						</div>
					) ) }
					{ options.length < MAX_OPTIONS && (
						<div className="zc-option-add">
							{ unused.length > 0 && (
								<div className="zc-option-add__saved">
									<span className="zc-muted zc-small">{ __( 'Add a saved option:', 'zestcart' ) }</span>
									{ unused.map( ( s ) => (
										<Button
											key={ s.id }
											size="sm"
											icon="plus"
											title={ s.values.join( ', ' ) }
											onClick={ () => setOptions( [ ...options, { name: s.name, values: [ ...s.values ] } ] ) }
										>
											{ s.name }
										</Button>
									) ) }
								</div>
							) }
							<div className="zc-row">
								<Button icon="plus" onClick={ () => setOptions( [ ...options, { name: '', values: [] } ] ) }>
									{ options.length ? __( 'Add another option', 'zestcart' ) : __( 'Add option', 'zestcart' ) }
								</Button>
								<Button variant="ghost" size="sm" onClick={ () => switchSection( 'options' ) }>{ __( 'Manage saved options', 'zestcart' ) }</Button>
							</div>
						</div>
					) }
					{ options.some( ( o ) => savedByName( o.name ) ) && (
						<p className="zc-muted zc-small">{ __( 'A saved option comes with all its values. Remove the ones this product doesn’t come in.', 'zestcart' ) }</p>
					) }
					{ errors.options && <p className="zc-field__error">{ errors.options }</p> }
				</div>
			</Card>

			<Card
				title={ __( 'Variants', 'zestcart' ) }
				description={ variants.length ? sprintf( /* translators: %s: number of combinations. */ _n( '%s combination', '%s combinations', variants.length, 'zestcart' ), variants.length ) : __( 'Add option values to create variants.', 'zestcart' ) }
				padded={ false }
			>
				{ errors.variants && (
					<p className="zc-field__error" style={ { padding: '12px 20px 0' } }>
						<Icon name="warning" size={ 14 } /> { errors.variants }
					</p>
				) }
				{ total > MAX_VARIANTS && (
					<p className="zc-field__error" style={ { padding: '12px 20px 0' } }>
						<Icon name="warning" size={ 14 } /> { sprintf( /* translators: 1: number of combinations, 2: the limit. */ __( '%1$s combinations. Only the first %2$s are kept.', 'zestcart' ), total, MAX_VARIANTS ) }
					</p>
				) }
				{ variants.length > 0 && (
					<>
						<div className="zc-variant-bulk">
							<div className="zc-variant-bulk__price">
								<MoneyInput aria-label={ __( 'Price for all variants', 'zestcart' ) } help={ __( 'Sets every variant to this price. Change any one below afterwards.', 'zestcart' ) } currency={ currency } value={ bulkPrice } onChange={ setBulkPrice } />
							</div>
							<Button
								size="sm"
								disabled={ bulkPrice === null }
								onClick={ () => onChange( { options, variants: variants.map( ( v ) => ( { ...v, price: bulkPrice } ) ) } ) }
							>
								{ __( 'Apply price to all', 'zestcart' ) }
							</Button>
							<div className="zc-variant-bulk__track">
								<Toggle
									label={ __( 'Track stock', 'zestcart' ) } help={ __( 'Count units for each variant and stop selling one when it reaches 0.', 'zestcart' ) }
									checked={ allTracked }
									onChange={ ( on ) =>
										onChange( {
											options,
											variants: variants.map( ( v ) => ( { ...v, manage_stock: on, stock_quantity: on ? v.stock_quantity ?? 0 : null } ) ),
										} )
									}
								/>
							</div>
						</div>
						<div className="zc-table-wrap zc-table-wrap--flush">
							<table className="zc-table zc-variant-table">
								<thead>
									<tr>
										<th scope="col">{ __( 'Variant', 'zestcart' ) }</th>
										<th scope="col" style={ { width: 170 } }>{ __( 'Price', 'zestcart' ) }</th>
										<th scope="col" style={ { width: 150 } }>{ __( 'Cost', 'zestcart' ) }</th>
										<th scope="col" style={ { width: 170 } }>{ __( 'SKU', 'zestcart' ) }</th>
										<th scope="col" style={ { width: 130 } }>{ __( 'Stock', 'zestcart' ) }</th>
									</tr>
								</thead>
								<tbody>
									{ variants.map( ( v, i ) => {
										const label = Object.values( v.attributes ).join( ' / ' );
										return (
											<tr key={ v.id || attrKey( v.attributes, options ) }>
												<td>
													<span className="zc-variant-name">{ label }</span>
													{ errors[ `variants.${ i }.attributes` ] && (
														<span className="zc-field__error">{ errors[ `variants.${ i }.attributes` ] }</span>
													) }
												</td>
												<td>
													<MoneyInput
														aria-label={ sprintf( /* translators: %s: label */ __( 'Price for %s', 'zestcart' ), label ) }
														currency={ currency }
														showCode={ false }
														value={ v.price }
														error={ errors[ `variants.${ i }.price` ] }
														onChange={ ( price ) => setVariant( i, { price } ) }
													/>
												</td>
												<td>
													<MoneyInput
														aria-label={ sprintf( /* translators: %s: variant name, e.g. M / Black. */ __( 'Cost for %s', 'zestcart' ), label ) }
														currency={ currency }
														showCode={ false }
														value={ v.cost_price ?? null }
														error={ errors[ `variants.${ i }.cost_price` ] }
														onChange={ ( cost_price ) => setVariant( i, { cost_price } ) }
													/>
												</td>
												<td>
													<TextInput
														aria-label={ sprintf( /* translators: %s: label */ __( 'SKU for %s', 'zestcart' ), label ) }
														value={ v.sku || '' }
														error={ errors[ `variants.${ i }.sku` ] }
														onChange={ ( sku ) => setVariant( i, { sku } ) }
													/>
												</td>
												<td>
													{ v.manage_stock ? (
														<TextInput
															aria-label={ sprintf( /* translators: %s: label */ __( 'Stock for %s', 'zestcart' ), label ) }
															type="number"
															min="0"
															value={ v.stock_quantity ?? 0 }
															error={ errors[ `variants.${ i }.stock_quantity` ] }
															onChange={ ( q ) => setVariant( i, { stock_quantity: q === '' ? 0 : Number( q ) } ) }
														/>
													) : (
														<Toggle
															label={ v.stock_status === 'out_of_stock' ? __( 'Sold out', 'zestcart' ) : __( 'Available', 'zestcart' ) }
															checked={ v.stock_status !== 'out_of_stock' }
															onChange={ ( on ) => setVariant( i, { stock_status: on ? 'in_stock' : 'out_of_stock' } ) }
														/>
													) }
												</td>
											</tr>
										);
									} ) }
								</tbody>
							</table>
						</div>
					</>
				) }
			</Card>
		</>
	);
}
