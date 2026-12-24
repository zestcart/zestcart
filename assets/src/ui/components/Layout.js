/**
 * Layout primitives: page header, card, settings section, empty state, badge, kbd.
 */
import Icon from './Icon';

export function PageHeader( { title, description, actions } ) {
	return (
		<header className="zc-page-header">
			<div>
				<h1 className="zc-page-header__title">{ title }</h1>
				{ description && <p className="zc-page-header__desc">{ description }</p> }
			</div>
			{ actions && <div className="zc-page-header__actions">{ actions }</div> }
		</header>
	);
}

export function Card( { title, description, actions, children, padded = true, className = '', id } ) {
	return (
		<section className={ `zc-card ${ className }` } id={ id ? `zc-set-${ id }` : undefined }>
			{ ( title || actions ) && (
				<header className="zc-card__header">
					<div>
						{ title && <h2 className="zc-card__title">{ title }</h2> }
						{ description && <p className="zc-card__desc">{ description }</p> }
					</div>
					{ actions && <div className="zc-card__actions">{ actions }</div> }
				</header>
			) }
			<div className={ padded ? 'zc-card__body' : '' }>{ children }</div>
		</section>
	);
}

/**
 * Two-column settings section: what it is on the left, the fields on the right.
 */
export function SettingsSection( { icon, title, description, children, id } ) {
	return (
		<section className="zc-settings-section" id={ id ? `zc-set-${ id }` : undefined }>
			<div className="zc-settings-section__intro">
				{ icon && (
					<span className="zc-settings-section__icon">
						<Icon name={ icon } size={ 18 } />
					</span>
				) }
				<h2 className="zc-settings-section__title">{ title }</h2>
				{ description && <p className="zc-settings-section__desc">{ description }</p> }
			</div>
			<div className="zc-card">
				<div className="zc-card__body zc-stack">{ children }</div>
			</div>
		</section>
	);
}

export function EmptyState( { icon = 'box', title, children, action } ) {
	return (
		<div className="zc-empty">
			<span className="zc-empty__icon">
				<Icon name={ icon } size={ 24 } />
			</span>
			<h3 className="zc-empty__title">{ title }</h3>
			{ children && <p className="zc-empty__body">{ children }</p> }
			{ action && <div className="zc-empty__action">{ action }</div> }
		</div>
	);
}

/**
 * Status badge.
 *
 * @param {Object} props
 * @param {'neutral'|'success'|'warning'|'danger'|'info'|'brand'} [props.tone]
 */
export function Badge( { tone = 'neutral', children, dot = true } ) {
	return (
		<span className={ `zc-badge zc-badge--${ tone }` }>
			{ dot && <span className="zc-badge__dot" /> }
			{ children }
		</span>
	);
}

export function Kbd( { children } ) {
	return <kbd className="zc-kbd">{ children }</kbd>;
}

export function Stat( { label, value, icon, hint } ) {
	return (
		<div className="zc-stat">
			<div className="zc-stat__top">
				<span className="zc-stat__label">{ label }</span>
				{ icon && <Icon name={ icon } size={ 16 } className="zc-stat__icon" /> }
			</div>
			<div className="zc-stat__value">{ value }</div>
			{ hint && <div className="zc-stat__hint">{ hint }</div> }
		</div>
	);
}
