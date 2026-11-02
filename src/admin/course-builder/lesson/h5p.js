/**
 * The Interactive content (H5P) lesson form (QT S4a; lazy chunk course-builder-kind-h5p): the unit's content and
 * its rules. The content card names the content; "Create new" shows our type chooser (the runnable content types
 * installed here, R400) and opens the embedded editor (window.roosterLmsH5P, build/h5p/editor.js: the editor
 * library's form in our page, no iframe); "Use existing" lists this site's contents (R407 GET); "Edit content"
 * reopens the editor on the content. Save posts to R407 / R408 (the editor's file processing included) and names
 * the content in the unit's settings (R418). The rules (completion, grading, pass mark, tries, resume, the display
 * options) save per field through R418 like the other kinds' forms.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { NumberInput, ToggleField } from '../../kit/fields';
import { SelectField } from '../../kit/select-field';
import { Button, Notice } from '../../kit/ui';
import { writeField } from './common';

/**
 * The settings as R418 takes them.
 *
 * @param {Object} s Settings.
 * @return {Object} Body.
 */
function settingsBody( s ) {
	return {
		content_id: s.content_id || 0,
		completion: s.completion || 'finished',
		pass_percent:
			null === s.pass_percent || undefined === s.pass_percent
				? null
				: s.pass_percent,
		grading: s.grading || 'highest',
		max_tries: s.max_tries || 0,
		resume: !! s.resume,
		display: {
			frame: !! ( s.display && s.display.frame ),
			download: !! ( s.display && s.display.download ),
			embed: !! ( s.display && s.display.embed ),
			copyright: !! ( s.display && s.display.copyright ),
		},
	};
}

/**
 * The form.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.pane     R272 answer (pane.form.h5p, pane.rules).
 * @param {Object}   props.unit     Unit header.
 * @param {Function} props.setForm  ( fields ).
 * @param {boolean}  props.readOnly Another language.
 * @return {Element} Form.
 */
export default function H5PForm( { api, pane, unit, setForm, readOnly } ) {
	const h5p = pane.form.h5p || {};
	const settings = h5p.settings || {};
	const content = h5p.content || null;
	const rules = pane.rules || {};
	const lang = api.lang;
	const [ mode, setMode ] = useState( content ? 'content' : 'choose' );
	const [ types, setTypes ] = useState( null );
	const [ existing, setExisting ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const [ editing, setEditing ] = useState( null ); // { library, contentId, params, metadata }
	const [ status, setStatus ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const host = useRef( null );
	const handle = useRef( null );

	const setSettings = ( next, label ) => {
		setForm( { h5p: { ...h5p, settings: next } } );
		return writeField( api, {
			label,
			method: 'PUT',
			path: ROUTES.h5pSettings( unit.id ),
			data: settingsBody( next ),
			undoData: settingsBody( settings ),
			show: ( answer, back ) =>
				back && setForm( { h5p: { ...h5p, settings } } ),
		} );
	};
	const set = ( field, value, label ) =>
		setSettings( { ...settings, [ field ]: value }, label );
	const setDisplay = ( field, value, label ) =>
		setSettings(
			{
				...settings,
				display: { ...( settings.display || {} ), [ field ]: value },
			},
			label
		);

	// The runnable types installed here (the editor's own list: newest versions, restricted ones flagged).
	const loadTypes = () => {
		if ( types ) {
			return;
		}
		api.rest( ROUTES.h5pEditorLibraries() ).then(
			( list ) =>
				setTypes(
					( Array.isArray( list ) ? list : [] ).filter(
						( t ) => ! t.isOld && ! t.restricted
					)
				),
			() => setTypes( [] )
		);
	};
	const loadExisting = ( text ) => {
		api.rest(
			ROUTES.h5pContents() +
				'?per_page=50' +
				( text ? '&search=' + encodeURIComponent( text ) : '' )
		).then(
			( answer ) => setExisting( ( answer && answer.rows ) || [] ),
			() => setExisting( [] )
		);
	};
	useEffect( () => {
		if ( 'choose' === mode ) {
			loadTypes();
		}
		if ( 'existing' === mode ) {
			loadExisting( search );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- on the mode only.
	}, [ mode ] );

	// The embedded editor: mounts when `editing` is set, unmounts when it clears.
	useEffect( () => {
		if ( ! editing || ! host.current ) {
			return undefined;
		}
		let alive = true;
		setStatus( __( 'Loading the editor…', 'rooster-lms' ) );
		setError( '' );
		if ( ! window.roosterLmsH5P ) {
			setError(
				__(
					'The interactive-content editor is not on this page.',
					'rooster-lms'
				)
			);
			return undefined;
		}
		window.roosterLmsH5P
			.open( host.current, {
				library: editing.library,
				params: editing.params || undefined,
				metadata: editing.metadata || undefined,
				contentId: editing.contentId || 0,
			} )
			.then( ( h ) => {
				if ( ! alive ) {
					h.destroy();
					return;
				}
				handle.current = h;
				setStatus( '' );
			} )
			.catch( ( e ) => {
				if ( alive ) {
					setError( e && e.message ? e.message : String( e ) );
					setStatus( '' );
				}
			} );
		return () => {
			alive = false;
			if ( handle.current ) {
				handle.current.destroy();
				handle.current = null;
			}
		};
	}, [ editing ] );

	const pickContent = ( row ) => {
		const next = { ...settings, content_id: row.id };
		setForm( {
			h5p: {
				...h5p,
				settings: next,
				content: {
					id: row.id,
					title: row.title,
					library:
						row.library && row.library.string
							? row.library.string
							: row.library,
				},
			},
		} );
		setMode( 'content' );
		return writeField( api, {
			label: __( 'Interactive content', 'rooster-lms' ),
			method: 'PUT',
			path: ROUTES.h5pSettings( unit.id ),
			data: settingsBody( next ),
			undoData: settingsBody( settings ),
		} );
	};

	const save = () => {
		if ( ! handle.current ) {
			return;
		}
		const got = handle.current.getContent();
		if ( ! got.library || ! got.params ) {
			setError( __( 'Nothing to save yet.', 'rooster-lms' ) );
			return;
		}
		if ( ! got.titleOk ) {
			setError( __( 'Give the content a title.', 'rooster-lms' ) );
			return;
		}
		setStatus( __( 'Saving…', 'rooster-lms' ) );
		setError( '' );
		const id = editing.contentId || 0;
		api.rest( id ? ROUTES.h5pContent( id ) : ROUTES.h5pContents(), {
			method: id ? 'PUT' : 'POST',
			data: {
				library: got.library,
				parameters: JSON.stringify( got.params ),
				metadata: got.metadata || {},
			},
		} ).then(
			( answer ) => {
				const row = answer && answer.content;
				setStatus( '' );
				setEditing( null );
				if ( row ) {
					if ( row.id !== settings.content_id ) {
						pickContent( row );
					} else {
						setForm( {
							h5p: {
								...h5p,
								content: {
									id: row.id,
									title: row.title,
									library: row.library.string,
								},
							},
						} );
						setMode( 'content' );
					}
					api.toast(
						__( 'Interactive content saved.', 'rooster-lms' ),
						{
							tone: 'success',
						}
					);
				}
			},
			( e ) => {
				setStatus( '' );
				setError(
					( e && e.message ) ||
						__( 'The content could not be saved.', 'rooster-lms' )
				);
			}
		);
	};

	const editCurrent = () => {
		if ( ! content ) {
			return;
		}
		setStatus( __( 'Loading…', 'rooster-lms' ) );
		api.rest( ROUTES.h5pEditorContent( content.id ) ).then(
			( answer ) => {
				setEditing( {
					library: answer.library,
					contentId: answer.id,
					params: answer.params ? JSON.parse( answer.params ) : {},
					metadata: answer.metadata || {},
				} );
				setMode( 'editor' );
			},
			() => {
				setStatus( '' );
				setError(
					__( 'The content could not be loaded.', 'rooster-lms' )
				);
			}
		);
	};

	const completionOptions = ( rules.completion || [] ).map( ( r ) => ( {
		value: r.value,
		label: r.label,
	} ) );
	const gradingOptions = ( rules.grading || [] ).map( ( g ) => ( {
		value: g.value,
		label: g.label,
	} ) );

	return (
		<div className="rl-cb-kindform rl-h5p-form">
			{ content && 'editor' !== mode && (
				<div className="rl-h5p-content-card">
					<div>
						<div className="rl-h5p-content-title">
							{ content.title }
						</div>
						<div className="rl-h5p-content-type">
							{ content.library }
							{ ' · #' + content.id }
						</div>
					</div>
					{ ! readOnly && (
						<div className="rl-h5p-actions">
							<Button variant="secondary" onClick={ editCurrent }>
								{ __( 'Edit content', 'rooster-lms' ) }
							</Button>
							<Button
								variant="tertiary"
								onClick={ () => setMode( 'choose' ) }
							>
								{ __( 'Change…', 'rooster-lms' ) }
							</Button>
						</div>
					) }
				</div>
			) }
			{ ! content &&
				'choose' !== mode &&
				'existing' !== mode &&
				'editor' !== mode && (
					<Notice tone="info">
						{ __( 'No interactive content yet.', 'rooster-lms' ) }
					</Notice>
				) }
			{ 'choose' === mode && ! readOnly && (
				<div>
					<p>
						<strong>{ __( 'Create new', 'rooster-lms' ) }</strong>
						{ ' — ' }
						{ __( 'pick a content type:', 'rooster-lms' ) }
					</p>
					{ null === types && (
						<p>{ __( 'Loading…', 'rooster-lms' ) }</p>
					) }
					{ types && 0 === types.length && (
						<Notice tone="warning">
							{ __(
								'No content type is installed yet. An administrator installs them on Settings → Integrations → H5P.',
								'rooster-lms'
							) }
						</Notice>
					) }
					{ types && types.length > 0 && (
						<div className="rl-h5p-types">
							{ types.map( ( t ) => (
								<button
									key={
										t.name +
										t.majorVersion +
										'.' +
										t.minorVersion
									}
									type="button"
									className="rl-h5p-type"
									onClick={ () => {
										setEditing( {
											library:
												t.name +
												' ' +
												t.majorVersion +
												'.' +
												t.minorVersion,
											contentId: 0,
											params: {},
											metadata: { title: '' },
										} );
										setMode( 'editor' );
									} }
								>
									<span className="rl-h5p-type-title">
										{ t.title }
									</span>
								</button>
							) ) }
						</div>
					) }
					<p>
						<Button
							variant="tertiary"
							onClick={ () => setMode( 'existing' ) }
						>
							{ __( 'Use an existing content…', 'rooster-lms' ) }
						</Button>
						{ content && (
							<Button
								variant="tertiary"
								onClick={ () => setMode( 'content' ) }
							>
								{ __( 'Keep the current one', 'rooster-lms' ) }
							</Button>
						) }
					</p>
				</div>
			) }
			{ 'existing' === mode && ! readOnly && (
				<div className="rl-h5p-existing">
					<label htmlFor="rl-h5p-existing-search">
						{ __( 'Search', 'rooster-lms' ) }{ ' ' }
						<input
							id="rl-h5p-existing-search"
							type="search"
							value={ search }
							onChange={ ( e ) => {
								setSearch( e.target.value );
								loadExisting( e.target.value );
							} }
						/>
					</label>
					{ null === existing && (
						<p>{ __( 'Loading…', 'rooster-lms' ) }</p>
					) }
					{ existing && 0 === existing.length && (
						<p>{ __( 'No content matches.', 'rooster-lms' ) }</p>
					) }
					{ existing && existing.length > 0 && (
						<ul>
							{ existing.map( ( row ) => (
								<li key={ row.id }>
									<button
										type="button"
										onClick={ () => pickContent( row ) }
									>
										<span>{ row.title }</span>
										<span className="rl-h5p-existing-type">
											{ row.library.string }
											{ sprintf(
												/* translators: %d: lessons using the content */
												__(
													'· used in %d',
													'rooster-lms'
												),
												( row.usage &&
													row.usage.units +
														row.usage.posts ) ||
													0
											) }
										</span>
									</button>
								</li>
							) ) }
						</ul>
					) }
					<Button
						variant="tertiary"
						onClick={ () => setMode( 'choose' ) }
					>
						{ __( 'Back', 'rooster-lms' ) }
					</Button>
				</div>
			) }
			{ 'editor' === mode && editing && (
				<div className="rl-h5p-editor">
					<div ref={ host } className="rl-h5p-editor-mount" />
					<div className="rl-h5p-editor-bar">
						<Button variant="primary" onClick={ save }>
							{ __( 'Save content', 'rooster-lms' ) }
						</Button>
						<Button
							variant="tertiary"
							onClick={ () => {
								setEditing( null );
								setMode( content ? 'content' : 'choose' );
							} }
						>
							{ __( 'Cancel', 'rooster-lms' ) }
						</Button>
						{ status && (
							<span className="rl-h5p-editor-status">
								{ status }
							</span>
						) }
					</div>
				</div>
			) }
			{ error && <Notice tone="error">{ error }</Notice> }
			<SelectField
				name="completion"
				label={ __( 'Completes when', 'rooster-lms' ) }
				help={ __(
					'Finished: the content reports completion. Passed: a passing score. Opened: the first view. Manual: the learner marks it done.',
					'rooster-lms'
				) }
				options={ completionOptions }
				value={ settings.completion || 'finished' }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set( 'completion', v, __( 'Completion', 'rooster-lms' ) )
				}
			/>
			<NumberInput
				name="pass_percent"
				label={ __( 'Pass mark (%)', 'rooster-lms' ) }
				help={ __(
					'Empty: the content type’s own rule.',
					'rooster-lms'
				) }
				min={ 0 }
				max={ 100 }
				nullable
				value={ settings.pass_percent }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'pass_percent',
						'' === v || null === v ? null : Number( v ),
						__( 'Pass mark', 'rooster-lms' )
					)
				}
			/>
			<SelectField
				name="grading"
				label={ __( 'Score to keep', 'rooster-lms' ) }
				options={ gradingOptions }
				value={ settings.grading || 'highest' }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set( 'grading', v, __( 'Grading', 'rooster-lms' ) )
				}
			/>
			<NumberInput
				name="max_tries"
				label={ __( 'Tries', 'rooster-lms' ) }
				help={ __( '0: unlimited.', 'rooster-lms' ) }
				min={ 0 }
				max={ 65535 }
				value={ settings.max_tries || 0 }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'max_tries',
						Number( v ) || 0,
						__( 'Tries', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="resume"
				label={ __( 'Resume', 'rooster-lms' ) }
				text={ __(
					'The learner continues where they left off',
					'rooster-lms'
				) }
				checked={ !! settings.resume }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set( 'resume', !! v, __( 'Resume', 'rooster-lms' ) )
				}
			/>
			<ToggleField
				name="display_frame"
				label={ __( 'Frame', 'rooster-lms' ) }
				text={ __(
					'Show the H5P action bar under the content',
					'rooster-lms'
				) }
				checked={ !! ( settings.display && settings.display.frame ) }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					setDisplay( 'frame', !! v, __( 'Frame', 'rooster-lms' ) )
				}
			/>
			<ToggleField
				name="display_download"
				label={ __( 'Download', 'rooster-lms' ) }
				text={ __(
					'Staff who edit lessons may download the .h5p file (learners: later)',
					'rooster-lms'
				) }
				checked={ !! ( settings.display && settings.display.download ) }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					setDisplay(
						'download',
						!! v,
						__( 'Download', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="display_embed"
				label={ __( 'Embed', 'rooster-lms' ) }
				text={ __(
					'Learners may copy an embed code (not available yet: the engine has no embed page)',
					'rooster-lms'
				) }
				checked={ !! ( settings.display && settings.display.embed ) }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					setDisplay( 'embed', !! v, __( 'Embed', 'rooster-lms' ) )
				}
			/>
			<ToggleField
				name="display_copyright"
				label={ __( 'Rights of use', 'rooster-lms' ) }
				text={ __( 'Show the rights-of-use button', 'rooster-lms' ) }
				checked={
					!! ( settings.display && settings.display.copyright )
				}
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					setDisplay(
						'copyright',
						!! v,
						__( 'Rights of use', 'rooster-lms' )
					)
				}
			/>
		</div>
	);
}
