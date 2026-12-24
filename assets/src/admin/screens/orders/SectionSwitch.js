/**
 * Orders | Coupons switch shown in the page header.
 */
import { switchSection } from '../../route';
import { screensFor, screenUrl } from '../../extend';
import { TabBar } from '../../../ui';
import { __ } from '@wordpress/i18n';

export default function SectionSwitch( { value } ) {
	return (
		<TabBar label={ __( 'Orders section', 'zestcart' ) }>
			{ [
				[ 'orders', __( 'Orders', 'zestcart' ) ],
				[ 'coupons', __( 'Coupons', 'zestcart' ) ],
				[ 'subscriptions', __( 'Subscriptions', 'zestcart' ) ],
				[ 'abandoned', __( 'Abandoned carts', 'zestcart' ) ],
			].filter( ( [ key ] ) => key === 'orders' || window.zestcart.can_manage !== false ).map( ( [ key, label ] ) => (
				<button
					key={ key }
					type="button"
					className={ `zc-tabs__tab ${ key === value ? 'is-active' : '' }` }
					aria-current={ key === value ? 'page' : undefined }
					onClick={ () => key !== value && switchSection( key === 'orders' ? null : key ) }
				>
					{ label }
				</button>
			) ) }
			{ screensFor( 'orders' ).map( ( s ) => (
				<a key={ s.key } className="zc-tabs__tab" href={ screenUrl( s ) }>{ s.title }</a>
			) ) }
		</TabBar>
	);
}
