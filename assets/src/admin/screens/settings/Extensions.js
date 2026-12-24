/**
 * Settings → Extensions: what's installed, whether it's running, what it may touch,
 * and its settings, drawn from the fields it declares in zestcart.json.
 */
import { createInterpolateElement, useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, EmptyState, Icon, SchemaField, useToast } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

const STATUS = {
	active: [ 'success', __( 'Active', 'zestcart' ) ],
	incompatible: [ 'warning', __( 'Can’t run here', 'zestcart' ) ],
	invalid: [ 'danger', __( 'Problem with its manifest', 'zestcart' ) ],
	error: [ 'danger', __( 'Switched off after an error', 'zestcart' ) ],
};

function ExtensionCard( { ext, onSaved } ) {
	const toast = useToast();
	const [ values, setValues ] = useState( ext.values );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const dirty = JSON.stringify( values ) !== JSON.stringify( ext.values );
	const [ tone, label ] = STATUS[ ext.status ] || STATUS.invalid;

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const next = await api( `/extensions/${ ext.slug }/settings`, { method: 'PUT', data: values } );
			setValues( next.values );
			onSaved( next );
			toast( { title: sprintf( /* translators: %s: ext.name */ __( '%s settings saved', 'zestcart' ), ext.name ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};
	const retry = async () => {
		await api( `/extensions/${ ext.slug }/retry`, { method: 'POST' } );
		window.location.reload();
	};

	// Group fields by their optional `section`.
	const groups = [];
	// A broken manifest's settings aren't trustworthy: show only what's wrong.
	( ext.status === 'invalid' ? [] : ext.fields ).forEach( ( f ) => {
		const g = groups.find( ( x ) => x.name === ( f.section || '' ) );
		if ( g ) {
			g.fields.push( f );
		} else {
			groups.push( { name: f.section || '', fields: [ f ] } );
		}
	} );

	return (
		<Card
			id={ `ext-${ ext.slug }` }
			title={ <span className="zc-row" style={ { gap: 8 } }>{ ext.name } <span className="zc-muted" style={ { fontWeight: 400 } }>{ ext.version }</span> <Badge tone={ tone }>{ label }</Badge></span> }
			description={ ext.description || undefined }
			actions={
				<div className="zc-row">
					{ ext.status === 'error' && <Button size="sm" onClick={ retry }>{ __( 'Try again', 'zestcart' ) }</Button> }
					{ dirty && <Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button> }
				</div>
			}
		>
			<div className="zc-stack">
				{ ext.problems.length > 0 && (
					<ul className="zc-ext-problems">
						{ ext.problems.map( ( p ) => <li key={ p }><Icon name="warning" size={ 14 } /> { p }</li> ) }
					</ul>
				) }
				{ groups.map( ( g ) => (
					<div key={ g.name } className="zc-stack">
						{ g.name && <h4 className="zc-ext-section">{ g.name }</h4> }
						{ g.fields.map( ( f ) => (
							<SchemaField
								key={ f.key }
								field={ f }
								value={ values[ f.key ] }
								saved={ ext.saved[ f.key ] }
								error={ errors[ f.key ] }
								onChange={ ( v ) => {
									setValues( ( o ) => ( { ...o, [ f.key ]: v } ) );
									setErrors( ( o ) => ( { ...o, [ f.key ]: undefined } ) );
								} }
							/>
						) ) }
					</div>
				) ) }
				<div className="zc-ext-meta zc-muted">
					{ ext.author && <span>{ ext.author_url ? createInterpolateElement( sprintf( /* translators: %s: author name. */ __( 'By <a>%s</a>', 'zestcart' ), ext.author ), { a: <a href={ ext.author_url } target="_blank" rel="noreferrer" /> } ) : sprintf( /* translators: %s: author name. */ __( 'By %s', 'zestcart' ), ext.author ) }</span> }
					{ ext.permissions.length > 0 && (
						<span>
							{ __( 'Can:', 'zestcart' ) }{ ' ' }{ ext.permissions.map( ( p ) => <Badge key={ p.key } tone="neutral" dot={ false }>{ p.label }</Badge> ) }
						</span>
					) }
				</div>
			</div>
		</Card>
	);
}

/** Old hooks or functions add-ons on this site still use (they keep working until the next major version). */
function Deprecations() {
	const [ list, setList ] = useState( [] );
	useEffect( () => {
		api( '/extensions/deprecations' ).then( setList ).catch( () => {} );
	}, [] );
	if ( list.length === 0 ) {
		return null;
	}
	return (
		<Card
			title={ __( 'Add-ons using features that are going away', 'zestcart' ) }
			description={ __( 'These still work, but will stop in the next major ZestCart version. Ask the add-on’s developer to update it.', 'zestcart' ) }
			actions={ <Button size="sm" variant="ghost" onClick={ () => api( '/extensions/deprecations', { method: 'DELETE' } ).then( () => setList( [] ) ) }>{ __( 'Clear', 'zestcart' ) }</Button> }
		>
			<ul className="zc-ext-problems">
				{ list.map( ( d ) => (
					<li key={ d.name }>
						<Icon name="warning" size={ 14 } /> <code>{ d.name }</code>{ d.replacement ? <>{ ' ' }{ createInterpolateElement( sprintf( /* translators: %s: hook or function name. */ __( '→ use <code>%s</code>', 'zestcart' ), d.replacement ), { code: <code /> } ) }</> : null }{ ' ' }{ sprintf( /* translators: %s: version number. */ __( '(since %s)', 'zestcart' ), d.version ) }
					</li>
				) ) }
			</ul>
		</Card>
	);
}

export default function Extensions() {
	const toast = useToast();
	const [ list, setList ] = useState( null );
	useEffect( () => {
		api( '/extensions' ).then( setList ).catch( ( e ) => toast( { title: __( 'Couldn’t load extensions', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ toast ] );
	if ( ! list ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}
	if ( list.length === 0 ) {
		return (
			<div className="zc-card">
				<EmptyState icon="market" title={ __( 'No extensions yet', 'zestcart' ) }>
					{ __( 'Extensions add features to ZestCart and keep their settings here, in the same look as the rest of your store. Install one like any WordPress plugin.', 'zestcart' ) }
				</EmptyState>
			</div>
		);
	}
	return (
		<div className="zc-stack">
			<Deprecations />
			{ list.map( ( ext ) => (
				<ExtensionCard key={ ext.slug } ext={ ext } onSaved={ ( next ) => setList( ( l ) => l.map( ( x ) => ( x.slug === next.slug ? next : x ) ) ) } />
			) ) }
		</div>
	);
}
