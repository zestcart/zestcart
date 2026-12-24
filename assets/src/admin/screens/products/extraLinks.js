/**
 * Links add-ons place on the catalogue screens: in a screen's header (from
 * window.zestcart.screenLinks) and beside Edit on each row (from the row's
 * `links`). ZestCart Translate uses them for "Translate".
 */
import { Button } from '../../../ui';

export function HeaderLinks( { section } ) {
	const links = window.zestcart?.screenLinks?.[ section ] || [];
	return links.map( ( l ) => (
		<Button key={ l.url } icon={ l.icon || 'globe' } href={ l.url }>
			{ l.label }
		</Button>
	) );
}

export function RowLinks( { row } ) {
	return ( row?.links || [] ).map( ( l ) => (
		<Button key={ l.url } variant="ghost" size="sm" icon={ l.icon || 'globe' } href={ l.url } aria-label={ l.label } title={ l.label } />
	) );
}
