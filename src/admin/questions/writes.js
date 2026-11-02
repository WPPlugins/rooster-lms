/**
 * The questions' writes with their Undo (design/QUESTIONS-DESIGNER.md §3), in the shape of the Designer's saver
 * (`save( write )` → Promise<answer>; a write's `data` and its Undo's may be functions called when sent): the
 * Designer passes api.save (its top bar's Undo, Keep mine / Take theirs), the questions page its own saver. Every
 * answer goes through `onAnswer` (the model follows: the question, the order). A save that answers null was dropped
 * for the other person's version ("Take theirs"): `reload` reads the questions again.
 */
import { __, sprintf } from '@wordpress/i18n';
import { basePath, questionPath } from './api';
import { typeLabel } from './helpers';

/**
 * The writes of one quiz.
 *
 * @param {Object}   options          Options.
 * @param {number}   options.unit     Quiz unit.
 * @param {Object}   options.model    The model (model.js).
 * @param {Function} options.save     ( write ) → Promise<answer|null>.
 * @param {Function} [options.opened] ( uuid ) a question added or duplicated (open it).
 * @param {string}   [options.tab]    The saver's tab of these writes (the Designer: 'curriculum', whose "Take theirs"
 *                                    it knows how to settle).
 * @param {Function} [options.reload] () after "Take theirs" (a save answered null): read the questions again.
 * @param {Function} [options.get]    GET a REST path (QT S11: the catalogue).
 * @return {Object} {patch, add, remove, move, duplicate, onAnswer}.
 */
export function createQuestionWrites( {
	unit,
	model,
	save,
	opened,
	tab = 'questions',
	reload,
	get = null,
} ) {
	const base = basePath( unit );
	let catalogue = null; // QT S11: the catalogue's promise, once.
	const settled = ( answer ) => {
		if ( null === answer && reload ) {
			reload();
		}
		return answer;
	};
	const onAnswer = ( answer ) => {
		if ( ! answer ) {
			return;
		}
		if ( answer.question && answer.question.uuid ) {
			model.set( answer.question );
		}
		( answer.questions || [] ).forEach( ( q ) => model.set( q ) );
		if ( Array.isArray( answer.order ) ) {
			model.setOrder( answer.order );
		}
	};
	const gone = ( answer ) => {
		if ( answer && answer.question && answer.question.uuid ) {
			model.remove( answer.question.uuid );
		}
		if ( answer && Array.isArray( answer.order ) ) {
			model.setOrder( answer.order );
		}
	};
	const run = ( write ) =>
		Promise.resolve( save( { ...write, tab } ) )
			.then( settled )
			.catch( () => null );

	return {
		onAnswer,
		/**
		 * Changes fields of a question: shown at once, saved with the rev this page knows; Undo puts the old values
		 * back the same way.
		 *
		 * @param {string} uuid   UUID.
		 * @param {Object} fields Fields.
		 * @param {string} label  What changed.
		 * @return {Promise<Object|null>} Answer.
		 */
		patch( uuid, fields, label ) {
			const q = model.get( uuid );
			if ( ! q ) {
				return Promise.resolve( null );
			}
			const old = {};
			Object.keys( fields ).forEach( ( k ) => {
				old[ k ] = q[ k ];
			} );
			model.set( { ...q, ...fields } );
			const path = questionPath( unit, uuid );
			return Promise.resolve(
				save( {
					label,
					method: 'PATCH',
					path,
					data: () => ( { ...fields, rev: model.rev( uuid ) } ),
					coalesce:
						'q:' +
						uuid +
						':' +
						Object.keys( fields ).sort().join( ',' ),
					undo: {
						method: 'PATCH',
						path,
						data: () => ( { ...old, rev: model.rev( uuid ) } ),
					},
					apply: onAnswer,
					revert: onAnswer,
					tab,
				} )
			)
				.then( settled )
				.catch( () => {
					const now = model.get( uuid );
					if ( now ) {
						model.set( { ...now, ...old } );
					}
					return null;
				} );
		},
		/**
		 * Adds a question of a type: after a question, at a 1-based position, or at the end; Undo deletes it.
		 *
		 * @param {string} type    Type slug.
		 * @param {Object} [where] {after: uuid} | {position: n} | {}.
		 * @return {Promise<Object|null>} Answer.
		 */
		/**
		 * QT S11: the interaction catalogue (R419), fetched once.
		 *
		 * @return {Promise<Array<Object>>} List A.
		 */
		h5pCatalogue() {
			if ( ! get ) {
				return Promise.resolve( [] );
			}
			if ( ! catalogue ) {
				catalogue = get( '/rooster-lms/v1/h5p/catalogue' )
					.then( ( answer ) => ( answer && answer.a ) || [] )
					.catch( () => {
						catalogue = null;
						return [];
					} );
			}
			return catalogue;
		},
		/**
		 * QT S11: an interactive (H5P) question of a catalogue type: a new content of that type (R407, a stub the
		 * editor fills), then the question holding it. Undo removes the question (the content stays, archivable).
		 *
		 * @param {Object} entry Catalogue entry (library, title).
		 * @param {Object} where {position} | {after}.
		 * @return {Promise} Done.
		 */
		addH5P( entry, where = {} ) {
			if ( ! entry || ! entry.library ) {
				return Promise.resolve( null );
			}
			return save( {
				label: sprintf(
					/* translators: %s: an H5P content type's name. */
					__( 'Create interactive content (%s)', 'rooster-lms' ),
					entry.title
				),
				method: 'POST',
				path: '/rooster-lms/v1/h5p/contents',
				data: {
					library: entry.library,
					parameters: '{}',
					metadata: { title: entry.title },
				},
				silent: true,
			} ).then( ( content ) => {
				const id = content && content.id ? Number( content.id ) : 0;
				if ( ! id ) {
					return null;
				}
				return this.add( 'h5p', {
					...where,
					attrs: { h5pContent: id, h5pLibrary: entry.library },
				} );
			} );
		},
		add( type, where = {} ) {
			const undo = { method: 'DELETE', path: base, data: {} };
			return run( {
				label: sprintf(
					/* translators: %s: question type ("Multiple choice"). */
					__( 'Add a question (%s)', 'rooster-lms' ),
					typeLabel( type )
				),
				method: 'POST',
				path: base,
				data: { type, ...where },
				undo,
				toast: true,
				apply: ( answer ) => {
					onAnswer( answer );
					if ( answer && answer.question ) {
						undo.path = questionPath( unit, answer.question.uuid );
						if ( opened ) {
							opened( answer.question.uuid );
						}
					}
				},
				revert: gone,
			} );
		},
		/**
		 * Deletes a question; Undo puts it back at its place.
		 *
		 * @param {string} uuid UUID.
		 * @return {Promise<Object|null>} Answer.
		 */
		remove( uuid ) {
			const undo = { method: 'POST', path: base, data: {} };
			const q = model.get( uuid );
			return run( {
				label: __( 'Delete a question', 'rooster-lms' ),
				method: 'DELETE',
				path: questionPath( unit, uuid ),
				data: () => ( { rev: model.rev( uuid ) } ),
				undo,
				toast: true,
				apply: ( answer ) => {
					gone( answer || { question: q } );
					if ( answer && answer.question ) {
						undo.data = {
							attrs: answer.question,
							position: answer.position,
						};
					}
				},
				revert: onAnswer,
			} );
		},
		/**
		 * Moves a question next to its new neighbours; Undo puts it back between the old ones.
		 *
		 * @param {string} uuid UUID.
		 * @param {Object} to   {after, before} (UUIDs or '').
		 * @param {Object} from {after, before} before the move.
		 * @return {Promise<Object|null>} Answer.
		 */
		move( uuid, to, from ) {
			return run( {
				label: __( 'Move a question', 'rooster-lms' ),
				method: 'PATCH',
				path: base + '/order',
				data: { uuid, after: to.after || '', before: to.before || '' },
				undo: {
					method: 'PATCH',
					path: base + '/order',
					data: {
						uuid,
						after: from.after || '',
						before: from.before || '',
					},
				},
				apply: onAnswer,
				revert: onAnswer,
			} );
		},
		/**
		 * AQ T1 (AQ-D5): "this changes what the question asks": a new version whose calibration starts again (the
		 * server raises the revision and the epoch). No Undo: a new calibration never goes back.
		 *
		 * @param {string} uuid UUID.
		 * @return {Promise<Object|null>} Answer.
		 */
		newEpoch( uuid ) {
			return run( {
				label: __( 'Start a new calibration', 'rooster-lms' ),
				method: 'PATCH',
				path: questionPath( unit, uuid ),
				data: () => ( { new_epoch: true, rev: model.rev( uuid ) } ),
				apply: onAnswer,
			} );
		},
		/**
		 * AQ T1 (AQ-D17): a suspended question back into delivery. No Undo (suspending is the item review's).
		 *
		 * @param {string} uuid UUID.
		 * @return {Promise<Object|null>} Answer.
		 */
		release( uuid ) {
			return run( {
				label: __( 'Release a suspended question', 'rooster-lms' ),
				method: 'POST',
				path: questionPath( unit, uuid ) + '/release',
				data: {},
				apply: onAnswer,
			} );
		},
		/**
		 * Duplicates a question (the copy right after it); Undo deletes the copy.
		 *
		 * @param {string} uuid UUID.
		 * @return {Promise<Object|null>} Answer.
		 */
		duplicate( uuid ) {
			const undo = { method: 'DELETE', path: base, data: {} };
			return run( {
				label: __( 'Duplicate a question', 'rooster-lms' ),
				method: 'POST',
				path: questionPath( unit, uuid ) + '/duplicate',
				data: {},
				undo,
				toast: true,
				apply: ( answer ) => {
					onAnswer( answer );
					if ( answer && answer.question ) {
						undo.path = questionPath( unit, answer.question.uuid );
						if ( opened ) {
							opened( answer.question.uuid );
						}
					}
				},
				revert: gone,
			} );
		},
	};
}

/**
 * The neighbours of a question at an index of an order (what the order route takes).
 *
 * @param {Array<string>} order UUIDs.
 * @param {string}        uuid  The question.
 * @return {{after: string, before: string}} Neighbours.
 */
export function neighbours( order, uuid ) {
	const at = order.indexOf( uuid );
	return {
		after: at > 0 ? order[ at - 1 ] : '',
		before: at >= 0 && at < order.length - 1 ? order[ at + 1 ] : '',
	};
}

/**
 * The plain text of a question's rich text (one line of the list): tags out, entities decoded, spaces folded.
 *
 * @param {string} html Text.
 * @return {string} Plain text.
 */
export function plainText( html ) {
	const text = String( html || '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /&nbsp;/g, ' ' )
		.replace( /&amp;/g, '&' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&quot;/g, '"' )
		.replace( /&#0?39;/g, "'" );
	return text.replace( /\s+/g, ' ' ).trim();
}
