/**
 * Settings → Shipping → Shipping classes: groups like "Bulky" that each Flat rate method can
 * charge extra for. Saved on their own; the Flat rate fields update straight after.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, TextInput, useToast } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

export default function ShippingClasses( { onSaved } ) {
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ list, setList ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		api( '/shipping-classes' ).then( ( l ) => { setSaved( l ); setList( l ); } ).catch( () => setSaved( [] ) );
	}, [] );
	if ( saved === null ) {
		return null;
	}
	const dirty = JSON.stringify( list ) !== JSON.stringify( saved );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const result = await api( '/shipping-classes', { method: 'PUT', data: { classes: list.filter( ( c ) => c.name.trim() || c.slug ) } } );
			setSaved( result );
			setList( result );
			toast( { title: __( 'Shipping classes saved', 'zestcart' ) } );
			onSaved?.();
		} catch ( e ) {
			setErrors( e.data?.fields || {} );
			toast( { title: __( 'Couldn’t save the shipping classes', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( false );
	};

	return (
		<Card
			id="shipping-classes"
			title={ __( 'Shipping classes', 'zestcart' ) }
			description={ __( 'Group products that cost more to send, like Bulky or Fragile. Pick a class on each product, then set an extra cost per item in each Flat rate method above.', 'zestcart' ) }
		>
			<div className="zc-stack">
				{ list.map( ( c, i ) => (
					<div className="zc-row" key={ c.slug || `new-${ i }` } style={ { alignItems: 'flex-start' } }>
						<div style={ { flex: 1 } }>
							<TextInput
								aria-label={ __( 'Class name', 'zestcart' ) }
								placeholder={ __( 'e.g. Bulky', 'zestcart' ) }
								value={ c.name }
								error={ errors[ `${ i }.name` ] }
								onChange={ ( name ) => setList( list.map( ( x, j ) => ( j === i ? { ...x, name } : x ) ) ) }
							/>
						</div>
						<Button variant="ghost" icon="delete" aria-label={ sprintf( /* translators: %s: class name. */ __( 'Remove %s', 'zestcart' ), c.name || __( 'class', 'zestcart' ) ) } onClick={ () => setList( list.filter( ( _, j ) => j !== i ) ) } />
					</div>
				) ) }
				{ errors.classes && <p className="zc-field__error">{ errors.classes }</p> }
				<div className="zc-row">
					<Button size="sm" icon="plus" onClick={ () => setList( [ ...list, { slug: '', name: '' } ] ) }>{ __( 'Add class', 'zestcart' ) }</Button>
					{ dirty && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save classes', 'zestcart' ) }</Button> }
				</div>
			</div>
		</Card>
	);
}
