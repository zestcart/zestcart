/**
 * Settings → Emails. The sender and look, then every email (built in or from
 * an add-on) drawn from the fields it declares, with a live preview.
 */
import { createInterpolateElement, useEffect, useState } from '@wordpress/element';
import { Badge, Button, Card, Icon, Modal, SchemaField, TextInput, Textarea, useToast } from '../../../ui';
import { api } from '../../api';
import { __, sprintf } from '@wordpress/i18n';

function Preview( { email, values, onClose } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ to, setTo ] = useState( window.zestcart.user?.email || '' );
	const [ sending, setSending ] = useState( false );

	useEffect( () => {
		const params = new URLSearchParams( { values: JSON.stringify( values ) } );
		api( `/emails/${ email.id }/preview?${ params }` )
			.then( setData )
			.catch( ( e ) => toast( { title: __( 'Couldn’t build the preview', 'zestcart' ), body: e.message, tone: 'danger' } ) );
	}, [ email.id, values, toast ] );

	const send = async () => {
		setSending( true );
		try {
			const r = await api( `/emails/${ email.id }/test`, { method: 'POST', data: { to, values } } );
			toast( { title: sprintf( /* translators: %s: r.sent_to */ __( 'Test sent to %s', 'zestcart' ), r.sent_to ) } );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t send the test', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setSending( false );
		}
	};

	return (
		<Modal
			open
			size="lg"
			title={ sprintf( /* translators: %s: email.title */ __( 'Preview: %s', 'zestcart' ), email.title ) }
			onClose={ onClose }
			footer={
				<div className="zc-email-test">
					<TextInput aria-label={ __( 'Send a test to', 'zestcart' ) } type="email" value={ to } onChange={ setTo } />
					<Button icon="arrow-right" busy={ sending } disabled={ ! to } onClick={ send }>{ __( 'Send test', 'zestcart' ) }</Button>
				</div>
			}
		>
			{ ! data ? (
				<div className="zc-editor-loading"><span className="zc-skeleton" /></div>
			) : (
				<div className="zc-stack">
					<div className="zc-email-subject">
						<span className="zc-muted">{ __( 'Subject', 'zestcart' ) }</span>
						<strong>{ data.subject }</strong>
					</div>
					{ data.sample && <p className="zc-muted">{ __( 'Shown with a sample order until your first sale.', 'zestcart' ) }</p> }
					<iframe className="zc-email-frame" title={ __( 'Email preview', 'zestcart' ) } srcDoc={ data.html } sandbox="" />
				</div>
			) }
		</Modal>
	);
}

function EmailRow( { email, onSaved } ) {
	const toast = useToast();
	const [ open, setOpen ] = useState( false );
	const [ preview, setPreview ] = useState( false );
	const [ values, setValues ] = useState( email.values );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => setValues( email.values ), [ email ] );
	const dirty = JSON.stringify( values ) !== JSON.stringify( email.values );

	const save = async ( patch = values ) => {
		setBusy( true );
		setErrors( {} );
		try {
			const updated = await api( `/emails/${ email.id }`, { method: 'POST', data: patch } );
			onSaved( updated );
			toast( { title: `${ updated.title } saved` } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			setOpen( true );
			toast( { title: sprintf( /* translators: %s: email.title */ __( 'Couldn’t save %s', 'zestcart' ), email.title ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<section className={ `zc-gateway ${ open ? 'is-open' : '' }` } id={ `zc-set-email-${ email.id }` }>
			<header className="zc-gateway__head">
				<span className="zc-gateway__icon">
					<Icon name={ email.builtin ? 'invoice' : 'market' } size={ 18 } />
				</span>
				<div className="zc-gateway__title">
					<strong>{ email.title }</strong>
					<span>{ email.description }</span>
				</div>
				<div className="zc-gateway__tags">
					{ ! email.builtin && <Badge tone="brand" dot={ false }>{ __( 'Add-on', 'zestcart' ) }</Badge> }
					{ email.theme && <Badge tone="info" dot={ false }>{ __( 'Theme template', 'zestcart' ) }</Badge> }
					{ email.enabled ? <Badge tone="success">{ __( 'On', 'zestcart' ) }</Badge> : <Badge tone="neutral">{ __( 'Off', 'zestcart' ) }</Badge> }
				</div>
				<Button size="sm" variant="ghost" icon="search" onClick={ () => setPreview( true ) }>{ __( 'Preview', 'zestcart' ) }</Button>
				<Button size="sm" icon={ open ? 'chevron-down' : 'settings' } onClick={ () => setOpen( ! open ) } aria-expanded={ open }>
					{ open ? __( 'Close', 'zestcart' ) : __( 'Manage', 'zestcart' ) }
				</Button>
			</header>
			{ open && (
				<div className="zc-gateway__body">
					<div className="zc-stack">
						{ email.fields.map( ( f ) => (
							<SchemaField
								key={ f.key }
								field={ f }
								value={ values[ f.key ] }
								error={ errors[ f.key ] }
								onChange={ ( v ) => {
									setValues( ( prev ) => ( { ...prev, [ f.key ]: v } ) );
									setErrors( ( prev ) => ( { ...prev, [ f.key ]: undefined } ) );
								} }
							/>
						) ) }
					</div>
					<footer className="zc-gateway__foot">
						<Button
							variant="ghost"
							disabled={ busy }
							onClick={ () => {
								const defaults = Object.fromEntries( email.fields.map( ( f ) => [ f.key, f.default ] ) );
								setValues( { ...defaults, enabled: values.enabled, ...( email.to_admin ? { recipient: values.recipient } : {} ) } );
							} }
						>
							{ __( 'Reset wording', 'zestcart' ) }
						</Button>
						<span style={ { flex: 1 } } />
						<Button variant="ghost" disabled={ ! dirty || busy } onClick={ () => { setValues( email.values ); setErrors( {} ); } }>
							{ __( 'Discard', 'zestcart' ) }
						</Button>
						<Button variant="primary" disabled={ ! dirty } busy={ busy } onClick={ () => save() }>
							{ __( 'Save', 'zestcart' ) }
						</Button>
					</footer>
				</div>
			) }
			{ preview && <Preview email={ email } values={ values } onClose={ () => setPreview( false ) } /> }
		</section>
	);
}

function SenderCard( { initial } ) {
	const toast = useToast();
	const [ saved, setSaved ] = useState( initial );
	const [ values, setValues ] = useState( initial );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const dirty = JSON.stringify( saved ) !== JSON.stringify( values );
	const set = ( key ) => ( v ) => {
		setValues( ( prev ) => ( { ...prev, [ key ]: v } ) );
		setErrors( ( prev ) => ( { ...prev, [ key ]: undefined } ) );
	};

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const r = await api( '/emails/settings', { method: 'PUT', data: values } );
			setSaved( r );
			setValues( r );
			toast( { title: __( 'Email settings saved', 'zestcart' ) } );
		} catch ( e ) {
			setErrors( e?.data?.fields || {} );
			toast( { title: __( 'Couldn’t save email settings', 'zestcart' ), body: e.message, tone: 'danger' } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card
			id="email-sender"
			title={ __( 'Sender and look', 'zestcart' ) }
			description={ __( 'Applies to every email. Your site logo (Appearance → Customize) appears at the top when one is set.', 'zestcart' ) }
			actions={ dirty && (
				<>
					<Button size="sm" variant="ghost" disabled={ busy } onClick={ () => { setValues( saved ); setErrors( {} ); } }>{ __( 'Discard', 'zestcart' ) }</Button>
					<Button size="sm" variant="primary" busy={ busy } onClick={ save }>{ __( 'Save', 'zestcart' ) }</Button>
				</>
			) }
		>
			<div className="zc-grid-2">
				<TextInput label={ __( 'From name', 'zestcart' ) } value={ values.from_name } onChange={ set( 'from_name' ) } error={ errors.from_name } help={ __( 'Who customers see the email is from.', 'zestcart' ) } />
				<TextInput label={ __( 'From address', 'zestcart' ) } type="email" value={ values.from_email } onChange={ set( 'from_email' ) } error={ errors.from_email } help={ __( 'Use an address at your own domain so emails don’t land in spam.', 'zestcart' ) } />
				<TextInput
					label={ __( 'Brand colour', 'zestcart' ) } help={ __( 'Used for buttons and the line at the top of every email.', 'zestcart' ) }
					value={ values.brand_color }
					onChange={ set( 'brand_color' ) }
					error={ errors.brand_color }
					prefix={ <input type="color" className="zc-color-swatch" aria-label={ __( 'Pick brand colour', 'zestcart' ) } value={ /^#[0-9a-f]{6}$/i.test( values.brand_color ) ? values.brand_color : '#000000' } onChange={ ( e ) => set( 'brand_color' )( e.target.value ) } /> }
				/>
				<Textarea label={ __( 'Footer', 'zestcart' ) } rows={ 2 } value={ values.footer_text } onChange={ set( 'footer_text' ) } help={ __( 'E.g. your address, GSTIN or support hours. Blank: your store name.', 'zestcart' ) } />
			</div>
		</Card>
	);
}

export default function Emails() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		api( '/emails' ).then( setData ).catch( ( e ) => setError( e.message ) );
	}, [] );

	if ( error ) {
		return <p className="zc-field__error"><Icon name="warning" size={ 14 } /> { error }</p>;
	}
	if ( ! data ) {
		return <div className="zc-editor-loading"><span className="zc-skeleton" /></div>;
	}

	const replace = ( updated ) => setData( ( d ) => ( { ...d, emails: d.emails.map( ( e ) => ( e.id === updated.id ? updated : e ) ) } ) );
	const group = ( toAdmin ) => data.emails.filter( ( e ) => e.to_admin === toAdmin );

	return (
		<div className="zc-stack">
			<SenderCard initial={ data.settings } />
			{ data.layout_overridden && (
				<div className="zc-callout">
					<Icon name="appearance" size={ 16 } />
					<div>
						<strong>{ __( 'Your theme designs the email frame', 'zestcart' ) }</strong>
						<p>{ createInterpolateElement( sprintf( /* translators: %s: template file path. */ __( 'It has a <code>%s</code> template, so the colour and footer above apply only where the theme uses them.', 'zestcart' ), 'zestcart/emails/layout.php' ), { code: <code /> } ) }</p>
					</div>
				</div>
			) }
			<h2 className="zc-section-title">{ __( 'To customers', 'zestcart' ) }</h2>
			<div className="zc-gateways">
				{ group( false ).map( ( e ) => <EmailRow key={ e.id } email={ e } onSaved={ replace } /> ) }
			</div>
			<h2 className="zc-section-title">{ __( 'To you', 'zestcart' ) }</h2>
			<div className="zc-gateways">
				{ group( true ).map( ( e ) => <EmailRow key={ e.id } email={ e } onSaved={ replace } /> ) }
			</div>
			<p className="zc-muted">
				{ __( 'Emails go out through WordPress, so any SMTP or email-service plugin you use also delivers them. Every email sent is recorded in the order’s notes.', 'zestcart' ) }
			</p>
		</div>
	);
}
