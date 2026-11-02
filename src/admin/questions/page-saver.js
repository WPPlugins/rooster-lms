/**
 * The questions page's one saver (design/QUESTIONS-DESIGNER.md QD-D02), shared by its two views — the table's editor
 * (app.js) and the list (page.js): the Designer's saver (one request at a time, writes of one field coalesced) with
 * one Undo stack and the save status; every answer is applied to the table's rows (glue.sync()); a stale write (409)
 * shows the other person's version and asks Keep mine / Take theirs. Deletes and adds get a toast with Undo (the
 * kit's toasts: fixed, so they show in either view).
 */
import { useCallback, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { createSaver } from '../course-builder/saver';
import { useSaveStatus } from '../course-builder/status';
import { addToast } from '../kit/toast';
import { Button, Dialog } from '../kit/ui';
import { isStale, staleQuestion, staleRows } from './helpers';

/**
 * Keep mine / Take theirs (the Designer's words).
 *
 * @param {Object}   props         Props.
 * @param {string}   props.label   The write's label.
 * @param {Function} props.onClose ( 'mine' | 'theirs' ).
 * @return {Element} Dialog.
 */
export function Conflict( { label, onClose } ) {
	return (
		<Dialog
			title={ __( 'Someone else changed this', 'rooster-lms' ) }
			role="alertdialog"
			onClose={ () => onClose( 'theirs' ) }
			initialFocus=".rl-qd-keep"
			footer={
				<>
					<Button
						variant="outline"
						onClick={ () => onClose( 'theirs' ) }
					>
						{ __( 'Take theirs', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						className="rl-qd-keep"
						onClick={ () => onClose( 'mine' ) }
					>
						{ __( 'Keep mine', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<p>
				{ __(
					'While you were editing, another person saved a change here. Keep mine makes your change again on their version (where you both changed the same thing, yours wins); Take theirs shows their version and drops yours.',
					'rooster-lms'
				) }
			</p>
			{ label && <p className="rl-obp-muted">{ label }</p> }
		</Dialog>
	);
}

/**
 * The page's saver.
 *
 * @param {Object}   options        Options.
 * @param {Function} options.fetch  apiFetch.
 * @param {Object}   options.model  The model.
 * @param {Object}   [options.glue] The table glue (wireTree()).
 * @return {Object} {save, undo, top, status, saver, say, conflict: {label, close}|null, toasts, closeToast}.
 */
export function usePageSaver( { fetch, model, glue } ) {
	const [ stack, setStack ] = useState( [] );
	const [ conflict, setConflict ] = useState( null );
	const [ toasts, setToasts ] = useState( [] );
	const closeToast = useCallback(
		( id ) => setToasts( ( list ) => list.filter( ( t ) => t.id !== id ) ),
		[]
	);
	const status = useSaveStatus();
	const statusRef = useRef( status );
	statusRef.current = status;
	const saver = useMemo( () => {
		const s = createSaver( {
			fetch,
			onState: ( state ) => statusRef.current.update( state ),
		} );
		s.onStack( setStack );
		return s;
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one saver per page.
	}, [] );
	const say = useCallback( ( text ) => speak( text, 'polite' ), [] );
	const sync = useCallback(
		( answer ) => {
			if ( answer && glue ) {
				( glue.sync || glue.applyAnswer )( answer );
			}
		},
		[ glue ]
	);
	const openConflict = useCallback(
		( label ) =>
			new Promise( ( resolve ) =>
				setConflict( {
					label,
					close: ( choice ) => {
						setConflict( null );
						resolve( choice );
					},
				} )
			),
		[]
	);
	const saveRef = useRef( null );

	/**
	 * Queues a write; a stale answer asks Keep mine / Take theirs (QD-D02). Take theirs answers null.
	 *
	 * @param {Object} write The saver's write.
	 * @return {Promise<Object|null>} The answer.
	 */
	const save = useCallback(
		( write ) =>
			saver.save( write ).then(
				( { answer, entry } ) => {
					sync( answer );
					if ( entry && write.toast ) {
						setToasts( ( list ) =>
							addToast( list, write.label, {
								tone: 'success',
								entry,
							} )
						);
					}
					return answer;
				},
				( error ) => {
					if ( isStale( error ) ) {
						statusRef.current.settle();
						const theirs = staleQuestion( error );
						if ( theirs ) {
							model.set( theirs );
							sync( { rows: staleRows( error ) } );
						}
						return openConflict( write.label ).then( ( choice ) => {
							if ( 'mine' === choice ) {
								return saveRef.current.save( write );
							}
							saver.forget( write.tab || '' );
							return null;
						} );
					}
					statusRef.current.fail(
						( error && error.message ) ||
							__(
								'The site did not answer. Check your connection.',
								'rooster-lms'
							)
					);
					throw error;
				}
			),
		[ saver, sync, model, openConflict ]
	);

	/**
	 * Undoes an entry (the top one by default).
	 *
	 * @param {Object} [entry] Entry.
	 * @return {Promise<Object|null>} The answer.
	 */
	const undo = useCallback(
		( entry ) => {
			const top = entry || saver.stack()[ saver.stack().length - 1 ];
			if ( ! top ) {
				return Promise.resolve( null );
			}
			return saver.undo( top ).then(
				( answer ) => {
					sync( answer );
					say( __( 'Undone.', 'rooster-lms' ) );
					return answer;
				},
				( error ) => {
					statusRef.current.fail( ( error && error.message ) || '' );
					return null;
				}
			);
		},
		[ saver, sync, say ]
	);
	saveRef.current = { save, undo };
	return {
		save,
		undo,
		top: stack[ stack.length - 1 ] || null,
		status,
		saver,
		say,
		conflict,
		toasts,
		closeToast,
	};
}
