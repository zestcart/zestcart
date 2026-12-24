/**
 * Products → Reviews: approve, reject, reply to and delete customers' reviews.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, DataTable, EmptyState, Icon, Modal, PageHeader, Pagination, Tabs, Textarea, TextInput, useToast } from '../../../ui';
import { api, timeAgo } from '../../api';
import { switchSection } from '../../route';
import { __, sprintf } from '@wordpress/i18n';

const PER_PAGE = 20;
const STATUS = { pending: [ __( 'Waiting', 'zestcart' ), 'warning' ], approved: [ __( 'Published', 'zestcart' ), 'success' ], rejected: [ __( 'Rejected', 'zestcart' ), 'neutral' ] };

export function Stars( { rating } ) {
	return (
		<span className="zc-stars" role="img" aria-label={ sprintf( /* translators: %s: rating */ __( '%s out of 5 stars', 'zestcart' ), rating ) }>
			<span aria-hidden="true">{ '★'.repeat( rating ) }</span>
			<span className="zc-stars__off" aria-hidden="true">{ '★'.repeat( 5 - rating ) }</span>
		</span>
	);
}

function ReviewModal( { review, onClose, onChanged } ) {
	const toast = useToast();
	const [ reply, setReply ] = useState( review.reply || '' );
	const [ busy, setBusy ] = useState( '' );
	const [ confirm, setConfirm ] = useState( false );

	const save = async ( key, data, message ) => {
		setBusy( key );
		try {
			const updated = await api( `/reviews/${ review.id }`, { method: 'PUT', data } );
			toast( { title: message } );
			onChanged( updated );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t update the review', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
		setBusy( '' );
	};

	const remove = async () => {
		setBusy( 'delete' );
		try {
			await api( `/reviews/${ review.id }`, { method: 'DELETE' } );
			toast( { title: __( 'Review deleted', 'zestcart' ) } );
			onChanged( null );
		} catch ( e ) {
			toast( { title: __( 'Couldn’t delete the review', 'zestcart' ), body: e.message, tone: 'danger' } );
			setBusy( '' );
		}
	};

	const [ label, tone ] = STATUS[ review.status ];
	return (
		<Modal
			open
			size="lg"
			title={ sprintf( /* translators: %s: review.product_name || 'a deleted produc */ __( 'Review of %s', 'zestcart' ), review.product_name || 'a deleted product' ) }
			onClose={ onClose }
			footer={
				confirm ? (
					<>
						<span className="zc-muted zc-small">{ __( 'Delete this review for good?', 'zestcart' ) }</span>
						<Button variant="ghost" onClick={ () => setConfirm( false ) }>{ __( 'Keep it', 'zestcart' ) }</Button>
						<Button variant="danger" busy={ busy === 'delete' } onClick={ remove }>{ __( 'Delete', 'zestcart' ) }</Button>
					</>
				) : (
					<>
						<Button variant="ghost" icon="delete" onClick={ () => setConfirm( true ) }>{ __( 'Delete', 'zestcart' ) }</Button>
						<span className="zc-modal__spacer" />
						{ review.status !== 'rejected' && (
							<Button busy={ busy === 'reject' } disabled={ !! busy } onClick={ () => save( 'reject', { status: 'rejected' }, __( 'Review rejected', 'zestcart' ) ) }>
								{ __( 'Reject', 'zestcart' ) }
							</Button>
						) }
						{ review.status === 'rejected' && (
							<Button busy={ busy === 'pending' } disabled={ !! busy } onClick={ () => save( 'pending', { status: 'pending' }, __( 'Moved back to waiting', 'zestcart' ) ) }>
								{ __( 'Move to waiting', 'zestcart' ) }
							</Button>
						) }
						{ review.status !== 'approved' && (
							<Button variant="primary" icon="check" busy={ busy === 'approve' } disabled={ !! busy } onClick={ () => save( 'approve', { status: 'approved' }, __( 'Review published', 'zestcart' ) ) }>
								{ __( 'Approve', 'zestcart' ) }
							</Button>
						) }
					</>
				)
			}
		>
			<div className="zc-stack">
				<div className="zc-review-head">
					<Stars rating={ review.rating } />
					<Badge tone={ tone }>{ label }</Badge>
					{ review.verified && <Badge tone="info" dot={ false }>{ __( 'Verified buyer', 'zestcart' ) }</Badge> }
				</div>
				{ review.title && <h3 className="zc-review-title">{ review.title }</h3> }
				<p className="zc-review-body">{ review.body }</p>
				<p className="zc-muted zc-small">
					{ review.author_name } · <a href={ `mailto:${ review.author_email }` }>{ review.author_email }</a> · { timeAgo( review.created_at ) }
				</p>
				<Textarea
					label={ __( 'Your public reply', 'zestcart' ) }
					rows={ 3 }
					value={ reply }
					onChange={ setReply }
					help={ __( 'Shown under the review in your store, signed with your store name. Leave empty for no reply.', 'zestcart' ) }
				/>
				<div>
					<Button
						size="sm"
						busy={ busy === 'reply' }
						disabled={ !! busy || reply === ( review.reply || '' ) }
						onClick={ () => save( 'reply', { reply }, reply ? __( 'Reply saved', 'zestcart' ) : __( 'Reply removed', 'zestcart' ) ) }
					>
						{ review.reply ? __( 'Update reply', 'zestcart' ) : __( 'Save reply', 'zestcart' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

export default function Reviews() {
	const toast = useToast();
	const initial = new URLSearchParams( window.location.search ).get( 'status' );
	const [ status, setStatus ] = useState( [ 'pending', 'approved', 'rejected' ].includes( initial ) ? initial : 'any' );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( { items: [], counts: null, total: 0 } );
	const [ loading, setLoading ] = useState( true );
	const [ open, setOpen ] = useState( null );
	const request = useRef( 0 );

	useEffect( () => {
		const t = setTimeout( () => {
			setQuery( search.trim() );
			setPage( 1 );
		}, 250 );
		return () => clearTimeout( t );
	}, [ search ] );

	const load = useCallback( () => {
		const id = ++request.current;
		setLoading( true );
		const params = new URLSearchParams( { status, search: query, page: String( page ), per_page: String( PER_PAGE ) } );
		apiFetch( { path: `/zestcart/v1/reviews?${ params }`, parse: false } )
			.then( async ( res ) => {
				const body = await res.json();
				if ( id === request.current ) {
					setData( { items: body.items, counts: body.counts, total: Number( res.headers.get( 'X-WP-Total' ) ) } );
				}
			} )
			.catch( ( e ) => toast( { title: __( 'Couldn’t load reviews', 'zestcart' ), body: e.message, tone: 'danger' } ) )
			.finally( () => id === request.current && setLoading( false ) );
	}, [ status, query, page, toast ] );

	useEffect( load, [ load ] );

	const quick = async ( review, next, message ) => {
		try {
			await api( `/reviews/${ review.id }`, { method: 'PUT', data: { status: next } } );
			toast( { title: message } );
			load();
		} catch ( e ) {
			toast( { title: __( 'Couldn’t update the review', 'zestcart' ), body: e.message, tone: 'danger' } );
		}
	};

	const counts = data.counts || {};
	const columns = [
		{ key: 'rating', label: __( 'Rating', 'zestcart' ), render: ( r ) => <Stars rating={ r.rating } /> },
		{
			key: 'review',
			label: __( 'Review', 'zestcart' ),
			render: ( r ) => (
				<div className="zc-review-cell">
					{ r.title && <strong>{ r.title }</strong> }
					<span className="zc-review-cell__body">{ r.body }</span>
				</div>
			),
		},
		{ key: 'product', label: __( 'Product', 'zestcart' ), render: ( r ) => <span className="zc-cell-clip">{ r.product_name || '—' }</span> },
		{
			key: 'author',
			label: __( 'By', 'zestcart' ),
			render: ( r ) => (
				<span className="zc-review-author">
					{ r.author_name }
					{ r.verified && <Icon name="check" size={ 14 } label={ __( 'Verified buyer', 'zestcart' ) } /> }
				</span>
			),
		},
		{ key: 'when', label: __( 'When', 'zestcart' ), render: ( r ) => <span className="zc-muted">{ timeAgo( r.created_at ) }</span> },
		{
			key: 'status',
			label: '',
			align: 'right',
			render: ( r ) =>
				r.status === 'pending' ? (
					<span className="zc-row zc-nowrap" onClick={ ( e ) => e.stopPropagation() } role="presentation">
						<Button size="sm" variant="ghost" onClick={ () => quick( r, 'rejected', __( 'Review rejected', 'zestcart' ) ) }>{ __( 'Reject', 'zestcart' ) }</Button>
						<Button size="sm" variant="primary" onClick={ () => quick( r, 'approved', __( 'Review published', 'zestcart' ) ) }>{ __( 'Approve', 'zestcart' ) }</Button>
					</span>
				) : (
					<Badge tone={ STATUS[ r.status ][ 1 ] }>{ STATUS[ r.status ][ 0 ] }</Badge>
				),
		},
	];

	return (
		<>
			<PageHeader
				title={ __( 'Reviews', 'zestcart' ) }
				description={ __( 'What customers say about your products. Approve reviews to show them in your store, and reply publicly.', 'zestcart' ) }
				actions={ <Button variant="ghost" icon="arrow-left" onClick={ () => switchSection( null ) }>{ __( 'Products', 'zestcart' ) }</Button> }
			/>
			<div className="zc-toolbar">
				<Tabs
					label={ __( 'Review status', 'zestcart' ) }
					value={ status }
					onChange={ ( v ) => {
						setStatus( v );
						setPage( 1 );
					} }
					tabs={ [
						{ value: 'any', label: __( 'All', 'zestcart' ), count: counts.any },
						{ value: 'pending', label: __( 'Waiting', 'zestcart' ), count: counts.pending },
						{ value: 'approved', label: __( 'Published', 'zestcart' ), count: counts.approved },
						{ value: 'rejected', label: __( 'Rejected', 'zestcart' ), count: counts.rejected },
					] }
				/>
				<div className="zc-toolbar__search">
					<TextInput aria-label={ __( 'Search reviews', 'zestcart' ) } type="search" placeholder={ __( 'Search reviews, names, products', 'zestcart' ) } prefix={ <Icon name="search" size={ 16 } /> } value={ search } onChange={ setSearch } />
				</div>
			</div>
			<DataTable
				columns={ columns }
				rows={ data.items }
				loading={ loading && ! data.items.length }
				onRowClick={ ( r ) => setOpen( r ) }
				empty={
					<EmptyState icon="sparkles" title={ query ? __( 'No reviews match', 'zestcart' ) : status === 'pending' ? __( 'Nothing waiting', 'zestcart' ) : __( 'No reviews yet', 'zestcart' ) }>
						{ query ? sprintf( /* translators: %s: query */ __( 'Nothing found for “%s”.', 'zestcart' ), query ) : status === 'pending' ? __( 'New reviews that need your approval show up here.', 'zestcart' ) : __( 'Customers can review products from each product page.', 'zestcart' ) }
					</EmptyState>
				}
			/>
			<div className="zc-table-foot">
				<Pagination page={ page } perPage={ PER_PAGE } total={ data.total } onChange={ setPage } />
			</div>
			{ open && (
				<ReviewModal
					review={ open }
					onClose={ () => setOpen( null ) }
					onChanged={ ( updated ) => {
						setOpen( updated );
						load();
					} }
				/>
			) }
		</>
	);
}
