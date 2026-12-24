/**
 * UI kit gallery: every component and token in one place, for design review
 * (Phase 0 gate) and as the reference for extension developers.
 */
import { useEffect, useState } from '@wordpress/element';
import {
	Badge,
	Button,
	Card,
	DataTable,
	EmptyState,
	Icon,
	ICONS,
	Kbd,
	Modal,
	MoneyInput,
	PageHeader,
	Select,
	Stat,
	Textarea,
	TextInput,
	Toggle,
	modKey,
	useToast,
} from '../../ui';
import { applyTheme } from '../theme';

const TOKENS = [
	'--zc-brand-600',
	'--zc-brand-100',
	'--zc-bg',
	'--zc-surface',
	'--zc-border',
	'--zc-text',
	'--zc-text-muted',
	'--zc-success',
	'--zc-warning',
	'--zc-danger',
	'--zc-info',
];

function Section( { label, children } ) {
	return (
		<div style={ { marginBottom: 32 } }>
			<div className="zc-kit-label">{ label }</div>
			{ children }
		</div>
	);
}

export default function UiKit() {
	const toast = useToast();
	const [ modal, setModal ] = useState( false );
	const [ theme, setTheme ] = useState( document.body.dataset.zcTheme || 'light' );
	const [ form, setForm ] = useState( { name: 'Trail Runner 2', sku: '', price: 12999, status: 'active', desc: '', track: true } );
	const set = ( k ) => ( v ) => setForm( ( f ) => ( { ...f, [ k ]: v } ) );
	const usd = window.zestcart.currencies.find( ( c ) => c.code === 'USD' );

	useEffect( () => {
		const on = ( e ) => setTheme( e.detail );
		window.addEventListener( 'zestcart:theme', on );
		return () => window.removeEventListener( 'zestcart:theme', on );
	}, [] );

	return (
		<>
			<PageHeader
				title="UI kit"
				description="The components and tokens every ZestCart screen, and every extension, is built from."
				actions={
					<Button icon={ theme === 'dark' ? 'sun' : 'moon' } onClick={ () => setTheme( applyTheme( theme === 'dark' ? 'light' : 'dark' ) ) }>
						{ theme === 'dark' ? 'Light mode' : 'Dark mode' }
					</Button>
				}
			/>

			<Section label="Colour tokens">
				<div className="zc-swatches">
					{ TOKENS.map( ( t ) => (
						<div className="zc-swatch" key={ t }>
							<div className="zc-swatch__color" style={ { background: `var(${ t })` } } />
							<code>{ t }</code>
						</div>
					) ) }
				</div>
			</Section>

			<Section label="Buttons">
				<div className="zc-row">
					<Button variant="primary" icon="plus">Add product</Button>
					<Button>Secondary</Button>
					<Button variant="ghost">Ghost</Button>
					<Button variant="danger" icon="delete">Delete</Button>
					<Button variant="primary" busy>Saving</Button>
					<Button disabled>Disabled</Button>
					<Button size="sm" icon="edit">Small</Button>
					<Button variant="ghost" icon="more" aria-label="More actions" />
				</div>
			</Section>

			<Section label="Fields">
				<Card>
					<div className="zc-stack">
						<div className="zc-grid-2">
							<TextInput label="Product name" required value={ form.name } onChange={ set( 'name' ) } />
							<TextInput label="SKU" value={ form.sku } onChange={ set( 'sku' ) } placeholder="e.g. TR2-BLK-42" help="Unique code for stock and invoices." />
						</div>
						<div className="zc-grid-2">
							<MoneyInput label="Price" currency={ usd } value={ form.price } onChange={ set( 'price' ) } help={ `Stored as ${ form.price ?? 'null' } (minor units)` } />
							<Select
								label="Status"
								value={ form.status }
								onChange={ set( 'status' ) }
								options={ [
									{ value: 'draft', label: 'Draft' },
									{ value: 'active', label: 'Active' },
									{ value: 'archived', label: 'Archived' },
								] }
							/>
						</div>
						<TextInput label="Weight" value="0.45" suffix="kg" onChange={ () => {} } />
						<TextInput label="Email" value="not-an-email" error="Enter a valid email address." onChange={ () => {} } />
						<Textarea label="Description" value={ form.desc } onChange={ set( 'desc' ) } placeholder="What makes this product worth buying?" />
						<Toggle label="Track stock" help="Stock goes down with each sale and you’re alerted when it runs low." checked={ form.track } onChange={ set( 'track' ) } />
					</div>
				</Card>
			</Section>

			<Section label="Badges">
				<div className="zc-row">
					<Badge tone="warning">Pending</Badge>
					<Badge tone="info">Processing</Badge>
					<Badge tone="neutral">On hold</Badge>
					<Badge tone="success">Completed</Badge>
					<Badge tone="danger">Refunded</Badge>
					<Badge tone="brand">Verified</Badge>
				</div>
			</Section>

			<Section label="Stats">
				<div className="zc-stats">
					<Stat label="Sales today" icon="sales" value="$1,284.00" hint="12 orders" />
					<Stat label="Orders to fulfil" icon="orders" value="7" hint="Paid and waiting to ship" />
					<Stat label="Low stock" icon="box" value="3" hint="At or below threshold" />
				</div>
			</Section>

			<Section label="Table">
				<DataTable
					columns={ [
						{ key: 'number', label: 'Order' },
						{ key: 'customer', label: 'Customer' },
						{ key: 'status', label: 'Status', render: ( r ) => <Badge tone={ r.tone }>{ r.status }</Badge> },
						{ key: 'total', label: 'Total', align: 'right' },
					] }
					rows={ [
						{ id: 1, number: '#1042', customer: 'Sample customer A', status: 'Processing', tone: 'info', total: '$129.99' },
						{ id: 2, number: '#1041', customer: 'Sample customer B', status: 'Completed', tone: 'success', total: '$48.00' },
						{ id: 3, number: '#1040', customer: 'Sample customer C', status: 'Pending', tone: 'warning', total: '$12.50' },
					] }
					onRowClick={ ( r ) => toast( { title: `Opened ${ r.number }`, tone: 'info' } ) }
				/>
				<p className="zc-field__help" style={ { marginTop: 8 } }>Sample rows for the gallery only.</p>
			</Section>

			<Section label="Loading">
				<DataTable columns={ [ { key: 'a', label: 'Product' }, { key: 'b', label: 'Stock' }, { key: 'c', label: 'Price' } ] } loading />
			</Section>

			<Section label="Empty state">
				<Card padded={ false }>
					<EmptyState icon="coupon" title="No coupons yet" action={ <Button variant="primary" icon="plus">Create coupon</Button> }>
						Percentage, fixed-cart and fixed-product discounts, with limits and expiry dates.
					</EmptyState>
				</Card>
			</Section>

			<Section label="Feedback">
				<div className="zc-row">
					<Button onClick={ () => toast( { title: 'Product saved' } ) }>Success toast</Button>
					<Button onClick={ () => toast( { title: 'Payment failed', body: 'The card was declined.', tone: 'danger' } ) }>Error toast</Button>
					<Button onClick={ () => setModal( true ) }>Open modal</Button>
					<span className="zc-field__help">
						Command palette: <Kbd>{ modKey }</Kbd><Kbd>K</Kbd>
					</span>
				</div>
				<Modal
					open={ modal }
					title="Delete product?"
					size="sm"
					onClose={ () => setModal( false ) }
					footer={
						<>
							<Button onClick={ () => setModal( false ) }>Cancel</Button>
							<Button variant="danger" onClick={ () => { setModal( false ); toast( { title: 'Product deleted' } ); } }>
								Delete
							</Button>
						</>
					}
				>
					“Trail Runner 2” and its 6 variants will be moved to Archived. Past orders keep their copy of the product.
				</Modal>
			</Section>

			<Section label={ `Icons (${ Object.keys( ICONS ).length })` }>
				<div className="zc-icon-grid">
					{ Object.keys( ICONS ).map( ( name ) => (
						<div className="zc-icon-tile" key={ name }>
							<Icon name={ name } size={ 22 } />
							<code>{ name }</code>
						</div>
					) ) }
				</div>
			</Section>
		</>
	);
}
