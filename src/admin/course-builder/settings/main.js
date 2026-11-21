/**
 * Settings › Main (lazy chunk course-builder-settings-main; W2 cb2): the name and its address (the slug follows the
 * name until it is typed by hand; Greek transliterated), the excerpt, the course image, the categories, the level,
 * the badge with its dates, featured, the stated durations and the intro video (a file from the media library, or a
 * YouTube / Vimeo / video URL with a preview loaded on demand). Name, excerpt and image are the post of the language
 * shown; categories and the rest belong to every language.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { NumberInput, TextArea, TextInput, ToggleField } from '../../kit/fields';
import { MultiSelectField, SelectField } from '../../kit/select-field';
import { MediaPicker } from '../../kit/media';
import { DateTimeField } from '../../kit/datetime';
import { Button } from '../../kit/ui';
import { follows, fromName } from '../../persons/slug';
import { restPath } from '../contract';
import { Loaded, Part, saveDetail } from './parts';
import {
	bindRev,
	coursePath,
	holdGroup,
	saveGroup,
	seenRevs,
	translating,
	useSection,
	withRevs,
} from './store';

/** Longest slug. */
const SLUG_MAX = 190;

/**
 * The provider of a video URL: youtube, vimeo, external, or '' (not a URL).
 *
 * @param {string} url URL.
 * @return {string} Source.
 */
export function videoSource( url ) {
	const u = String( url || '' ).trim();
	if ( ! /^https?:\/\/\S+$/i.test( u ) ) {
		return '';
	}
	if (
		/^https?:\/\/(www\.|m\.)?(youtube\.com|youtu\.be|youtube-nocookie\.com)\//i.test(
			u
		)
	) {
		return 'youtube';
	}
	if ( /^https?:\/\/(www\.|player\.)?vimeo\.com\//i.test( u ) ) {
		return 'vimeo';
	}
	return 'external';
}

/**
 * The embed URL of a YouTube or Vimeo link ('' = none).
 *
 * @param {string} url URL.
 * @return {string} Embed URL.
 */
export function embedUrl( url ) {
	const u = String( url || '' );
	let m =
		/(?:youtu\.be\/|[?&]v=|\/embed\/|\/shorts\/)([A-Za-z0-9_-]{6,20})/.exec(
			u
		);
	if ( m && 'youtube' === videoSource( u ) ) {
		return 'https://www.youtube-nocookie.com/embed/' + m[ 1 ];
	}
	m = /vimeo\.com\/(?:video\/)?(\d{4,12})/.exec( u );
	if ( m ) {
		return 'https://player.vimeo.com/video/' + m[ 1 ];
	}
	return '';
}

/**
 * The intro video: a file, or a URL with its preview (an embed loads only when asked: no third-party request on
 * opening the builder).
 *
 * @param {Object} props       Props.
 * @param {Object} props.api   CourseBuilderApi.
 * @param {Object} props.state useSection( 'main' ) state.
 * @return {Element} Field.
 */
function IntroVideo( { api, state } ) {
	const intro = state.data.intro;
	const [ preview, setPreview ] = useState( false );
	const readOnly = translating( api );
	const path = restPath( coursePath( api, '/intro-media' ), api.lang );
	const bodyOf = ( m ) =>
		m
			? {
					kind: 'video',
					source: m.source,
					attachment_id: m.attachment_id || 0,
					url: m.attachment_id ? '' : m.url,
			  }
			: null;
	const write = ( next, label ) => {
		const old = intro;
		const set = ( m ) => state.patch( ( d ) => ( { ...d, intro: m } ) );
		set( next );
		// W2 review C-9: the body and its Undo carry the newest intro rev this page knows when they are sent.
		const data = bindRev(
			api,
			'intro',
			state.data.revs,
			next ? bodyOf( next ) : {}
		);
		const done = holdGroup( 'intro' );
		const undo = old
			? {
					method: 'PUT',
					path,
					data: bindRev( api, 'intro', null, bodyOf( old ) ),
			  }
			: {
					method: 'DELETE',
					path,
					data: bindRev( api, 'intro', null, {} ),
			  };
		const take = ( answer ) => {
			if ( answer && answer.revs ) {
				seenRevs( api, answer.revs );
				state.patch( ( d ) => withRevs( d, answer.revs ) );
			}
		};
		return api
			.save( {
				label,
				method: next ? 'PUT' : 'DELETE',
				path,
				data,
				tab: 'settings',
				undo,
				revert: ( answer ) => {
					set( old );
					take( answer );
				},
				apply: take,
			} )
			.then( ( answer ) => {
				done();
				if ( null === answer ) {
					state.reload();
				}
				return answer;
			} )
			.catch( ( e ) => {
				done();
				set( old );
				throw e;
			} );
	};
	const isUrl = intro && ! intro.attachment_id;
	const embed = isUrl ? embedUrl( intro.url ) : '';
	return (
		<>
			<MediaPicker
				label={ __( 'Intro video', 'rooster-lms' ) }
				name="intro"
				lang={ api.lang }
				type="video"
				readOnly={ readOnly }
				help={ __(
					'A video from the media library, or paste a YouTube, Vimeo or video address below.',
					'rooster-lms'
				) }
				value={
					intro && intro.attachment_id
						? {
								id: intro.attachment_id,
								url: intro.url,
								title: intro.url.split( '/' ).pop(),
						  }
						: null
				}
				onCommit={ ( file ) =>
					write(
						file
							? {
									source: 'file',
									attachment_id: file.id,
									url: file.url,
							  }
							: null,
						file
							? __( 'Set the intro video', 'rooster-lms' )
							: __( 'Remove the intro video', 'rooster-lms' )
					)
				}
			/>
			<TextInput
				label={ __( 'Intro video address', 'rooster-lms' ) }
				name="intro_url"
				type="url"
				lang={ api.lang }
				readOnly={ readOnly }
				maxLength={ 2000 }
				placeholder="https://www.youtube.com/watch?v=…"
				value={ isUrl ? intro.url : '' }
				onCommit={ ( v ) => {
					if ( '' === v ) {
						return isUrl
							? write(
									null,
									__(
										'Remove the intro video',
										'rooster-lms'
									)
							  )
							: null;
					}
					const source = videoSource( v );
					if ( ! source ) {
						return Promise.reject(
							new Error(
								__(
									'Paste a full address starting with https://.',
									'rooster-lms'
								)
							)
						);
					}
					setPreview( false );
					return write(
						{ source, attachment_id: 0, url: v },
						__( 'Set the intro video', 'rooster-lms' )
					);
				} }
			/>
			{ intro && (
				<div className="rl-cb-video">
					{ intro.attachment_id || 'external' === intro.source ? (
						// eslint-disable-next-line jsx-a11y/media-has-caption -- a preview for the author; captions are the lesson's.
						<video
							className="rl-cb-video__player"
							src={ intro.url }
							controls
							preload="metadata"
						/>
					) : null }
					{ embed && ! preview && (
						<Button
							size="sm"
							variant="outline"
							onClick={ () => setPreview( true ) }
						>
							{ sprintf(
								/* translators: %s: YouTube or Vimeo. */
								__( 'Preview from %s', 'rooster-lms' ),
								'youtube' === intro.source ? 'YouTube' : 'Vimeo'
							) }
						</Button>
					) }
					{ embed && preview && (
						<iframe
							className="rl-cb-video__player"
							src={ embed }
							title={ __( 'Intro video preview', 'rooster-lms' ) }
							allow="encrypted-media; picture-in-picture"
							allowFullScreen
						/>
					) }
				</div>
			) }
		</>
	);
}

/**
 * The section.
 *
 * @param {Object} props      Props.
 * @param {Object} props.api  CourseBuilderApi.
 * @param {Object} props.data Settings tab data (MA details, choices).
 * @return {Element} Section.
 */
export default function Main( { api, data } ) {
	const state = useSection( api, 'main' );
	const d = data.details || {};
	const choices = data.choices || { levels: [], badges: [] };
	const zone = ( api.boot.time && api.boot.time.zone ) || 'UTC';
	const other = translating( api );
	const setDetails = ( values ) =>
		api.patchData( 'settings', ( s ) => {
			const details = { ...s.details };
			if ( 'level_id' in values ) {
				details.level = values.level_id
					? choices.levels.find(
							( l ) => l.id === values.level_id
					  ) || {
							id: values.level_id,
					  }
					: null;
			}
			if ( 'badge_id' in values ) {
				details.badge = values.badge_id
					? {
							...( choices.badges.find(
								( b ) => b.id === values.badge_id
							) || {} ),
							id: values.badge_id,
					  }
					: null;
			}
			[
				'is_featured',
				'code',
				'length_minutes',
				'duration_label',
				'video_duration_label',
				'badge_from',
				'badge_until',
			].forEach( ( k ) => {
				if ( k in values ) {
					details[ k ] = values[ k ];
				}
			} );
			return { ...s, details };
		} );
	const detail = ( group, key, label, value, old, coalesce ) =>
		saveDetail( api, {
			label,
			group,
			patch: { [ key ]: value },
			old: { [ key ]: old },
			set: setDetails,
			coalesce,
		} );
	const post = ( values, old, label, group, coalesce ) =>
		saveGroup( api, {
			label,
			path: coursePath( api, '/builder/post' ),
			data: values,
			old,
			group,
			revs: state.data && state.data.revs,
			coalesce,
			set: ( v ) =>
				state.patch( ( s ) => {
					const next = { ...s, post: { ...s.post } };
					[ 'title', 'slug', 'excerpt' ].forEach( ( k ) => {
						if ( k in v ) {
							next.post[ k ] = v[ k ];
						}
					} );
					if ( 'categories' in v ) {
						next.categories = {
							...s.categories,
							ids: v.categories,
						};
					}
					if ( 'image_id' in v ) {
						next.image = v.image_id ? v.image || s.image : null;
					}
					return next;
				} ),
			onRevs: ( revs ) => state.patch( ( s ) => withRevs( s, revs ) ),
			onAnswer: ( answer ) => {
				if ( answer && answer.course ) {
					api.setCourse( answer.course );
				}
				if ( answer && answer.image !== undefined ) {
					state.patch( ( s ) => ( { ...s, image: answer.image } ) );
				}
			},
			reload: state.reload,
		} );
	return (
		<Loaded state={ state }>
			{ ( m ) => (
				<>
					<TextInput
						label={ __( 'Course name', 'rooster-lms' ) }
						name="title"
						lang={ api.lang }
						translatable
						required
						maxLength={ 200 }
						value={ m.post.title }
						onCommit={ ( v ) => {
							const values = { title: v };
							const old = { title: m.post.title };
							if (
								follows(
									m.post.slug,
									m.post.title,
									SLUG_MAX,
									'-'
								)
							) {
								values.slug = fromName( v, SLUG_MAX, '-' );
								old.slug = m.post.slug;
							}
							return post(
								values,
								old,
								__( 'Rename the course', 'rooster-lms' ),
								'title',
								'title'
							);
						} }
					/>
					<TextInput
						label={ __( 'Address', 'rooster-lms' ) }
						name="slug"
						lang={ api.lang }
						translatable
						maxLength={ SLUG_MAX }
						help={
							m.post.link
								? sprintf(
										/* translators: %s: the course page's address. */
										__(
											'The last part of %s. It follows the name until you change it here.',
											'rooster-lms'
										),
										m.post.link
								  )
								: __(
										'It follows the name until you change it here.',
										'rooster-lms'
								  )
						}
						value={ m.post.slug }
						onCommit={ ( v ) =>
							post(
								{ slug: fromName( v, SLUG_MAX, '-' ) || v },
								{ slug: m.post.slug },
								__( 'Change the address', 'rooster-lms' ),
								'slug',
								'slug'
							)
						}
					/>
					<TextArea
						label={ __( 'Excerpt', 'rooster-lms' ) }
						name="excerpt"
						lang={ api.lang }
						translatable
						rows={ 5 }
						help={ __(
							'One or two sentences for the catalogue cards.',
							'rooster-lms'
						) }
						value={ m.post.excerpt }
						onCommit={ ( v ) =>
							post(
								{ excerpt: v },
								{ excerpt: m.post.excerpt },
								__( 'Change the excerpt', 'rooster-lms' ),
								'excerpt',
								'excerpt'
							)
						}
					/>
					<MediaPicker
						label={ __( 'Course image', 'rooster-lms' ) }
						name="image"
						lang={ api.lang }
						translatable
						type="image"
						value={ m.image }
						onCommit={ ( file ) =>
							post(
								{
									image_id: file ? file.id : 0,
									image: file
										? {
												id: file.id,
												url: file.url,
												title: file.title,
										  }
										: null,
								},
								{
									image_id: m.image ? m.image.id : 0,
									image: m.image,
								},
								file
									? __(
											'Change the course image',
											'rooster-lms'
									  )
									: __(
											'Remove the course image',
											'rooster-lms'
									  ),
								'image'
							)
						}
					/>
					<MultiSelectField
						label={ __( 'Categories', 'rooster-lms' ) }
						name="categories"
						lang={ api.lang }
						number
						readOnly={ ! m.categories.can }
						options={ m.categories.choices }
						value={ m.categories.ids }
						onCommit={ ( ids ) =>
							post(
								{ categories: ids },
								{ categories: m.categories.ids },
								__( 'Change the categories', 'rooster-lms' ),
								'categories'
							)
						}
					/>
					<Part title={ __( 'On the course page', 'rooster-lms' ) } />
					<SelectField
						label={ __( 'Level', 'rooster-lms' ) }
						name="level"
						lang={ api.lang }
						number
						empty={ __( 'No level', 'rooster-lms' ) }
						options={ choices.levels.map( ( l ) => ( {
							value: l.id,
							label: l.label,
						} ) ) }
						value={ d.level ? d.level.id : '' }
						onCommit={ ( v ) =>
							detail(
								'level',
								'level_id',
								__( 'Change the level', 'rooster-lms' ),
								v,
								d.level ? d.level.id : 0
							)
						}
					/>
					<SelectField
						label={ __( 'Badge', 'rooster-lms' ) }
						name="badge"
						lang={ api.lang }
						number
						empty={ __( 'No badge', 'rooster-lms' ) }
						options={ choices.badges.map( ( b ) => ( {
							value: b.id,
							label: b.label,
						} ) ) }
						value={ d.badge ? d.badge.id : '' }
						onCommit={ ( v ) =>
							detail(
								'badge',
								'badge_id',
								__( 'Change the badge', 'rooster-lms' ),
								v,
								d.badge ? d.badge.id : 0
							)
						}
					/>
					{ d.badge && (
						<div className="rl-cb-inline">
							<DateTimeField
								label={ __(
									'Badge shown from',
									'rooster-lms'
								) }
								name="badge_from"
								lang={ api.lang }
								zone={ zone }
								value={ d.badge_from }
								help={ __( 'Empty: from now.', 'rooster-lms' ) }
								onCommit={ ( v ) =>
									detail(
										'badge',
										'badge_from',
										__(
											'Change when the badge shows',
											'rooster-lms'
										),
										v || '',
										d.badge_from || ''
									)
								}
							/>
							<DateTimeField
								label={ __( 'until', 'rooster-lms' ) }
								name="badge_until"
								lang={ api.lang }
								zone={ zone }
								value={ d.badge_until }
								help={ __( 'Empty: no end.', 'rooster-lms' ) }
								onCommit={ ( v ) =>
									detail(
										'badge',
										'badge_until',
										__(
											'Change when the badge ends',
											'rooster-lms'
										),
										v || '',
										d.badge_until || ''
									)
								}
							/>
						</div>
					) }
					<ToggleField
						label={ __( 'Featured', 'rooster-lms' ) }
						text={ __(
							'Show it first in the catalogue',
							'rooster-lms'
						) }
						name="is_featured"
						lang={ api.lang }
						checked={ !! d.is_featured }
						onCommit={ ( v ) =>
							detail(
								'featured',
								'is_featured',
								v
									? __( 'Feature the course', 'rooster-lms' )
									: __(
											'Stop featuring the course',
											'rooster-lms'
									  ),
								v,
								!! d.is_featured
							)
						}
					/>
					<TextInput
						label={ __( 'Course code', 'rooster-lms' ) }
						name="code"
						lang={ api.lang }
						maxLength={ 32 }
						placeholder={ __( 'e.g. N-102', 'rooster-lms' ) }
						help={ __(
							'Shown before the title in the course index and sorted by in its "Course code" order. The same in every language.',
							'rooster-lms'
						) }
						value={ d.code || '' }
						onCommit={ ( v ) =>
							detail(
								'code',
								'code',
								__( 'Change the course code', 'rooster-lms' ),
								v,
								d.code || ''
							)
						}
					/>
					<NumberInput
						label={ __( 'Length in minutes', 'rooster-lms' ) }
						name="length_minutes"
						lang={ api.lang }
						min={ 0 }
						max={ 60000 }
						unit={ __( 'minutes', 'rooster-lms' ) }
						help={ __(
							'The whole course, for the catalogue’s Duration filter (under 3 hours, 3 to 8 hours, over 8 hours). 0: not given.',
							'rooster-lms'
						) }
						value={ d.length_minutes || 0 }
						onCommit={ ( v ) =>
							detail(
								'length_minutes',
								'length_minutes',
								__( 'Change the course length', 'rooster-lms' ),
								v || 0,
								d.length_minutes || 0
							)
						}
					/>
					<TextInput
						label={ __( 'Duration', 'rooster-lms' ) }
						name="duration_label"
						lang={ api.lang }
						translatable
						maxLength={ 100 }
						placeholder={ __( 'e.g. 12 hours', 'rooster-lms' ) }
						help={ __(
							'As the course page states it.',
							'rooster-lms'
						) }
						value={ d.duration_label || '' }
						onCommit={ ( v ) =>
							detail(
								'duration_label',
								'duration_label',
								__( 'Change the duration', 'rooster-lms' ),
								v,
								d.duration_label || '',
								'duration_label'
							)
						}
					/>
					<TextInput
						label={ __( 'Video duration', 'rooster-lms' ) }
						name="video_duration_label"
						lang={ api.lang }
						translatable
						maxLength={ 100 }
						placeholder={ __(
							'e.g. 3 h 20 min of video',
							'rooster-lms'
						) }
						value={ d.video_duration_label || '' }
						onCommit={ ( v ) =>
							detail(
								'video_duration_label',
								'video_duration_label',
								__(
									'Change the video duration',
									'rooster-lms'
								),
								v,
								d.video_duration_label || '',
								'video_duration_label'
							)
						}
					/>
					<IntroVideo api={ api } state={ state } />
					{ other && (
						<p className="rl-cb-muted">
							{ __(
								'Categories, level, badge, code, length and the intro video are the same in every language.',
								'rooster-lms'
							) }
						</p>
					) }
				</>
			) }
		</Loaded>
	);
}
