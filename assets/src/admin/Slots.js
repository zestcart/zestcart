/**
 * Draws add-on content: PHP panels (data from the REST API) and components add-ons
 * registered for a slot, plus whole add-on screens. Each add-on component sits in an
 * error boundary, so a broken add-on shows a short note instead of breaking the page.
 */
import apiFetch from '@wordpress/api-fetch';
import { Component, useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, PageHeader, TabBar, useToast } from '../ui';
import { getScreen, getSlotComponents, onRegistryChange, screensFor, screenUrl } from './extend';
import { __, sprintf } from '@wordpress/i18n';

class Boundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}
	static getDerivedStateFromError() {
		return { failed: true };
	}
	componentDidCatch( error ) {
		// eslint-disable-next-line no-console
		console.error( `ZestCart add-on "${ this.props.name }" failed:`, error );
	}
	render() {
		if ( this.state.failed ) {
			return <p className="zc-muted zc-small"><Icon name="warning" size={ 14 } /> { sprintf( /* translators: %s: name of an add-on's panel. */ __( '“%s” couldn’t show here.', 'zestcart' ), this.props.name ) }</p>;
		}
		return this.props.children;
	}
}

/** Re-render when add-ons register. */
function useRegistry() {
	const [ , setTick ] = useState( 0 );
	useEffect( () => onRegistryChange( () => setTick( ( n ) => n + 1 ) ), [] );
}

function PhpPanel( { panel, onChanged } ) {
	const toast = useToast();
	const [ busy, setBusy ] = useState( '' );
	const run = async ( a ) => {
		// eslint-disable-next-line no-alert
		if ( a.confirm && ! window.confirm( a.confirm ) ) {
			return;
		}
		setBusy( a.label );
		try {
			const res = await apiFetch( { path: `/${ a.rest }`, method: a.method } );
			toast( { title: res?.message || __( 'Done', 'zestcart' ) } );
			onChanged?.();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t do that', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( '' );
		}
	};
	return (
		<Card
			title={ <span className="zc-row" style={ { gap: 8 } }>{ panel.title }{ panel.badge && <Badge tone={ panel.badge.tone }>{ panel.badge.label }</Badge> }</span> }
			description={ panel.description || undefined }
		>
			<div className="zc-stack">
				{ panel.text && <p style={ { margin: 0 } }>{ panel.text }</p> }
				{ panel.rows.length > 0 && (
					<dl className="zc-totals zc-totals--plain">
						{ panel.rows.map( ( r, i ) => (
							<div key={ i }>
								<dt>{ r.label }</dt>
								<dd>{ r.url ? <a href={ r.url } target="_blank" rel="noreferrer">{ r.value }</a> : r.value }</dd>
							</div>
						) ) }
					</dl>
				) }
				{ panel.actions.length > 0 && (
					<div className="zc-row">
						{ panel.actions.map( ( a ) => ( a.url ? (
							<Button key={ a.label } size="sm" variant="secondary" href={ a.url } target="_blank" rel="noreferrer">{ a.label }</Button>
						) : (
							<Button key={ a.label } size="sm" variant="secondary" busy={ busy === a.label } onClick={ () => run( a ) }>{ a.label }</Button>
						) ) ) }
					</div>
				) }
			</div>
		</Card>
	);
}

/**
 * A slot: PHP panels from the API, then registered components.
 *
 * @param {Object}   props
 * @param {string}   props.name      Slot name.
 * @param {Array}    props.panels    Panels from the REST response.
 * @param {Object}   props.context   Passed to components (e.g. { order }).
 * @param {Function} props.onChanged Reload the screen's data.
 */
export function Slot( { name, panels = [], context = {}, onChanged } ) {
	useRegistry();
	const components = getSlotComponents( name );
	if ( panels.length === 0 && components.length === 0 ) {
		return null;
	}
	return (
		<>
			{ panels.map( ( p ) => <PhpPanel key={ p.id } panel={ p } onChanged={ onChanged } /> ) }
			{ components.map( ( [ id, C ] ) => (
				<Boundary key={ id } name={ id }>
					<C { ...context } reload={ onChanged } />
				</Boundary>
			) ) }
		</>
	);
}

/** An add-on's full screen (…&ext=my-addon/import). */
export function ExtensionScreen( { extKey, section } ) {
	useRegistry();
	const meta = screensFor( section ).find( ( s ) => s.key === extKey );
	const C = getScreen( extKey );
	if ( ! meta || ! C ) {
		return (
			<>
				<PageHeader title={ __( 'Add-on screen', 'zestcart' ) } />
				<div className="zc-card">
					<EmptyState icon="warning" title={ __( 'This add-on screen isn’t available', 'zestcart' ) }>
						{ __( 'The add-on that provides it may be switched off or not loaded. Check Settings → Extensions.', 'zestcart' ) }
					</EmptyState>
				</div>
			</>
		);
	}
	return (
		<Boundary name={ meta.title }>
			<C screen={ meta } />
		</Boundary>
	);
}

/** Links to add-on screens in a section, for page headers. */
export function ExtensionLinks( { section } ) {
	const list = screensFor( section );
	if ( list.length === 0 ) {
		return null;
	}
	return (
		<TabBar label={ __( 'Add-ons', 'zestcart' ) }>
			{ list.map( ( s ) => (
				<a key={ s.key } className="zc-tabs__tab" href={ screenUrl( s ) }>
					<Icon name={ s.icon || 'box' } size={ 14 } /> { s.title }
				</a>
			) ) }
		</TabBar>
	);
}
