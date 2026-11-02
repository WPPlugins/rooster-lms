/**
 * The Video, Audio and PDF lesson forms (W2 cb1; lazy chunk course-builder-kind-media): the lesson's media through MA
 * track M's R220 (PUT replaces it whole; DELETE removes it and the lesson becomes Text again), its captions through
 * R222 / R223. Video: source (file, YouTube, Vimeo, a file URL, embed code), file or URL, poster, length, required %,
 * download, play the next lesson; Audio the same without poster; PDF: the file, "read every page", download.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import {
	FieldRow,
	NumberInput,
	TextArea,
	TextInput,
	ToggleField,
} from '../../kit/fields';
import { DurationField } from '../../kit/duration';
import { MediaPicker, attachmentError, openMediaFrame } from '../../kit/media';
import { SelectField } from '../../kit/select-field';
import { Button, Notice } from '../../kit/ui';
import { writeField } from './common';

/** Media::FLAG_DOWNLOAD, Media::FLAG_AUTOPLAY_NEXT. */
const DOWNLOAD = 1;
const AUTOPLAY = 2;

/**
 * Whether a flag bit is set.
 *
 * @param {number} flags Flags.
 * @param {number} bit   Bit (1, 2, 4 …).
 * @return {boolean} Set.
 */
export function hasFlag( flags, bit ) {
	return 1 === Math.floor( ( Number( flags ) || 0 ) / bit ) % 2;
}

/**
 * Flags with a bit set or cleared.
 *
 * @param {number}  flags Flags.
 * @param {number}  bit   Bit.
 * @param {boolean} on    Set it.
 * @return {number} Flags.
 */
export function withFlag( flags, bit, on ) {
	const n = Number( flags ) || 0;
	if ( hasFlag( n, bit ) === !! on ) {
		return n;
	}
	return on ? n + bit : n - bit;
}

/**
 * The sources a kind offers (plus the current one when it is another: an imported Presto or VdoCipher video).
 *
 * @param {string} kind    video | audio | pdf.
 * @param {string} current Current source.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function sourcesFor( kind, current ) {
	const labels = {
		file: __( 'Media library file', 'rooster-lms' ),
		youtube: __( 'YouTube', 'rooster-lms' ),
		vimeo: __( 'Vimeo', 'rooster-lms' ),
		external: __( 'File URL', 'rooster-lms' ),
		embed: __( 'Embed code', 'rooster-lms' ),
		shortcode: __( 'Shortcode', 'rooster-lms' ),
		presto: __( 'Presto Player', 'rooster-lms' ),
		vdocipher: __( 'VdoCipher', 'rooster-lms' ),
	};
	const keys = {
		video: [ 'file', 'youtube', 'vimeo', 'external', 'embed' ],
		audio: [ 'file', 'external', 'embed' ],
		pdf: [ 'file', 'external' ],
	}[ kind ] || [ 'file' ];
	if ( current && ! keys.includes( current ) ) {
		keys.push( current );
	}
	return keys.map( ( k ) => ( { value: k, label: labels[ k ] || k } ) );
}

/**
 * The body of R220 PUT from a media shape (the fields its source uses).
 *
 * @param {string} kind  Kind.
 * @param {Object} media Media (staff shape, possibly partial).
 * @return {Object} Body.
 */
export function mediaBody( kind, media ) {
	const out = { kind, source: media.source || 'file' };
	[
		'attachment_id',
		'poster_id',
		'duration_sec',
		'required_percent',
		'flags',
	].forEach( ( k ) => {
		if ( null !== media[ k ] && undefined !== media[ k ] ) {
			out[ k ] = Number( media[ k ] ) || 0;
		}
	} );
	[ 'url', 'embed', 'ref' ].forEach( ( k ) => {
		if ( media[ k ] ) {
			out[ k ] = String( media[ k ] );
		}
	} );
	if ( 'file' !== out.source ) {
		delete out.attachment_id;
	}
	return out;
}

/**
 * Whether a media shape has what its source needs (else it is not saved yet).
 *
 * @param {Object} media Media.
 * @return {boolean} Complete.
 */
export function complete( media ) {
	switch ( media.source ) {
		case 'file':
			return Number( media.attachment_id ) > 0;
		case 'youtube':
		case 'vimeo':
		case 'external':
			return !! media.url;
		case 'embed':
		case 'shortcode':
			return !! media.embed;
		default:
			return !! media.ref;
	}
}

/**
 * The form.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.pane     R272 answer.
 * @param {Object}   props.unit     Unit header.
 * @param {Function} props.setForm  ( fields ).
 * @param {Function} props.reload   ().
 * @param {boolean}  props.readOnly Another language (the media is the same in every language).
 * @return {Element} Form.
 */
export default function MediaForm( {
	api,
	pane,
	unit,
	setForm,
	reload,
	readOnly,
} ) {
	const kind = unit.kind;
	const saved = pane.form.media;
	const fresh = () => ( {
		source: 'video' === kind ? 'youtube' : 'file',
		flags: 0,
	} );
	const [ draft, setDraft ] = useState( () => saved || fresh() );
	const [ error, setError ] = useState( '' );
	const lang = api.lang;
	const types = ( api.boot.media && api.boot.media.types ) || [];
	// The form shows the draft: the saved media, or a source picked whose file or URL is not given yet.
	useEffect( () => {
		setDraft( saved || fresh() );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- when the saved media changes.
	}, [ saved ] );
	const media = draft;

	const put = ( changes, label ) => {
		const next = { ...media, ...changes };
		setDraft( next );
		if ( ! complete( next ) ) {
			return Promise.resolve();
		}
		const old = saved;
		setError( '' );
		setForm( { media: next } );
		return writeField( api, {
			label,
			method: 'PUT',
			path: ROUTES.R220( unit.id ),
			data: mediaBody( kind, next ),
			undo: old
				? {
						method: 'PUT',
						path: ROUTES.R220( unit.id ),
						data: mediaBody( kind, old ),
				  }
				: { method: 'DELETE', path: ROUTES.R220( unit.id ) },
			reload,
			apply: ( answer ) =>
				answer &&
				answer.media &&
				setForm( {
					media: {
						...answer.media,
						file: next.file || null,
						poster: next.poster || null,
					},
				} ),
			show: ( answer, back ) => {
				if ( back ) {
					setForm( {
						media:
							answer && answer.media
								? {
										...answer.media,
										file: old && old.file,
										poster: old && old.poster,
								  }
								: old,
					} );
				}
			},
		} ).catch( ( e ) => setError( attachmentError( e ) ) );
	};

	const removeAll = () => {
		const old = saved;
		setForm( { media: null } );
		return writeField( api, {
			label: __( 'Remove the media', 'rooster-lms' ),
			method: 'DELETE',
			path: ROUTES.R220( unit.id ),
			toast: true,
			undo: {
				method: 'PUT',
				path: ROUTES.R220( unit.id ),
				data: mediaBody( kind, old ),
			},
			reload,
			show: ( a, back ) =>
				back &&
				setForm( {
					media:
						a && a.media
							? { ...a.media, file: old.file, poster: old.poster }
							: old,
				} ),
		} ).catch( () => {} );
	};

	const addTrack = () => {
		if ( ! saved ) {
			return;
		}
		openMediaFrame( {
			title: __( 'Add captions (.vtt)', 'rooster-lms' ),
			onSelect: ( file ) => {
				if ( ! /\.vtt$/i.test( file.filename || file.url || '' ) ) {
					setError(
						__( 'Captions are WebVTT files (.vtt).', 'rooster-lms' )
					);
					return;
				}
				api.rest( ROUTES.R222( saved.id ), {
					method: 'POST',
					data: {
						attachment_id: file.id,
						track_lang: lang.current || lang.default,
						kind: 'captions',
						label: file.title || '',
					},
				} ).then(
					( track ) =>
						setForm( {
							media: {
								...saved,
								tracks: [
									...( saved.tracks || [] ),
									track.track || track,
								],
							},
						} ),
					( e ) => setError( attachmentError( e ) )
				);
			},
		} );
	};
	const removeTrack = ( track ) =>
		api
			.rest( ROUTES.R223( saved.id, track.id ), { method: 'DELETE' } )
			.then(
				() =>
					setForm( {
						media: {
							...saved,
							tracks: ( saved.tracks || [] ).filter(
								( t ) => t.id !== track.id
							),
						},
					} ),
				( e ) => setError( attachmentError( e ) )
			);

	const source = media.source || 'file';
	const flags = Number( media.flags ) || 0;
	const mime = { video: 'video', audio: 'audio', pdf: 'application/pdf' }[
		kind
	];

	return (
		<div className="rl-cb-kindform">
			{ error && <Notice tone="warning">{ error }</Notice> }
			{ ! saved && (
				<Notice tone="info">
					{ 'pdf' === kind
						? __(
								'Choose the PDF learners read in the lesson.',
								'rooster-lms'
						  )
						: __(
								'Choose where the lesson’s media comes from.',
								'rooster-lms'
						  ) }
				</Notice>
			) }
			<SelectField
				name="source"
				label={ __( 'Source', 'rooster-lms' ) }
				options={ sourcesFor( kind, saved ? saved.source : '' ) }
				value={ source }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					put(
						{ source: v },
						__( 'Change the media source', 'rooster-lms' )
					)
				}
			/>
			{ 'file' === source && (
				<MediaPicker
					name="file"
					label={
						'pdf' === kind
							? __( 'PDF file', 'rooster-lms' )
							: __( 'File', 'rooster-lms' )
					}
					type={ mime }
					allowed={ types }
					value={
						media.file ||
						( media.attachment_id
							? {
									id: media.attachment_id,
									title: '#' + media.attachment_id,
							  }
							: null )
					}
					lang={ lang }
					readOnly={ readOnly }
					onCommit={ ( file ) =>
						file
							? put(
									{
										attachment_id: file.id,
										file: {
											id: file.id,
											url: file.url,
											title: file.title,
											mime: file.mime,
										},
									},
									__( 'Change the file', 'rooster-lms' )
							  )
							: removeAll()
					}
				/>
			) }
			{ [ 'youtube', 'vimeo', 'external' ].includes( source ) && (
				<TextInput
					name="url"
					type="url"
					label={ __( 'URL', 'rooster-lms' ) }
					placeholder="https://"
					maxLength={ 2000 }
					value={ media.url || '' }
					lang={ lang }
					readOnly={ readOnly }
					onCommit={ ( v ) =>
						put(
							{ url: v },
							__( 'Change the media URL', 'rooster-lms' )
						)
					}
				/>
			) }
			{ [ 'embed', 'shortcode' ].includes( source ) && (
				<TextArea
					name="embed"
					label={
						'shortcode' === source
							? __( 'Shortcode', 'rooster-lms' )
							: __( 'Embed code', 'rooster-lms' )
					}
					help={ __(
						'Iframes of the allowed video sites; other HTML only from people allowed to post it.',
						'rooster-lms'
					) }
					rows={ 3 }
					value={ media.embed || '' }
					lang={ lang }
					readOnly={ readOnly }
					onCommit={ ( v ) =>
						put(
							{ embed: v },
							__( 'Change the embed code', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'video' === kind && (
				<MediaPicker
					name="poster"
					label={ __( 'Poster image', 'rooster-lms' ) }
					type="image"
					value={
						media.poster ||
						( media.poster_id
							? {
									id: media.poster_id,
									title: '#' + media.poster_id,
							  }
							: null )
					}
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( file ) =>
						put(
							file
								? {
										poster_id: file.id,
										poster: {
											id: file.id,
											url: file.url,
											title: file.title,
											mime: file.mime,
										},
								  }
								: { poster_id: 0, poster: null },
							__( 'Change the poster', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'pdf' !== kind && (
				<DurationField
					name="length"
					label={ __( 'Length', 'rooster-lms' ) }
					help={ __(
						'Needed for “required %” when the player cannot tell (embeds, external files).',
						'rooster-lms'
					) }
					value={ media.duration_sec || null }
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( s ) =>
						put(
							{ duration_sec: s || 0 },
							__( 'Change the length', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'pdf' === kind ? (
				<ToggleField
					name="required_percent"
					label={ __( 'Read all', 'rooster-lms' ) }
					text={ __(
						'The lesson completes once every page was shown',
						'rooster-lms'
					) }
					checked={ 100 === Number( media.required_percent ) }
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( v ) =>
						put(
							{ required_percent: v ? 100 : 0 },
							__( 'Change “read all”', 'rooster-lms' )
						)
					}
				/>
			) : (
				<NumberInput
					name="required_percent"
					label={ __( 'Required %', 'rooster-lms' ) }
					help={ __(
						'How much learners watch or listen to before the lesson completes (0 = no rule).',
						'rooster-lms'
					) }
					min={ 0 }
					max={ 100 }
					unit="%"
					value={ media.required_percent || 0 }
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( v ) =>
						put(
							{ required_percent: v || 0 },
							__( 'Change the required share', 'rooster-lms' )
						)
					}
				/>
			) }
			{ ( 'file' === source || 'pdf' === kind ) && (
				<ToggleField
					name="download"
					label={ __( 'Allow download', 'rooster-lms' ) }
					checked={ hasFlag( flags, DOWNLOAD ) }
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( v ) =>
						put(
							{ flags: withFlag( flags, DOWNLOAD, v ) },
							__( 'Change “allow download”', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'pdf' !== kind && (
				<ToggleField
					name="autoplay"
					label={ __( 'Play the next lesson', 'rooster-lms' ) }
					text={ __(
						'When the media ends, the next lesson opens',
						'rooster-lms'
					) }
					checked={ hasFlag( flags, AUTOPLAY ) }
					lang={ lang }
					readOnly={ readOnly || ! saved }
					onCommit={ ( v ) =>
						put(
							{ flags: withFlag( flags, AUTOPLAY, v ) },
							__( 'Change “play the next lesson”', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'pdf' !== kind && saved && (
				<FieldRow
					name="captions"
					label={ __( 'Captions', 'rooster-lms' ) }
					lang={ lang }
					wide
				>
					{ () => (
						<div className="rl-cb-tracks">
							{ ( saved.tracks || [] ).length ? (
								<ul className="rl-cb-tracks__list">
									{ saved.tracks.map( ( t ) => (
										<li key={ t.id }>
											<span>
												{ ( t.label || t.kind ) +
													' · ' +
													String(
														t.lang || ''
													).toUpperCase() }
											</span>{ ' ' }
											{ ! readOnly && (
												<Button
													size="sm"
													variant="ghost"
													onClick={ () =>
														removeTrack( t )
													}
												>
													{ __(
														'Remove',
														'rooster-lms'
													) }
												</Button>
											) }
										</li>
									) ) }
								</ul>
							) : (
								<p className="rl-obp-muted">
									{ __( 'No captions yet.', 'rooster-lms' ) }
								</p>
							) }
							{ ! readOnly && (
								<Button
									size="sm"
									variant="outline"
									onClick={ addTrack }
								>
									{ sprintf(
										/* translators: %s: language code ("EN"). */
										__(
											'Add captions (%s)…',
											'rooster-lms'
										),
										String(
											lang.current || lang.default
										).toUpperCase()
									) }
								</Button>
							) }
						</div>
					) }
				</FieldRow>
			) }
			{ saved && ! readOnly && (
				<p>
					<button
						type="button"
						className="rl-ob-link"
						onClick={ removeAll }
					>
						{ __(
							'Remove the media (the lesson becomes a text lesson)',
							'rooster-lms'
						) }
					</button>
				</p>
			) }
			{ saved && ! saved.usable && (
				<Notice tone="warning">
					{ __(
						'This source cannot play on this site (its plugin is not active).',
						'rooster-lms'
					) }
				</Notice>
			) }
		</div>
	);
}
