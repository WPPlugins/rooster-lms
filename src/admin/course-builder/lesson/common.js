/**
 * Shared parts of the lesson editor (W2 cb1): the write of one field with its Undo and its `rev`, and the labels of
 * the kinds. Every field saves itself (CB-D03): a write goes through the builder's serial queue (api.save), puts the
 * new value on screen at once, and puts the old one back when it fails or is undone.
 */
import { __ } from '@wordpress/i18n';
import { restPath } from '../contract';

/**
 * A field write of the lesson pane.
 *
 * @param {Object}   api             CourseBuilderApi (or the standalone editor's).
 * @param {Object}   opts            Options.
 * @param {string}   opts.label      Step name.
 * @param {string}   opts.method     PATCH | PUT | POST | DELETE.
 * @param {string}   opts.path       REST path (without lang).
 * @param {Object}   [opts.data]     Body.
 * @param {Object}   [opts.undoData] Body that puts the old value back (same method and path), or…
 * @param {Object}   [opts.undo]     …a full undo op {method, path, data} (path without lang), or…
 * @param {Object}   [opts.undoOp]   …an undo op used as it is (filled in later by `apply`: path with lang).
 * @param {Function} [opts.show]     ( answer|null, old: boolean ) puts the value on screen (old = put it back).
 * @param {Function} [opts.apply]    ( answer ) after the write answered.
 * @param {string}   [opts.coalesce] Coalesce key (typing).
 * @param {boolean}  [opts.toast]    Undo toast (destructive).
 * @param {Object}   [opts.tracker]  Rev tracker and…
 * @param {string}   [opts.revKey]   …the key whose rev the bodies carry.
 * @param {Function} [opts.reload]   () after "Take theirs" (the pane's data again).
 * @return {Promise} The answer (null when the user took the other person's version).
 */
export function writeField( api, opts ) {
	const path = restPath( opts.path, api.lang );
	const bind = ( body ) =>
		opts.tracker && opts.revKey && body
			? opts.tracker.bind( opts.revKey, body )
			: body;
	const data = bind( opts.data ? { ...opts.data } : undefined );
	let undo = opts.undoOp || null;
	if ( opts.undo ) {
		undo = {
			...opts.undo,
			path: restPath( opts.undo.path, api.lang ),
			data: bind( opts.undo.data ? { ...opts.undo.data } : undefined ),
		};
	} else if ( opts.undoData ) {
		undo = {
			method: opts.method,
			path,
			data: bind( { ...opts.undoData } ),
		};
	}
	if ( opts.show ) {
		opts.show( null, false );
	}
	return api
		.save( {
			label: opts.label,
			method: opts.method,
			path,
			data,
			undo,
			coalesce: opts.coalesce,
			toast: opts.toast,
			tab: 'curriculum',
			apply: ( answer ) => {
				if ( opts.tracker && opts.revKey && answer ) {
					opts.tracker.seen(
						opts.revKey,
						answer.rev || answer.flags_rev
					);
				}
				if ( opts.apply ) {
					opts.apply( answer );
				}
			},
			revert: ( answer ) => {
				if ( opts.tracker && opts.revKey && answer ) {
					opts.tracker.seen(
						opts.revKey,
						answer.rev || answer.flags_rev
					);
				}
				if ( opts.show ) {
					opts.show( answer, true );
				}
			},
		} )
		.then(
			( answer ) => {
				if ( null === answer && opts.reload ) {
					opts.reload();
				}
				return answer;
			},
			( error ) => {
				if ( opts.show ) {
					opts.show( null, true );
				}
				throw error;
			}
		);
}

/**
 * The kinds' names.
 *
 * @return {Object<string, string>} kind → label.
 */
export function kindLabels() {
	return {
		text: __( 'Text', 'rooster-lms' ),
		video: __( 'Video', 'rooster-lms' ),
		audio: __( 'Audio', 'rooster-lms' ),
		pdf: __( 'PDF', 'rooster-lms' ),
		stream: __( 'Stream', 'rooster-lms' ),
		live: __( 'Live', 'rooster-lms' ),
		quiz: __( 'Quiz', 'rooster-lms' ),
		assignment: __( 'Assignment', 'rooster-lms' ),
		scorm: __( 'SCORM', 'rooster-lms' ),
		external: __( 'External tool', 'rooster-lms' ),
	};
}
