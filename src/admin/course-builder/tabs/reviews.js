/**
 * The Reviews tab (lazy chunk course-builder-moderation; W2 cb3, COURSE-BUILDER-PLAN §5.1, MA §4.8): the course's
 * reviews mode (site default / off / on), the summary (count, average, a bar per star: a bar filters), the state
 * filter (waiting first), the reviews with Approve / Reject / Reply / Trash (Restore and Delete for good in the
 * trash), each step saved at once through R238 / R239 with Undo. Keys on a focused review: ↑ / ↓ (j / k) move,
 * A approve, R reject, Delete to the trash.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { RichTextField } from '../../kit/rich-text';
import { Badge, Button, Dialog, cx } from '../../kit/ui';
import { Empty } from '../../kit/frame';
import {
	Chips,
	Html,
	ModeField,
	MoreNote,
	cardKeys,
	changeItem,
	moveCount,
	when,
} from './moderation';

/**
 * The summary after a review left or joined the approved ones.
 *
 * @param {Object} summary {count, average, distribution}.
 * @param {number} rating  Stars.
 * @param {number} delta   +1 joined, -1 left.
 * @return {Object} Summary.
 */
export function shiftSummary( summary, rating, delta ) {
	const dist = { ...( summary.distribution || {} ) };
	dist[ rating ] = Math.max( 0, ( dist[ rating ] || 0 ) + delta );
	let count = 0;
	let sum = 0;
	for ( let s = 1; s <= 5; s++ ) {
		count += dist[ s ] || 0;
		sum += s * ( dist[ s ] || 0 );
	}
	return {
		count,
		average: count ? Math.round( ( sum / count ) * 100 ) / 100 : null,
		distribution: dist,
	};
}

/**
 * The tab's data with one review's state changed (item, counts, summary).
 *
 * @param {Object} data Tab data.
 * @param {number} id   Review.
 * @param {string} next New state.
 * @return {Object} Data.
 */
export function withReviewState( data, id, next ) {
	const item = ( data.items || [] ).find( ( r ) => r.id === id );
	if ( ! item || item.state === next ) {
		return data;
	}
	let summary = data.summary;
	if ( 'approved' === item.state ) {
		summary = shiftSummary( summary, item.rating, -1 );
	}
	if ( 'approved' === next ) {
		summary = shiftSummary( summary, item.rating, 1 );
	}
	return {
		...data,
		items: changeItem( data.items, id, { state: next } ),
		counts: moveCount( data.counts, item.state, next ),
		summary,
	};
}

/**
 * The tab's data without a review (deleted for good).
 *
 * @param {Object} data Tab data.
 * @param {number} id   Review.
 * @return {Object} Data.
 */
export function withoutReview( data, id ) {
	const item = ( data.items || [] ).find( ( r ) => r.id === id );
	if ( ! item ) {
		return data;
	}
	const counts = { ...data.counts };
	counts[ item.state ] = Math.max( 0, ( counts[ item.state ] || 0 ) - 1 );
	return {
		...data,
		items: data.items.filter( ( r ) => r.id !== id ),
		counts,
		total: Math.max( 0, ( data.total || 0 ) - 1 ),
		summary:
			'approved' === item.state
				? shiftSummary( data.summary, item.rating, -1 )
				: data.summary,
	};
}

/**
 * The reviews a filter shows.
 *
 * @param {Array}  items Reviews.
 * @param {string} state State filter ('all' = every state but the trash).
 * @param {number} stars Stars (0 = any).
 * @return {Array} Reviews.
 */
export function filterReviews( items, state, stars ) {
	return ( items || [] ).filter(
		( r ) =>
			( 'all' === state ? 'trashed' !== r.state : r.state === state ) &&
			( ! stars || r.rating === stars )
	);
}

/**
 * One star (UI wave 2: drawn, not the ★ character the visual scan counts as an emoji; the unit icons' star shape).
 *
 * @param {Object}  props        Props.
 * @param {boolean} props.filled Filled, else its outline.
 * @return {Element} Star.
 */
function Star( { filled } ) {
	return (
		<svg
			className="rl-cb-star"
			viewBox="0 0 20 20"
			width="14"
			height="14"
			fill={ filled ? 'currentColor' : 'none' }
			stroke="currentColor"
			strokeWidth="1.6"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
		>
			<path d="m10 2 2.4 5 5.4.7-4 3.8 1 5.4L10 14.3 5.2 16.9l1-5.4-4-3.8 5.4-.7z" />
		</svg>
	);
}

/**
 * Stars (five, the rating's filled) with a label.
 *
 * @param {Object} props        Props.
 * @param {number} props.rating Stars.
 * @return {Element} Stars.
 */
function Stars( { rating } ) {
	return (
		<span
			className="rl-cb-stars"
			role="img"
			aria-label={ sprintf(
				/* translators: %d: stars (1–5). */
				_n( '%d star', '%d stars', rating, 'rooster-lms' ),
				rating
			) }
		>
			{ [ 1, 2, 3, 4, 5 ].map( ( n ) => (
				<Star key={ n } filled={ n <= rating } />
			) ) }
		</span>
	);
}

/**
 * The summary: count, average and a bar per star (a bar is a filter button).
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.summary Summary.
 * @param {number}   props.stars   Star filter.
 * @param {Function} props.onStars ( stars ).
 * @return {Element} Summary.
 */
function Summary( { summary, stars, onStars } ) {
	const count = summary.count || 0;
	const dist = summary.distribution || {};
	return (
		<div className="rl-cb-rating">
			<div className="rl-cb-rating__big">
				<span className="rl-cb-rating__avg">
					{ null === summary.average || undefined === summary.average
						? '–'
						: Number( summary.average ).toFixed( 1 ) }
				</span>
				<span className="rl-cb-rating__count">
					{ sprintf(
						/* translators: %d: published reviews. */
						_n(
							'%d published review',
							'%d published reviews',
							count,
							'rooster-lms'
						),
						count
					) }
				</span>
			</div>
			<ul className="rl-cb-rating__bars">
				{ [ 5, 4, 3, 2, 1 ].map( ( s ) => {
					const n = dist[ s ] || 0;
					const pct = count ? Math.round( ( n / count ) * 100 ) : 0;
					return (
						<li key={ s }>
							<button
								type="button"
								className={ cx(
									'rl-cb-bar',
									stars === s && 'is-active'
								) }
								aria-pressed={ stars === s }
								onClick={ () => onStars( stars === s ? 0 : s ) }
							>
								<span className="rl-cb-bar__label">
									{ s }
									<Star filled />
									<span className="screen-reader-text">
										{ _n(
											'star',
											'stars',
											s,
											'rooster-lms'
										) }
									</span>
								</span>
								<span
									className="rl-cb-bar__track"
									aria-hidden="true"
								>
									<span
										className="rl-cb-bar__fill"
										style={ { width: pct + '%' } }
									/>
								</span>
								<span className="rl-cb-bar__n">
									{ sprintf(
										/* translators: 1: reviews, 2: percent. */
										__( '%1$d (%2$d%%)', 'rooster-lms' ),
										n,
										pct
									) }
								</span>
							</button>
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}

/**
 * State words.
 *
 * @return {Object} slug → label.
 */
function stateLabels() {
	return {
		pending: __( 'Waiting', 'rooster-lms' ),
		approved: __( 'Published', 'rooster-lms' ),
		rejected: __( 'Rejected', 'rooster-lms' ),
		trashed: __( 'In the trash', 'rooster-lms' ),
	};
}

/**
 * The words of a review's reply button.
 *
 * @param {Object}  r    Review.
 * @param {boolean} open The reply field is open.
 * @return {string} Words.
 */
function replyLabel( r, open ) {
	if ( open ) {
		return __( 'Close the reply', 'rooster-lms' );
	}
	return r.reply
		? __( 'Edit the reply', 'rooster-lms' )
		: __( 'Reply', 'rooster-lms' );
}

const TONE = {
	pending: 'warning',
	approved: 'success',
	rejected: 'destructive',
	trashed: 'secondary',
};

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer ({data: {mode, site_on, summary, counts, items, total, limit, …}}).
 * @return {Element} Tab.
 */
export default function ReviewsTab( { api, answer } ) {
	const d = answer.data || {};
	const counts = d.counts || {};
	const [ state, setState ] = useState( counts.pending ? 'pending' : 'all' );
	const [ stars, setStars ] = useState( 0 );
	const [ replying, setReplying ] = useState( {} );
	const [ confirm, setConfirm ] = useState( null );
	const labels = stateLabels();
	const path = ( id ) => '/rooster-lms/v1/reviews/' + id;
	const patch = ( fn ) => api.patchData( 'reviews', fn );

	const setReview = ( r, next, label, destructive ) => {
		const old = r.state;
		patch( ( x ) => withReviewState( x, r.id, next ) );
		api.say( label );
		return api
			.save( {
				label,
				method: 'PATCH',
				path: path( r.id ),
				data: { state: next },
				undo: {
					method: 'PATCH',
					path: path( r.id ),
					data: { state: old },
				},
				revert: () => patch( ( x ) => withReviewState( x, r.id, old ) ),
				toast: !! destructive,
			} )
			.catch( () => patch( ( x ) => withReviewState( x, r.id, old ) ) );
	};
	const approve = ( r ) =>
		setReview( r, 'approved', __( 'Approve the review', 'rooster-lms' ) );
	const reject = ( r ) =>
		setReview(
			r,
			'rejected',
			__( 'Reject the review', 'rooster-lms' ),
			true
		);
	const trash = ( r ) =>
		setReview(
			r,
			'trashed',
			__( 'Move the review to the trash', 'rooster-lms' ),
			true
		);
	const restore = ( r ) =>
		setReview( r, 'pending', __( 'Restore the review', 'rooster-lms' ) );
	const reply = ( r, html ) => {
		const old = r.reply || '';
		const set = ( v ) =>
			patch( ( x ) => ( {
				...x,
				items: changeItem( x.items, r.id, { reply: v } ),
			} ) );
		set( html );
		return api.save( {
			label: __( 'Reply to the review', 'rooster-lms' ),
			method: 'PATCH',
			path: path( r.id ),
			data: { reply: html },
			undo: { method: 'PATCH', path: path( r.id ), data: { reply: old } },
			revert: () => set( old ),
			coalesce: 'review-reply-' + r.id,
		} );
	};
	const destroy = ( r ) =>
		api
			.save( {
				label: __( 'Delete the review for good', 'rooster-lms' ),
				method: 'DELETE',
				path: path( r.id ),
			} )
			.then( () => {
				patch( ( x ) => withoutReview( x, r.id ) );
				api.say( __( 'The review is deleted.', 'rooster-lms' ) );
			} );

	const shown = filterReviews( d.items, state, stars );
	const siteWord = d.site_on
		? __( 'on', 'rooster-lms' )
		: __( 'off', 'rooster-lms' );
	const chips = [
		{
			key: 'pending',
			label: labels.pending,
			count: counts.pending || 0,
		},
		{
			key: 'approved',
			label: labels.approved,
			count: counts.approved || 0,
		},
		{
			key: 'rejected',
			label: labels.rejected,
			count: counts.rejected || 0,
		},
		{
			key: 'all',
			label: __( 'All', 'rooster-lms' ),
			count:
				( counts.pending || 0 ) +
				( counts.approved || 0 ) +
				( counts.rejected || 0 ),
		},
		{
			key: 'trashed',
			label: labels.trashed,
			count: counts.trashed || 0,
		},
	];

	return (
		<section
			className="rl-cb-section rl-cb-reviews"
			aria-labelledby="rl-cb-reviews-title"
		>
			<h2 className="rl-cb-section__title" id="rl-cb-reviews-title">
				{ __( 'Reviews', 'rooster-lms' ) }
			</h2>
			<ModeField
				api={ api }
				tab="reviews"
				field="reviews_mode"
				value={ d.mode || 0 }
				label={ __( 'Reviews of this course', 'rooster-lms' ) }
				help={
					d.approval
						? __(
								'New reviews wait for your approval before they show on the course page.',
								'rooster-lms'
						  )
						: __(
								'New reviews show on the course page at once.',
								'rooster-lms'
						  )
				}
				options={ [
					{
						value: 0,
						label: sprintf(
							/* translators: %s: on / off. */
							__( 'As the site’s setting (%s)', 'rooster-lms' ),
							siteWord
						),
					},
					{ value: 1, label: __( 'Off', 'rooster-lms' ) },
					{ value: 2, label: __( 'On', 'rooster-lms' ) },
				] }
			/>
			<Summary
				summary={ d.summary || {} }
				stars={ stars }
				onStars={ setStars }
			/>
			<Chips
				label={ __( 'Show reviews', 'rooster-lms' ) }
				items={ chips }
				current={ state }
				onSelect={ setState }
			/>
			{ stars > 0 && (
				<p className="rl-cb-filter-note">
					{ sprintf(
						/* translators: %d: stars. */
						__( 'Only %d-star reviews.', 'rooster-lms' ),
						stars
					) }{ ' ' }
					<button
						type="button"
						className="rl-ob-link"
						onClick={ () => setStars( 0 ) }
					>
						{ __( 'Show every rating', 'rooster-lms' ) }
					</button>
				</p>
			) }
			{ ! shown.length ? (
				<Empty
					title={
						( d.items || [] ).length
							? __( 'No reviews here', 'rooster-lms' )
							: __( 'No reviews yet', 'rooster-lms' )
					}
					text={
						( d.items || [] ).length
							? __( 'Pick another filter above.', 'rooster-lms' )
							: __(
									'Learners’ reviews of this course show here, the ones waiting for approval first.',
									'rooster-lms'
							  )
					}
				/>
			) : (
				<ul
					className="rl-cb-cards"
					aria-label={ __( 'Reviews', 'rooster-lms' ) }
				>
					{ shown.map( ( r ) => (
						// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- the card's moderation keys.
						<li
							key={ r.id }
							className={ cx( 'rl-cb-card', 'is-' + r.state ) }
							// eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- a card is a keyboard stop for its keys.
							tabIndex={ 0 }
							data-review={ r.id }
							aria-keyshortcuts="A R Delete"
							onKeyDown={ ( e ) =>
								cardKeys( e, {
									a: () =>
										'approved' !== r.state && approve( r ),
									r: () =>
										'rejected' !== r.state && reject( r ),
									Delete: () =>
										'trashed' !== r.state && trash( r ),
								} )
							}
						>
							<div className="rl-cb-card__head">
								<Stars rating={ r.rating } />
								<strong className="rl-cb-card__title">
									{ r.title }
								</strong>
								<Badge tone={ TONE[ r.state ] }>
									{ labels[ r.state ] || r.state }
								</Badge>
							</div>
							<p className="rl-cb-card__meta">
								{ r.author } ·{ ' ' }
								{ when( r.created_at, api.boot.time ) }
								{ r.lang ? ' · ' + r.lang.toUpperCase() : '' }
							</p>
							{ r.body && <Html html={ r.body } /> }
							{ r.reply && ! replying[ r.id ] && (
								<div className="rl-cb-card__reply">
									<span className="rl-cb-card__reply-label">
										{ __( 'Your reply', 'rooster-lms' ) }
									</span>
									<Html html={ r.reply } />
								</div>
							) }
							{ replying[ r.id ] && (
								<RichTextField
									label={ __( 'Reply', 'rooster-lms' ) }
									name={ 'reply-' + r.id }
									value={ r.reply || '' }
									minRows={ 3 }
									help={ __(
										'Shown under the review on the course page. Empty: no reply.',
										'rooster-lms'
									) }
									onCommit={ ( html ) => reply( r, html ) }
								/>
							) }
							<div className="rl-cb-card__actions">
								{ 'trashed' === r.state ? (
									<>
										<Button
											size="sm"
											variant="outline"
											onClick={ () => restore( r ) }
										>
											{ __( 'Restore', 'rooster-lms' ) }
										</Button>
										<Button
											size="sm"
											variant="destructive"
											onClick={ () => setConfirm( r ) }
										>
											{ __(
												'Delete for good',
												'rooster-lms'
											) }
										</Button>
									</>
								) : (
									<>
										{ 'approved' !== r.state && (
											<Button
												size="sm"
												variant="primary"
												onClick={ () => approve( r ) }
											>
												{ __(
													'Approve',
													'rooster-lms'
												) }
											</Button>
										) }
										{ 'rejected' !== r.state && (
											<Button
												size="sm"
												variant="outline"
												onClick={ () => reject( r ) }
											>
												{ __(
													'Reject',
													'rooster-lms'
												) }
											</Button>
										) }
										<Button
											size="sm"
											variant="ghost"
											aria-expanded={
												!! replying[ r.id ]
											}
											onClick={ () =>
												setReplying( ( x ) => ( {
													...x,
													[ r.id ]: ! x[ r.id ],
												} ) )
											}
										>
											{ replyLabel(
												r,
												replying[ r.id ]
											) }
										</Button>
										<Button
											size="sm"
											variant="ghost"
											onClick={ () => trash( r ) }
										>
											{ __( 'Trash', 'rooster-lms' ) }
										</Button>
									</>
								) }
							</div>
						</li>
					) ) }
				</ul>
			) }
			<MoreNote
				shown={ ( d.items || [] ).length }
				total={ d.total || 0 }
				url={ d.moderation_url }
			/>
			{ confirm && (
				<Dialog
					title={ __(
						'Delete this review for good?',
						'rooster-lms'
					) }
					role="alertdialog"
					onClose={ () => setConfirm( null ) }
					footer={
						<>
							<Button
								variant="outline"
								onClick={ () => setConfirm( null ) }
							>
								{ __( 'Cancel', 'rooster-lms' ) }
							</Button>
							<Button
								variant="destructive"
								onClick={ () => {
									const r = confirm;
									setConfirm( null );
									destroy( r ).catch( () => {} );
								} }
							>
								{ __( 'Delete for good', 'rooster-lms' ) }
							</Button>
						</>
					}
				>
					<p>
						{ __(
							'The review and its reply are deleted; this cannot be undone.',
							'rooster-lms'
						) }
					</p>
				</Dialog>
			) }
		</section>
	);
}
