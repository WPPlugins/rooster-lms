/**
 * The Settings tab (lazy chunk course-builder-settings; W2 cb0 shell, W2 cb2 sections; COURSE-BUILDER-PLAN §5.1): the
 * side menu of sections — Main, Course texts, Access, Prerequisites, Course files, Certificate, Course page, Staff,
 * Links and editions, Live, Exam rules, Connections, and the add-ons' sections — each saved as you go (R206 details,
 * R207–R210 files, R283–R288, R293–R294) with Undo and `rev` checks. Course texts and Course files are in this chunk (their
 * data is the tab's own read); the others are lazy chunks with a read of their own (R293). W2 DSQ: Prerequisites now
 * live in the Sequencing tab ("Before this course"); the menu keeps the entry, which links there. The section shown is
 * in the URL (`section`), so a reload or a documentation link opens it.
 */
import {
	lazy,
	Suspense,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { addFilter, hasFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { FILTERS, sectionsFor } from '../contract';
import { SideMenu, Skeleton } from '../../kit/frame';
import { RichTextField } from '../../kit/rich-text';
import { MediaPicker } from '../../kit/media';
import { SelectField } from '../../kit/select-field';
import { SortableList, moveItem } from '../../kit/reorder-list';
import { TextInput } from '../../kit/fields';
import { Button, Notice } from '../../kit/ui';
import { Placeholder } from './common';
import { Part, PointsEditor, saveDetail } from '../settings/parts';
import {
	prefetchSections,
	coursePath,
	saveGroup,
	translating,
	withRevs,
} from '../settings/store';

/** The sections' lazy chunks (sections sharing a chunk name share one file). */
export const SECTION_LOADERS = {
	main: () =>
		import(
			/* webpackChunkName: "course-builder-settings-main" */ '../settings/main'
		),
	access: () =>
		import(
			/* webpackChunkName: "course-builder-settings-access" */ '../settings/access'
		),
	certificate: () =>
		import(
			/* webpackChunkName: "course-builder-settings-access" */ '../settings/certificate'
		),
	page: () =>
		import(
			/* webpackChunkName: "course-builder-settings-access" */ '../settings/page'
		),
	staff: () =>
		import(
			/* webpackChunkName: "course-builder-settings-people" */ '../settings/staff'
		),
	links: () =>
		import(
			/* webpackChunkName: "course-builder-settings-people" */ '../settings/links'
		),
	connections: () =>
		import(
			/* webpackChunkName: "course-builder-settings-people" */ '../settings/connections'
		),
	live: () =>
		import(
			/* webpackChunkName: "course-builder-settings-live" */ '../settings/live'
		),
	exams: () =>
		import(
			/* webpackChunkName: "course-builder-settings-live" */ '../settings/exams'
		),
};

/** Free's extra sections after the contract's ten (W2 cb2): Exam rules and Connections. */
const NAMESPACE = 'rooster-lms/cb2-sections';
if ( ! hasFilter( FILTERS.settingsSections, NAMESPACE ) ) {
	addFilter( FILTERS.settingsSections, NAMESPACE, ( list ) => [
		...( Array.isArray( list ) ? list : [] ),
		{
			key: 'exams',
			label: __( 'Exam rules', 'rooster-lms' ),
			order: 65,
			load: SECTION_LOADERS.exams,
		},
		{
			key: 'connections',
			label: __( 'Connections', 'rooster-lms' ),
			order: 110,
			load: SECTION_LOADERS.connections,
		},
	] );
}

/**
 * Course texts: what learners will learn, requirements, audience, what the course includes (point lists), the
 * description and the access devices (small rich text).
 *
 * @param {Object} props      Props.
 * @param {Object} props.api  CourseBuilderApi.
 * @param {Object} props.data Settings data.
 * @return {Element} Section.
 */
export function Texts( { api, data } ) {
	const texts = data.texts || {};
	const points = data.points || {};
	const setText = ( field ) => ( v ) =>
		api.patchData( 'settings', ( s ) => ( {
			...s,
			texts: { ...s.texts, [ field ]: v.texts[ field ] },
		} ) );
	const setPoints = ( kind ) => ( v ) =>
		api.patchData( 'settings', ( s ) => ( {
			...s,
			points: { ...s.points, [ kind ]: v.points[ kind ] },
		} ) );
	const text = ( field, label, help ) => (
		<RichTextField
			label={ label }
			name={ field }
			help={ help }
			lang={ api.lang }
			translatable
			value={ texts[ field ] || '' }
			minRows={ 'about' === field ? 16 : 7 }
			onCommit={ ( next ) =>
				saveDetail( api, {
					label: sprintf(
						/* translators: %s: field name ("About the course"). */
						__( 'Change “%s”', 'rooster-lms' ),
						label
					),
					group: 'texts.' + field,
					patch: { texts: { [ field ]: next } },
					old: { texts: { [ field ]: texts[ field ] || '' } },
					coalesce: field,
					set: setText( field ),
				} )
			}
		/>
	);
	const list = ( kind, label, placeholder ) => (
		<PointsEditor
			label={ label }
			name={ 'points_' + kind }
			lang={ api.lang }
			value={ points[ kind ] || [] }
			placeholder={ placeholder }
			onCommit={ ( next ) =>
				saveDetail( api, {
					label: sprintf(
						/* translators: %s: list name ("Requirements"). */
						__( 'Change “%s”', 'rooster-lms' ),
						label
					),
					group: 'points.' + kind,
					patch: { points: { [ kind ]: next } },
					old: { points: { [ kind ]: points[ kind ] || [] } },
					set: setPoints( kind ),
				} )
			}
		/>
	);
	return (
		<>
			{ text(
				'about',
				__( 'About the course', 'rooster-lms' ),
				__( 'The description on the course page.', 'rooster-lms' )
			) }
			{ list(
				'learn',
				__( 'What you will learn', 'rooster-lms' ),
				__( 'e.g. Plan a menu for a week', 'rooster-lms' )
			) }
			{ list(
				'requirements',
				__( 'Requirements', 'rooster-lms' ),
				__( 'e.g. A laptop with a web browser', 'rooster-lms' )
			) }
			{ list(
				'audience',
				__( 'Who it is for', 'rooster-lms' ),
				__( 'e.g. New front-office staff', 'rooster-lms' )
			) }
			{ list(
				'includes',
				__( 'This course includes', 'rooster-lms' ),
				__( 'e.g. 12 video lessons', 'rooster-lms' )
			) }
			{ text(
				'access_devices',
				__( 'Access on devices', 'rooster-lms' ),
				__(
					'Optional: where and how learners can follow it.',
					'rooster-lms'
				)
			) }
		</>
	);
}

/**
 * Course files: the downloads of the course page (files from the media library or links), each with its title and
 * who sees it; reordered by drag; added from the media library (the site's allowed file types) or as a link.
 *
 * @param {Object} props      Props.
 * @param {Object} props.api  CourseBuilderApi.
 * @param {Object} props.data Settings data.
 * @return {Element} Section.
 */
export function Files( { api, data } ) {
	const files = data.files || [];
	const revs = data.revs || {};
	const readOnly = translating( api );
	const [ link, setLink ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const allowed = ( api.boot.media && api.boot.media.types ) || [];
	const setFiles = ( list ) =>
		api.patchData( 'settings', ( s ) => ( { ...s, files: list } ) );
	const onRevs = ( next ) =>
		api.patchData( 'settings', ( s ) => withRevs( s, next ) );
	const reload = () => api.load( 'settings', true );
	const access = [
		{ value: 'enrolled', label: __( 'Enrolled learners', 'rooster-lms' ) },
		{
			value: 'everyone',
			label: __( 'Everyone on the course page', 'rooster-lms' ),
		},
	];
	const add = ( body ) => {
		setError( '' );
		return api
			.rest( coursePath( api, '/files' ), { method: 'POST', data: body } )
			.then( () => reload() )
			.catch( ( e ) => {
				setError( ( e && e.message ) || '' );
				throw e;
			} );
	};
	const patchFile = ( file, values, label ) =>
		saveGroup( api, {
			label,
			path: coursePath( api, '/files/' + file.id ),
			data: values,
			old: Object.keys( values ).reduce(
				( o, k ) => ( { ...o, [ k ]: file[ k ] } ),
				{}
			),
			group: 'file.' + file.id,
			revs,
			set: ( v ) =>
				setFiles(
					( api.data( 'settings' ).data.files || [] ).map( ( f ) =>
						f.id === file.id ? { ...f, ...v } : f
					)
				),
			onRevs,
			reload,
		} );
	return (
		<>
			{ files.length ? (
				<SortableList
					items={ files.map( ( f ) => ( {
						...f,
						key: 'f' + f.id,
					} ) ) }
					label={ __( 'Course files', 'rooster-lms' ) }
					readOnly={ readOnly }
					nameOf={ ( f ) => f.title }
					onMove={ ( from, to ) => {
						const next = moveItem( files, from, to );
						const ids = next.map( ( f ) => f.id );
						saveGroup( api, {
							label: __(
								'Reorder the course files',
								'rooster-lms'
							),
							method: 'PUT',
							path: coursePath( api, '/files/order' ),
							data: { ids },
							old: { ids: files.map( ( f ) => f.id ) },
							group: 'files.order',
							revs,
							set: ( v ) =>
								setFiles(
									v.ids
										.map( ( id ) =>
											files.find( ( f ) => f.id === id )
										)
										.filter( Boolean )
								),
							onRevs,
							reload,
						} ).catch( () => {} );
					} }
					renderItem={ ( file ) => (
						<span className="rl-cb-file">
							<TextInput
								label={ __( 'Title', 'rooster-lms' ) }
								name={ 'file_' + file.id }
								lang={ api.lang }
								translatable
								value={ file.title }
								maxLength={ 190 }
								onCommit={ ( v ) =>
									patchFile(
										file,
										{ title: v },
										__(
											'Rename a course file',
											'rooster-lms'
										)
									)
								}
							/>
							<SelectField
								label={ __( 'Who sees it', 'rooster-lms' ) }
								name={ 'file_access_' + file.id }
								lang={ api.lang }
								options={ access }
								value={ file.access }
								onCommit={ ( v ) =>
									patchFile(
										file,
										{ access: v },
										__(
											'Change who sees a course file',
											'rooster-lms'
										)
									)
								}
							/>
							{ ! readOnly && (
								<Button
									size="sm"
									variant="ghost"
									onClick={ () =>
										saveGroup( api, {
											label: __(
												'Remove a course file',
												'rooster-lms'
											),
											method: 'DELETE',
											path: coursePath(
												api,
												'/files/' + file.id
											),
											data: {},
											set: () =>
												setFiles(
													(
														api.data( 'settings' )
															.data.files || []
													).filter(
														( f ) =>
															f.id !== file.id
													)
												),
											toast: true,
											reload,
										} ).catch( () => {} )
									}
								>
									{ __( 'Remove', 'rooster-lms' ) }
								</Button>
							) }
						</span>
					) }
				/>
			) : (
				<p className="rl-cb-muted">
					{ __( 'No course files yet.', 'rooster-lms' ) }
				</p>
			) }
			{ ! readOnly && (
				<>
					<Part title={ __( 'Add a file', 'rooster-lms' ) } />
					<MediaPicker
						label={ __( 'From the media library', 'rooster-lms' ) }
						name="file_new"
						lang={ api.lang }
						value={ null }
						allowed={ allowed }
						help={
							allowed.length
								? sprintf(
										/* translators: %s: file extensions ("pdf, docx, zip"). */
										__( 'Allowed: %s.', 'rooster-lms' ),
										allowed.join( ', ' )
								  )
								: ''
						}
						onCommit={ ( file ) =>
							file
								? add( {
										attachment_id: file.id,
										title: file.title || '',
										access: 'enrolled',
								  } )
								: null
						}
					/>
					<div className="rl-cb-inline">
						<TextInput
							label={ __( 'Or a link', 'rooster-lms' ) }
							name="file_link"
							type="url"
							lang={ api.lang }
							value={ link }
							maxLength={ 2000 }
							placeholder="https://"
							onCommit={ ( v ) => setLink( v ) }
						/>
						<Button
							size="sm"
							variant="outline"
							reason={
								! /^https?:\/\/\S+$/i.test( link )
									? __(
											'Enter the address (https://…) first.',
											'rooster-lms'
									  )
									: undefined
							}
							onClick={ () =>
								add( { url: link, access: 'enrolled' } )
									.then( () => setLink( '' ) )
									.catch( () => {} )
							}
						>
							{ __( 'Add the link', 'rooster-lms' ) }
						</Button>
					</div>
					<Notice tone="destructive">{ error }</Notice>
					<p className="rl-cb-muted">
						{ __(
							'Files are delivered through an access check: a learner who may not open the course never gets a link to them.',
							'rooster-lms'
						) }
					</p>
				</>
			) }
		</>
	);
}

/**
 * Settings › Prerequisites (W2 DSQ): the prerequisites moved to the Sequencing tab's "Before this course" (one
 * implementation); this entry says so and opens it.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export function PrerequisitesMoved( { api } ) {
	return (
		<div data-field="prerequisites">
			<p className="rl-cb-section__desc">
				{ __(
					'The courses a learner must finish before this one are set in the Sequencing tab, under “Before this course”, next to the order of the lessons.',
					'rooster-lms'
				) }
			</p>
			<Button
				size="sm"
				variant="outline"
				onClick={ () =>
					api.setTab( 'sequencing', { section: 'before' } )
				}
			>
				{ __( 'Open “Before this course”', 'rooster-lms' ) }
			</Button>
		</div>
	);
}

/** Sections drawn by this chunk. */
const BUILT = { texts: Texts, files: Files, prerequisites: PrerequisitesMoved };

/**
 * W2 DSQ: the URL with the Settings section shown (`section`), so a reload or a shared link opens it.
 *
 * @param {string} href    URL.
 * @param {string} section Section key.
 * @return {string} URL.
 */
export function sectionUrl( href, section ) {
	const url = new URL( href );
	if ( section ) {
		url.searchParams.set( 'section', section );
	} else {
		url.searchParams.delete( 'section' );
	}
	return url.toString();
}

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer.
 * @return {Element} Tab.
 */
export default function SettingsTab( { api, answer } ) {
	const sections = useMemo(
		() => sectionsFor( SECTION_LOADERS, api ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the menu is built once per mount.
		[]
	);
	const [ current, setCurrent ] = useState(
		( api.focus && api.focus.section ) ||
			( sections[ 0 ] && sections[ 0 ].key )
	);
	useEffect( () => {
		if ( api.focus && api.focus.section ) {
			setCurrent( api.focus.section );
		}
	}, [ api.focus ] );
	const section =
		sections.find( ( s ) => s.key === current ) || sections[ 0 ];
	const key = section ? section.key : '';
	// W2 DSQ: the section shown is in the URL (a documentation link's section opens; a reload keeps it).
	useEffect( () => {
		if ( key && 'undefined' !== typeof window ) {
			window.history.replaceState(
				window.history.state,
				'',
				sectionUrl( window.location.href, key )
			);
		}
	}, [ key ] );
	// One lazy component per section key (an add-on's filter may hand a new `load` function on every call).
	const lazies = useRef( {} );
	if (
		section &&
		section.load &&
		! BUILT[ key ] &&
		! lazies.current[ key ]
	) {
		lazies.current[ key ] = lazy( section.load );
	}
	const Built = section ? BUILT[ section.key ] : null;
	const Loaded =
		! Built && section && section.load ? lazies.current[ key ] : null;
	// PERF-FINDINGS item 2: the sections not shown yet are read one by one in the background, a moment after the
	// first one painted, so the next tab opens without a wait (store.js keeps them per course and language).
	useEffect( () => {
		const t = setTimeout( () => prefetchSections( api ), 900 );
		return () => clearTimeout( t );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per mount (and per language, by its key).
	}, [ ( api.lang && api.lang.current ) || '' ] );
	return (
		<div className="rl-cb-split">
			<SideMenu
				items={ sections }
				current={ section ? section.key : '' }
				onSelect={ setCurrent }
				label={ __( 'Settings sections', 'rooster-lms' ) }
			/>
			<section
				className="rl-cb-section"
				aria-labelledby="rl-cb-settings-title"
			>
				<h2 className="rl-cb-section__title" id="rl-cb-settings-title">
					{ section ? section.label : '' }
				</h2>
				{ Loaded && (
					<Suspense fallback={ <Skeleton /> }>
						<Loaded
							api={ api }
							data={ answer.data }
							section={ section.key }
						/>
					</Suspense>
				) }
				{ Built && <Built api={ api } data={ answer.data } /> }
				{ ! Loaded && ! Built && section && (
					<Placeholder
						api={ api }
						title={ __( 'Nothing to set here yet', 'rooster-lms' ) }
						text={ __(
							'This part belongs to an add-on that is not active.',
							'rooster-lms'
						) }
					/>
				) }
			</section>
		</div>
	);
}
