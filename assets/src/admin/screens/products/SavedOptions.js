/**
 * Products → Options: variant options set up once (Size: S, M, L, XL) and added to any
 * variable product in one click. Products keep their own copy, so editing here never changes
 * an existing product's variants, prices or stock.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Card, EmptyState, Icon, PageHeader, TextInput, TokenInput, useToast } from '../../../ui';
import { switchSection } from '../../route';
import { saveSavedOptions, useSavedOptions } from './savedOptionsData';
import { __, sprintf } from '@wordpress/i18n';
import { HeaderLinks } from './extraLinks';

export default function SavedOptions() {
	const toast = useToast();
	const saved = useSavedOptions();
	const [ list, setList ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		if ( saved && list === null ) {
			setList( saved );
		}
	}, [ saved, list ] );

	const dirty = useMemo( () => list !== null && JSON.stringify( list ) !== JSON.stringify( saved ), [ list, saved ] );

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( e ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	if ( list === null ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const update = ( i, patch ) => setList( list.map( ( o, j ) => ( j === i ? { ...o, ...patch } : o ) ) );
	const move = ( i, step ) => {
		const next = [ ...list ];
		const [ item ] = next.splice( i, 1 );
		next.splice( i + step, 0, item );
		setList( next );
	};

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			// Rows left completely empty are dropped rather than reported.
			const result = await saveSavedOptions( list.filter( ( o ) => o.name.trim() || o.values.length ) );
			setList( result );
			toast( { title: __( 'Options saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			toast( { title: __( 'Couldn’t save the options', 'zestcart' ), body: e.data?.fields ? __( 'Check the highlighted fields.', 'zestcart' ) : e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	const back = () => {
		// eslint-disable-next-line no-alert
		if ( ! dirty || window.confirm( __( 'Leave without saving? Your changes will be lost.', 'zestcart' ) ) ) {
			switchSection( null );
		}
	};

	const add = () => setList( [ ...list, { id: '', name: '', values: [] } ] );

	return (
		<>
			<PageHeader
				title={ __( 'Options', 'zestcart' ) }
				description={ __( 'Set up options like Size or Colour once, then add them to any product with variants in one click. Changing them here doesn’t change products that already use them.', 'zestcart' ) }
				actions={
					<div className="zc-row">
						<HeaderLinks section="options" />
						<Button variant="ghost" icon="arrow-left" onClick={ back }>{ __( 'Products', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } disabled={ ! dirty || busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				}
			/>

			{ list.length === 0 ? (
				<Card>
					<EmptyState icon="products" title={ __( 'No saved options yet', 'zestcart' ) } action={ <Button variant="primary" icon="plus" onClick={ add }>{ __( 'Add option', 'zestcart' ) }</Button> }>
						{ __( 'For example Size with S, M, L and XL. You can also save an option straight from a product’s variants.', 'zestcart' ) }
					</EmptyState>
				</Card>
			) : (
				<Card>
					<div className="zc-stack">
						{ list.map( ( opt, i ) => (
							<div className="zc-option-row zc-option-row--saved" key={ opt.id || `new-${ i }` }>
								<div className="zc-option-row__name">
									<TextInput
										label={ i === 0 ? __( 'Option name', 'zestcart' ) : undefined }
										aria-label={ __( 'Option name', 'zestcart' ) }
										placeholder={ __( 'Size', 'zestcart' ) }
										value={ opt.name }
										error={ errors[ `${ i }.name` ] }
										onChange={ ( name ) => update( i, { name } ) }
									/>
								</div>
								<div className="zc-option-row__values">
									<TokenInput
										label={ i === 0 ? __( 'Values', 'zestcart' ) : undefined }
										aria-label={ sprintf( /* translators: %s: option name. */ __( '%s values', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) }
										placeholder="S, M, L, XL"
										value={ opt.values }
										error={ errors[ `${ i }.values` ] }
										onChange={ ( values ) => update( i, { values } ) }
									/>
								</div>
								<div className={ `zc-row zc-option-row__tools${ i === 0 ? ' zc-option-row__remove--first' : '' }` }>
									<Button variant="ghost" size="sm" icon="chevron-up" aria-label={ sprintf( /* translators: %s: option name. */ __( 'Move %s up', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) } disabled={ i === 0 } onClick={ () => move( i, -1 ) } />
									<Button variant="ghost" size="sm" icon="chevron-down" aria-label={ sprintf( /* translators: %s: option name. */ __( 'Move %s down', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) } disabled={ i === list.length - 1 } onClick={ () => move( i, 1 ) } />
									<Button variant="ghost" size="sm" icon="delete" aria-label={ sprintf( /* translators: %s: option name. */ __( 'Remove %s', 'zestcart' ), opt.name || __( 'Option', 'zestcart' ) ) } onClick={ () => setList( list.filter( ( _, j ) => j !== i ) ) } />
								</div>
							</div>
						) ) }
						{ errors.options && <p className="zc-field__error"><Icon name="warning" size={ 14 } /> { errors.options }</p> }
						<div>
							<Button icon="plus" onClick={ add }>{ __( 'Add another option', 'zestcart' ) }</Button>
						</div>
					</div>
				</Card>
			) }

			{ dirty && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg">
						<Icon name="info" size={ 16 } /> { __( 'Unsaved changes', 'zestcart' ) }
					</span>
					<div className="zc-row">
						<Button variant="ghost" disabled={ busy } onClick={ () => { setList( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
						<Button variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
					</div>
				</div>
			) }
		</>
	);
}
