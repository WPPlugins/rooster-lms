/**
 * The answer key of an interactive (H5P) question (QT S11; QT-PLAN section 3): the content is the key. The card names
 * the content and its type, opens the embedded editor on it (window.roosterLmsH5P, S4a) and saves through R408 (the
 * server mirrors the quiz: a new question version), or picks another content of the site (R407 GET).
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { SelectField } from '../kit/select-field';
import { Button, Notice } from '../kit/ui';
import { changeLabel } from './helpers';

/**
 * The library string of a content row (R407 / R408 answers).
 *
 * @param {Object} row Row.
 * @return {string} "H5P.X 1.2" or ''.
 */
export function libraryOf( row ) {
	if ( ! row ) {
		return '';
	}
	if ( row.library && typeof row.library === 'object' ) {
		return String( row.library.string || '' );
	}
	return String( row.library || '' );
}

/**
 * The card.
 *
 * @param {Object} ctx The section context (question, patch, lang, say).
 * @return {JSX.Element} Card.
 */
export function H5PKey( ctx ) {
	const { question, patch, lang, say } = ctx;
	const contentId = Number( question.h5pContent ) || 0;
	const [ content, setContent ] = useState( null );
	const [ contents, setContents ] = useState( null );
	const [ editing, setEditing ] = useState( false );
	const [ status, setStatus ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const host = useRef( null );
	const handle = useRef( null );

	useEffect( () => {
		if ( ! contentId ) {
			setContent( null );
			return;
		}
		let alive = true;
		apiFetch( { path: '/rooster-lms/v1/h5p/contents/' + contentId } )
			.then( ( row ) => alive && setContent( row ) )
			.catch( () => alive && setContent( null ) );
		return () => {
			alive = false;
		};
	}, [ contentId ] );

	useEffect( () => {
		if ( ! editing || ! host.current || ! content ) {
			return undefined;
		}
		if ( ! window.roosterLmsH5P ) {
			setError(
				__(
					'The interactive-content editor is not on this page.',
					'rooster-lms'
				)
			);
			return undefined;
		}
		let alive = true;
		setStatus( __( 'Loading the editor…', 'rooster-lms' ) );
		window.roosterLmsH5P
			.open( host.current, {
				library: libraryOf( content ),
				params: content.params ? JSON.parse( content.params ) : {},
				metadata: content.metadata || {},
				contentId,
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
	}, [ editing, content, contentId ] );

	const save = () => {
		const got = handle.current ? handle.current.getContent() : null;
		if ( ! got || ! got.library || ! got.params ) {
			setError( __( 'Nothing to save yet.', 'rooster-lms' ) );
			return;
		}
		setError( '' );
		setStatus( __( 'Saving…', 'rooster-lms' ) );
		apiFetch( {
			path: '/rooster-lms/v1/h5p/contents/' + contentId,
			method: 'PUT',
			data: {
				library: got.library,
				parameters: JSON.stringify( got.params ),
				metadata: got.metadata || {},
			},
		} )
			.then( ( row ) => {
				setStatus( '' );
				setEditing( false );
				setContent( row && row.params !== undefined ? row : content );
				if ( say ) {
					say(
						__(
							'Interactive content saved: the question has a new version.',
							'rooster-lms'
						)
					);
				}
			} )
			.catch( ( e ) => {
				setStatus( '' );
				setError(
					e && e.message
						? e.message
						: __( 'The content could not be saved.', 'rooster-lms' )
				);
			} );
	};

	const loadContents = () => {
		if ( contents ) {
			return;
		}
		apiFetch( { path: '/rooster-lms/v1/h5p/contents?per_page=100' } )
			.then( ( answer ) =>
				setContents( ( answer && answer.rows ) || [] )
			)
			.catch( () => setContents( [] ) );
	};

	const title = content ? String( content.title || '' ) : '';
	const library = libraryOf( content );
	return (
		<div className="rl-qd-h5p">
			<p className="rl-cb-section__desc">
				{ __(
					'The content is the answer key: H5P scores the answer in the learner’s browser; the server keeps the parameters of every version.',
					'rooster-lms'
				) }
			</p>
			{ contentId > 0 ? (
				<p className="rl-qd-h5p__content">
					<strong>{ title || `#${ contentId }` }</strong>
					{ library && (
						<span className="rl-qd-h5p__library">
							{ ' ' }
							· { library }
						</span>
					) }
				</p>
			) : (
				<Notice tone="warning">
					{ __( 'No content chosen yet.', 'rooster-lms' ) }
				</Notice>
			) }
			{ error && <Notice tone="error">{ error }</Notice> }
			{ status && <p className="rl-qd-h5p__status">{ status }</p> }
			{ ! editing && (
				<p className="rl-qd-h5p__actions">
					{ contentId > 0 && (
						<Button
							variant="secondary"
							onClick={ () => {
								setError( '' );
								setEditing( true );
							} }
						>
							{ __( 'Edit the content', 'rooster-lms' ) }
						</Button>
					) }{ ' ' }
					<Button variant="link" onClick={ loadContents }>
						{ __( 'Choose another content…', 'rooster-lms' ) }
					</Button>
				</p>
			) }
			{ editing && (
				<div className="rl-qd-h5p__editor">
					<div ref={ host } className="rl-h5p-editor-host" />
					<p className="rl-qd-h5p__actions">
						<Button variant="primary" onClick={ save }>
							{ __( 'Save the content', 'rooster-lms' ) }
						</Button>{ ' ' }
						<Button
							variant="secondary"
							onClick={ () => setEditing( false ) }
						>
							{ __( 'Cancel', 'rooster-lms' ) }
						</Button>
					</p>
				</div>
			) }
			{ contents && (
				<SelectField
					label={ __( 'Existing content', 'rooster-lms' ) }
					name="h5pContent"
					lang={ lang }
					options={ [
						{ value: '', label: __( 'Choose…', 'rooster-lms' ) },
						...contents.map( ( row ) => ( {
							value: String( row.id ),
							label: sprintf(
								/* translators: 1: a content's title, 2: its type. */
								__( '%1$s (%2$s)', 'rooster-lms' ),
								row.title,
								row.library && row.library.title
									? row.library.title
									: libraryOf( row )
							),
						} ) ),
					] }
					value={ String( contentId || '' ) }
					onCommit={ ( v ) => {
						const id = Number( v ) || 0;
						const row = contents.find(
							( r ) => Number( r.id ) === id
						);
						if ( ! id || ! row ) {
							return;
						}
						patch(
							{ h5pContent: id, h5pLibrary: libraryOf( row ) },
							changeLabel(
								__( 'Interactive content', 'rooster-lms' )
							)
						);
					} }
				/>
			) }
		</div>
	);
}
