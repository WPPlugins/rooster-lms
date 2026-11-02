/**
 * Owner 2026-10-20 ("Where is the full text of a lesson?"): the Lesson tab's Content section, after the short
 * description — the lesson's body as the site renders it (R290 with `preview`: blocks and shortcodes, kses-cleaned by
 * the server), read once when the tab opens, in a box about 400 px high that scrolls, with a fade at the bottom when
 * the text is longer; "Edit content" (the block editor's frame; the portal's editor on the front end) and "Edit with
 * Elementor" (only when Elementor may edit it) right there. The preview is read again after the editor closes with
 * changes, and when this tab gets the focus back from Elementor. An empty body says so; an Elementor body without an
 * HTML copy says it is built with Elementor.
 */
import { useEffect, useReducer, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { CONTENT_ROUTES, openContentEditor } from '../../kit/content-editor';
import { wordsText } from '../../kit/content-card';
import { Notice } from '../../kit/ui';
import { kitClass } from '../../kit/chrome-kit';

/**
 * R290's path with the rendered body.
 *
 * @param {number} postId Post.
 * @return {string} Path (the api adds the language).
 */
export function previewPath( postId ) {
	return CONTENT_ROUTES.R290( postId ) + '?preview=1';
}

/**
 * The section.
 *
 * @param {Object}      props            Props.
 * @param {Object}      props.api        The builder's api (rest, lang, boot; openContentEditor in the course view).
 * @param {Object}      props.unit       The lesson's header (post_id).
 * @param {Object|null} props.editor     contentEditor(): the portal's editor ({kind: 'portal', open}) or a link.
 * @param {boolean}     [props.readOnly] No translation in the language shown: nothing to edit here (as the pane).
 * @return {Element} Section.
 */
export function LessonContent( { api, unit, editor, readOnly = false } ) {
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ reads, reread ] = useReducer( ( x ) => x + 1, 0 );
	const [ away, setAway ] = useState( false );
	const [ long, setLong ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const box = useRef( null );

	useEffect( () => {
		let live = true;
		api.rest( previewPath( unit.post_id ) ).then(
			( summary ) => live && setState( { status: 'ready', summary } ),
			( error ) =>
				live &&
				setState( {
					status: 'error',
					message:
						( error && error.message ) ||
						__( 'The site did not answer.', 'rooster-lms' ),
				} )
		);
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per lesson, and after an edit.
	}, [ unit.post_id, reads ] );

	// Back from Elementor (a new tab): read the preview again when this tab gets the focus.
	useEffect( () => {
		if ( ! away ) {
			return undefined;
		}
		const back = () => {
			setAway( false );
			reread();
		};
		window.addEventListener( 'focus', back );
		return () => window.removeEventListener( 'focus', back );
	}, [ away ] );

	const summary = 'ready' === state.status ? state.summary : null;
	const html = summary && summary.preview_html ? summary.preview_html : '';
	// The fade only when the text is longer than the box.
	useEffect( () => {
		const el = box.current;
		setLong( !! el && el.scrollHeight > el.clientHeight + 1 );
	}, [ html ] );
	const portal = 'portal' === ( api.boot && api.boot.surface );
	const edit = () => {
		let opened = null;
		if ( editor && 'portal' === editor.kind ) {
			opened = editor.open();
		} else if ( ! portal ) {
			opened = api.openContentEditor
				? api.openContentEditor( { postId: unit.post_id } )
				: openContentEditor( {
						postId: unit.post_id,
						lang: api.lang,
						api,
				  } );
		}
		setBusy( true );
		Promise.resolve( opened )
			.then( ( result ) => {
				if ( result && result.changed ) {
					reread();
				}
			} )
			.finally( () => setBusy( false ) );
	};
	const canEdit = ( editor && 'portal' === editor.kind ) || ! portal;
	// UI wave 2 (FR7: a disabled control says why): the line that says why Edit content waits (loading, an error, no
	// translation) describes it.
	const whyId = 'rl-cb-content-' + unit.id + '-why';
	const why =
		'loading' === state.status ||
		'error' === state.status ||
		( !! summary && ! summary.exists );

	return (
		<section
			className="rl-cb-content"
			data-field="content"
			aria-labelledby={ 'rl-cb-content-' + unit.id }
		>
			<div className="rl-cb-content__head">
				<h3
					className="rl-cb-content__title"
					id={ 'rl-cb-content-' + unit.id }
				>
					{ __( 'Content', 'rooster-lms' ) }
				</h3>
				{ summary && summary.exists && ! summary.empty && (
					<span className="rl-cb-content__words">
						{ wordsText( summary.words ) }
					</span>
				) }
				<span className="rl-cb-content__actions">
					{ canEdit && (
						<button
							type="button"
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-cb-content__edit'
							) }
							disabled={
								readOnly ||
								busy ||
								! summary ||
								! summary.exists
							}
							aria-describedby={ why ? whyId : undefined }
							onClick={ edit }
						>
							{ __( 'Edit content', 'rooster-lms' ) }
						</button>
					) }
					{ ! canEdit && editor && 'link' === editor.kind && (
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
					{ summary && summary.elementor_url ? (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-cb-content__elementor'
							) }
							href={ summary.elementor_url }
							target="_blank"
							rel="noreferrer"
							onClick={ () => setAway( true ) }
						>
							{ __( 'Edit with Elementor', 'rooster-lms' ) }
						</a>
					) : null }
				</span>
			</div>
			{ 'loading' === state.status && (
				<p className="rl-cb-muted" id={ whyId }>
					{ __( 'Loading…', 'rooster-lms' ) }
				</p>
			) }
			{ 'error' === state.status && (
				<div id={ whyId }>
					<Notice tone="warning">{ state.message }</Notice>
				</div>
			) }
			{ summary && ! summary.exists && (
				<p className="rl-cb-muted" id={ whyId }>
					{ __(
						'This language has no translation of the post yet.',
						'rooster-lms'
					) }
				</p>
			) }
			{ summary && summary.exists && ! html && (
				<p className="rl-cb-content__empty">
					{ summary.elementor_built && ! summary.empty
						? __(
								'This lesson is built with Elementor: edit it there.',
								'rooster-lms'
						  )
						: __( 'No text yet', 'rooster-lms' ) }
				</p>
			) }
			{ html && (
				<div
					className={
						'rl-cb-content__frame' + ( long ? ' is-long' : '' )
					}
				>
					<div
						ref={ box }
						className="rl-cb-content__preview"
						// The server renders and cleans it (ContentInfo::preview_html(): wp_kses_post()).
						dangerouslySetInnerHTML={ { __html: html } }
						tabIndex={ 0 }
						role="region"
						aria-label={ __( 'The lesson’s text', 'rooster-lms' ) }
					/>
				</div>
			) }
		</section>
	);
}
