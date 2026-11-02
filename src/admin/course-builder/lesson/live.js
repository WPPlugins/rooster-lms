/**
 * The Live and Stream lesson forms (W2 cb1; lazy chunk course-builder-kind-live; CB1-D03): the lesson's session
 * through the Live services' own routes (POST /live/sessions with placement lesson and the unit — the first time the
 * form has what the provider needs — then PATCH /live/sessions/{id} per field). Provider (the ones this site has set
 * up; Stream for an embedded stream), start (wall time in the session's zone), zone, duration, the meeting link
 * (Meeting link provider) or the stream and studio links (Stream). Links are never shown back (only whether one is
 * set). Repeats, attendance and the recording are on the lesson's live page.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { FieldRow, NumberInput, TextInput } from '../../kit/fields';
import { SelectField } from '../../kit/select-field';
import { Notice } from '../../kit/ui';
import MaterialQr from '../material-qr';
import { writeField } from './common';
import { kitClass } from '../../kit/chrome-kit';

/**
 * What a provider needs before its session can be created.
 *
 * @param {string} provider Provider.
 * @return {Array<string>} provider_input keys.
 */
export function needs( provider ) {
	if ( 'link' === provider ) {
		return [ 'join_url' ];
	}
	if ( 'stream' === provider ) {
		return [ 'stream_url' ];
	}
	return [];
}

/**
 * The form.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.pane     R272 answer.
 * @param {Object}   props.unit     Unit header.
 * @param {Function} props.setForm  ( fields ).
 * @param {Function} props.onLesson ( unitId, patch ).
 * @param {string}   props.provider Provider picked when the lesson was created.
 * @param {boolean}  props.readOnly Another language.
 * @return {Element} Form.
 */
export default function LiveForm( {
	api,
	pane,
	unit,
	setForm,
	onLesson,
	provider: hint,
	readOnly,
} ) {
	const session = pane.form.session;
	const picker = pane.form.picker || {};
	const zone =
		pane.form.zone || ( api.boot.time && api.boot.time.zone ) || 'UTC';
	const options = ( picker.providers || [] )
		.filter( ( p ) => p.available )
		.map( ( p ) => ( { value: p.key, label: p.label } ) );
	if ( picker.stream ) {
		options.push( {
			value: 'stream',
			label: __( 'Live stream (embedded)', 'rooster-lms' ),
		} );
	}
	const first =
		( 'stream' === unit.kind && 'stream' ) ||
		hint ||
		( options[ 0 ] && options[ 0 ].value ) ||
		'link';
	const [ draft, setDraft ] = useState( () => ( {
		provider: first,
		timezone: zone,
		starts_local: '',
		duration_min: 60,
		provider_input: {},
	} ) );
	const [ error, setError ] = useState( '' );
	const lang = api.lang;
	const course =
		( api.course && api.course.id ) ||
		( pane.courses && pane.courses[ 0 ] ) ||
		0;

	const take = ( answer ) => {
		if ( ! answer || ! answer.id ) {
			return;
		}
		const next = {
			...( session || {} ),
			id: answer.id,
			provider: answer.provider,
			state: answer.state,
			timezone: answer.timezone,
			scheduled: answer.scheduled,
			starts_local: answer.starts_local
				? String( answer.starts_local ).slice( 0, 16 )
				: '',
			duration_min: answer.duration_min,
			rrule: answer.rrule,
			recurrence_text: answer.recurrence_text,
			page_url:
				( answer.links && answer.links.page ) ||
				( session && session.page_url ) ||
				'',
		};
		setForm( { session: next } );
		const kind = 'stream' === answer.provider ? 'stream' : 'live';
		if ( kind !== unit.kind ) {
			onLesson( unit.id, { kind } );
		}
	};

	const create = ( changes ) => {
		const next = {
			...draft,
			...changes,
			provider_input: {
				...draft.provider_input,
				...( changes.provider_input || {} ),
			},
		};
		setDraft( next );
		const missing = needs( next.provider ).filter(
			( k ) => ! next.provider_input[ k ]
		);
		if ( missing.length ) {
			return Promise.resolve();
		}
		setError( '' );
		return api
			.rest( ROUTES.live(), {
				method: 'POST',
				data: {
					placement: 'lesson',
					unit_id: unit.id,
					course_id: course,
					title: unit.title,
					provider: next.provider,
					timezone: next.timezone,
					starts_local: next.starts_local,
					duration_min: next.duration_min,
					provider_input: next.provider_input,
				},
			} )
			.then( take, ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The meeting was not created.', 'rooster-lms' )
				)
			);
	};

	const change = ( field, value, label, old ) => {
		if ( ! session ) {
			return create(
				'provider_input' === field
					? { provider_input: value }
					: { [ field ]: value }
			);
		}
		setError( '' );
		return writeField( api, {
			label,
			method: 'PATCH',
			path: ROUTES.live( session.id ),
			data: { [ field ]: value },
			undoData: undefined === old ? undefined : { [ field ]: old },
			apply: take,
			show: ( a, back ) => back && a && take( a ),
		} ).catch( ( e ) => setError( ( e && e.message ) || '' ) );
	};

	const shown = session || draft;
	const provider = shown.provider;
	const has = ( key ) =>
		session
			? session[ 'has_' + key.replace( '_url', '' ) ]
			: !! draft.provider_input[ key ];

	return (
		<div className="rl-cb-kindform">
			{ error && <Notice tone="warning">{ error }</Notice> }
			{ ! session && (
				<Notice tone="info">
					{ needs( provider ).length
						? __(
								'Give the link below and the lesson’s meeting is created.',
								'rooster-lms'
						  )
						: __(
								'Pick the date and the lesson’s meeting is created.',
								'rooster-lms'
						  ) }
				</Notice>
			) }
			{ ! options.length && (
				<Notice tone="warning">
					{ __(
						'No meeting provider is set up yet: set one up in Live settings.',
						'rooster-lms'
					) }
				</Notice>
			) }
			<SelectField
				name="provider"
				label={ __( 'Where it meets', 'rooster-lms' ) }
				options={ options }
				value={ provider }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					session
						? change(
								'provider',
								v,
								__(
									'Change where the lesson meets',
									'rooster-lms'
								),
								session.provider
						  )
						: setDraft( { ...draft, provider: v } )
				}
			/>
			<FieldRow
				name="starts_local"
				label={ __( 'Starts', 'rooster-lms' ) }
				lang={ lang }
			>
				{ ( { id, describedBy } ) => (
					<span className="rl-kit-datetime">
						<input
							id={ id }
							className={ kitClass( 'rooster-lms-input' ) }
							type="datetime-local"
							defaultValue={ ( shown.starts_local || '' ).replace(
								' ',
								'T'
							) }
							key={ shown.starts_local || 'none' }
							readOnly={ readOnly }
							aria-describedby={ describedBy }
							onBlur={ ( e ) => {
								const v = e.target.value.replace( 'T', ' ' );
								if ( v !== ( shown.starts_local || '' ) ) {
									change(
										'starts_local',
										v,
										__( 'Change the start', 'rooster-lms' ),
										session
											? session.starts_local
											: undefined
									);
								}
							} }
						/>
						<span className="rl-kit-datetime__zone">
							{ sprintf(
								/* translators: %s: time zone ("Europe/Athens"). */
								__( 'Time in %s', 'rooster-lms' ),
								shown.timezone || zone
							) }
						</span>
					</span>
				) }
			</FieldRow>
			<TextInput
				name="timezone"
				label={ __( 'Time zone', 'rooster-lms' ) }
				value={ shown.timezone || zone }
				maxLength={ 64 }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					change(
						'timezone',
						v,
						__( 'Change the time zone', 'rooster-lms' ),
						session ? session.timezone : undefined
					)
				}
			/>
			<NumberInput
				name="duration_min"
				label={ __( 'Duration', 'rooster-lms' ) }
				min={ 1 }
				max={ 1440 }
				unit={ __( 'min', 'rooster-lms' ) }
				value={ shown.duration_min || 60 }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					change(
						'duration_min',
						v,
						__( 'Change the duration', 'rooster-lms' ),
						session ? session.duration_min : undefined
					)
				}
			/>
			{ 'link' === provider && (
				<TextInput
					name="join_url"
					type="url"
					label={ __( 'Meeting link', 'rooster-lms' ) }
					help={
						has( 'join_url' )
							? __(
									'A link is set; type a new one to replace it.',
									'rooster-lms'
							  )
							: __(
									'Learners join through this link (it stays hidden until the lesson opens).',
									'rooster-lms'
							  )
					}
					placeholder="https://"
					value=""
					maxLength={ 2000 }
					lang={ lang }
					readOnly={ readOnly }
					onCommit={ ( v ) =>
						v &&
						change(
							'provider_input',
							{ join_url: v },
							__( 'Change the meeting link', 'rooster-lms' )
						)
					}
				/>
			) }
			{ 'stream' === provider && (
				<>
					<TextInput
						name="stream_url"
						type="url"
						label={ __( 'Stream link', 'rooster-lms' ) }
						help={
							has( 'stream_url' )
								? __(
										'A link is set; type a new one to replace it.',
										'rooster-lms'
								  )
								: __(
										'The embeddable link of the stream (YouTube Live, Vimeo, …).',
										'rooster-lms'
								  )
						}
						placeholder="https://"
						value=""
						maxLength={ 2000 }
						lang={ lang }
						readOnly={ readOnly }
						onCommit={ ( v ) =>
							v &&
							change(
								'provider_input',
								{ stream_url: v },
								__( 'Change the stream link', 'rooster-lms' )
							)
						}
					/>
					<TextInput
						name="studio_url"
						type="url"
						label={ __( 'Studio link', 'rooster-lms' ) }
						help={ __(
							'Where the trainer runs the stream (only trainers see it).',
							'rooster-lms'
						) }
						placeholder="https://"
						value=""
						maxLength={ 2000 }
						lang={ lang }
						readOnly={ readOnly }
						onCommit={ ( v ) =>
							v &&
							change(
								'provider_input',
								{ studio_url: v },
								__( 'Change the studio link', 'rooster-lms' )
							)
						}
					/>
				</>
			) }
			{ session && session.recurrence_text && (
				<p className="rl-obp-muted">{ session.recurrence_text }</p>
			) }
			{ session && (
				<MaterialQr
					api={ api }
					kind="unit"
					id={ unit.id }
					readOnly={ readOnly }
				/>
			) }
			{ session && session.page_url && (
				<p>
					<a
						href={ session.page_url }
						target="_blank"
						rel="noreferrer"
					>
						{ __(
							'Repeats, attendance and the recording: the lesson’s live page',
							'rooster-lms'
						) }
					</a>
				</p>
			) }
		</div>
	);
}
