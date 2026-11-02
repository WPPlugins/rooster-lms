/**
 * The questions page's two views (owner 2026-10-20: "the UI we compete with" — MasterStudy's quiz editor — is the
 * default): the List (list.js: one line per question, opened inline, answers edited in place) and the Table (the tree
 * table with the editor beside it, app.js). One saver serves both (page-saver.js: one Undo stack, the save status,
 * Keep mine / Take theirs, the toasts); the table follows the list's writes (glue.sync()) and the list follows the
 * model. The List / Table switch (server markup, data-rl-qd-view) is remembered per user (ui_prefs questions_view).
 */
import {
	Suspense,
	createPortal,
	lazy,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SaveStatus } from '../course-builder/status';
import { Toasts } from '../kit/toast';
import { Button, Notice } from '../kit/ui';
import { undoLabel } from '../kit/undo';
import App from './app';
import { QuestionList } from './list';
import { Conflict, usePageSaver } from './page-saver';
import { createQuestionWrites } from './writes';
import { DrawList, createDraws } from './draws';

// AQ T3: the depth table is its own chunk (the course builder's questions chunk keeps its 30 KB budget).
const SkillDepth = lazy( () =>
	import( /* webpackChunkName: "questions-skill-depth" */ './skill-depth' )
);

/** The views. */
export const VIEWS = Object.freeze( [ 'list', 'table' ] );

/**
 * The list view: the save status and Undo over the list.
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.boot   The boot.
 * @param {Object}   props.model  The model.
 * @param {Object}   props.saving usePageSaver().
 * @param {Function} props.fetch  apiFetch (the banks' list).
 * @return {Element} View.
 */
export function ListView( { boot, model, saving, fetch } ) {
	const register = useRef( null );
	const { save, undo, top, status, saver, say } = saving;
	const saveRef = useRef( save );
	saveRef.current = save;
	const writes = useMemo(
		() =>
			createQuestionWrites( {
				unit: boot.unit,
				model,
				save: ( write ) => saveRef.current( write ),
				opened: ( uuid ) =>
					register.current && register.current.open( uuid ),
				// QT S11: the interactive (H5P) types' catalogue (the list's "Interactive (H5P)…").
				get: ( path ) => fetch( { path } ),
			} ),
		[ boot.unit, model, fetch ]
	);
	// Owner 2026-10-20 (QD item 5): the quiz's bank draws, after its questions.
	const draws = useMemo(
		() =>
			createDraws( {
				unit: boot.unit,
				initial: boot.draws || [],
				save: ( write ) => saveRef.current( write ),
				get: ( path ) => fetch( { path } ),
			} ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one store per page.
		[ boot.unit ]
	);
	const drawing = ! ( model.quiz() || {} ).bank;
	// Owner 2026-10-20: a question just added from the Quizzes list: the caret in its text, and its Undo here.
	const [ added, setAdded ] = useState( () =>
		boot.added && model.get( boot.added ) ? String( boot.added ) : ''
	);
	useEffect( () => {
		if ( added ) {
			setTimeout(
				() => register.current && register.current.edit( added ),
				0
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, on arrival.
	}, [] );
	// Ctrl/⌘+Z outside text fields undoes (as in the editor).
	const onKeyDown = ( e ) => {
		if (
			'z' === String( e.key ).toLowerCase() &&
			( e.ctrlKey || e.metaKey ) &&
			! e.shiftKey &&
			! /^(INPUT|TEXTAREA|SELECT)$/.test( e.target.tagName ) &&
			! e.target.isContentEditable
		) {
			e.preventDefault();
			undo();
		}
	};
	return (
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- the view's Ctrl+Z.
		<div className="rl-qd-listview" onKeyDown={ onKeyDown }>
			{ added && model.get( added ) && (
				<Notice tone="success" className="rl-qd-added">
					{ __( 'Question added.', 'rooster-lms' ) }{ ' ' }
					<Button
						size="sm"
						variant="ghost"
						onClick={ () => {
							const uuid = added;
							setAdded( '' );
							writes.remove( uuid );
						} }
					>
						{ __( 'Undo', 'rooster-lms' ) }
					</Button>
				</Notice>
			) }
			<div className="rl-qd-listview__bar">
				<SaveStatus
					view={ status.view }
					onRetry={ () => saver.retryNow() }
				/>
				{ /* Undo once there is a step to undo (the library's FR7: no control disabled without saying why). */ }
				{ top && (
					<Button
						size="sm"
						variant="ghost"
						onClick={ () => undo() }
						title={ undoLabel( top ) }
					>
						{ __( 'Undo', 'rooster-lms' ) }
					</Button>
				) }
			</div>
			<QuestionList
				model={ model }
				writes={ writes }
				boot={ { media: !! boot.media } }
				lang={ boot.lang }
				say={ say }
				register={ register }
				initial={ boot.open || '' }
				onAddDraw={ drawing ? () => draws.addDraft() : undefined }
				after={
					<>
						{ drawing && (
							<DrawList store={ draws } model={ model } />
						) }
						{ /* AQ T3 (plan §4.7): the difficulty mix and depth per skill of the quiz's or bank's own questions. */ }
						<Suspense fallback={ null }>
							<SkillDepth unit={ boot.unit } fetch={ fetch } />
						</Suspense>
					</>
				}
			/>
		</div>
	);
}

/**
 * The page: the table's editor (in its card), the list (in the questions card, a portal), one saver, its conflict
 * dialog and toasts.
 *
 * @param {Object}      props            Props.
 * @param {Object}      props.boot       The boot.
 * @param {Object}      props.model      The model.
 * @param {Object}      props.glue       The table glue.
 * @param {Element}     [props.listHost] Where the list goes.
 * @param {Function}    props.fetch      apiFetch.
 * @param {Object|null} [props.portal]   Where the dialog and toasts go (document.body).
 * @return {Element} Page.
 */
export default function Page( { boot, model, glue, listHost, fetch, portal } ) {
	const saving = usePageSaver( { fetch, model, glue } );
	const layer = portal || document.body;
	return (
		<>
			<App
				boot={ boot }
				model={ model }
				glue={ glue }
				saving={ saving }
			/>
			{ listHost &&
				createPortal(
					<ListView
						boot={ boot }
						model={ model }
						saving={ saving }
						fetch={ fetch }
					/>,
					listHost
				) }
			{ createPortal(
				<>
					{ saving.conflict && (
						<Conflict
							label={ saving.conflict.label }
							onClose={ saving.conflict.close }
						/>
					) }
					<Toasts
						toasts={ saving.toasts }
						top={ saving.top }
						onUndo={ ( toast ) => saving.undo( toast.entry ) }
						onClose={ saving.closeToast }
					/>
				</>,
				layer
			) }
		</>
	);
}

/**
 * Wires the List / Table switch of the page: shows one view, remembers the choice (POST /admin/ui-prefs
 * questions_view), and gives the list's first row or the table the focus after a switch.
 *
 * @param {Element}  host            The page root ([data-rl-qd]).
 * @param {Object}   options         Options.
 * @param {string}   options.view    The view at first ('list' | 'table').
 * @param {Function} options.fetch   apiFetch.
 * @param {string}   [options.prefs] The ui-prefs route path.
 * @return {Function} ( view ) shows a view.
 */
export function wireViews( host, { view, fetch, prefs } ) {
	const buttons = Array.from( host.querySelectorAll( '[data-rl-qd-view]' ) );
	let current = VIEWS.includes( view ) ? view : 'list';
	const show = ( next, remember ) => {
		if ( ! VIEWS.includes( next ) ) {
			return;
		}
		current = next;
		VIEWS.forEach( ( v ) =>
			host.classList.toggle( 'is-view-' + v, v === next )
		);
		host.querySelectorAll( '[data-rl-qd-part]' ).forEach( ( el ) => {
			el.hidden = el.getAttribute( 'data-rl-qd-part' ) !== next;
		} );
		buttons.forEach( ( b ) =>
			b.setAttribute(
				'aria-pressed',
				b.getAttribute( 'data-rl-qd-view' ) === next ? 'true' : 'false'
			)
		);
		if ( remember && prefs && fetch ) {
			Promise.resolve(
				fetch( {
					path: prefs,
					method: 'POST',
					data: { key: 'questions_view', value: next },
				} )
			).catch( () => {} );
		}
	};
	buttons.forEach( ( b ) =>
		b.addEventListener( 'click', () => {
			const next = b.getAttribute( 'data-rl-qd-view' );
			if ( next !== current ) {
				show( next, true );
			}
		} )
	);
	show( current, false );
	return ( next ) => show( next, true );
}
