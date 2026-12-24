/**
 * Dashboard: today's numbers, what needs doing, recent orders, low stock, and the
 * setup checklist (ticks itself off from real settings; can be hidden).
 */
import { lazy, Suspense, useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, PageHeader, Stat, TabBar } from '../../ui';
import { api, formatMoney, timeAgo } from '../api';
import { STATUS_LABELS, STATUS_TONES } from './orders/status';
import { onRouteChange, readRoute, switchSection } from '../route';
import { Slot } from '../Slots';
import { screensFor, screenUrl } from '../extend';
import { __, _n, sprintf } from '@wordpress/i18n';

const Reports = lazy( () => import( /* webpackChunkName: "reports" */ './reports/Reports' ) );

/** Overview | Reports, in the page header. */
function DashboardSwitch( { value } ) {
	return (
		<TabBar label={ __( 'Dashboard section', 'zestcart' ) }>
			{ [
				[ 'overview', __( 'Overview', 'zestcart' ) ],
				[ 'reports', __( 'Reports', 'zestcart' ) ],
			].map( ( [ key, label ] ) => (
				<button
					key={ key }
					type="button"
					className={ `zc-tabs__tab ${ key === value ? 'is-active' : '' }` }
					aria-current={ key === value ? 'page' : undefined }
					onClick={ () => key !== value && switchSection( key === 'overview' ? null : key ) }
				>
					{ label }
				</button>
			) ) }
			{ screensFor( 'dashboard' ).map( ( s ) => (
				<a key={ s.key } className="zc-tabs__tab" href={ screenUrl( s ) }>{ s.title }</a>
			) ) }
		</TabBar>
	);
}

function greeting() {
	const h = new Date().getHours();
	if ( h < 12 ) {
		return __( 'Good morning', 'zestcart' );
	}
	return h < 18 ? __( 'Good afternoon', 'zestcart' ) : __( 'Good evening', 'zestcart' );
}

function Checklist( { items, onboarding, onHide } ) {
	const done = items.filter( ( i ) => i.done ).length;
	const setupUrl = `${ window.zestcart.urls.dashboard.replace( 'page=zestcart', 'page=zestcart-setup' ) }`;
	return (
		<Card
			title={ __( 'Get your store ready', 'zestcart' ) }
			description={ done === items.length ? __( 'All done. Your store is ready for customers.', 'zestcart' ) : sprintf( /* translators: %1$s: done, %2$s: items.length */ __( '%1$s of %2$s done', 'zestcart' ), done, items.length ) }
			padded={ false }
			actions={
				<div className="zc-row">
					{ onboarding.status !== 'done' && (
						<Button size="sm" icon="sparkles" href={ setupUrl }>{ onboarding.status === 'new' || onboarding.status === 'skipped' ? __( 'Guide me', 'zestcart' ) : __( 'Resume setup', 'zestcart' ) }</Button>
					) }
					<Button size="sm" variant="ghost" onClick={ onHide }>{ __( 'Hide', 'zestcart' ) }</Button>
				</div>
			}
		>
			<div style={ { padding: '0 20px 12px' } }>
				<div className="zc-progress" aria-hidden="true">
					<span style={ { width: `${ ( done / items.length ) * 100 }%` } } />
				</div>
			</div>
			<ul className="zc-checklist">
				{ items.map( ( s ) => (
					<li key={ s.key } className={ s.done ? 'is-done' : '' }>
						<span className={ `zc-check ${ s.done ? 'is-done' : '' }` }>
							<Icon name="check" size={ 14 } />
						</span>
						<div className="zc-checklist__text">
							<div className="zc-checklist__title">{ s.title }</div>
							<div className="zc-checklist__desc">{ s.desc }</div>
						</div>
						{ ! s.done && (
							<Button size="sm" href={ s.url } icon="arrow-right" target={ s.key === 'order' ? '_blank' : undefined }>
								{ s.key === 'order' ? __( 'Open shop', 'zestcart' ) : __( 'Start', 'zestcart' ) }
							</Button>
						) }
					</li>
				) ) }
			</ul>
		</Card>
	);
}

function Overview() {
	const { user, urls } = window.zestcart;
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );

	const load = () => api( '/overview' ).then( setData ).catch( ( e ) => setError( e.message ) );
	useEffect( () => {
		load();
	}, [] );

	const value = ( v ) => ( data ? v : '—' );
	const money = ( v ) => formatMoney( v ?? 0, data?.currency ?? window.zestcart.settings.currency );
	const ordersUrl = ( extra = '' ) => `${ urls.orders }${ extra }`;

	const hideChecklist = async () => {
		await api( '/onboarding/checklist', { method: 'POST', data: { hidden: true } } );
		load();
	};

	const attention = data
		? [
			data.to_fulfil > 0 && { icon: 'orders', text: sprintf( /* translators: %s: number of orders. */ _n( '%s paid order to pack and send', '%s paid orders to pack and send', data.to_fulfil, 'zestcart' ), data.to_fulfil ), href: ordersUrl( '&status=processing' ), tone: 'brand' },
			data.on_hold > 0 && { icon: 'payments', text: sprintf( /* translators: %s: number of orders. */ _n( '%s order waiting for a bank transfer', '%s orders waiting for a bank transfer', data.on_hold, 'zestcart' ), data.on_hold ), href: ordersUrl( '&status=on-hold' ), tone: 'neutral' },
			data.awaiting > 0 && { icon: 'invoice', text: sprintf( /* translators: %s: number of payment links. */ _n( '%s payment link not paid yet', '%s payment links not paid yet', data.awaiting, 'zestcart' ), data.awaiting ), href: ordersUrl( '&status=pending' ), tone: 'neutral' },
			data.late_payments > 0 && { icon: 'warning', text: sprintf( /* translators: %s: number of orders. */ _n( '%s order paid after being cancelled: refund or fulfil', '%s orders paid after being cancelled: refund or fulfil', data.late_payments, 'zestcart' ), data.late_payments ), href: ordersUrl( '&status=cancelled' ), tone: 'danger' },
			data.low_stock > 0 && { icon: 'box', text: sprintf( /* translators: %s: number of products. */ _n( '%s product is running low', '%s products are running low', data.low_stock, 'zestcart' ), data.low_stock ), href: urls.products, tone: 'warning' },
		].filter( Boolean )
		: [];

	const showChecklist = data && ! data.onboarding.checklist_hidden && data.checklist.some( ( i ) => ! i.done );

	return (
		<>
			<PageHeader title={ `${ greeting() }, ${ user.name }` } description={ __( 'Here’s how your store is doing today.', 'zestcart' ) } actions={ <DashboardSwitch value="overview" /> } />

			{ error && (
				<p className="zc-field__error" style={ { marginBottom: 16 } }>
					<Icon name="warning" size={ 14 } />{ ' ' }{ sprintf( /* translators: %s: error message. */ __( 'Couldn’t load store numbers: %s', 'zestcart' ), error ) }
				</p>
			) }

			<div className="zc-stats zc-stats--4">
				<Stat label={ __( 'Sales today', 'zestcart' ) } icon="sales" value={ value( money( data?.sales_today ) ) } hint={ __( 'Paid orders, after refunds', 'zestcart' ) } />
				<Stat label={ __( 'Orders today', 'zestcart' ) } icon="orders" value={ value( data?.orders_today ) } hint={ __( 'Paid or awaiting transfer', 'zestcart' ) } />
				<Stat label={ __( 'Last 7 days', 'zestcart' ) } icon="sales" value={ value( money( data?.sales_week ) ) } hint={ __( 'Paid sales, after refunds', 'zestcart' ) } />
				<Stat label={ __( 'To fulfil', 'zestcart' ) } icon="box" value={ value( data?.to_fulfil ) } hint={ __( 'Paid and waiting to ship', 'zestcart' ) } />
			</div>

			{ data && <Slot name="dashboard.cards" panels={ data.panels || [] } context={ { overview: data } } onChanged={ load } /> }

			{ showChecklist && <Checklist items={ data.checklist } onboarding={ data.onboarding } onHide={ hideChecklist } /> }

			<div className="zc-dash-grid">
				<Card title={ __( 'Recent orders', 'zestcart' ) } padded={ false } actions={ <Button size="sm" variant="ghost" href={ urls.orders } icon="arrow-right">{ __( 'All orders', 'zestcart' ) }</Button> }>
					{ data && data.recent.length === 0 ? (
						<EmptyState icon="orders" title={ __( 'No orders yet', 'zestcart' ) }>{ __( 'Orders show up here the moment someone buys.', 'zestcart' ) }</EmptyState>
					) : (
						<ul className="zc-dash-list">
							{ ( data?.recent || [] ).map( ( o ) => (
								<li key={ o.id }>
									<a href={ ordersUrl( `&id=${ o.id }` ) }>
										<strong>#{ o.number }</strong>
										<span className="zc-dash-list__who">{ o.customer }</span>
									</a>
									<Badge tone={ STATUS_TONES[ o.status ] }>{ STATUS_LABELS[ o.status ] }</Badge>
									<span className="zc-dash-list__amount">{ formatMoney( o.total, o.currency ) }</span>
									<span className="zc-muted zc-dash-list__when">{ timeAgo( o.created_at ) }</span>
								</li>
							) ) }
						</ul>
					) }
				</Card>

				<div className="zc-stack">
					<Card title={ __( 'Needs your attention', 'zestcart' ) } padded={ false }>
						{ data && attention.length === 0 ? (
							<p className="zc-dash-clear"><Icon name="check" size={ 16 } />{ ' ' }{ __( 'Nothing waiting on you.', 'zestcart' ) }</p>
						) : (
							<ul className="zc-dash-list zc-dash-list--todo">
								{ attention.map( ( a ) => (
									<li key={ a.text }>
										<a href={ a.href }>
											<Icon name={ a.icon } size={ 16 } />
											<span>{ a.text }</span>
											<Icon name="chevron-right" size={ 14 } />
										</a>
									</li>
								) ) }
							</ul>
						) }
					</Card>

					{ data && data.low_items.length > 0 && (
						<Card title={ __( 'Low stock', 'zestcart' ) } padded={ false }>
							<ul className="zc-dash-list">
								{ data.low_items.map( ( p ) => (
									<li key={ p.id }>
										<a href={ `${ urls.products }&id=${ p.id }` }><span>{ p.name }</span></a>
										<Badge tone={ p.stock <= 0 ? 'danger' : 'warning' }>{ p.stock <= 0 ? __( 'Sold out', 'zestcart' ) : `${ p.stock } left` }</Badge>
									</li>
								) ) }
							</ul>
						</Card>
					) }
				</div>
			</div>
		</>
	);
}

export default function Dashboard() {
	const [ route, setRoute ] = useState( readRoute );
	useEffect( () => onRouteChange( setRoute ), [] );
	if ( route.section !== 'reports' ) {
		return <Overview />;
	}
	return (
		<>
			<PageHeader title={ __( 'Reports', 'zestcart' ) } description={ __( 'Sales, products, profit, customers and tax for any dates, ready to download.', 'zestcart' ) } actions={ <DashboardSwitch value="reports" /> } />
			<Suspense fallback={ <div className="zc-editor-loading"><span className="zc-skeleton" /></div> }>
				<Reports />
			</Suspense>
		</>
	);
}
