/**
 * The standalone lesson editor (W2 cb1; COURSE-BUILDER-PLAN §5.1; lazy chunk course-builder-lesson-app):
 * `admin.php?page=rooster-lms-course&lesson=<unit>`, opened from the Lessons list. The course builder's lesson pane in
 * the builder's frame, with the same save queue, status, Undo (button, Ctrl+Z, toasts), Keep mine / Take theirs and
 * the language chip; no course tabs. The boot carries R272's answer (no request before the first paint).
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import {
	lazy,
	Suspense,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { CONFLICT, restPath } from './contract';
import { createSaver } from './saver';
import { SaveStatus, useSaveStatus } from './status';
import { Frame, LanguageChip, Skeleton, TopBar } from '../kit/frame';
import { Toasts, addToast } from '../kit/toast';
import { undoLabel } from '../kit/undo';
import { isTextField } from '../kit/keyboard';
import { Button } from '../kit/ui';

const LessonPane = lazy( () =>
	import( /* webpackChunkName: "course-builder-lesson" */ './lesson/pane' )
);
const Dialogs = lazy( () =>
	import( /* webpackChunkName: "course-builder-dialogs" */ './dialogs' )
);

/**
 * The app.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.boot    Boot (LessonPage::boot()).
 * @param {Function} [props.fetch] apiFetch (tests).
 * @return {Element} App.
 */
export default function LessonApp( { boot, fetch = apiFetch } ) {
	const [ lang, setLang ] = useState( boot.lang );
	const [ initial, setInitial ] = useState( boot.lesson );
	const [ toasts, setToasts ] = useState( [] );
	const [ stack, setStack ] = useState( [] );
	const [ dialog, setDialog ] = useState( null );
	const status = useSaveStatus();
	const langRef = useRef( lang );
	langRef.current = lang;
	const saver = useMemo( () => {
		const s = createSaver( { fetch, onState: status.update } );
		s.onStack( setStack );
		return s;
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one saver per mount.
	}, [] );
	const unitId = boot.lesson.unit.id;
	const toast = useCallback(
		( message, opts ) =>
			setToasts( ( list ) => addToast( list, message, opts ) ),
		[]
	);
	const say = useCallback( ( message ) => speak( message, 'polite' ), [] );
	const openDialog = useCallback(
		( name, props = {} ) =>
			new Promise( ( resolve ) =>
				setDialog( {
					name,
					props,
					close: ( result ) => {
						setDialog( null );
						resolve( result ?? null );
					},
				} )
			),
		[]
	);
	const save = useCallback(
		( write ) =>
			saver.save( write ).then(
				( { answer, entry } ) => {
					if ( entry && write.toast ) {
						toast(
							sprintf(
								/* translators: %s: what was done. */
								__( 'Saved: %s', 'rooster-lms' ),
								write.label
							),
							{ tone: 'success', entry }
						);
					}
					return answer;
				},
				( error ) => {
					if (
						error &&
						409 === error.status &&
						CONFLICT.stale === error.code
					) {
						status.settle();
						return openDialog( 'conflict', {
							label: write.label,
						} ).then( ( choice ) => {
							if ( 'mine' === choice ) {
								return save( {
									...write,
									rev:
										( error.data && error.data.rev ) ||
										write.rev,
								} );
							}
							saver.forget( '' );
							return null;
						} );
					}
					status.fail(
						( error && error.message ) ||
							__(
								'The site did not answer. Check your connection.',
								'rooster-lms'
							)
					);
					throw error;
				}
			),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- save calls itself for Keep mine.
		[ saver, toast, status, openDialog ]
	);
	const undo = useCallback(
		( entry ) => {
			const top = entry || stack[ stack.length - 1 ];
			if ( ! top ) {
				return Promise.resolve( null );
			}
			return saver.undo( top ).then(
				( answer ) => {
					say(
						sprintf(
							/* translators: %s: step name. */
							__( 'Undone: %s.', 'rooster-lms' ),
							top.label
						)
					);
					return answer;
				},
				( error ) =>
					toast( ( error && error.message ) || '', { tone: 'error' } )
			);
		},
		[ saver, stack, say, toast ]
	);
	const api = useMemo(
		() => ( {
			boot,
			course: null,
			lang,
			tab: 'lesson',
			data: () => null,
			load: () => Promise.resolve( null ),
			patchData: () => {},
			save,
			undo,
			toast,
			say,
			openDialog,
			picker: ( initial && initial.form && initial.form.picker ) || {},
			rest: ( path, opts = {} ) =>
				fetch( { ...opts, path: restPath( path, langRef.current ) } ),
		} ),
		[ boot, lang, save, undo, toast, say, openDialog, fetch, initial ]
	);
	const changeLang = ( code ) => {
		saver.forget( '' );
		setInitial( null );
		setLang( { ...lang, current: code } );
		const url = new URL( window.location.href );
		if ( code !== lang.default ) {
			url.searchParams.set( 'lang', code );
		} else {
			url.searchParams.delete( 'lang' );
		}
		window.history.replaceState( window.history.state, '', url.toString() );
	};
	useEffect( () => {
		const onKey = ( e ) => {
			if (
				isTextField( e.target ) ||
				( e.target && e.target.isContentEditable )
			) {
				return;
			}
			if (
				( e.ctrlKey || e.metaKey ) &&
				! e.shiftKey &&
				'z' === e.key.toLowerCase()
			) {
				e.preventDefault();
				undo();
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ undo ] );
	const top = stack[ stack.length - 1 ];
	return (
		<>
			<Frame
				className="rl-cb rl-cb--lesson"
				topbar={
					<TopBar
						tabs={
							boot.links && boot.links.lessons ? (
								<span className="rl-cb-backlinks">
									{ /* Owner 2026-10-22: back to each course it sits in (opened on it), then the list. */ }
									{ ( boot.links.courses || [] ).map(
										( c ) => (
											<a
												key={ c.url }
												className="rl-ob-link"
												href={ c.url }
											>
												{ sprintf(
													/* translators: %s: a course's title. */
													__( '← %s', 'rooster-lms' ),
													c.title
												) }
											</a>
										)
									) }
									<a
										className="rl-ob-link"
										href={ boot.links.lessons }
									>
										{ 'quizzes' === boot.links.list
											? __(
													'← All quizzes',
													'rooster-lms'
											  )
											: __(
													'← All lessons',
													'rooster-lms'
											  ) }
									</a>
								</span>
							) : null
						}
						tools={
							<>
								<SaveStatus
									view={ status.view }
									onRetry={ () => saver.retryNow() }
								/>
								<LanguageChip
									lang={ lang }
									onChange={ changeLang }
								/>
								{ /* Undo once there is a step to undo (FR7, as the board's Reset layout). */ }
								{ top && (
									<Button
										size="sm"
										variant="ghost"
										className="rl-cb-undo"
										title={ undoLabel( top ) + ' (Ctrl+Z)' }
										onClick={ () => undo() }
									>
										{ __( 'Undo', 'rooster-lms' ) }
									</Button>
								) }
							</>
						}
					/>
				}
			>
				<div className="rl-cb-panel">
					<Suspense fallback={ <Skeleton /> }>
						<LessonPane
							key={ lang.current }
							api={ api }
							unitId={ unitId }
							initial={ initial }
						/>
					</Suspense>
				</div>
			</Frame>
			<Toasts
				toasts={ toasts }
				top={ top }
				onUndo={ ( t ) => undo( t.entry ) }
				onClose={ ( id ) =>
					setToasts( ( list ) => list.filter( ( x ) => x.id !== id ) )
				}
			/>
			{ dialog && (
				<Suspense fallback={ null }>
					<Dialogs
						name={ dialog.name }
						props={ dialog.props }
						api={ api }
						onClose={ dialog.close }
					/>
				</Suspense>
			) }
		</>
	);
}
