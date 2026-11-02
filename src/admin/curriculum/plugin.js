/**
 * The course editor's Curriculum entry (A2-PLAN 8.1): a "Curriculum" panel in the document settings (sections,
 * lessons and quizzes counted; Open curriculum builder, Add lesson, Add quiz), a pinnable "Curriculum" sidebar with the
 * outline, a "Curriculum builder" item in the editor's more menu, and a notice while the course has no lessons. After
 * a builder save the course box's sections and items part says it changed (A2-D23). Rooster writes no editor
 * preference (pinning is the editor's own).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, PanelBody, Spinner } from '@wordpress/components';
import { dispatch } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginMoreMenuItem,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { __, sprintf, _n } from '@wordpress/i18n';
import { counts, fromResponse, groups } from './model';
import { errorMessage, fetchCurriculum } from './api';
import BuilderModal from './builder';

const NOTICE_ID = 'rooster-lms-curriculum-empty';
const SIDEBAR = 'rooster-lms-curriculum';

/**
 * Replaces the course box's sections and items part (its form fields go with it, so saving the post does not send
 * the old order).
 */
function markBoxChanged() {
	document
		.querySelectorAll( '[data-rooster-lms-curriculum-part]' )
		.forEach( ( part ) => {
			part.textContent = '';
			const note = document.createElement( 'p' );
			note.className =
				'notice notice-info inline rooster-lms-curriculum-changed';
			note.textContent = __(
				'Changed in the curriculum builder — reload to edit here.',
				'rooster-lms'
			);
			part.appendChild( note );
		} );
}

/**
 * The counts line.
 *
 * @param {Object} c Counts.
 * @return {string} Text.
 */
function summary( c ) {
	return [
		sprintf(
			/* translators: %d: number of sections. */
			_n( '%d section', '%d sections', c.sections, 'rooster-lms' ),
			c.sections
		),
		sprintf(
			/* translators: %d: number of lessons. */
			_n( '%d lesson', '%d lessons', c.lessons, 'rooster-lms' ),
			c.lessons
		),
		sprintf(
			/* translators: %d: number of quizzes. */
			_n( '%d quiz', '%d quizzes', c.quizzes, 'rooster-lms' ),
			c.quizzes
		),
	].join( ' · ' );
}

/**
 * The plugin.
 *
 * @param {Object} props          Props.
 * @param {Object} props.settings Editor settings (CurriculumEditor::settings()).
 * @return {Element} Plugin.
 */
export default function CurriculumPlugin( { settings } ) {
	const courseId = Number( settings.courseId ) || 0;
	const [ body, setBody ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ open, setOpen ] = useState( '' );

	const load = useCallback( () => {
		if ( ! courseId ) {
			return;
		}
		fetchCurriculum( courseId )
			.then( setBody )
			.catch( ( e ) => setError( errorMessage( e ) ) );
	}, [ courseId ] );

	useEffect( load, [ load ] );

	const openBuilder = useCallback( ( focus ) => {
		setOpen( 'string' === typeof focus ? focus || 'outline' : 'outline' );
	}, [] );

	useEffect( () => {
		const notices = dispatch( 'core/notices' );
		if ( body && 0 === body.items.length ) {
			notices.createNotice(
				'info',
				__( 'This course has no lessons yet.', 'rooster-lms' ),
				{
					id: NOTICE_ID,
					isDismissible: true,
					actions: [
						{
							label: __(
								'Open curriculum builder',
								'rooster-lms'
							),
							onClick: () => openBuilder( 'outline' ),
						},
					],
				}
			);
		} else if ( body ) {
			notices.removeNotice( NOTICE_ID );
		}
	}, [ body, openBuilder ] );

	const state = body ? fromResponse( body ) : null;

	const buttons = (
		<div className="rooster-lms-curriculum-panel__buttons">
			<Button
				variant="primary"
				onClick={ () => openBuilder( 'outline' ) }
				disabled={ ! body }
			>
				{ __( 'Open curriculum builder', 'rooster-lms' ) }
			</Button>
			<Button
				variant="secondary"
				onClick={ () => openBuilder( 'lesson' ) }
				disabled={ ! body }
			>
				{ __( 'Add lesson', 'rooster-lms' ) }
			</Button>
			<Button
				variant="secondary"
				onClick={ () => openBuilder( 'quiz' ) }
				disabled={ ! body }
			>
				{ __( 'Add quiz', 'rooster-lms' ) }
			</Button>
		</div>
	);

	let content;
	if ( ! courseId ) {
		content = (
			<p>
				{ __(
					'Save the course, then reload the editor to build its curriculum.',
					'rooster-lms'
				) }
			</p>
		);
	} else if ( error ) {
		content = (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	} else if ( ! state ) {
		content = <Spinner />;
	} else {
		content = (
			<>
				<p className="rooster-lms-curriculum-panel__counts">
					{ summary( counts( state ) ) }
				</p>
				{ buttons }
			</>
		);
	}

	const outline = state && (
		<ol className="rooster-lms-curriculum-outline">
			{ groups( state, __( 'Without a section', 'rooster-lms' ) )
				.filter( ( g ) => ! g.isNone || g.items.length > 0 )
				.map( ( g ) => (
					<li key={ g.key || 'none' }>
						<strong>{ g.title }</strong>
						<ol>
							{ g.items.map( ( i ) => (
								<li key={ i.key }>
									{ 'quiz' === i.type
										? __( 'Quiz:', 'rooster-lms' ) + ' '
										: '' }
									{ i.title }
								</li>
							) ) }
						</ol>
					</li>
				) ) }
		</ol>
	);

	return (
		<>
			<PluginDocumentSettingPanel
				name="rooster-lms-curriculum"
				title={ __( 'Curriculum', 'rooster-lms' ) }
				className="rooster-lms-curriculum-panel"
			>
				{ content }
			</PluginDocumentSettingPanel>
			<PluginSidebarMoreMenuItem target={ SIDEBAR } icon="list-view">
				{ __( 'Curriculum', 'rooster-lms' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name={ SIDEBAR }
				title={ __( 'Curriculum', 'rooster-lms' ) }
				icon="list-view"
			>
				<PanelBody>
					{ content }
					{ outline }
				</PanelBody>
			</PluginSidebar>
			{ courseId > 0 && (
				<PluginMoreMenuItem
					icon="list-view"
					onClick={ () => openBuilder( 'outline' ) }
				>
					{ __( 'Curriculum builder', 'rooster-lms' ) }
				</PluginMoreMenuItem>
			) }
			{ open && body && (
				<BuilderModal
					courseId={ courseId }
					body={ body }
					settings={ settings }
					focus={ 'outline' === open ? '' : open }
					onClose={ ( saved ) => {
						setOpen( '' );
						if ( saved ) {
							setBody( saved );
							markBoxChanged();
							dispatch( 'core/notices' ).createNotice(
								'success',
								__( 'Curriculum saved.', 'rooster-lms' ),
								{
									type: 'snackbar',
									id: 'rooster-lms-curriculum-saved',
								}
							);
						}
					} }
				/>
			) }
		</>
	);
}
