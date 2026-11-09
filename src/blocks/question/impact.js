/**
 * The quiz editor's impact warning (M4B-PLAN 10; R59, R60), registered on quiz posts only: a document panel
 * "Learners' answers" listing what saving the edited content would do to each question and its earlier answers
 * (R59, sent 1.5 s after the last edit, the previous request aborted, and once more right before a manual save), and
 * after a manual save a snackbar for the questions that got a new version, with links to Regrade and, when earlier
 * attempts would pass or complete under the current rules, Re-evaluate (R60). It fills the rooster-lms/quiz-impact
 * store, which the question blocks read for their own notices, "Change type…" and Versions panel.
 *
 * The block editor's own stores are read by name (core/editor), so this module adds no dependency on the post
 * editor's script: the question block's editor script also loads in the site and widget editors.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner } from '@wordpress/components';
import { dispatch, select, subscribe, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import {
	canAnalyse,
	createImpactRunner,
	hasPending,
	impactSummary,
	savedSnackbar,
	translationText,
} from '../shared/impact-helpers';
import { STORE_NAME } from '../shared/impact-store';

const QUIZ = 'rooster_quiz';
const PLUGIN = 'rooster-lms-quiz-impact';
const ROUTES = '/rooster-lms/v1';
const PRE_SAVE_WAIT = 2500;

let runner = null;

/**
 * The post editor's store selectors, or null outside the post editor.
 *
 * @return {Object|null} Selectors.
 */
function postEditor() {
	try {
		const editor = select( 'core/editor' );
		return editor && editor.getCurrentPostId ? editor : null;
	} catch ( e ) {
		return null;
	}
}

/**
 * Reads R60 for the post into the store.
 *
 * @param {number} postId Quiz post.
 * @return {Promise<Object|null>} The answer, or null on failure.
 */
export function loadQuiz( postId ) {
	const store = dispatch( STORE_NAME );
	store.setQuizStatus( 'loading' );
	return apiFetch( {
		path: `${ ROUTES }/quiz-posts/${ postId }/questions`,
	} ).then(
		( data ) => {
			store.setQuiz( data );
			return data;
		},
		() => {
			store.setQuizStatus( 'error' );
			return null;
		}
	);
}

/**
 * The R59 runner (one per page).
 *
 * @return {Object} createImpactRunner() runner.
 */
function impactRunner() {
	if ( runner === null ) {
		runner = createImpactRunner( {
			request: ( content, signal ) => {
				const editor = postEditor();
				const postId = editor ? editor.getCurrentPostId() : 0;
				return apiFetch( {
					path: `${ ROUTES }/quiz-posts/${ postId }/impact`,
					method: 'POST',
					data: { content },
					signal,
				} );
			},
			onStart: () => dispatch( STORE_NAME ).setImpactStatus( 'loading' ),
			onResult: ( result ) => dispatch( STORE_NAME ).setImpact( result ),
			onError: () => dispatch( STORE_NAME ).setImpactStatus( 'error' ),
		} );
	}
	return runner;
}

/**
 * Before a manual save: the edited content's impact, at most PRE_SAVE_WAIT ms (the save never fails because of it).
 *
 * @param {Object} edits   The save's edits.
 * @param {Object} options The save's options (isAutosave, isPreview).
 * @return {Promise<Object>} The edits, unchanged.
 */
function beforeSave( edits, options ) {
	if (
		runner === null ||
		( options && ( options.isAutosave || options.isPreview ) )
	) {
		return edits;
	}
	return Promise.race( [
		runner.flush(),
		new Promise( ( resolve ) => setTimeout( resolve, PRE_SAVE_WAIT ) ),
	] ).then(
		() => edits,
		() => edits
	);
}

/**
 * After a manual save: R60 again (the versions the save wrote), a snackbar for questions that got a new version with
 * earlier answers, and the Versions panels read again when opened.
 *
 * @param {number} postId Quiz post.
 */
function afterSave( postId ) {
	const before = select( STORE_NAME ).getQuiz();
	dispatch( STORE_NAME ).forgetVersions();
	loadQuiz( postId ).then( ( after ) => {
		const snack = savedSnackbar( before, after );
		if ( ! snack ) {
			return;
		}
		const actions = [];
		if ( snack.regradeUrl ) {
			actions.push( {
				label: __( 'Regrade', 'rooster-lms' ),
				url: snack.regradeUrl,
			} );
		}
		if ( snack.reevaluateUrl ) {
			actions.push( {
				label: __( 'Re-evaluate', 'rooster-lms' ),
				url: snack.reevaluateUrl,
			} );
		}
		try {
			dispatch( 'core/notices' ).createNotice( 'info', snack.text, {
				id: 'rooster-lms-quiz-versions',
				type: 'snackbar',
				isDismissible: true,
				actions,
			} );
		} catch ( e ) {
			// No notices store: nothing to show.
		}
	} );
}

/**
 * The document panel component of the post editor, or null.
 *
 * @return {Function|null} Component.
 */
function documentPanel() {
	const wp = typeof window !== 'undefined' ? window.wp || {} : {};
	if ( wp.editor && wp.editor.PluginDocumentSettingPanel ) {
		return wp.editor.PluginDocumentSettingPanel;
	}
	if ( wp.editPost && wp.editPost.PluginDocumentSettingPanel ) {
		return wp.editPost.PluginDocumentSettingPanel;
	}
	return null;
}

/**
 * The plugin: watches the edited content and the saves, and renders the "Learners' answers" panel.
 */
function QuizImpact() {
	const editorState = useSelect( ( sel ) => {
		let editor = null;
		try {
			editor = sel( 'core/editor' );
		} catch ( e ) {
			editor = null;
		}
		if ( ! editor || ! editor.getCurrentPostId ) {
			return null;
		}
		return {
			postId: editor.getCurrentPostId(),
			content: editor.getEditedPostContent(),
			dirty: editor.isEditedPostDirty(),
			saving: editor.isSavingPost(),
			autosaving: editor.isAutosavingPost(),
			succeeded: editor.didPostSaveRequestSucceed(),
		};
	}, [] );
	const { impact, impactStatus, quiz } = useSelect( ( sel ) => {
		const s = sel( STORE_NAME );
		return {
			impact: s.getImpact(),
			impactStatus: s.getImpactStatus(),
			quiz: s.getQuiz(),
		};
	}, [] );
	const postId = editorState ? editorState.postId : 0;
	const content = editorState ? editorState.content : '';
	const dirty = editorState ? editorState.dirty : false;
	const saving = editorState ? editorState.saving : false;
	const autosaving = editorState ? editorState.autosaving : false;
	const succeeded = editorState ? editorState.succeeded : false;
	const manualSave = useRef( false );

	// The saved quiz (R60) once per post.
	useEffect( () => {
		if ( postId > 0 ) {
			loadQuiz( postId );
		}
	}, [ postId ] );

	// The edited content's impact (R59), only while there are unsaved edits: the home post of a saved quiz, and a quiz
	// not saved yet (canAnalyse()).
	const analysable = canAnalyse( quiz, postId );
	useEffect( () => {
		const r = impactRunner();
		if ( ! analysable || ! dirty ) {
			r.reset();
			if ( select( STORE_NAME ).getImpact() !== null ) {
				dispatch( STORE_NAME ).setImpact( null );
			}
			return;
		}
		r.schedule( content );
	}, [ analysable, dirty, content ] );

	// A manual save: R60 again when it ends well.
	useEffect( () => {
		if ( saving && ! autosaving ) {
			manualSave.current = true;
			return;
		}
		if ( ! saving && manualSave.current ) {
			manualSave.current = false;
			if ( succeeded && postId > 0 ) {
				afterSave( postId );
			}
		}
	}, [ saving, autosaving, succeeded, postId ] );

	const Panel = documentPanel();
	if ( ! Panel || ! editorState ) {
		return null;
	}
	const summary = impactSummary( impact );
	// Another language's post: saved (R60), or not saved yet and joining a translated quiz (R59).
	const translation =
		( !! quiz && quiz.unit_id > 0 && quiz.is_home === false ) ||
		( !! impact && impact.status === 'translation' );
	// A quiz not saved yet versions nothing: only the blocks its first save would skip are worth a line.
	const unsaved = !! impact && impact.status === 'new';
	return (
		<Panel
			name="rooster-lms-learners-answers"
			title={ __( 'Learners’ answers', 'rooster-lms' ) }
			className="rooster-lms-impact-panel"
		>
			{ translation && <p>{ translationText() }</p> }
			{ ! translation && (
				<p className="rooster-lms-impact-panel__rule">
					{ __(
						'A question gets a new version when its answer key, type, points or options change. Wording and order changes never do. Saving re-aligns the earlier answers to the new version; answers that cannot be mapped and answers staff corrected by hand keep their grades.',
						'rooster-lms'
					) }
				</p>
			) }
			{ impactStatus === 'loading' && (
				<p className="rooster-lms-impact-panel__loading">
					<Spinner />
					{ __(
						'Checking what saving would change…',
						'rooster-lms'
					) }
				</p>
			) }
			{ impactStatus === 'error' && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'What saving would change could not be checked. You can still save: the Regrade screen then shows what was re-aligned.',
						'rooster-lms'
					) }
				</Notice>
			) }
			{ ! translation &&
				! unsaved &&
				dirty &&
				impact &&
				summary.lines.length === 0 &&
				impactStatus !== 'loading' && (
					<p>
						{ __(
							'Saving now creates no new version.',
							'rooster-lms'
						) }
					</p>
				) }
			{ summary.lines
				.filter( ( line ) => line.kind !== 'translation' )
				.map( ( line, i ) => (
					<Notice
						key={ `${ line.kind }-${ line.uuid }-${ i }` }
						status={ line.kind === 'problem' ? 'error' : 'warning' }
						isDismissible={ false }
						className={ `rooster-lms-impact-panel__line is-${ line.kind }` }
					>
						{ line.text }
					</Notice>
				) ) }
			{ quiz && hasPending( quiz.pending ) && quiz.reevaluate_url && (
				<p className="rooster-lms-impact-panel__pending">
					{ __(
						'Some earlier attempts would pass or complete under the current quiz rules; they keep their results until you re-evaluate.',
						'rooster-lms'
					) }{ ' ' }
					<Button variant="link" href={ quiz.reevaluate_url }>
						{ __( 'Re-evaluate…', 'rooster-lms' ) }
					</Button>
				</p>
			) }
		</Panel>
	);
}

let registered = false;

/**
 * Registers the plugin and the pre-save check once the post type is known, on quiz posts only.
 *
 * @return {boolean} Whether the post type was known (nothing more to wait for).
 */
function maybeRegister() {
	if ( registered ) {
		return true;
	}
	let type = null;
	if ( typeof window !== 'undefined' && typeof window.typenow === 'string' ) {
		type = window.typenow;
	} else {
		const editor = postEditor();
		type = editor ? editor.getCurrentPostType() : null;
	}
	if ( ! type ) {
		return false;
	}
	registered = true;
	if ( type === QUIZ ) {
		registerPlugin( PLUGIN, { render: QuizImpact } );
		addFilter(
			'editor.preSavePost',
			'rooster-lms/quiz-impact',
			beforeSave
		);
	}
	return true;
}

/**
 * Starts: registers now when the post type is known, else as soon as the editor knows it.
 */
export function startQuizImpact() {
	if ( maybeRegister() ) {
		return;
	}
	const unsubscribe = subscribe( () => {
		if ( maybeRegister() ) {
			unsubscribe();
		}
	} );
}
