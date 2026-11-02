/**
 * The block editor's panel of an interactive (H5P) question (QT S11): which content the question renders (R407 GET
 * list), and the embedded editor on it (window.roosterLmsH5P, S4a; R408 PUT saves, the server mirrors the quiz).
 * Interactive questions are created in the Questions designer; here a translation or a site without the designer
 * picks and edits the content.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, PanelBody, SelectControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * The library string of a content row.
 *
 * @param {Object} row Row.
 * @return {string} "H5P.X 1.2" or ''.
 */
function libraryOf( row ) {
	if ( ! row ) {
		return '';
	}
	if ( row.library && typeof row.library === 'object' ) {
		return String( row.library.string || '' );
	}
	return String( row.library || '' );
}

export default function H5PPanel( { attributes, setAttributes } ) {
	const contentId = Number( attributes.h5pContent ) || 0;
	const [ contents, setContents ] = useState( [] );
	const [ editing, setEditing ] = useState( false );
	const [ message, setMessage ] = useState( '' );
	const host = useRef( null );
	const handle = useRef( null );

	useEffect( () => {
		let alive = true;
		apiFetch( { path: '/rooster-lms/v1/h5p/contents?per_page=100' } )
			.then( ( a ) => alive && setContents( ( a && a.rows ) || [] ) )
			.catch( () => alive && setContents( [] ) );
		return () => {
			alive = false;
		};
	}, [] );

	useEffect( () => {
		if ( ! editing || ! host.current || ! contentId ) {
			return undefined;
		}
		if ( ! window.roosterLmsH5P ) {
			setMessage(
				__(
					'The interactive-content editor is not on this page.',
					'rooster-lms'
				)
			);
			return undefined;
		}
		let alive = true;
		apiFetch( { path: '/rooster-lms/v1/h5p/contents/' + contentId } )
			.then( ( row ) => {
				if ( ! alive ) {
					return null;
				}
				return window.roosterLmsH5P.open( host.current, {
					library: libraryOf( row ),
					params: row && row.params ? JSON.parse( row.params ) : {},
					metadata: ( row && row.metadata ) || {},
					contentId,
				} );
			} )
			.then( ( h ) => {
				if ( h && ! alive ) {
					h.destroy();
					return;
				}
				handle.current = h;
			} )
			.catch(
				( e ) =>
					alive &&
					setMessage( e && e.message ? e.message : String( e ) )
			);
		return () => {
			alive = false;
			if ( handle.current ) {
				handle.current.destroy();
				handle.current = null;
			}
		};
	}, [ editing, contentId ] );

	const save = () => {
		const got = handle.current ? handle.current.getContent() : null;
		if ( ! got || ! got.library || ! got.params ) {
			setMessage( __( 'Nothing to save yet.', 'rooster-lms' ) );
			return;
		}
		apiFetch( {
			path: '/rooster-lms/v1/h5p/contents/' + contentId,
			method: 'PUT',
			data: {
				library: got.library,
				parameters: JSON.stringify( got.params ),
				metadata: got.metadata || {},
			},
		} )
			.then( () => {
				setEditing( false );
				setMessage(
					__(
						'Interactive content saved: the question gets a new version when the quiz is saved.',
						'rooster-lms'
					)
				);
			} )
			.catch( ( e ) =>
				setMessage(
					e && e.message
						? e.message
						: __( 'The content could not be saved.', 'rooster-lms' )
				)
			);
	};

	return (
		<PanelBody title={ __( 'Interactive content', 'rooster-lms' ) }>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Content', 'rooster-lms' ) }
				help={ __(
					'The content is the answer key; H5P scores the answer in the learner’s browser.',
					'rooster-lms'
				) }
				value={ String( contentId || '' ) }
				options={ [
					{ label: __( 'Choose…', 'rooster-lms' ), value: '' },
					...contents.map( ( row ) => ( {
						label: `${ row.title } (${
							row.library && row.library.title
								? row.library.title
								: libraryOf( row )
						})`,
						value: String( row.id ),
					} ) ),
				] }
				onChange={ ( v ) => {
					const id = Number( v ) || 0;
					const row = contents.find( ( r ) => Number( r.id ) === id );
					setAttributes( {
						h5pContent: id,
						h5pLibrary: row ? libraryOf( row ) : '',
					} );
				} }
			/>
			{ message && (
				<p className="rooster-lms-question__note">{ message }</p>
			) }
			{ contentId > 0 && ! editing && (
				<Button
					variant="secondary"
					onClick={ () => setEditing( true ) }
				>
					{ __( 'Edit the content', 'rooster-lms' ) }
				</Button>
			) }
			{ editing && (
				<div className="rooster-lms-question__h5p-editor">
					<div ref={ host } className="rl-h5p-editor-host" />
					<Button variant="primary" onClick={ save }>
						{ __( 'Save the content', 'rooster-lms' ) }
					</Button>{ ' ' }
					<Button
						variant="tertiary"
						onClick={ () => setEditing( false ) }
					>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
				</div>
			) }
		</PanelBody>
	);
}
