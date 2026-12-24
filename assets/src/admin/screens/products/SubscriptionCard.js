/**
 * Product editor → Subscription: sell this product on a repeating schedule.
 */
import { Card, MoneyInput, Select, TextInput, Toggle } from '../../../ui';
import { formatMoney } from '../../api';
import { __, _n, sprintf } from '@wordpress/i18n';

const PERIODS = [
	{ value: 'day', label: __( 'Day', 'zestcart' ) },
	{ value: 'week', label: __( 'Week', 'zestcart' ) },
	{ value: 'month', label: __( 'Month', 'zestcart' ) },
	{ value: 'year', label: __( 'Year', 'zestcart' ) },
];

/** "₹499 / month · 7-day free trial", for the preview line. */
export function planText( plan, price, code ) {
	if ( ! plan?.enabled ) {
		return '';
	}
	const n = Number( plan.interval ) || 1;
	const unit = plan.period || 'month';
	const amount = price === null || price === undefined || price === '' ? '…' : formatMoney( Number( price ), code );
	const units = {
		/* translators: 1: price, 2: number of days. */
		day: [ __( '%1$s / day', 'zestcart' ), _n( '%1$s every %2$s day', '%1$s every %2$s days', n, 'zestcart' ) ],
		/* translators: 1: price, 2: number of weeks. */
		week: [ __( '%1$s / week', 'zestcart' ), _n( '%1$s every %2$s week', '%1$s every %2$s weeks', n, 'zestcart' ) ],
		/* translators: 1: price, 2: number of months. */
		month: [ __( '%1$s / month', 'zestcart' ), _n( '%1$s every %2$s month', '%1$s every %2$s months', n, 'zestcart' ) ],
		/* translators: 1: price, 2: number of years. */
		year: [ __( '%1$s / year', 'zestcart' ), _n( '%1$s every %2$s year', '%1$s every %2$s years', n, 'zestcart' ) ],
	}[ unit ] || [ '%1$s', '%1$s' ];
	const parts = [ sprintf( n === 1 ? units[ 0 ] : units[ 1 ], amount, n ) ];
	if ( Number( plan.trial_days ) > 0 ) {
		parts.push( sprintf( /* translators: %s: plan.trial_days */ __( '%s-day free trial', 'zestcart' ), plan.trial_days ) );
	}
	if ( Number( plan.signup_fee ) > 0 ) {
		parts.push( sprintf( /* translators: %s: amount. */ __( '%s sign-up fee', 'zestcart' ), formatMoney( Number( plan.signup_fee ), code ) ) );
	}
	if ( Number( plan.length ) > 0 ) {
		parts.push( sprintf( /* translators: %s: number of payments. */ _n( '%s payment', '%s payments', Number( plan.length ), 'zestcart' ), plan.length ) );
	}
	return parts.join( ' · ' );
}

export default function SubscriptionCard( { value, price, currency, errors, onChange } ) {
	const plan = value || { enabled: false, interval: 1, period: 'month', trial_days: 0, signup_fee: null, length: null };
	const set = ( k ) => ( v ) => onChange( { ...plan, [ k ]: v } );
	const err = ( k ) => errors[ `subscription.${ k }` ];
	return (
		<Card title={ __( 'Subscription', 'zestcart' ) } description={ __( 'Charge customers on a repeating schedule. They manage, pause or cancel it from My account.', 'zestcart' ) }>
			<div className="zc-stack">
				<Toggle label={ __( 'Sell as a subscription', 'zestcart' ) } help={ err( 'enabled' ) || __( 'The price above is charged every period.', 'zestcart' ) } checked={ !! plan.enabled } onChange={ set( 'enabled' ) } />
				{ plan.enabled && (
					<>
						<div className="zc-grid-2">
							<TextInput label={ __( 'Bill every', 'zestcart' ) } type="number" min="1" max="12" value={ plan.interval } onChange={ ( v ) => set( 'interval' )( v === '' ? '' : Number( v ) ) } error={ err( 'interval' ) } />
							<Select label={ __( 'Period', 'zestcart' ) } value={ plan.period } onChange={ set( 'period' ) } options={ PERIODS } />
						</div>
						<div className="zc-grid-3">
							<TextInput label={ __( 'Free trial', 'zestcart' ) } type="number" min="0" max="365" suffix="days" value={ plan.trial_days || '' } placeholder={ __( 'None', 'zestcart' ) } onChange={ ( v ) => set( 'trial_days' )( v === '' ? 0 : Number( v ) ) } error={ err( 'trial_days' ) } help={ __( 'Nothing is charged until it ends.', 'zestcart' ) } />
							<MoneyInput label={ __( 'Sign-up fee', 'zestcart' ) } currency={ currency } value={ plan.signup_fee } onChange={ set( 'signup_fee' ) } error={ err( 'signup_fee' ) } help={ __( 'Once, with the first order.', 'zestcart' ) } />
							<TextInput label={ __( 'Ends after', 'zestcart' ) } type="number" min="1" suffix="payments" value={ plan.length || '' } placeholder={ __( 'Never', 'zestcart' ) } onChange={ ( v ) => set( 'length' )( v === '' ? null : Number( v ) ) } error={ err( 'length' ) } help={ __( 'Empty: until cancelled.', 'zestcart' ) } />
						</div>
						<p className="zc-muted">{ __( 'Customers see:', 'zestcart' ) }{ ' ' }<strong>{ planText( plan, price, currency.code || window.zestcart.settings.currency ) }</strong></p>
					</>
				) }
			</div>
		</Card>
	);
}
