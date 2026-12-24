/**
 * Orders → Abandoned carts: what reminders brought back, the carts waiting, and the reminder settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, DataTable, EmptyState, Icon, MoneyInput, PageHeader, Pagination, Select, Stat, TextInput, Toggle, useToast } from '../../../ui';
import { currency } from '../products/format';
import { api, formatMoney, timeAgo } from '../../api';
import SectionSwitch from './SectionSwitch';
import { __, _n, sprintf } from '@wordpress/i18n';

const STATE = {
	waiting: [ 'info', __( 'Reminders scheduled', 'zestcart' ) ],
	done: [ 'neutral', __( 'All reminders sent', 'zestcart' ) ],
	recovered: [ 'success', __( 'Recovered', 'zestcart' ) ],
	unsubscribed: [ 'neutral', __( 'Unsubscribed', 'zestcart' ) ],
	ordered: [ 'success', __( 'Ordered separately', 'zestcart' ) ],
};

function Settings( { initial, onSaved } ) {
	const toast = useToast();
	const [ v, setV ] = useState( { ...initial, delays: [ ...initial.delays, '', '', '' ].slice( 0, 3 ) } );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const set = ( k ) => ( x ) => setV( ( o ) => ( { ...o, [ k ]: x } ) );
	const setDelay = ( i, x ) => setV( ( o ) => ( { ...o, delays: o.delays.map( ( d, j ) => ( j === i ? x : d ) ) } ) );

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const s = await api( '/abandoned-carts/settings', { method: 'PUT', data: { ...v, delays: v.delays.filter( ( d ) => d !== '' && d !== null ) } } );
			onSaved( s );
			toast( { title: __( 'Reminder settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card id="abandoned-settings" title={ __( 'Reminders', 'zestcart' ) } description={ __( 'Shoppers who type their email at checkout and leave get up to three reminders with a link straight back to their cart.', 'zestcart' ) } actions={ <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }>
			<div className="zc-stack">
				<Toggle label={ __( 'Send cart reminders', 'zestcart' ) } checked={ v.enabled } onChange={ set( 'enabled' ) } />
				<div className="zc-grid-3">
					{ [ __( 'First reminder', 'zestcart' ), __( 'Second', 'zestcart' ), __( 'Third', 'zestcart' ) ].map( ( label, i ) => (
						<TextInput
							key={ label }
							label={ label }
							type="number"
							min="1"
							suffix="hours"
							placeholder={ i === 0 ? '1' : __( 'Off', 'zestcart' ) }
							value={ v.delays[ i ] }
							onChange={ ( x ) => setDelay( i, x === '' ? '' : Number( x ) ) }
							error={ errors[ `delays.${ i }` ] }
							help={ i === 0 ? __( 'After they leave.', 'zestcart' ) : __( 'Blank: don’t send.', 'zestcart' ) }
						/>
					) ) }
				</div>
				<Toggle label={ __( 'Ask permission first', 'zestcart' ) } help={ __( 'Shows a tick box at checkout; only shoppers who tick it get reminders. Recommended for customers in the EU and UK.', 'zestcart' ) } checked={ v.require_consent } onChange={ set( 'require_consent' ) } />
				<Toggle label={ __( 'Add a discount to the last reminder', 'zestcart' ) } help={ __( 'A one-time code, made for that shopper, that expires.', 'zestcart' ) } checked={ v.coupon } onChange={ set( 'coupon' ) } />
				{ v.coupon && (
					<div className="zc-grid-3">
						<Select label={ __( 'Discount', 'zestcart' ) } value={ v.coupon_type } onChange={ set( 'coupon_type' ) } options={ [ { value: 'percent', label: __( 'Percentage', 'zestcart' ) }, { value: 'fixed_cart', label: __( 'Fixed amount', 'zestcart' ) } ] } />
						{ v.coupon_type === 'percent' ? (
							<TextInput label={ __( 'Percent off', 'zestcart' ) } type="number" min="0" max="90" suffix="%" value={ v.coupon_amount } onChange={ ( x ) => set( 'coupon_amount' )( x ) } error={ errors.coupon_amount } />
						) : (
							<MoneyInput label={ __( 'Amount off', 'zestcart' ) } currency={ currency() } value={ v.coupon_amount } onChange={ ( x ) => set( 'coupon_amount' )( x ?? 0 ) } error={ errors.coupon_amount } />
						) }
						<TextInput label={ __( 'Code works for', 'zestcart' ) } type="number" min="1" suffix="days" value={ v.coupon_days } onChange={ ( x ) => set( 'coupon_days' )( Number( x ) ) } />
					</div>
				) }
				<p className="zc-muted"><Icon name="invoice" size={ 14 } />{ ' ' }{ __( 'Edit the reminder wording in Settings → Emails (Cart reminder 1–3).', 'zestcart' ) }</p>
			</div>
		</Card>
	);
}

export default function AbandonedCarts() {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ page, setPage ] = useState( 1 );

	useEffect( () => {
		api( `/abandoned-carts?page=${ page }` ).then( setData ).catch( ( e ) => toast( { title: __( 'Couldn’t load abandoned carts', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ page, toast ] );

	const code = window.zestcart.settings.currency;
	const columns = [
		{ key: 'email', label: __( 'Shopper', 'zestcart' ), render: ( c ) => <span className="zc-product-cell__name">{ c.email }</span> },
		{ key: 'value', label: __( 'Cart', 'zestcart' ), render: ( c ) => <span>{ formatMoney( c.value, c.currency ) } <span className="zc-muted">· { sprintf( /* translators: %s: number of items. */ _n( '%s item', '%s items', c.items, 'zestcart' ), c.items ) }</span></span> },
		{ key: 'when', label: __( 'Last activity', 'zestcart' ), render: ( c ) => timeAgo( c.updated_at ) },
		{ key: 'reminders', label: __( 'Reminders', 'zestcart' ), align: 'right', render: ( c ) => `${ c.reminders }${ c.clicked ? ' · clicked' : '' }` },
		{
			key: 'state',
			label: __( 'Status', 'zestcart' ),
			render: ( c ) => ( c.state === 'recovered' && c.order_id ? (
				<a href={ `${ window.zestcart.urls.orders }&id=${ c.order_id }` }><Badge tone="success">{ sprintf( /* translators: %s: c.order_number */ __( 'Order #%s', 'zestcart' ), c.order_number ) }</Badge></a>
			) : (
				<Badge tone={ STATE[ c.state ][ 0 ] }>{ STATE[ c.state ][ 1 ] }</Badge>
			) ),
		},
	];

	return (
		<>
			<PageHeader title={ __( 'Abandoned carts', 'zestcart' ) } description={ __( 'Carts left at checkout, the reminders sent, and the sales they brought back.', 'zestcart' ) } actions={ <SectionSwitch value="abandoned" /> } />
			{ ! data ? (
				<div className="zc-editor-loading"><span className="zc-skeleton" /></div>
			) : (
				<div className="zc-stack">
					<div className="zc-stats zc-stats--4">
						<Stat label={ __( 'Abandoned', 'zestcart' ) } icon="orders" value={ data.stats.abandoned } hint={ __( 'Carts with an email, last 30 days', 'zestcart' ) } />
						<Stat label={ __( 'Reminded', 'zestcart' ) } icon="invoice" value={ data.stats.reminded } hint={ __( 'Got at least one reminder', 'zestcart' ) } />
						<Stat label={ __( 'Recovered', 'zestcart' ) } icon="check" value={ data.stats.recovered } hint={ sprintf( /* translators: %s: data.stats.rate */ __( '%s%% of reminded carts', 'zestcart' ), data.stats.rate ) } />
						<Stat label={ __( 'Recovered sales', 'zestcart' ) } icon="sales" value={ formatMoney( data.stats.revenue, code ) } hint={ __( 'Orders placed after a reminder', 'zestcart' ) } />
					</div>
					{ data.items.length === 0 ? (
						<div className="zc-card">
							<EmptyState icon="orders" title={ __( 'No abandoned carts yet', 'zestcart' ) }>
								{ __( 'When a shopper types their email at checkout and leaves, their cart appears here and reminders go out on your schedule.', 'zestcart' ) }
							</EmptyState>
						</div>
					) : (
						<>
							<DataTable columns={ columns } rows={ data.items } />
							<div className="zc-table-foot"><Pagination page={ page } perPage={ 20 } total={ data.total } onChange={ setPage } /></div>
						</>
					) }
					<Settings initial={ data.settings } onSaved={ ( s ) => setData( ( d ) => ( { ...d, settings: s } ) ) } />
				</div>
			) }
		</>
	);
}
