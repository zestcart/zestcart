import { useEffect, useMemo, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, Modal, MoneyInput, Select, TextInput, Textarea, Toggle, useToast } from '../../../ui';
import { api } from '../../api';
import { navigate } from '../../route';
import { currency } from '../products/format';
import ProductPicker from './ProductPicker';
import { STATE_LABELS, STATE_TONES, TYPE_LABELS, discountLabel, fromLocalInput, generateCode, toLocalInput, usesLabel } from './format';
import { __, _n, sprintf } from '@wordpress/i18n';

const BLANK = {
	code: '',
	type: 'percent',
	amount: '',
	description: '',
	status: 'active',
	free_shipping: false,
	minimum_spend: null,
	usage_limit: '',
	usage_limit_per_customer: '',
	starts_at: '',
	expires_at: '',
	products: [],
	excluded_products: [],
};

function fromApi( c ) {
	return {
		code: c.code,
		type: c.type,
		amount: c.type === 'percent' ? String( c.amount ) : c.amount,
		description: c.description,
		status: c.status,
		free_shipping: c.free_shipping,
		minimum_spend: c.minimum_spend,
		usage_limit: c.usage_limit ?? '',
		usage_limit_per_customer: c.usage_limit_per_customer ?? '',
		starts_at: toLocalInput( c.starts_at ),
		expires_at: toLocalInput( c.expires_at ),
		products: c.products || [],
		excluded_products: c.excluded_products || [],
	};
}

function toApi( v ) {
	const { products, excluded_products: excluded, starts_at: s, expires_at: e, ...rest } = v;
	return {
		...rest,
		product_ids: products.map( ( p ) => p.id ),
		excluded_product_ids: excluded.map( ( p ) => p.id ),
		starts_at: fromLocalInput( s ),
		expires_at: fromLocalInput( e ),
	};
}

export default function CouponEditor( { id } ) {
	const toast = useToast();
	const isNew = ! id;
	const [ saved, setSaved ] = useState( isNew ? BLANK : null );
	const [ values, setValues ] = useState( isNew ? { ...BLANK, code: generateCode() } : null );
	const [ meta, setMeta ] = useState( null ); // State, usage count — read-only.
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ loadError, setLoadError ] = useState( null );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const money = currency();

	useEffect( () => {
		if ( isNew ) {
			return;
		}
		api( `/coupons/${ id }` )
			.then( ( c ) => {
				setSaved( fromApi( c ) );
				setValues( fromApi( c ) );
				setMeta( c );
			} )
			.catch( ( e ) => setLoadError( e.message ) );
	}, [ id, isNew ] );

	const dirty = useMemo( () => values && JSON.stringify( toApi( values ) ) !== JSON.stringify( toApi( saved ) ), [ values, saved ] );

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

	if ( loadError ) {
		return (
			<div className="zc-card">
				<EmptyState icon="warning" title={ __( 'Coupon not found', 'zestcart' ) } action={ <Button onClick={ () => navigate( { view: 'list' } ) }>{ __( 'Back to coupons', 'zestcart' ) }</Button> }>
					{ loadError }
				</EmptyState>
			</div>
		);
	}
	if ( ! values ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /><span className="zc-skeleton" /></div>;
	}

	const set = ( key ) => ( v ) => {
		setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
		setErrors( ( prev ) => ( { ...prev, [ key ]: undefined } ) );
	};

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const result = await api( isNew ? '/coupons' : `/coupons/${ id }`, { method: isNew ? 'POST' : 'PUT', data: toApi( values ) } );
			setSaved( fromApi( result ) );
			setValues( fromApi( result ) );
			setMeta( result );
			toast( { title: isNew ? __( 'Coupon created', 'zestcart' ) : __( 'Coupon saved', 'zestcart' ) } );
			if ( isNew ) {
				navigate( { view: 'edit', id: result.id }, true );
			}
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save coupon', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	const remove = async () => {
		setBusy( true );
		try {
			await api( `/coupons/${ id }`, { method: 'DELETE' } );
			setSaved( values );
			toast( { title: __( 'Coupon deleted', 'zestcart' ) } );
			navigate( { view: 'list' } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete coupon', 'zestcart' ), body: e.message, tone: 'danger' } );
			setBusy( false );
		}
	};

	const back = () => {
		// eslint-disable-next-line no-alert
		if ( ! dirty || window.confirm( __( 'Leave without saving? Your changes will be lost.', 'zestcart' ) ) ) {
			navigate( { view: 'list' } );
		}
	};

	const percent = values.type === 'percent';
	const preview = values.amount !== '' && values.amount !== null ? discountLabel( { ...values, amount: percent ? values.amount : Number( values.amount ) } ) : null;

	return (
		<form
			noValidate
			style={ { paddingBottom: dirty ? 24 : 0 } }
			onSubmit={ ( e ) => {
				e.preventDefault();
				save();
			} }
		>
			<header className="zc-editor-head">
				<button type="button" className="zc-back" onClick={ back } aria-label={ __( 'Back to coupons', 'zestcart' ) }>
					<Icon name="arrow-left" size={ 18 } />
				</button>
				<div className="zc-editor-head__title">
					<h1 className={ isNew ? '' : 'zc-mono' }>{ isNew ? __( 'New coupon', 'zestcart' ) : saved.code }</h1>
					{ meta && <Badge tone={ STATE_TONES[ meta.state ] }>{ STATE_LABELS[ meta.state ] }</Badge> }
				</div>
				<div className="zc-row">
					{ ! isNew && (
						<Button variant="ghost" icon="delete" onClick={ () => setConfirmDelete( true ) }>
							{ __( 'Delete', 'zestcart' ) }
						</Button>
					) }
					<Button variant="primary" type="submit" busy={ busy } disabled={ ! dirty && ! isNew }>
						{ isNew ? __( 'Create coupon', 'zestcart' ) : __( 'Save', 'zestcart' ) }
					</Button>
				</div>
			</header>

			<div className="zc-editor">
				<div className="zc-editor__main">
					<Card>
						<div className="zc-stack">
							<div className="zc-coupon-code">
								<TextInput
									label={ __( 'Code', 'zestcart' ) }
									required
									value={ values.code }
									onChange={ ( v ) => set( 'code' )( v.toUpperCase().replace( /\s+/g, '' ) ) }
									error={ errors.code }
									help={ __( 'What shoppers type. Letters, numbers, dashes and underscores; not case-sensitive.', 'zestcart' ) }
									maxLength={ 50 }
									className="zc-input__el zc-mono"
								/>
								<Button icon="sparkles" onClick={ () => set( 'code' )( generateCode() ) }>{ __( 'Generate', 'zestcart' ) }</Button>
							</div>
							<Textarea label={ __( 'Note', 'zestcart' ) } rows={ 2 } value={ values.description } onChange={ set( 'description' ) } help={ __( 'For your team only, e.g. “Diwali email campaign”.', 'zestcart' ) } />
						</div>
					</Card>

					<Card title={ __( 'Discount', 'zestcart' ) }>
						<div className="zc-stack">
							<Select
								label={ __( 'Type', 'zestcart' ) } help={ __( 'Percentage off the eligible items, a fixed amount off the whole order, or a fixed amount off each eligible item.', 'zestcart' ) }
								value={ values.type }
								onChange={ ( type ) => setValues( ( v ) => ( { ...v, type, amount: '' } ) ) }
								options={ Object.entries( TYPE_LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ) }
							/>
							{ percent ? (
								<TextInput label={ __( 'Percentage', 'zestcart' ) } help={ __( 'From 0.01 to 100.', 'zestcart' ) } required inputMode="decimal" suffix="%" value={ values.amount } onChange={ set( 'amount' ) } error={ errors.amount } />
							) : (
								<MoneyInput label={ values.type === 'fixed_product' ? __( 'Amount off each item', 'zestcart' ) : __( 'Amount off the order', 'zestcart' ) } required currency={ money } value={ values.amount === '' ? null : values.amount } onChange={ ( v ) => set( 'amount' )( v ?? '' ) } error={ errors.amount } />
							) }
							<Toggle label={ __( 'Free delivery', 'zestcart' ) } help={ __( 'Delivery is free when this coupon is used. For free delivery only, set the amount to 0.', 'zestcart' ) } checked={ values.free_shipping } onChange={ set( 'free_shipping' ) } />
							{ preview && (
								<p className="zc-muted">
									<Icon name="coupon" size={ 14 } />{ ' ' }{ __( 'Shoppers get', 'zestcart' ) }{ ' ' }<strong>{ preview }</strong>. Discounts come off before tax.
								</p>
							) }
						</div>
					</Card>

					<Card title={ __( 'Products', 'zestcart' ) } description={ __( 'Leave both empty to apply to the whole order.', 'zestcart' ) }>
						<div className="zc-stack">
							<ProductPicker label={ __( 'Only these products', 'zestcart' ) } value={ values.products } onChange={ set( 'products' ) } help={ __( 'The discount applies just to these items.', 'zestcart' ) } />
							<ProductPicker label={ __( 'Never these products', 'zestcart' ) } value={ values.excluded_products } onChange={ set( 'excluded_products' ) } />
						</div>
					</Card>
				</div>

				<aside className="zc-editor__side">
					<Card title={ __( 'Status', 'zestcart' ) }>
						<div className="zc-stack">
							<Select
								aria-label={ __( 'Status', 'zestcart' ) }
								value={ values.status }
								onChange={ set( 'status' ) }
								options={ [
									{ value: 'active', label: __( 'Active — can be used', 'zestcart' ) },
									{ value: 'disabled', label: __( 'Disabled — switched off', 'zestcart' ) },
								] }
							/>
							{ meta && <p className="zc-muted">{ sprintf( /* translators: %s: times used, e.g. 3 or 3 / 100. */ _n( 'Used %s time.', 'Used %s times.', meta.usage_count, 'zestcart' ), usesLabel( meta ) ) }</p> }
						</div>
					</Card>

					<Card title={ __( 'Dates', 'zestcart' ) }>
						<div className="zc-stack">
							<TextInput label={ __( 'Starts', 'zestcart' ) } type="datetime-local" value={ values.starts_at } onChange={ set( 'starts_at' ) } error={ errors.starts_at } help={ __( 'Blank: right away.', 'zestcart' ) } />
							<TextInput label={ __( 'Ends', 'zestcart' ) } type="datetime-local" value={ values.expires_at } onChange={ set( 'expires_at' ) } error={ errors.expires_at } help={ __( 'Blank: never.', 'zestcart' ) } />
						</div>
					</Card>

					<Card title={ __( 'Limits', 'zestcart' ) }>
						<div className="zc-stack">
							<MoneyInput label={ __( 'Minimum spend', 'zestcart' ) } currency={ money } value={ values.minimum_spend } onChange={ set( 'minimum_spend' ) } error={ errors.minimum_spend } help={ __( 'Cart subtotal before discounts.', 'zestcart' ) } />
							<TextInput label={ __( 'Total uses', 'zestcart' ) } help={ __( 'Across all customers. Blank: unlimited.', 'zestcart' ) } type="number" min="0" placeholder={ __( 'Unlimited', 'zestcart' ) } value={ values.usage_limit } onChange={ set( 'usage_limit' ) } error={ errors.usage_limit } />
							<TextInput label={ __( 'Uses per customer', 'zestcart' ) } type="number" min="0" placeholder={ __( 'Unlimited', 'zestcart' ) } value={ values.usage_limit_per_customer } onChange={ set( 'usage_limit_per_customer' ) } error={ errors.usage_limit_per_customer } help={ __( 'Counted by email address.', 'zestcart' ) } />
						</div>
					</Card>
				</aside>
			</div>

			{ dirty && ! isNew && (
				<div className="zc-savebar" role="region" aria-label={ __( 'Unsaved changes', 'zestcart' ) }>
					<span className="zc-savebar__msg">
						<Icon name="info" size={ 16 } />{ ' ' }{ __( 'Unsaved changes', 'zestcart' ) }
					</span>
					<div className="zc-row">
						<Button variant="ghost" onClick={ () => { setValues( saved ); setErrors( {} ); } } disabled={ busy }>
							{ __( 'Discard', 'zestcart' ) }
						</Button>
						<Button variant="primary" type="submit" busy={ busy }>
							{ __( 'Save', 'zestcart' ) }
						</Button>
					</div>
				</div>
			) }

			<Modal
				open={ confirmDelete }
				title={ __( 'Delete this coupon?', 'zestcart' ) }
				size="sm"
				onClose={ () => setConfirmDelete( false ) }
				footer={
					<>
						<Button onClick={ () => setConfirmDelete( false ) }>{ __( 'Cancel', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy } onClick={ remove }>
							{ __( 'Delete permanently', 'zestcart' ) }
						</Button>
					</>
				}
			>
				{ sprintf( /* translators: %s: coupon code. */ __( 'Shoppers won’t be able to use %s any more. Past orders keep their discount. To pause it instead, set Status to Disabled.', 'zestcart' ), saved.code ) }
			</Modal>
		</form>
	);
}
