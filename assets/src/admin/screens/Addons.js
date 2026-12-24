/**
 * ZestCart → Plugins / Themes.
 *
 * With the ZestCart Add-on Manager (from zestcart.io) active, its screen (addon-manager/market)
 * shows here and installs add-ons in one click. Without it, this page can show the zestcart.io
 * catalog to browse, once the store owner turns that on: names, prices and icons, each linking to
 * its page on zestcart.io. ZestCart itself never downloads or installs code.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, PageHeader, Tabs, TextInput, useToast } from '../../ui';
import { getScreen, onRegistryChange } from '../extend';
import { api, formatMoney } from '../api';
import { __, sprintf } from '@wordpress/i18n';
import './addons.css';

const SITE = 'https://zestcart.io';

/**
 * "$49 a year", "$9 a month", "$29" or "Free".
 *
 * @param {Object} item Catalog item.
 */
function priceLabel( item ) {
	if ( item.tier !== 'paid' ) {
		return __( 'Free', 'zestcart' );
	}
	if ( ! item.price ) {
		return __( 'Pro', 'zestcart' );
	}
	const money = formatMoney( item.price.amount, item.price.currency );
	switch ( item.price.period ) {
		case 'year':
			/* translators: %s: price. */
			return sprintf( __( '%s a year', 'zestcart' ), money );
		case 'month':
			/* translators: %s: price. */
			return sprintf( __( '%s a month', 'zestcart' ), money );
		case 'week':
			/* translators: %s: price. */
			return sprintf( __( '%s a week', 'zestcart' ), money );
		case 'day':
			/* translators: %s: price. */
			return sprintf( __( '%s a day', 'zestcart' ), money );
		default:
			return money;
	}
}

function ItemCard( { item, themes } ) {
	let status = null;
	if ( item.active ) {
		status = <Badge tone="success">{ themes ? __( 'Current theme', 'zestcart' ) : __( 'Active', 'zestcart' ) }</Badge>;
	} else if ( item.installed ) {
		status = <Badge tone="info">{ __( 'Installed', 'zestcart' ) }</Badge>;
	}
	return (
		<article className={ `zc-showcase-card ${ themes ? 'is-theme' : '' }` }>
			<div className="zc-showcase-card__media">
				{ item.icon ? <img src={ item.icon } alt="" loading="lazy" /> : <Icon name={ themes ? 'appearance' : 'market' } size={ 28 } /> }
			</div>
			<div className="zc-showcase-card__body">
				<div className="zc-showcase-card__title">
					<h3>{ item.name }</h3>
					{ item.tier === 'paid' ? (
						<Badge tone="warning" dot={ false }>
							{ __( 'Pro', 'zestcart' ) }
						</Badge>
					) : (
						<Badge dot={ false }>{ __( 'Free', 'zestcart' ) }</Badge>
					) }
				</div>
				<p className="zc-showcase-card__summary">{ item.summary }</p>
				{ item.category && <p className="zc-muted zc-small">{ item.category }</p> }
			</div>
			<footer className="zc-showcase-card__foot">
				<strong className="zc-showcase-card__price">{ priceLabel( item ) }</strong>
				{ status }
				{ item.url && ! item.installed && (
					<Button variant="secondary" size="sm" icon="external" href={ item.url } target="_blank" rel="noreferrer">
						{ item.tier === 'paid' ? __( 'Buy', 'zestcart' ) : __( 'Get it', 'zestcart' ) }
						<span className="screen-reader-text">
							{ /* translators: %s: add-on name. */ sprintf( __( '%s on zestcart.io (opens in a new tab)', 'zestcart' ), item.name ) }
						</span>
					</Button>
				) }
			</footer>
		</article>
	);
}

function ManagerCard( { manager, managerUrl, compact } ) {
	if ( manager.status === 'installed' ) {
		return (
			<Card
				className="zc-showcase-turn-on"
				title={ __( 'Turn on the Add-on Manager to install here', 'zestcart' ) }
				description={ __( 'The ZestCart Add-on Manager is installed but switched off. Turn it on, connect your zestcart.io account, and install and update these in one click.', 'zestcart' ) }
				actions={
					manager.activate && (
						<Button variant="primary" href={ manager.activate }>
							{ __( 'Turn it on', 'zestcart' ) }
						</Button>
					)
				}
			/>
		);
	}
	const steps = (
		<ol className="zc-addons-steps">
			<li>
				{ __( 'Download the free Add-on Manager. No zestcart.io account yet? You make a free one on the way.', 'zestcart' ) }
				<div className="zc-addons-steps__action">
					<Button variant="primary" size="sm" icon="download" href={ `${ SITE }/?zcl_get=zestcart-addon-manager` } target="_blank" rel="noreferrer">
						{ __( 'Download Add-on Manager', 'zestcart' ) }
					</Button>
					{ managerUrl && (
						<a href={ managerUrl } target="_blank" rel="noreferrer">
							{ __( 'About it', 'zestcart' ) }
							<Icon name="external" size={ 12 } />
						</a>
					) }
				</div>
			</li>
			<li>
				{ __( 'In WordPress, go to Plugins → Add New Plugin → Upload Plugin, choose the zip and activate it.', 'zestcart' ) }{ ' ' }
				{ window.zestcart.urls.uploadPlugin && <a href={ window.zestcart.urls.uploadPlugin }>{ __( 'Upload a plugin', 'zestcart' ) }</a> }
			</li>
			<li>{ __( 'Come back here and click Connect your account: your keys are added for you. Then install what you need.', 'zestcart' ) }</li>
		</ol>
	);
	if ( compact ) {
		return (
			<details className="zc-card zc-showcase-manager">
				<summary>
					<Icon name="download" size={ 16 } />
					<span>
						<strong>{ __( 'Install in one click', 'zestcart' ) }</strong>{ ' ' }
						<span className="zc-muted">{ __( 'with the free ZestCart Add-on Manager. How to set it up', 'zestcart' ) }</span>
					</span>
				</summary>
				<div className="zc-card__body">{ steps }</div>
			</details>
		);
	}
	return (
		<Card
			title={ __( 'Install them here in one click', 'zestcart' ) }
			description={ __( 'The free ZestCart Add-on Manager installs and updates add-ons and themes with your zestcart.io account, and checks every download’s signature first.', 'zestcart' ) }
		>
			{ steps }
		</Card>
	);
}

export default function Addons( { type } ) {
	const [ , setTick ] = useState( 0 );
	useEffect( () => onRegistryChange( () => setTick( ( n ) => n + 1 ) ), [] );
	const Manager = getScreen( 'addon-manager/market' );
	if ( Manager ) {
		return <Manager type={ type } />;
	}
	return <Showcase type={ type } />;
}

function Showcase( { type } ) {
	const toast = useToast();
	const themes = type === 'themes';
	const [ data, setData ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ category, setCategory ] = useState( '' );

	const load = ( refresh = false ) => {
		setBusy( refresh ? 'refresh' : 'load' );
		return api( `/addons/showcase${ refresh ? '?refresh=1' : '' }` )
			.then( setData )
			.catch( ( e ) => setData( ( d ) => ( { ...( d || { enabled: true, items: [], manager: { status: 'missing' } } ), error: e.message } ) ) )
			.finally( () => setBusy( '' ) );
	};
	useEffect( () => {
		load();
	}, [] );

	const turn = ( enabled ) => {
		setBusy( enabled ? 'on' : 'off' );
		api( '/addons/showcase', { method: 'PUT', data: { enabled } } )
			.then( ( d ) => {
				setData( d );
				if ( ! enabled ) {
					toast( { title: __( 'Catalog hidden', 'zestcart' ), body: __( 'ZestCart won’t contact zestcart.io for it.', 'zestcart' ) } );
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => setBusy( '' ) );
	};

	const items = useMemo( () => ( data?.items || [] ).filter( ( i ) => i.type === ( themes ? 'theme' : 'plugin' ) ), [ data, themes ] );
	const categories = useMemo( () => [ ...new Set( items.map( ( i ) => i.category ).filter( Boolean ) ) ].sort(), [ items ] );
	const shown = items.filter(
		( i ) =>
			( ! category || i.category === category ) &&
			( ! search || `${ i.name } ${ i.summary } ${ i.category }`.toLowerCase().includes( search.toLowerCase() ) )
	);
	const browse = themes ? `${ SITE }/themes/` : data?.browse || `${ SITE }/add-ons/`;
	const managerUrl = ( data?.items || [] ).find( ( i ) => i.slug === 'zestcart-addon-manager' )?.url || '';

	const header = (
		<PageHeader
			title={ themes ? __( 'Themes', 'zestcart' ) : __( 'Plugins', 'zestcart' ) }
			description={
				themes
					? __( 'Store designs made for ZestCart, free and Pro, from zestcart.io.', 'zestcart' )
					: __( 'Add-ons made for ZestCart, free and Pro: payments, marketing, imports, marketplaces and more, from zestcart.io.', 'zestcart' )
			}
			actions={
				<>
					{ data?.enabled && (
						<Button variant="secondary" busy={ busy === 'refresh' } onClick={ () => load( true ) }>
							{ __( 'Check for new', 'zestcart' ) }
						</Button>
					) }
					<Button variant={ data?.enabled ? 'secondary' : 'primary' } icon="external" href={ browse } target="_blank" rel="noreferrer">
						{ __( 'Open zestcart.io', 'zestcart' ) }
					</Button>
				</>
			}
		/>
	);

	if ( ! data ) {
		return (
			<>
				{ header }
				<div className="zc-editor-loading">
					<span className="zc-skeleton" />
				</div>
			</>
		);
	}

	if ( ! data.enabled ) {
		return (
			<>
				{ header }
				<div className="zc-stack">
					<Card>
						<EmptyState
							icon="market"
							title={ themes ? __( 'See ZestCart themes here', 'zestcart' ) : __( 'See ZestCart add-ons here', 'zestcart' ) }
							action={
								<Button variant="primary" busy={ busy === 'on' } onClick={ () => turn( true ) }>
									{ __( 'Show the zestcart.io catalog', 'zestcart' ) }
								</Button>
							}
						>
							{ __( 'Browse every add-on and theme with its price, right on this page. ZestCart asks zestcart.io for the list about twice a day and sends only its version number. Nothing about your store or customers is sent. You can hide it again any time.', 'zestcart' ) }
						</EmptyState>
					</Card>
					<ManagerCard manager={ data.manager } managerUrl={ managerUrl } />
				</div>
			</>
		);
	}

	return (
		<>
			{ header }
			<div className="zc-stack">
				<ManagerCard manager={ data.manager } managerUrl={ managerUrl } compact />
				{ data.error && ! items.length ? (
					<Card>
						<EmptyState
							icon="warning"
							title={ __( 'The catalog isn’t available', 'zestcart' ) }
							action={
								<Button variant="secondary" busy={ busy === 'refresh' } onClick={ () => load( true ) }>
									{ __( 'Try again', 'zestcart' ) }
								</Button>
							}
						>
							{ data.error }
						</EmptyState>
					</Card>
				) : (
					<>
						{ items.length > 0 && (
							<div className="zc-showcase-filters">
								<TextInput
									type="search"
									value={ search }
									onChange={ setSearch }
									placeholder={ themes ? __( 'Search themes', 'zestcart' ) : __( 'Search add-ons', 'zestcart' ) }
									aria-label={ themes ? __( 'Search themes', 'zestcart' ) : __( 'Search add-ons', 'zestcart' ) }
									prefix={ <Icon name="search" size={ 16 } /> }
								/>
								{ categories.length > 1 && (
									<Tabs
										label={ __( 'Category', 'zestcart' ) }
										value={ category }
										onChange={ setCategory }
										tabs={ [ { value: '', label: __( 'All', 'zestcart' ), count: items.length } ].concat(
											categories.map( ( c ) => ( { value: c, label: c, count: items.filter( ( i ) => i.category === c ).length } ) )
										) }
									/>
								) }
							</div>
						) }
						{ shown.length ? (
							<div className={ `zc-showcase-grid ${ themes ? 'is-themes' : '' }` }>
								{ shown.map( ( item ) => (
									<ItemCard key={ item.slug } item={ item } themes={ themes } />
								) ) }
							</div>
						) : (
							<Card>
								<EmptyState icon={ themes ? 'appearance' : 'market' } title={ items.length ? __( 'Nothing matches', 'zestcart' ) : themes ? __( 'No themes yet', 'zestcart' ) : __( 'No add-ons yet', 'zestcart' ) }>
									{ items.length
										? __( 'Try another word or category.', 'zestcart' )
										: __( 'New ones appear here as soon as they’re on zestcart.io.', 'zestcart' ) }
								</EmptyState>
							</Card>
						) }
					</>
				) }
				<p className="zc-muted zc-small zc-showcase-note">
					{ __( 'Listed by zestcart.io. Free add-ons download from your free account; Pro ones come with ZestCart Pro or on their own. You can also upload any add-on’s zip in WordPress yourself.', 'zestcart' ) }{ ' ' }
					<Button variant="ghost" size="sm" busy={ busy === 'off' } onClick={ () => turn( false ) }>
						{ __( 'Hide the catalog', 'zestcart' ) }
					</Button>
				</p>
			</div>
		</>
	);
}
