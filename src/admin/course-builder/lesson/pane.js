/**
 * The lesson editor (W2 cb1; COURSE-BUILDER-PLAN §5.1; lazy chunk course-builder-lesson): the right pane of the
 * Curriculum tab, and the standalone editor (`…&lesson=<unit>`). Top: the kind chip, the title (saved as you type,
 * R276), the language shown, the status and "Edit content" (the block editor; CB-4 frames it later). Tabs:
 *
 * - Lesson: duration (R225), preview and optional (R277, in a course), short description (R276), then the kind's
 *   own form (lazy chunks course-builder-kind-<media|live|quiz|assignment>; add-on kinds through the `lessonKinds`
 *   filter's `load`);
 * - Files: the lesson's materials (R279–R281; the media library or a link; the one attachment rule);
 * - Q&A: the lesson's questions with the moderation actions (MA track K's R230 / R233).
 *
 * Every field saves itself with Undo; a stale `rev` asks Keep mine / Take theirs (the shell); Take theirs reloads the
 * pane.
 */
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
import { lessonKinds, ROUTES } from '../contract';
import { KindIcon } from '../curriculum/outline';
import { createRevTracker } from '../curriculum/revs';
import { TextInput, ToggleField } from '../../kit/fields';
import { RichTextField } from '../../kit/rich-text';
import { DurationField } from '../../kit/duration';
import { Skeleton, Tabs } from '../../kit/frame';
import { SelectField } from '../../kit/select-field';
import { Button, Notice } from '../../kit/ui';
import { kindLabels, writeField } from './common';
import { FilesPanel } from './files';
import { QaPanel } from './qa';
import { chromeUi, kitClass, KitIcon } from '../../kit/chrome-kit';
import { LessonContent } from './content'; // Owner 2026-10-20: the lesson's text.
import { contentEditor } from '../portal'; // W2 cb5.
import { paneUrl, takePaneLink } from '../deep-link'; // W2 DSQ.

/** Owner 2026-10-20: a quiz's questions (lazy chunk course-builder-questions). */
const QuestionsPart = lazy( () =>
	import( /* webpackChunkName: "course-builder-questions" */ './questions' )
);

/** The kinds' forms (lazy chunks). */
export const KIND_FORMS = {
	video: () =>
		import( /* webpackChunkName: "course-builder-kind-media" */ './media' ),
	audio: () =>
		import( /* webpackChunkName: "course-builder-kind-media" */ './media' ),
	pdf: () =>
		import( /* webpackChunkName: "course-builder-kind-media" */ './media' ),
	live: () =>
		import( /* webpackChunkName: "course-builder-kind-live" */ './live' ),
	stream: () =>
		import( /* webpackChunkName: "course-builder-kind-live" */ './live' ),
	quiz: () =>
		import( /* webpackChunkName: "course-builder-kind-quiz" */ './quiz' ),
	assignment: () =>
		import(
			/* webpackChunkName: "course-builder-kind-assignment" */ './assignment'
		),
	// QT S4a: the interactive content (H5P) form with the embedded editor.
	h5p: () =>
		import( /* webpackChunkName: "course-builder-kind-h5p" */ './h5p' ),
};

const forms = {};

/**
 * The lazy form of a kind (memoised per kind).
 *
 * @param {string}   kind Kind.
 * @param {Function} load Loader.
 * @return {Object} Lazy component.
 */
function formOf( kind, load ) {
	if ( ! forms[ kind ] ) {
		forms[ kind ] = lazy( load );
	}
	return forms[ kind ];
}

/**
 * The pane.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.api        CourseBuilderApi (or the standalone editor's).
 * @param {number}   props.unitId     Unit.
 * @param {Object}   [props.item]     The course's item (flags) when opened in a course.
 * @param {Object}   [props.initial]  R272's answer already loaded (the standalone boot).
 * @param {string}   [props.provider] The provider picked for a new live lesson.
 * @param {boolean}  [props.fresh]    Just created: the title gets the focus.
 * @param {Function} [props.onFlag]   ( item, patch ) the Curriculum tab's flag write.
 * @param {Function} [props.onLesson] ( unitId, patch ) what the outline shows changed.
 * @param {Function} [props.onClose]  () close the pane.
 * @return {Element} Pane.
 */
export default function LessonPane( {
	api,
	unitId,
	item,
	initial,
	provider = '',
	fresh = false,
	onFlag,
	onLesson = () => {},
	onClose,
} ) {
	const [ pane, setPane ] = useState( initial || null );
	const [ error, setError ] = useState( '' );
	// W2 DSQ: the first pane of a page load opens the part a documentation link asks for (?pane=files|qa).
	const asked = useRef(
		'undefined' !== typeof window
			? takePaneLink( window.location.href )
			: ''
	);
	const [ tab, setTab ] = useState( () => asked.current || 'lesson' );
	// Owner 2026-10-20: a quiz opens on its questions once its header is read (a link's part wins).
	const quizOpened = useRef( false );
	useEffect( () => {
		if (
			! quizOpened.current &&
			pane &&
			pane.unit &&
			'quiz' === pane.unit.type
		) {
			quizOpened.current = true;
			if ( ! asked.current ) {
				setTab( 'questions' );
			}
		}
	}, [ pane ] );
	// W2 DSQ: the part shown is in the URL while the pane is open (a reload or a shared link opens it again).
	useEffect( () => {
		if ( 'undefined' === typeof window ) {
			return undefined;
		}
		window.history.replaceState(
			window.history.state,
			'',
			paneUrl( window.location.href, tab )
		);
		return () =>
			window.history.replaceState(
				window.history.state,
				'',
				paneUrl( window.location.href, '' )
			);
	}, [ tab ] );
	const tracker = useRef( null );
	if ( ! tracker.current ) {
		tracker.current = createRevTracker();
	}
	const titleRef = useRef( null );
	const labels = useMemo( () => kindLabels(), [] );

	const load = useCallback( () => {
		setError( '' );
		return api.rest( ROUTES.R272( unitId ) ).then(
			( answer ) => {
				tracker.current.forget( 'header' );
				setPane( answer );
				return answer;
			},
			( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The lesson did not load.', 'rooster-lms' )
				)
		);
	}, [ api, unitId ] );

	useEffect( () => {
		if ( ! initial ) {
			load();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per unit.
	}, [ unitId ] );

	useEffect( () => {
		if ( pane ) {
			tracker.current.seen( 'header', pane.unit.rev );
		}
	}, [ pane ] );

	// A new lesson: the title is ready to type into.
	useEffect( () => {
		if ( pane && fresh && titleRef.current ) {
			const input = titleRef.current.querySelector( 'input' );
			if ( input ) {
				input.focus();
				input.select();
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- on load.
	}, [ pane && pane.unit.id ] );

	const patch = useCallback(
		( fn ) => setPane( ( p ) => ( p ? fn( p ) : p ) ),
		[]
	);
	const setUnit = ( fields ) =>
		patch( ( p ) => ( { ...p, unit: { ...p.unit, ...fields } } ) );
	const setForm = ( fields ) =>
		patch( ( p ) => ( { ...p, form: { ...p.form, ...fields } } ) );
	// Owner 2026-10-22: the Questions badge from the questions part (adds and deletes there).
	const countQuestions = useCallback(
		( n ) =>
			patch( ( p ) =>
				p.form.quiz && p.form.quiz.questions === n
					? p
					: {
							...p,
							form: {
								...p.form,
								quiz: {
									...( p.form.quiz || {} ),
									questions: n,
								},
							},
					  }
			),
		[ patch ]
	);

	if ( error && ! pane ) {
		return (
			<Notice tone="warning">
				{ error }{ ' ' }
				<button type="button" className="rl-ob-link" onClick={ load }>
					{ __( 'Try again', 'rooster-lms' ) }
				</button>
			</Notice>
		);
	}
	if ( ! pane ) {
		return <Skeleton />;
	}

	const unit = pane.unit;
	const editor = contentEditor( api.boot, unit.post_id, unit.edit_url ); // W2 cb5.
	const lang = api.lang;
	const other = lang.current !== lang.default;
	const textReadOnly = other && ! unit.translated;
	const header = ( field, value, label ) => {
		const old = unit[ field ];
		setUnit( { [ field ]: value } );
		if ( 'title' === field ) {
			onLesson( unit.id, { title: value } );
		}
		if ( 'status' === field ) {
			onLesson( unit.id, { published: 'publish' === value } );
		}
		return writeField( api, {
			label,
			method: 'PATCH',
			path: ROUTES.R276( unit.id ),
			data: { [ field ]: value },
			undoData: { [ field ]: old },
			coalesce:
				'title' === field || 'excerpt' === field
					? 'lp-' + field + unit.id
					: '',
			tracker: tracker.current,
			revKey: 'header',
			reload: load,
			apply: ( a ) => a && setUnit( { status: a.status, rev: a.rev } ),
			show: ( a, back ) => {
				if ( back ) {
					setUnit(
						a && a.title !== undefined
							? {
									title: a.title,
									excerpt: a.excerpt,
									status: a.status,
							  }
							: { [ field ]: old }
					);
					if ( 'title' === field ) {
						onLesson( unit.id, {
							title: a && a.title !== undefined ? a.title : old,
						} );
					}
				}
			},
		} );
	};
	const duration = ( seconds ) => {
		const old = pane.form.duration_sec;
		setForm( { duration_sec: seconds } );
		onLesson( unit.id, { duration_sec: seconds } );
		return writeField( api, {
			label: __( 'Change the duration', 'rooster-lms' ),
			method: 'PATCH',
			path: ROUTES.R225( unit.id ),
			data: { duration_sec: seconds || 0 },
			undoData: { duration_sec: old || 0 },
			show: ( a, back ) => {
				if ( back ) {
					setForm( { duration_sec: old } );
					onLesson( unit.id, { duration_sec: old } );
				}
			},
		} );
	};

	const changeKind = ( kind ) => {
		const old = unit.kind;
		const show = ( k ) => {
			setUnit( { kind: k } );
			onLesson( unit.id, { kind: k, lesson_kind: k } );
		};
		show( kind );
		return writeField( api, {
			label: sprintf(
				/* translators: %s: lesson type ("Video"). */
				__( 'Make it a %s lesson', 'rooster-lms' ),
				( labels[ kind ] || kind ).toLowerCase()
			),
			method: 'PATCH',
			path: ROUTES.R225( unit.id ),
			data: { lesson_kind: kind },
			undoData: { lesson_kind: old },
			toast: true,
			show: ( a, back ) => back && show( old ),
		} );
	};

	const kinds = lessonKinds( api );
	const def = kinds.find( ( k ) => k.key === unit.kind );
	const load2 = ( def && def.load ) || KIND_FORMS[ unit.kind ];
	const Form = load2 ? formOf( unit.kind, load2 ) : null;
	const formProps = {
		api,
		pane,
		unit,
		setPane: patch,
		setForm,
		reload: load,
		provider,
		onLesson,
		tracker: tracker.current,
		readOnly: other,
	};
	const quiz = 'quiz' === unit.type;
	const tabs = [
		// Owner 2026-10-20: a quiz opens on its questions (the list of the questions designer).
		...( quiz
			? [
					{
						key: 'questions',
						label: __( 'Questions', 'rooster-lms' ),
						badge:
							( pane.form.quiz && pane.form.quiz.questions ) ||
							'',
					},
			  ]
			: [] ),
		{
			key: 'lesson',
			label: quiz
				? __( 'Settings', 'rooster-lms' )
				: __( 'Lesson', 'rooster-lms' ),
		},
		{
			key: 'files',
			label: __( 'Files', 'rooster-lms' ),
			badge: pane.files.items.length || '',
		},
		{
			key: 'qa',
			label: __( 'Questions and answers', 'rooster-lms' ),
			badge: ( pane.qa.counts && pane.qa.counts.pending ) || '',
		},
	];

	return (
		<div className="rl-cb-lesson" data-kind={ unit.kind }>
			<div className="rl-cb-lesson__head">
				{ /* The kind, the language and the status: the kit's badge, one size (the owner, 26 Oct 2026). */ }
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--lg rooster-lms-badge--secondary'
					) }
				>
					<KindIcon kind={ unit.kind } small />
					{ labels[ unit.kind ] || unit.kind }
				</span>
				{ other && (
					<span
						className={
							chromeUi()
								? kitClass(
										'rooster-lms-badge rooster-lms-badge--primary'
								  )
								: 'rl-kit-chip is-translating'
						}
						title={ __( 'The language shown', 'rooster-lms' ) }
					>
						{ String( lang.current ).toUpperCase() }
					</span>
				) }
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--lg ' +
							( 'publish' === unit.status
								? 'rooster-lms-badge--success'
								: 'rooster-lms-badge--warning' )
					) }
				>
					{ 'publish' === unit.status
						? __( 'Published', 'rooster-lms' )
						: __( 'Draft', 'rooster-lms' ) }
				</span>
				<span className="rl-cb-lesson__actions">
					{ 'publish' !== unit.status && ! textReadOnly && (
						<Button
							size="sm"
							variant="outline"
							onClick={ () =>
								header(
									'status',
									'publish',
									unit.can_publish
										? __(
												'Publish the lesson',
												'rooster-lms'
										  )
										: __(
												'Send the lesson for review',
												'rooster-lms'
										  )
								).catch( () => {} )
							}
						>
							{ unit.can_publish
								? __( 'Publish', 'rooster-lms' )
								: __( 'Submit for review', 'rooster-lms' ) }
						</Button>
					) }
					{ /* W2 cb5: CB-4 HOOK — the portal's body editor (portal.js contentEditor), else the block editor link. */ }
					{ editor && 'portal' === editor.kind && (
						<Button
							size="sm"
							variant="outline"
							disabled={ textReadOnly }
							aria-describedby={
								textReadOnly
									? 'rl-cb-langnote-' + unit.id
									: undefined
							}
							onClick={ () => editor.open() }
						>
							{ __( 'Edit content', 'rooster-lms' ) }
						</Button>
					) }
					{ editor && 'link' === editor.kind && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ editor.href }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'Edit content', 'rooster-lms' ) }
						</a>
					) }
					{ unit.elementor && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ unit.elementor }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'Edit with Elementor', 'rooster-lms' ) }
						</a>
					) }
					{ unit.view_url && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ unit.view_url }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'View', 'rooster-lms' ) }
						</a>
					) }
					{ onClose && (
						<button
							type="button"
							className={
								chromeUi()
									? kitClass(
											'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cb-lesson__close',
											{ iconOnly: true }
									  )
									: 'rl-obp-dialog__close'
							}
							aria-label={ __(
								'Close the lesson',
								'rooster-lms'
							) }
							onClick={ onClose }
						>
							{ chromeUi() ? (
								<KitIcon name="x" size={ 16 } />
							) : (
								<span aria-hidden="true">×</span>
							) }
						</button>
					) }
				</span>
			</div>
			<div className="rl-cb-lesson__title" ref={ titleRef }>
				<TextInput
					name="title"
					label={ __( 'Title', 'rooster-lms' ) }
					value={ unit.title }
					maxLength={ 200 }
					required
					lang={ lang }
					translatable={ unit.translated }
					readOnly={ textReadOnly }
					onCommit={ ( v ) =>
						header(
							'title',
							v,
							__( 'Rename the lesson', 'rooster-lms' )
						)
					}
				/>
			</div>
			{ textReadOnly && (
				<p
					className="rl-cb-langnote"
					id={ 'rl-cb-langnote-' + unit.id }
				>
					{ __(
						'This lesson has no translation in this language yet: create it with your translation plugin, then edit its title here.',
						'rooster-lms'
					) }
				</p>
			) }
			<Tabs
				items={ tabs }
				current={ tab }
				onSelect={ setTab }
				idBase={ 'rl-cb-lp' + unit.id }
				label={ __( 'Designer: lesson', 'rooster-lms' ) }
			/>
			<div
				role="tabpanel"
				id={ 'rl-cb-lp' + unit.id + '-panel-' + tab }
				aria-labelledby={ 'rl-cb-lp' + unit.id + '-tab-' + tab }
				className="rl-cb-lesson__panel"
			>
				{ 'lesson' === tab && (
					<>
						{ 'lesson' === unit.type && ! pane.form.media && (
							<SelectField
								name="kind"
								label={ __( 'Lesson type', 'rooster-lms' ) }
								options={ [
									'text',
									'video',
									'audio',
									'pdf',
								].map( ( k ) => ( {
									value: k,
									label: labels[ k ],
								} ) ) }
								value={ unit.kind }
								lang={ lang }
								readOnly={ other }
								onCommit={ changeKind }
							/>
						) }
						<DurationField
							name="duration"
							label={ __( 'Duration', 'rooster-lms' ) }
							help={
								pane.form.duration_label
									? sprintf(
											/* translators: %s: the duration text imported ("about an hour"). */
											__( 'Shown as: %s', 'rooster-lms' ),
											pane.form.duration_label
									  )
									: ''
							}
							value={ pane.form.duration_sec }
							lang={ lang }
							onCommit={ duration }
						/>
						{ item && onFlag && (
							<>
								<ToggleField
									name="preview"
									label={ __(
										'Free preview',
										'rooster-lms'
									) }
									text={ __(
										'Visitors may open this lesson without enrolling',
										'rooster-lms'
									) }
									checked={ !! item.preview }
									lang={ lang }
									onCommit={ ( v ) =>
										onFlag( item, { preview: v } )
									}
								/>
								<ToggleField
									name="required"
									label={ __( 'Required', 'rooster-lms' ) }
									text={ __(
										'Counts for completing the course',
										'rooster-lms'
									) }
									checked={ !! item.required }
									lang={ lang }
									onCommit={ ( v ) =>
										onFlag( item, { required: v } )
									}
								/>
							</>
						) }
						<RichTextField
							name="excerpt"
							label={ __( 'Short description', 'rooster-lms' ) }
							help={ __(
								'Shown in the curriculum and on the course page.',
								'rooster-lms'
							) }
							value={ unit.excerpt || '' }
							minRows={ 5 }
							lang={ lang }
							translatable={ unit.translated }
							readOnly={ textReadOnly }
							onCommit={ ( v ) =>
								header(
									'excerpt',
									v,
									__(
										'Change the short description',
										'rooster-lms'
									)
								)
							}
						/>
						{ 'lesson' === unit.type && (
							<LessonContent
								api={ api }
								unit={ unit }
								editor={ editor }
								readOnly={ textReadOnly }
							/>
						) }
						{ Form ? (
							<Suspense fallback={ <Skeleton lines={ 3 } /> }>
								<Form { ...formProps } />
							</Suspense>
						) : null }
						{ ! Form && def && ! def.active && (
							<Notice tone="info">
								{ 'pro' === def.tier
									? __(
											'This kind of lesson needs Rooster LMS Pro.',
											'rooster-lms'
									  )
									: __(
											'This kind of lesson needs its add-on.',
											'rooster-lms'
									  ) }
							</Notice>
						) }
					</>
				) }
				{ 'files' === tab && (
					<FilesPanel
						api={ api }
						unit={ unit }
						files={ pane.files }
						media={
							( api.boot.media && api.boot.media.types ) || []
						}
						readOnly={ false }
						setFiles={ ( fn ) =>
							patch( ( p ) => ( { ...p, files: fn( p.files ) } ) )
						}
						reload={ load }
					/>
				) }
				{ 'qa' === tab && (
					<QaPanel api={ api } unit={ unit } qa={ pane.qa } />
				) }
				{ 'questions' === tab && quiz && (
					<Suspense fallback={ <Skeleton lines={ 4 } /> }>
						<QuestionsPart
							api={ api }
							unit={ unit }
							onCount={ countQuestions }
						/>
					</Suspense>
				) }
			</div>
		</div>
	);
}
