/**
 * The lesson editor's Files tab (W2 cb1): the lesson's materials (unit_materials) — a file of the media library (the
 * one attachment rule: the types the site allows for course files; the server checks it again) or a link; titles
 * edited in place (another language: that language's translation), the order by drag or Alt+↑ / Alt+↓, live lessons
 * also "when learners see it" (before, during, after). Remove has Undo (the file comes back).
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { restPath, ROUTES } from '../contract';
import { createRevTracker } from '../curriculum/revs';
import { attachmentError, extensionOf, openMediaFrame } from '../../kit/media';
import { moveItem, SortableList } from '../../kit/reorder-list';
import { Button, Notice } from '../../kit/ui';
import { writeField } from './common';
import { kitClass } from '../../kit/chrome-kit';

/**
 * One file's title, saved on blur or Enter.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.file     File.
 * @param {boolean}  props.readOnly Read only.
 * @param {Function} props.onCommit ( title ).
 * @return {Element} Field.
 */
function TitleField( { file, readOnly, onCommit } ) {
	const [ text, setText ] = useState( file.title );
	const shown = useRef( file.title );
	if ( shown.current !== file.title ) {
		shown.current = file.title;
		setText( file.title );
	}
	const commit = () => {
		const clean = text.trim();
		if ( clean && clean !== file.title ) {
			onCommit( clean );
		} else {
			setText( file.title );
		}
	};
	return (
		<input
			className={ kitClass( 'rooster-lms-input rl-cb-file__title' ) }
			value={ text }
			maxLength={ 190 }
			readOnly={ readOnly }
			aria-label={ sprintf(
				/* translators: %s: file title. */
				__( 'Title of %s', 'rooster-lms' ),
				file.title
			) }
			onChange={ ( e ) => setText( e.target.value ) }
			onBlur={ commit }
			onKeyDown={ ( e ) => {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					commit();
				} else if ( 'Escape' === e.key ) {
					e.stopPropagation();
					setText( file.title );
				}
			} }
		/>
	);
}

/**
 * The panel.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.unit     Unit header.
 * @param {Object}   props.files    {items, releases, rev}.
 * @param {Array}    props.media    Allowed extensions ([] = any).
 * @param {Function} props.setFiles ( fn( files ) → files ).
 * @param {Function} props.reload   () the pane again.
 * @return {Element} Panel.
 */
export function FilesPanel( { api, unit, files, media, setFiles, reload } ) {
	const tracker = useRef( null );
	if ( ! tracker.current ) {
		tracker.current = createRevTracker();
		tracker.current.seen( 'files', files.rev );
	}
	const [ error, setError ] = useState( '' );
	const [ link, setLink ] = useState( null );
	const other = api.lang.current !== api.lang.default;
	const kind = unit.kind;
	const take = ( answer ) => {
		if ( answer && Array.isArray( answer.items ) ) {
			setFiles( () => answer );
		}
	};
	const write = ( opts ) =>
		writeField( api, {
			tracker: tracker.current,
			revKey: 'files',
			reload,
			apply: take,
			...opts,
			show: ( answer, back ) => back && take( answer ),
		} ).catch( ( e ) => {
			setError( attachmentError( e ) );
			reload();
		} );

	const add = ( input ) => {
		// Undo removes the new file: its ID is known once the add answered (the op is filled in then).
		const undo = {
			method: 'DELETE',
			path: '',
			data: { kind },
		};
		return write( {
			label: __( 'Add a file', 'rooster-lms' ),
			method: 'POST',
			path: ROUTES.R279( unit.id ),
			data: { ...input, kind },
			undoOp: undo,
			apply: ( answer ) => {
				take( answer );
				if ( answer && answer.file ) {
					undo.path = restPath(
						ROUTES.R280( unit.id, answer.file.id ),
						api.lang
					);
					undo.data = tracker.current.bind( 'files', { kind } );
				}
			},
		} );
	};

	const pick = () => {
		setError( '' );
		const opened = openMediaFrame( {
			title: __( 'Add a file', 'rooster-lms' ),
			onSelect: ( file ) => {
				const ext = extensionOf( file.filename || file.url );
				if ( media.length && ! media.includes( ext ) ) {
					setError( attachmentError( { reason: 'type', ext } ) );
					return;
				}
				add( { attachment_id: file.id, title: file.title || '' } );
			},
		} );
		if ( ! opened ) {
			setError(
				__(
					'The media library is not available on this screen.',
					'rooster-lms'
				)
			);
		}
	};

	const remove = ( file ) => {
		setFiles( ( f ) => ( {
			...f,
			items: f.items.filter( ( x ) => x.id !== file.id ),
		} ) );
		return write( {
			label: sprintf(
				/* translators: %s: file title. */
				__( 'Remove the file %s', 'rooster-lms' ),
				file.title
			),
			method: 'DELETE',
			path: ROUTES.R280( unit.id, file.id ),
			data: { kind },
			toast: true,
			undo: {
				method: 'POST',
				path: ROUTES.R279( unit.id ),
				data: file.file
					? {
							attachment_id: file.attachment_id || 0,
							title: file.stored,
							release: file.release,
							kind,
					  }
					: {
							url: file.url,
							title: file.stored,
							release: file.release,
							kind,
					  },
			},
		} );
	};

	const rename = ( file, title ) => {
		setFiles( ( f ) => ( {
			...f,
			items: f.items.map( ( x ) =>
				x.id === file.id ? { ...x, title } : x
			),
		} ) );
		return write( {
			label: __( 'Rename the file', 'rooster-lms' ),
			method: 'PATCH',
			path: ROUTES.R280( unit.id, file.id ),
			data: { title, kind },
			undoData: { title: file.title, kind },
		} );
	};

	const release = ( file, value ) => {
		setFiles( ( f ) => ( {
			...f,
			items: f.items.map( ( x ) =>
				x.id === file.id ? { ...x, release: value } : x
			),
		} ) );
		return write( {
			label: __( 'Change when learners see the file', 'rooster-lms' ),
			method: 'PATCH',
			path: ROUTES.R280( unit.id, file.id ),
			data: { release: value, kind },
			undoData: { release: file.release, kind },
		} );
	};

	const move = ( from, to ) => {
		const before = files.items.map( ( f ) => f.id );
		const next = moveItem( files.items, from, to );
		setFiles( ( f ) => ( { ...f, items: next } ) );
		return write( {
			label: __( 'Reorder the files', 'rooster-lms' ),
			method: 'PUT',
			path: ROUTES.R281( unit.id ),
			data: { ids: next.map( ( f ) => f.id ), kind },
			undoData: { ids: before, kind },
		} );
	};

	return (
		<div className="rl-cb-files">
			{ error && <Notice tone="warning">{ error }</Notice> }
			{ files.items.length ? (
				<SortableList
					label={ __( 'Files of the lesson', 'rooster-lms' ) }
					items={ files.items.map( ( f ) => ( {
						...f,
						key: String( f.id ),
						label: f.title,
					} ) ) }
					readOnly={ other }
					onMove={ move }
					renderItem={ ( file ) => (
						<div className="rl-cb-file">
							<span
								className={ kitClass(
									'rl-cb-file__kind rooster-lms-badge rooster-lms-badge--sm'
								) }
							>
								{ file.file
									? __( 'File', 'rooster-lms' )
									: __( 'Link', 'rooster-lms' ) }
							</span>
							<TitleField
								file={ file }
								readOnly={ false }
								onCommit={ ( t ) => rename( file, t ) }
							/>
							<span className="rl-cb-file__meta">
								{ file.file ? file.filename : file.url }
							</span>
							{ files.releases && (
								<select
									className={ kitClass(
										'rooster-lms-select'
									) }
									data-rl-native=""
									value={ file.release }
									disabled={ other }
									aria-label={ __(
										'When learners see it',
										'rooster-lms'
									) }
									onChange={ ( e ) =>
										release( file, e.target.value )
									}
								>
									<option value="before">
										{ __(
											'Before the lesson',
											'rooster-lms'
										) }
									</option>
									<option value="during">
										{ __(
											'From the start of the lesson',
											'rooster-lms'
										) }
									</option>
									<option value="after">
										{ __(
											'After the lesson',
											'rooster-lms'
										) }
									</option>
								</select>
							) }
							{ ! other && (
								<Button
									size="sm"
									variant="ghost"
									onClick={ () => remove( file ) }
								>
									{ __( 'Remove', 'rooster-lms' ) }
								</Button>
							) }
						</div>
					) }
				/>
			) : (
				<p className="rl-obp-muted">
					{ __(
						'No files yet. Learners download the files you add here from the lesson.',
						'rooster-lms'
					) }
				</p>
			) }
			{ ! other && (
				<div className="rl-cb-files__add">
					<Button size="sm" variant="outline" onClick={ pick }>
						{ __( 'Add a file…', 'rooster-lms' ) }
					</Button>
					{ link ? (
						<span className="rl-cb-files__link">
							<input
								className={ kitClass( 'rooster-lms-input' ) }
								type="url"
								placeholder="https://"
								aria-label={ __( 'Link', 'rooster-lms' ) }
								value={ link.url }
								onChange={ ( e ) =>
									setLink( { ...link, url: e.target.value } )
								}
							/>
							<input
								className={ kitClass( 'rooster-lms-input' ) }
								placeholder={ __( 'Title', 'rooster-lms' ) }
								aria-label={ __( 'Title', 'rooster-lms' ) }
								value={ link.title }
								onChange={ ( e ) =>
									setLink( {
										...link,
										title: e.target.value,
									} )
								}
							/>
							<Button
								size="sm"
								variant="primary"
								reason={
									! /^https?:\/\/\S+$/.test(
										link.url.trim()
									) || ! link.title.trim()
										? __(
												'Enter the address (https://…) and the title first.',
												'rooster-lms'
										  )
										: undefined
								}
								onClick={ () => {
									add( {
										url: link.url.trim(),
										title: link.title.trim(),
									} );
									setLink( null );
								} }
							>
								{ __( 'Add the link', 'rooster-lms' ) }
							</Button>
						</span>
					) : (
						<Button
							size="sm"
							variant="ghost"
							onClick={ () => setLink( { url: '', title: '' } ) }
						>
							{ __( 'Add a link', 'rooster-lms' ) }
						</Button>
					) }
					{ media.length > 0 && (
						<span className="rl-obp-muted rl-cb-files__types">
							{ sprintf(
								/* translators: %s: file extensions ("pdf, docx"). */
								__( 'Allowed: %s', 'rooster-lms' ),
								media.join( ', ' )
							) }
						</span>
					) }
				</div>
			) }
		</div>
	);
}
