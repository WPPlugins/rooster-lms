/**
 * The course builder's contract (W2 cb0; design/COURSE-BUILDER-PLAN.md §4–§6, §9 CB-0): the boot shape, the tab
 * reads, the write steps, the routes R270–R279, and the slots (wp.hooks filters) through which CB-1…6, Pro and the
 * add-ons extend the builder without touching the shell: tabs, settings sections, lesson kinds, type-picker cards
 * and publish checks. PHP side: includes/CourseBuilder (Boot, Tabs, Rev, PublishChecks, Access, Rest\
 * CourseBuilderController). Changing a shape here is an API change: bump COURSE_BUILDER_API and Boot::API together.
 *
 * Exports: constants (COURSE_BUILDER_API, HOOK_NAMESPACE, FILTERS, EVENTS, TABS, TAB_ALIASES, SETTINGS_SECTIONS,
 * LESSON_KINDS, ROUTES, SAVE_STATES, CONFLICT), the JSDoc types below, and helpers (tabsFor, canonicalTab, sectionsFor,
 * lessonKinds, pickerCards, clientChecks, restPath, CourseBuilderContext, exposeGlobal).
 */
import { createContext } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { newOpKey } from '../kit/ids';

/** The builder's public API version (= PHP CourseBuilder\Boot::API). */
export const COURSE_BUILDER_API = 1;

/** The wp.hooks namespace prefix of the builder's filters and actions. */
export const HOOK_NAMESPACE = 'rooster_lms.courseBuilder';

/**
 * Filters (wp.hooks.addFilter( name, namespace, callback )):
 * - tabs( tabs: TabDef[], boot ) → TabDef[]: add or reorder tabs (an add-on's tab also needs its key in PHP
 *   `rooster_lms_course_builder_tabs` and its data in `rooster_lms_course_builder_tab_data`).
 * - settingsSections( sections: SectionDef[], api ) → SectionDef[]: sections of the Settings side menu.
 * - lessonKinds( kinds: LessonKindDef[], api ) → LessonKindDef[]: lesson kinds (CB-1 renders their forms).
 * - pickerCards( cards: PickerCard[], api ) → PickerCard[]: the "Select lesson type" cards.
 * - publishChecks( failures: PublishCheck[], api ) → PublishCheck[]: client checks before R271.
 */
export const FILTERS = Object.freeze( {
	tabs: HOOK_NAMESPACE + '.tabs',
	settingsSections: HOOK_NAMESPACE + '.settingsSections',
	lessonKinds: HOOK_NAMESPACE + '.lessonKinds',
	pickerCards: HOOK_NAMESPACE + '.pickerCards',
	publishChecks: HOOK_NAMESPACE + '.publishChecks',
} );

/**
 * Actions (wp.hooks.doAction( name, … )): ready( api ), tabChanged( tab, api ), saved( answer, step ),
 * failed( error, step ), conflict( error, step ), undone( entry ), published( answer ), langChanged( code ).
 */
export const EVENTS = Object.freeze( {
	ready: HOOK_NAMESPACE + '.ready',
	tabChanged: HOOK_NAMESPACE + '.tabChanged',
	saved: HOOK_NAMESPACE + '.saved',
	failed: HOOK_NAMESPACE + '.failed',
	conflict: HOOK_NAMESPACE + '.conflict',
	undone: HOOK_NAMESPACE + '.undone',
	published: HOOK_NAMESPACE + '.published',
	langChanged: HOOK_NAMESPACE + '.langChanged',
	loaded: HOOK_NAMESPACE + '.loaded', // W2 review C-2: ( tab, TabAnswer, {course, lang} ) a tab's data was read.
} );

/** Free's tab keys in order (= PHP CourseBuilder\Tabs::FREE). W2 DSQ: "Drip" became "Sequencing". */
export const TABS = Object.freeze( [
	'curriculum',
	'sequencing',
	'settings',
	'pricing',
	'faq',
	'notice',
	'reviews',
	'qa',
] );

/** Old tab keys that still open their tab (= PHP Tabs::ALIASES): `tab=drip` opens Sequencing. */
export const TAB_ALIASES = Object.freeze( { drip: 'sequencing' } );

/**
 * A tab key as the builder knows it (an alias becomes its tab).
 *
 * @param {string} key Requested key.
 * @return {string} Key.
 */
export function canonicalTab( key ) {
	return TAB_ALIASES[ key ] || key;
}

/** The Settings side menu's free sections (= PHP Tabs::SETTINGS_SECTIONS). */
export const SETTINGS_SECTIONS = Object.freeze( [
	'main',
	'texts',
	'access',
	'prerequisites',
	'files',
	'certificate',
	'page',
	'staff',
	'links',
	'live',
] );

/** Free's lesson kinds (CB-1 adds their forms; SCORM is Pro's, the external tool LTI's: added through the filter). */
export const LESSON_KINDS = Object.freeze( [
	'text',
	'video',
	'audio',
	'pdf',
	'stream',
	'live',
	'quiz',
	'assignment',
	'h5p',
] );

/** Save states of the top bar (kit/saved.js createSaved()). */
export const SAVE_STATES = Object.freeze( [
	'idle',
	'saving',
	'saved',
	'offline',
	'error',
] );

/** Error codes the shell handles itself. */
export const CONFLICT = Object.freeze( {
	stale: 'rooster_lms_stale', // 409 data {rev, value?}: Keep mine / Take theirs (CB-D03).
	curriculumStale: 'rooster_lms_stale_curriculum', // R65 PUT's 409.
	publishChecks: 'rooster_lms_publish_checks', // R271's 422 data {checks}.
	notBuilt: 'rooster_lms_not_built', // 501 of a reserved route.
} );

/**
 * The builder's routes: number → path builder (R270–R281; W2 cb1 added R276–R281 and the entity routes it uses).
 */
export const ROUTES = Object.freeze( {
	R270: ( id, tab ) => '/rooster-lms/v1/courses/' + id + '/builder/' + tab,
	R271: ( id ) => '/rooster-lms/v1/courses/' + id + ':publish',
	R272: ( unit ) => '/rooster-lms/v1/units/' + unit + '/builder',
	R273: ( id ) => '/rooster-lms/v1/courses/' + id + '/units',
	R274: ( id ) => '/rooster-lms/v1/courses/' + id + '/items:add',
	R275: () => '/rooster-lms/v1/units:search',
	// W2 cb1: the lesson editor's writes.
	R276: ( unit ) => '/rooster-lms/v1/units/' + unit + '/header',
	R277: ( id, item ) => '/rooster-lms/v1/courses/' + id + '/items/' + item,
	R278: ( unit ) => '/rooster-lms/v1/units/' + unit + '/quiz-settings',
	R279: ( unit ) => '/rooster-lms/v1/units/' + unit + '/files',
	R280: ( unit, file ) => '/rooster-lms/v1/units/' + unit + '/files/' + file,
	R281: ( unit ) => '/rooster-lms/v1/units/' + unit + '/files:order',
	R282: ( id ) => '/rooster-lms/v1/courses/' + id + '/picker',
	// W2 review C-7: what removing an item or making it optional touches.
	R292: ( id, item ) =>
		'/rooster-lms/v1/courses/' + id + '/items/' + item + '/impact',
	// The entity routes the builder writes through (R65 curriculum, MA track M's R220 / R222 / R223 / R225, K's R230 /
	// R233, Q's assignment settings, the live sessions).
	R65: ( id ) => '/rooster-lms/v1/courses/' + id + '/curriculum',
	R220: ( unit ) => '/rooster-lms/v1/lessons/' + unit + '/media',
	R222: ( media ) => '/rooster-lms/v1/media/' + media + '/tracks',
	R223: ( media, track ) =>
		'/rooster-lms/v1/media/' + media + '/tracks/' + track,
	R225: ( unit ) => '/rooster-lms/v1/lessons/' + unit + '/details',
	R230: ( id ) => '/rooster-lms/v1/courses/' + id + '/discussions',
	R233: ( post ) => '/rooster-lms/v1/discussions/' + post,
	assignment: ( unit ) => '/rooster-lms/v1/units/' + unit + '/assignment',
	live: ( session ) =>
		'/rooster-lms/v1/live/sessions' + ( session ? '/' + session : '' ),
	// EQ-B: the material QR of a live course or lesson.
	R395: ( kind, id ) => '/rooster-lms/v1/material-qr/' + kind + '/' + id,
	// QT S4a: the interactive content (H5P) form.
	h5pSettings: ( unit ) => '/rooster-lms/v1/units/' + unit + '/h5p/settings',
	h5pContents: () => '/rooster-lms/v1/h5p/contents',
	h5pContent: ( id ) => '/rooster-lms/v1/h5p/contents/' + id,
	h5pEditorContent: ( id ) => '/rooster-lms/v1/h5p/contents/' + id,
	h5pEditorLibraries: () => '/rooster-lms/v1/h5p/editor/libraries',
} );

/**
 * @typedef {Object} LangInfo
 * @property {string}                                            current    The language shown.
 * @property {string}                                            default    The site's default language.
 * @property {boolean}                                           translates Texts have translations (WPML / Polylang).
 * @property {Array<{code: string, name: string}>}               languages  The site's languages, the default first.
 * @property {Array<{code: string, label: string, url: string}>} [create]   W2 tr: "+ EN" links of the languages without a
 *                                                                          version (admin only; Admin\TranslationLinks).
 */

/**
 * @typedef {Object} CourseHeader
 * @property {number}  id          Course ID.
 * @property {number}  post_id     Main post.
 * @property {number}  shown_post  The post of the language shown (WPML), else post_id.
 * @property {string}  title       Title (in the language shown).
 * @property {string}  slug        Slug.
 * @property {string}  status      Post status (draft, pending, publish, future, private).
 * @property {string}  rev         Rev of the course row and post (CourseBuilder\Rev::course()).
 * @property {string}  edit_url    The block editor of the post shown.
 * @property {string}  view_url    The course page.
 * @property {boolean} can_publish The viewer may publish (else "Submit for review").
 */

/**
 * @typedef {Object} TabAnswer R270's answer (and the boot's data[tab]).
 * @property {string} tab  Tab key.
 * @property {string} rev  Rev of what the tab shows.
 * @property {Object} data The tab's data (shapes: includes/CourseBuilder/Tabs.php).
 */

/**
 * @typedef {Object} Boot window.roosterLmsCourseBuilder (PHP CourseBuilder\Boot::build()).
 * @property {number}                                                                        api      COURSE_BUILDER_API.
 * @property {string}                                                                        surface  'admin' | 'portal'.
 * @property {number}                                                                        userId   Viewer.
 * @property {CourseHeader}                                                                  course   Course.
 * @property {string}                                                                        tab      Opening tab.
 * @property {Array<string>}                                                                 tabs     Tab keys the server knows.
 * @property {Array<string>}                                                                 sections Settings sections.
 * @property {Object<string, TabAnswer>}                                                     data     The opening tab's answer.
 * @property {LangInfo}                                                                      lang     Languages.
 * @property {{zone: string, date_format: string, time_format: string, week_starts: number}} time     Site time.
 * @property {{builder: string, courses: string}}                                            links    Links.
 * @property {{types: Array<string>}}                                                        [media]  The file types courses may use (setting course_file_types).
 */

/**
 * @typedef {Object} TabDef
 * @property {string}   key     Key (URL `tab`).
 * @property {string}   label   Label.
 * @property {number}   [order] Free 10–80 (curriculum 10 … qa 80); add-ons ≥ 100.
 * @property {Function} load    () → Promise<{default: Component}> (a lazy chunk `course-builder-<key>`).
 * @property {Function} [badge] ( api ) → a count shown on the tab.
 */

/**
 * @typedef {Object} SectionDef
 * @property {string}   key     Key.
 * @property {string}   label   Label.
 * @property {number}   [order] Free 10–100; add-ons ≥ 200.
 * @property {Function} [load]  () → Promise<{default: Component}> (else the placeholder).
 * @property {Function} [when]  ( api ) → shown (Live only for live courses).
 */

/**
 * @typedef {Object} LessonKindDef
 * @property {string}   key      Kind (units.lesson_kind slug or an add-on's).
 * @property {string}   label    Label.
 * @property {string}   group    'content' | 'assessment'.
 * @property {string}   [tier]   'free' | 'pro' | 'addon' (the PRO / ADD-ON badge only while it is inactive).
 * @property {boolean}  [active] The tier is active.
 * @property {Function} [load]   () → Promise<{default: Component}> (the kind's form; CB-1).
 */

/**
 * @typedef {Object} PickerCard
 * @property {string}  kind        LessonKindDef key.
 * @property {string}  label       Label.
 * @property {string}  description One line.
 * @property {string}  group       'content' | 'assessment'.
 * @property {string}  [badge]     'PRO' | 'ADD-ON' (inactive tiers only).
 * @property {boolean} [disabled]  Not available.
 */

/**
 * @typedef {Object} PublishCheck A failure (R271 data.checks, or a client check).
 * @property {string} key       Unique key.
 * @property {string} message   Sentence.
 * @property {string} tab       Tab to open.
 * @property {string} [section] Settings section.
 * @property {string} [field]   Field key (FieldRow `name` → data-field) to focus.
 * @property {string} [level]   'block' (default: the course is not published) or 'warning' (shown in amber, the
 *                              course is published anyway; W2 gaps 1).
 */

/**
 * @typedef {Object} Write One write of a field (the shell's save()); queued serially with the kit queue.
 * @property {string}       label      What it does ("Change the notice"): the Undo toast names it.
 * @property {string}       method     PATCH | PUT | POST | DELETE.
 * @property {string}       path       REST path.
 * @property {Object}       [data]     Body.
 * @property {Object|Array} [undo]     {method, path, data} that puts the old value back, or a list of them (absent: not undoable).
 * @property {Function}     [revert]   () after an Undo answered: put the old value back in the tab's state.
 * @property {Function}     [apply]    ( answer ) after the write answered: merge it into the tab's state.
 * @property {string}       [coalesce] Writes with the same key merge while they wait (typing in one field).
 * @property {string}       [tab]      Tab whose data the write changes (Take theirs reloads it).
 * @property {string}       [rev]      Rev the change is based on (sent as `rev` when set).
 * @property {boolean}      [toast]    A destructive step (remove, change a kind): an Undo toast too (CB-D03).
 * @property {Function}     [rebase]   ( error ) → Promise<Write|null> after a 409: "Keep mine" rebuilt (W2 review C-1).
 * @property {Function}     [prepare]  () just before a rebased write is sent ("Keep mine" chosen): show it locally.
 */

/*
 * W2 review C-1: `rebase` re-applies the user's own change to the server's newest state (null = it no longer applies:
 * only "Take theirs"). An undo op ({method, path, data}) may hold `data` as a function (async allowed) called when it
 * is sent, and its own `rebase` for a 409 of the Undo.
 */

/**
 * @typedef {Object} CourseBuilderApi The React context's value (app.js).
 * @property {Boot}         boot              Boot.
 * @property {CourseHeader} course            Course (live).
 * @property {LangInfo}     lang              Languages (live).
 * @property {string}       tab               Current tab.
 * @property {Function}     data              ( tab ) → TabAnswer|null (loaded data).
 * @property {Function}     peek              ( tab ) → TabAnswer|null as it is now (W2 review C-1: Undo built when sent).
 * @property {Function}     idle              () → Promise resolved once no write waits or is in flight.
 * @property {Function}     load              ( tab, force? ) → Promise<TabAnswer>.
 * @property {Function}     patchData         ( tab, fn( data ) → data ): update a tab's data locally.
 * @property {Function}     save              ( Write ) → Promise<answer>.
 * @property {Function}     setTab            ( tab, {section?, field?} ).
 * @property {Function}     setLang           ( code ): show another language (the language chip's switch).
 * @property {Function}     toast             ( message, {tone?, entry?} ).
 * @property {Function}     say               ( message ): the live region.
 * @property {Function}     rest              ( path, options ) → apiFetch.
 * @property {Function}     openDialog        ( name, props ) → Promise<result|null>.
 * @property {Object}       focus             {section, field} asked by setTab (a publish check's link).
 * @property {Function}     openContentEditor ( {postId, lang?} ) → Promise<{changed, summary}>: "Edit content" (W2 cb4,
 *                                            kit/content-editor.js; the body in the block editor frame / portal editor).
 * @property {Function}     editorStatus      ( state, reason ): the content editor's save state in the top bar (W2 cb4).
 */

/** React context of the builder (value: CourseBuilderApi). */
export const CourseBuilderContext = createContext( null );

/**
 * Free's tab labels.
 *
 * @return {Object<string, string>} key → label.
 */
export function tabLabels() {
	return {
		curriculum: __( 'Curriculum', 'rooster-lms' ),
		sequencing: __( 'Sequencing', 'rooster-lms' ),
		settings: __( 'Settings', 'rooster-lms' ),
		pricing: __( 'Pricing', 'rooster-lms' ),
		faq: __( 'FAQ', 'rooster-lms' ),
		notice: __( 'Notice', 'rooster-lms' ),
		reviews: __( 'Reviews', 'rooster-lms' ),
		qa: __( 'Questions and answers', 'rooster-lms' ), // FR13: "and", not "&".
	};
}

/**
 * Free's settings section labels.
 *
 * @return {Object<string, string>} key → label.
 */
export function sectionLabels() {
	return {
		main: __( 'Main', 'rooster-lms' ),
		texts: __( 'Course texts', 'rooster-lms' ),
		access: __( 'Access', 'rooster-lms' ),
		prerequisites: __( 'Prerequisites', 'rooster-lms' ),
		files: __( 'Course files', 'rooster-lms' ),
		certificate: __( 'Certificate', 'rooster-lms' ),
		page: __( 'Course page', 'rooster-lms' ),
		staff: __( 'Staff', 'rooster-lms' ),
		links: __( 'Links and editions', 'rooster-lms' ),
		live: __( 'Live', 'rooster-lms' ),
	};
}

/**
 * Valid definitions with a key and a label, unique, sorted by `order` (stable).
 *
 * @param {Array} list List.
 * @return {Array} List.
 */
function cleanDefs( list ) {
	const seen = new Set();
	return ( Array.isArray( list ) ? list : [] )
		.filter( ( d ) => {
			const ok =
				d &&
				'string' === typeof d.key &&
				/^[a-z][a-z0-9_-]{0,31}$/.test( d.key ) &&
				d.label &&
				! seen.has( d.key );
			if ( ok ) {
				seen.add( d.key );
			}
			return ok;
		} )
		.map( ( d, i ) => ( {
			...d,
			order: Number.isFinite( d.order ) ? d.order : 1000 + i,
		} ) )
		.sort( ( a, b ) => a.order - b.order );
}

/**
 * The tabs: free's (with their lazy loaders) through the `tabs` filter, limited to the keys the server knows.
 *
 * @param {Object<string, Function>} loaders key → () => import( … ).
 * @param {Boot}                     boot    Boot.
 * @return {Array<TabDef>} Tabs.
 */
export function tabsFor( loaders, boot ) {
	const labels = tabLabels();
	const free = TABS.map( ( key, i ) => ( {
		key,
		label: labels[ key ],
		order: 10 * ( i + 1 ),
		load: loaders[ key ],
	} ) );
	const known = new Set( ( boot && boot.tabs ) || TABS );
	return cleanDefs( applyFilters( FILTERS.tabs, free, boot ) ).filter(
		( t ) => known.has( t.key ) && 'function' === typeof t.load
	);
}

/**
 * The Settings side menu: free's sections through the `settingsSections` filter (and their `when`).
 *
 * @param {Object<string, Function>} loaders key → loader (absent = the placeholder).
 * @param {CourseBuilderApi}         api     Api.
 * @return {Array<SectionDef>} Sections.
 */
export function sectionsFor( loaders, api ) {
	const labels = sectionLabels();
	const free = SETTINGS_SECTIONS.map( ( key, i ) => ( {
		key,
		label: labels[ key ],
		order: 10 * ( i + 1 ),
		load: loaders[ key ],
	} ) );
	return cleanDefs(
		applyFilters( FILTERS.settingsSections, free, api )
	).filter( ( s ) => 'function' !== typeof s.when || s.when( api ) );
}

/**
 * The type picker's facts (the Curriculum tab's `picker`: live providers, tiers, create rights), or {}.
 *
 * @param {CourseBuilderApi} api Api.
 * @return {Object} Facts.
 */
export function pickerFacts( api ) {
	const answer =
		api && 'function' === typeof api.data ? api.data( 'curriculum' ) : null;
	return (
		( answer && answer.data && answer.data.picker ) ||
		( api && api.picker ) ||
		{}
	);
}

/**
 * The lesson kinds through the `lessonKinds` filter.
 *
 * @param {CourseBuilderApi} api Api.
 * @return {Array<LessonKindDef>} Kinds.
 */
export function lessonKinds( api ) {
	const labels = {
		text: __( 'Text', 'rooster-lms' ),
		video: __( 'Video', 'rooster-lms' ),
		audio: __( 'Audio', 'rooster-lms' ),
		pdf: __( 'PDF', 'rooster-lms' ),
		stream: __( 'Stream', 'rooster-lms' ),
		live: __( 'Live', 'rooster-lms' ),
		quiz: __( 'Quiz', 'rooster-lms' ),
		assignment: __( 'Assignment', 'rooster-lms' ),
		h5p: __( 'Interactive content', 'rooster-lms' ),
	};
	const descriptions = {
		text: __( 'Text, images and blocks', 'rooster-lms' ),
		video: __( 'A video file, YouTube or Vimeo', 'rooster-lms' ),
		audio: __( 'An audio file or a podcast link', 'rooster-lms' ),
		pdf: __( 'A PDF to read in the page', 'rooster-lms' ),
		stream: __( 'A live stream embedded in the lesson', 'rooster-lms' ),
		live: __(
			'A meeting: Zoom, Meet, Teams, eRoom, a link',
			'rooster-lms'
		),
		quiz: __( 'Questions with a score', 'rooster-lms' ),
		assignment: __( 'Work handed in and graded', 'rooster-lms' ),
		h5p: __(
			'An H5P interaction: drag and drop, hotspots, interactive video and more',
			'rooster-lms'
		),
	};
	const free = LESSON_KINDS.map( ( key, i ) => ( {
		key,
		label: labels[ key ],
		group:
			'quiz' === key || 'assignment' === key ? 'assessment' : 'content',
		tier: 'free',
		active: true,
		// QT S3: interactive content sits with the content kinds, before the add-on slots (85, 86).
		order: 'h5p' === key ? 65 : 10 * ( i + 1 ),
		description: descriptions[ key ],
	} ) );
	// W2 cb1: the add-on slots, shown with their badge while the tier is inactive (Pro / Rooster LTI replace or
	// complete these entries through the filter: map over the list, set `active` and `load`).
	const facts = pickerFacts( api );
	free.push(
		{
			key: 'scorm',
			label: __( 'SCORM', 'rooster-lms' ),
			description: __( 'A SCORM or xAPI package', 'rooster-lms' ),
			group: 'content',
			tier: 'pro',
			active:
				!! facts.pro && ( facts.addon_kinds || [] ).includes( 'scorm' ),
			order: 85,
		},
		{
			key: 'external',
			label: __( 'External tool', 'rooster-lms' ),
			description: __( 'An LTI tool from another site', 'rooster-lms' ),
			group: 'content',
			tier: 'addon',
			active:
				!! facts.lti &&
				( facts.addon_kinds || [] ).includes( 'external' ),
			order: 86,
		}
	);
	return cleanDefs( applyFilters( FILTERS.lessonKinds, free, api ) );
}

/**
 * The type picker's cards through the `pickerCards` filter (one per kind by default).
 *
 * @param {CourseBuilderApi} api Api.
 * @return {Array<PickerCard>} Cards.
 */
export function pickerCards( api ) {
	const tierBadge = ( k ) => {
		if ( k.active || 'free' === k.tier ) {
			return '';
		}
		return 'pro' === k.tier ? 'PRO' : 'ADD-ON';
	};
	const cards = lessonKinds( api ).map( ( k ) => ( {
		kind: k.key,
		label: k.label,
		description: k.description || '',
		group: k.group,
		badge: tierBadge( k ),
		disabled: ! k.active && 'free' !== k.tier,
	} ) );
	const out = applyFilters( FILTERS.pickerCards, cards, api );
	return Array.isArray( out )
		? out.filter( ( c ) => c && c.kind && c.label )
		: cards;
}

/**
 * The client publish checks (the `publishChecks` filter; free adds none: the server runs its own).
 *
 * @param {CourseBuilderApi} api Api.
 * @return {Array<PublishCheck>} Failures.
 */
export function clientChecks( api ) {
	const out = applyFilters( FILTERS.publishChecks, [], api );
	return Array.isArray( out )
		? out.filter( ( c ) => c && c.key && c.message )
		: [];
}

/**
 * A REST path with the language shown (`lang`) when it is not the default.
 *
 * @param {string}   path Path.
 * @param {LangInfo} lang Languages.
 * @return {string} Path.
 */
export function restPath( path, lang ) {
	if ( ! lang || ! lang.current || lang.current === lang.default ) {
		return path;
	}
	return (
		path +
		( path.includes( '?' ) ? '&' : '?' ) +
		'lang=' +
		encodeURIComponent( lang.current )
	);
}

/**
 * Puts the public API on window.roosterLms.courseBuilder (frozen) for add-ons and themes.
 *
 * @param {Object} [target] Global object (tests).
 * @return {Object} The object.
 */
export function exposeGlobal( target ) {
	const root = target || ( 'undefined' !== typeof window ? window : {} );
	root.roosterLms = root.roosterLms || {};
	if ( ! root.roosterLms.courseBuilder ) {
		root.roosterLms.courseBuilder = Object.freeze( {
			api: COURSE_BUILDER_API,
			FILTERS,
			EVENTS,
			TABS,
			TAB_ALIASES,
			SETTINGS_SECTIONS,
			LESSON_KINDS,
			ROUTES,
			newOpKey,
		} );
	}
	return root.roosterLms.courseBuilder;
}
