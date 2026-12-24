import { __ } from '@wordpress/i18n';
/**
 * Order status presentation and the actions offered for each status.
 */
export const STATUS_TONES = {
	pending: 'warning',
	'on-hold': 'warning',
	processing: 'info',
	completed: 'success',
	cancelled: 'neutral',
	refunded: 'danger',
	failed: 'danger',
};

export const STATUS_LABELS = {
	pending: __( 'Pending payment', 'zestcart' ),
	'on-hold': __( 'On hold', 'zestcart' ),
	processing: __( 'Processing', 'zestcart' ),
	completed: __( 'Completed', 'zestcart' ),
	cancelled: __( 'Cancelled', 'zestcart' ),
	refunded: __( 'Refunded', 'zestcart' ),
	failed: __( 'Failed', 'zestcart' ),
};

/**
 * Button wording for moving to a status, given where the order is now.
 * `confirm` actions put stock back and get a confirmation dialog.
 */
export const ACTIONS = {
	processing: { label: ( from ) => ( from === 'processing' ? '' : __( 'Mark as paid', 'zestcart' ) ), icon: 'check', primary: true },
	completed: { label: () => __( 'Mark as completed', 'zestcart' ), icon: 'check', primary: true },
	pending: { label: () => __( 'Reopen for payment', 'zestcart' ), icon: 'arrow-right', primary: true },
	'on-hold': { label: () => __( 'Put on hold', 'zestcart' ), icon: 'info' },
	cancelled: {
		label: () => __( 'Cancel order', 'zestcart' ),
		icon: 'close',
		confirm: {
			title: __( 'Cancel this order?', 'zestcart' ),
			body: __( 'Items go back into stock. The customer isn’t refunded automatically.', 'zestcart' ),
			button: __( 'Cancel order', 'zestcart' ),
		},
	},
	failed: { label: () => __( 'Mark payment failed', 'zestcart' ), icon: 'warning' },
};
