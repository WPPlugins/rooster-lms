/**
 * The lesson editor's Q&A tab (W2 cb1): the lesson's questions in its course (MA track K's R230, staff see every
 * state), filtered by state, with the moderation actions of R233 — approve, hide, pin, delete — each with Undo.
 * Replies and the full thread stay in the course's Q&A tab (CB-3) and on the lesson page.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { Button, Notice } from '../../kit/ui';
import { writeField } from './common';

/**
 * Plain text of a post's limited HTML (shown, never rendered as HTML).
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
export function plainText( html ) {
	return String( html || '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /&nbsp;/g, ' ' )
		.replace( /&amp;/g, '&' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&quot;/g, '"' )
		.replace( /&#0?39;/g, "'" )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * The panel.
 *
 * @param {Object} props      Props.
 * @param {Object} props.api  Api.
 * @param {Object} props.unit Unit header.
 * @param {Object} props.qa   {course_id, counts}.
 * @return {Element} Panel.
 */
export function QaPanel( { api, unit, qa } ) {
	const [ state, setState ] = useState(
		qa.counts && qa.counts.pending ? 'pending' : ''
	);
	const [ items, setItems ] = useState( null );
	const [ error, setError ] = useState( '' );
	const course = qa.course_id;

	useEffect( () => {
		if ( ! course ) {
			return;
		}
		setItems( null );
		setError( '' );
		api.rest(
			ROUTES.R230( course ) +
				'?unit_id=' +
				unit.id +
				'&per_page=20' +
				( state ? '&state=' + state : '' )
		).then(
			( answer ) => setItems( ( answer && answer.items ) || [] ),
			( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The questions did not load.', 'rooster-lms' )
				)
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the filter only.
	}, [ state, course, unit.id ] );

	if ( ! course ) {
		return (
			<p className="rl-obp-muted">
				{ __(
					'Questions come once the lesson is in a course.',
					'rooster-lms'
				) }
			</p>
		);
	}

	const change = ( post, patch, label, toast ) => {
		const old = {};
		Object.keys( patch ).forEach( ( k ) => {
			old[ k ] = 'state' === k ? post.state : post[ k ];
		} );
		const show = ( values ) =>
			setItems( ( list ) =>
				( list || [] ).map( ( p ) =>
					p.id === post.id ? { ...p, ...values } : p
				)
			);
		show( patch );
		return writeField( api, {
			label,
			method: 'PATCH',
			path: ROUTES.R233( post.id ),
			data: patch,
			undoData: old,
			toast,
			show: ( answer, back ) =>
				back && show( answer && answer.id ? answer : old ),
		} ).catch( () => {} );
	};

	const filters = [
		[ '', __( 'All', 'rooster-lms' ) ],
		[ 'pending', __( 'Waiting', 'rooster-lms' ) ],
		[ 'visible', __( 'Shown', 'rooster-lms' ) ],
		[ 'hidden', __( 'Hidden', 'rooster-lms' ) ],
	];
	return (
		<div className="rl-cb-qa">
			<div
				className="rl-cb-qa__filters"
				role="group"
				aria-label={ __( 'Show', 'rooster-lms' ) }
			>
				{ filters.map( ( [ key, label ] ) => (
					<button
						key={ key }
						type="button"
						className={
							'rl-cb-flag' + ( state === key ? ' is-on' : '' )
						}
						aria-pressed={ state === key }
						onClick={ () => setState( key ) }
					>
						{ label }
						{ key && qa.counts && qa.counts[ key ]
							? ' (' + qa.counts[ key ] + ')'
							: '' }
					</button>
				) ) }
			</div>
			{ error && <Notice tone="warning">{ error }</Notice> }
			{ null === items && ! error && (
				<p className="rl-obp-muted">
					{ __( 'Loading…', 'rooster-lms' ) }
				</p>
			) }
			{ items && ! items.length && (
				<p className="rl-obp-muted">
					{ __( 'No questions here.', 'rooster-lms' ) }
				</p>
			) }
			{ items && items.length > 0 && (
				<ul className="rl-cb-qa__list">
					{ items.map( ( post ) => (
						<li
							key={ post.id }
							className={ 'rl-cb-qa__post is-' + post.state }
						>
							<p className="rl-cb-qa__body">
								{ plainText( post.body ) }
							</p>
							<p className="rl-cb-qa__meta">
								{ post.author ||
									__( 'A learner', 'rooster-lms' ) }
								{ ' · ' }
								{ sprintf(
									/* translators: %d: number of replies. */
									_n(
										'%d reply',
										'%d replies',
										post.reply_count || 0,
										'rooster-lms'
									),
									post.reply_count || 0
								) }
								{ post.pinned
									? ' · ' + __( 'Pinned', 'rooster-lms' )
									: '' }
								{ 'visible' !== post.state
									? ' · ' +
									  ( 'pending' === post.state
											? __( 'Waiting', 'rooster-lms' )
											: __( 'Hidden', 'rooster-lms' ) )
									: '' }
							</p>
							<span className="rl-cb-qa__actions">
								{ 'visible' !== post.state && (
									<Button
										size="sm"
										variant="outline"
										onClick={ () =>
											change(
												post,
												{ state: 'visible' },
												__(
													'Show the question',
													'rooster-lms'
												),
												false
											)
										}
									>
										{ 'pending' === post.state
											? __( 'Approve', 'rooster-lms' )
											: __( 'Show', 'rooster-lms' ) }
									</Button>
								) }
								{ 'hidden' !== post.state && (
									<Button
										size="sm"
										variant="ghost"
										onClick={ () =>
											change(
												post,
												{ state: 'hidden' },
												__(
													'Hide the question',
													'rooster-lms'
												),
												true
											)
										}
									>
										{ __( 'Hide', 'rooster-lms' ) }
									</Button>
								) }
								<Button
									size="sm"
									variant="ghost"
									onClick={ () =>
										change(
											post,
											{ pinned: ! post.pinned },
											post.pinned
												? __(
														'Unpin the question',
														'rooster-lms'
												  )
												: __(
														'Pin the question',
														'rooster-lms'
												  ),
											false
										)
									}
								>
									{ post.pinned
										? __( 'Unpin', 'rooster-lms' )
										: __( 'Pin', 'rooster-lms' ) }
								</Button>
								<Button
									size="sm"
									variant="ghost"
									onClick={ () =>
										change(
											post,
											{ state: 'trashed' },
											__(
												'Delete the question',
												'rooster-lms'
											),
											true
										)
									}
								>
									{ __( 'Delete', 'rooster-lms' ) }
								</Button>
							</span>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}
