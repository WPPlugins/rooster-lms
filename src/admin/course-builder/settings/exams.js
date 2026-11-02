/**
 * Settings › Exam rules (lazy chunk course-builder-settings-live; W2 cb2; M4C-PLAN 10): per quiz of the course, its
 * exam window, when learners see results, what they see, timing and retakes. Each rule inherits the quiz's own until
 * it is changed here; organisations may change it for their learners unless it is locked. A quiz's rules load when
 * it opens (R73) and every change saves the quiz's row at once (R74, organisation 0). AQ T6r (T6's request 3): after
 * free's rules the extra fields a placement may set (Sections::extra_fields(), headed by their group, with their help
 * and "Lock for organisations" where organisations may set them), and under "Going back" why it stays off in a quiz
 * that chooses its questions as the learner answers (R73's `adaptive`).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { utcToLocal, localToUtc } from '../../kit/datetime';
import { Notice } from '../../kit/ui';
import { Table } from '../../kit/table';
import { Loaded } from './parts';
import { translating, useSection } from './store';
import { kitClass } from '../../kit/chrome-kit';

/**
 * A value as the select shows it ('' = inherit).
 *
 * @param {*} v Value.
 * @return {string} Option value.
 */
export function optionValue( v ) {
	if ( null === v || undefined === v ) {
		return '';
	}
	if ( true === v ) {
		return '1';
	}
	if ( false === v ) {
		return '0';
	}
	return String( v );
}

/**
 * A select's value as the policy stores it.
 *
 * @param {Object} field Field definition.
 * @param {string} v     Option value.
 * @return {*} Value (null = inherit).
 */
export function policyValue( field, v ) {
	if ( '' === v || null === v || undefined === v ) {
		return null;
	}
	if ( 'bool' === field.type ) {
		return '1' === String( v );
	}
	if ( 'int' === field.type || 'number' === field.type ) {
		return Number( v );
	}
	return String( v );
}

/**
 * A number field's typed text as the policy stores it (null = inherit): a whole number, or (AQ T6r: an extra field
 * of step 'any') a decimal one; not a number: 0; then within the field's min and max when it has them.
 *
 * @param {Object} field Field definition (min, max, step).
 * @param {string} text  Typed text.
 * @return {number|null} Value.
 */
export function numberValue( field, text ) {
	if ( '' === String( text ?? '' ).trim() ) {
		return null;
	}
	const n =
		'any' === field.step
			? parseFloat( String( text ) )
			: parseInt( String( text ), 10 );
	let v = Number.isFinite( n ) ? n : 0;
	if ( null !== field.min && undefined !== field.min ) {
		v = Math.max( field.min, v );
	}
	if ( null !== field.max && undefined !== field.max ) {
		v = Math.min( field.max, v );
	}
	return v;
}

/**
 * AQ T6r: a set field's values after a box is ticked or cleared, in the order of its options.
 *
 * @param {Object}   field   Field definition (options).
 * @param {string[]} current The values chosen.
 * @param {string}   value   The box's value.
 * @param {boolean}  on      Whether it is ticked.
 * @return {string[]} Values.
 */
export function setValue( field, current, value, on ) {
	const chosen = new Set( ( current || [] ).map( String ) );
	if ( on ) {
		chosen.add( String( value ) );
	} else {
		chosen.delete( String( value ) );
	}
	return ( field.options || [] )
		.map( ( o ) => String( o.value ) )
		.filter( ( v ) => chosen.has( v ) );
}

/**
 * A value in words for the "Inherit" choice: an option's label, a set's labels (or "None"), else the value.
 *
 * @param {Object} field Field definition.
 * @param {*}      v     Value (not null).
 * @return {string} Text.
 */
export function valueLabel( field, v ) {
	const label = ( x ) => {
		const opt = ( field.options || [] ).find(
			( o ) => o.value === optionValue( x )
		);
		return opt ? opt.label : String( x );
	};
	if ( Array.isArray( v ) ) {
		return v.length
			? v.map( label ).join( ', ' )
			: __( 'None', 'rooster-lms' );
	}
	return label( v );
}

/**
 * One quiz's rules form.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.quiz   Quiz row.
 * @param {Array}  props.fields Field definitions.
 * @param {Object} props.texts  Warning texts by code.
 * @param {string} props.zone   Site zone.
 * @param {Object} props.notes  AQ T6r: notes by key (adaptive: why going back stays off).
 * @return {Element} Form.
 */
function QuizRules( { api, quiz, fields, texts, zone, notes } ) {
	const path = '/rooster-lms/v1/items/' + quiz.item_id + '/policy';
	const [ scope, setScope ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const readOnly = translating( api );
	// The dates of a window being typed (both are needed before it saves).
	const dates = useRef( {} );
	useEffect( () => {
		api.rest( path ).then( setScope, ( e ) =>
			setError( ( e && e.message ) || '' )
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- read once per quiz.
	}, [ path ] );
	if ( ! scope ) {
		return error ? (
			<Notice tone="warning">{ error }</Notice>
		) : (
			<p className="rl-cb-muted">{ __( 'Loading…', 'rooster-lms' ) }</p>
		);
	}
	const layer = scope.layers.find( ( l ) => 'placement' === l.level ) || {
		values: {},
		locks: [],
		editable: false,
	};
	const quizLayer = scope.layers.find( ( l ) => 'quiz' === l.level ) || {
		values: {},
	};
	const editable = layer.editable && ! readOnly;
	const save = ( values, locks ) => {
		const old = { policy: layer.values, locks: layer.locks };
		setBusy( true );
		setError( '' );
		return api
			.save( {
				label: sprintf(
					/* translators: %s: quiz title. */
					__( 'Change the exam rules of “%s”', 'rooster-lms' ),
					quiz.title
				),
				method: 'PUT',
				path,
				data: { org: 0, cohort: 0, policy: values, locks },
				undo: {
					method: 'PUT',
					path,
					data: { org: 0, cohort: 0, ...old },
				},
				revert: ( answer ) =>
					answer && answer.layers && setScope( answer ),
				apply: ( answer ) =>
					answer && answer.layers && setScope( answer ),
				tab: 'settings',
			} )
			.catch( ( e ) => setError( ( e && e.message ) || '' ) )
			.finally( () => setBusy( false ) );
	};
	const set = ( key, value ) =>
		save( { ...layer.values, [ key ]: value }, layer.locks );
	const lock = ( key, on ) =>
		save(
			layer.values,
			on
				? [ ...layer.locks.filter( ( k ) => k !== key ), key ]
				: layer.locks.filter( ( k ) => k !== key )
		);
	const inheritLabel = ( f ) => {
		const v = quizLayer.values[ f.key ];
		if ( null === v || undefined === v || 'window' === f.type ) {
			return __( 'Inherit from the quiz', 'rooster-lms' );
		}
		return sprintf(
			/* translators: %s: the quiz's own value. */
			__( 'Inherit from the quiz (%s)', 'rooster-lms' ),
			valueLabel( f, v )
		);
	};
	// AQ T6r: the extra fields' groups, each headed once before its first field.
	let group = '';
	return (
		<div className="rl-cb-exam" aria-busy={ busy || undefined }>
			{ ( scope.warnings || [] ).map( ( code ) =>
				texts[ code ] ? (
					<Notice key={ code } tone="warning">
						{ texts[ code ] }
					</Notice>
				) : null
			) }
			{ ! quiz.scores && (
				<p className="rl-cb-muted">
					{ __(
						'A survey quiz is never timed and its answers are never withheld.',
						'rooster-lms'
					) }
				</p>
			) }
			<Table
				className="rl-cb-table rl-cb-exam__table"
				caption={ sprintf(
					/* translators: %s: a quiz's title. */
					__( 'Rules of “%s”', 'rooster-lms' ),
					quiz.title || __( 'Quiz', 'rooster-lms' )
				) }
				cards
				columns={ [
					{
						key: 'setting',
						label: __( 'Rule', 'rooster-lms' ),
						srOnly: true,
						rowHead: true,
						type: 'html',
					},
					{
						key: 'value',
						label: __( 'Value', 'rooster-lms' ),
						srOnly: true,
						type: 'html',
					},
					{
						key: 'lock',
						label: __( 'Lock', 'rooster-lms' ),
						srOnly: true,
						type: 'html',
					},
				] }
				rows={ fields.flatMap( ( f ) => {
					const id = 'rl-cb-exam-' + quiz.item_id + '-' + f.key;
					const value = layer.values[ f.key ];
					let control;
					if ( 'window' === f.type ) {
						const w = value || null;
						const kind = w ? w.kind : '';
						control = (
							<span className="rl-cb-window">
								<select
									id={ id }
									className={ kitClass(
										'rooster-lms-select'
									) }
									value={ kind }
									disabled={ ! editable }
									onChange={ ( e ) => {
										const k = e.target.value;
										if ( '' === k ) {
											set( 'window', null );
										} else if ( 'none' === k ) {
											set( 'window', {
												kind: 'none',
											} );
										}
										// Dates and relative windows save once their values are typed.
										else if ( 'dates' === k ) {
											setScope( {
												...scope,
												layers: scope.layers.map(
													( l ) =>
														l === layer
															? {
																	...l,
																	values: {
																		...l.values,
																		window: {
																			kind: 'dates',
																			opens_at:
																				null,
																			closes_at:
																				null,
																		},
																	},
															  }
															: l
												),
											} );
										} else {
											setScope( {
												...scope,
												layers: scope.layers.map(
													( l ) =>
														l === layer
															? {
																	...l,
																	values: {
																		...l.values,
																		window: {
																			kind: 'relative',
																			open_days: 0,
																			close_days: 7,
																			anchor: (
																				f
																					.anchors[ 0 ] ||
																				{}
																			)
																				.value,
																		},
																	},
															  }
															: l
												),
											} );
										}
									} }
								>
									<option value="">
										{ __(
											'Inherit from the quiz',
											'rooster-lms'
										) }
									</option>
									<option value="none">
										{ __(
											'Switch off: no exam window',
											'rooster-lms'
										) }
									</option>
									<option value="dates">
										{ __(
											'Between two dates',
											'rooster-lms'
										) }
									</option>
									<option value="relative">
										{ __(
											'A number of days after…',
											'rooster-lms'
										) }
									</option>
								</select>
								{ 'dates' === kind && (
									<>
										<input
											type="datetime-local"
											className={ kitClass(
												'rooster-lms-input'
											) }
											aria-label={ __(
												'Opens',
												'rooster-lms'
											) }
											defaultValue={ utcToLocal(
												w.opens_at,
												zone
											) }
											disabled={ ! editable }
											onBlur={ ( e ) => {
												dates.current = {
													...w,
													...dates.current,
													opens_at: e.target.value
														? localToUtc(
																e.target.value,
																zone
														  )
														: null,
												};
												if (
													dates.current.opens_at &&
													dates.current.closes_at
												) {
													set(
														'window',
														dates.current
													);
												}
											} }
										/>
										<input
											type="datetime-local"
											className={ kitClass(
												'rooster-lms-input'
											) }
											aria-label={ __(
												'Closes',
												'rooster-lms'
											) }
											defaultValue={ utcToLocal(
												w.closes_at,
												zone
											) }
											disabled={ ! editable }
											onBlur={ ( e ) => {
												dates.current = {
													...w,
													...dates.current,
													closes_at: e.target.value
														? localToUtc(
																e.target.value,
																zone
														  )
														: null,
												};
												if (
													dates.current.opens_at &&
													dates.current.closes_at
												) {
													set(
														'window',
														dates.current
													);
												}
											} }
										/>
										<span className="rl-cb-muted">
											{ sprintf(
												/* translators: %s: time zone name. */
												__(
													'Time zone: %s',
													'rooster-lms'
												),
												zone
											) }
										</span>
									</>
								) }
								{ 'relative' === kind && (
									<>
										<input
											type="number"
											className={ kitClass(
												'rooster-lms-input rl-cb-num',
												{ short: true }
											) }
											min={ 0 }
											aria-label={ __(
												'From day',
												'rooster-lms'
											) }
											defaultValue={ w.open_days ?? 0 }
											disabled={ ! editable }
											onBlur={ ( e ) =>
												set( 'window', {
													...w,
													open_days: Math.max(
														0,
														parseInt(
															e.target.value,
															10
														) || 0
													),
												} )
											}
										/>
										<input
											type="number"
											className={ kitClass(
												'rooster-lms-input rl-cb-num',
												{ short: true }
											) }
											min={ 1 }
											aria-label={ __(
												'to day',
												'rooster-lms'
											) }
											defaultValue={ w.close_days ?? 7 }
											disabled={ ! editable }
											onBlur={ ( e ) =>
												set( 'window', {
													...w,
													close_days: Math.max(
														1,
														parseInt(
															e.target.value,
															10
														) || 1
													),
												} )
											}
										/>
										<select
											className={ kitClass(
												'rooster-lms-select'
											) }
											aria-label={ __(
												'after',
												'rooster-lms'
											) }
											value={ w.anchor || '' }
											disabled={ ! editable }
											onChange={ ( e ) =>
												set( 'window', {
													...w,
													anchor: e.target.value,
												} )
											}
										>
											{ f.anchors.map( ( a ) => (
												<option
													key={ a.value }
													value={ a.value }
												>
													{ a.label }
												</option>
											) ) }
										</select>
									</>
								) }
							</span>
						);
					} else if ( 'number' === f.type ) {
						control = (
							<input
								id={ id }
								type="number"
								className={ kitClass(
									'rooster-lms-input rl-cb-num',
									{ short: true }
								) }
								min={ f.min ?? undefined }
								max={ f.max ?? undefined }
								step={ f.step || 1 }
								placeholder={ __( 'Inherit', 'rooster-lms' ) }
								defaultValue={
									null === value || undefined === value
										? ''
										: value
								}
								disabled={ ! editable }
								onBlur={ ( e ) => {
									const v = numberValue( f, e.target.value );
									if ( v !== ( value ?? null ) ) {
										set( f.key, v );
									}
								} }
							/>
						);
					} else if ( 'set' === f.type ) {
						// AQ T6r: inherit, or only the values ticked (an empty set is a value).
						const chosen = Array.isArray( value ) ? value : null;
						control = (
							<span className="rl-cb-set">
								<select
									id={ id }
									className={ kitClass(
										'rooster-lms-select'
									) }
									value={ chosen ? 'set' : '' }
									disabled={ ! editable }
									onChange={ ( e ) =>
										set(
											f.key,
											'set' === e.target.value ? [] : null
										)
									}
								>
									<option value="">
										{ inheritLabel( f ) }
									</option>
									<option value="set">
										{ __(
											'Only the ones ticked:',
											'rooster-lms'
										) }
									</option>
								</select>
								{ f.options.map( ( o ) => (
									<label
										key={ o.value }
										className={ kitClass(
											'rooster-lms-check'
										) }
										htmlFor={ id + '-' + o.value }
									>
										<input
											id={ id + '-' + o.value }
											type="checkbox"
											value={ o.value }
											checked={
												!! chosen &&
												chosen.includes( o.value )
											}
											disabled={ ! editable || ! chosen }
											onChange={ ( e ) =>
												set(
													f.key,
													setValue(
														f,
														chosen,
														o.value,
														e.target.checked
													)
												)
											}
										/>{ ' ' }
										{ o.label }
									</label>
								) ) }
							</span>
						);
					} else {
						control = (
							<select
								id={ id }
								className={ kitClass( 'rooster-lms-select' ) }
								value={ optionValue( value ) }
								disabled={ ! editable }
								onChange={ ( e ) =>
									set(
										f.key,
										policyValue( f, e.target.value )
									)
								}
							>
								<option value="">{ inheritLabel( f ) }</option>
								{ f.options.map( ( o ) => (
									<option key={ o.value } value={ o.value }>
										{ o.label }
									</option>
								) ) }
							</select>
						);
					}
					// The group's heading before its first field: a row across the table (the library's label row).
					const head =
						f.extra && f.group !== group
							? {
									key: 'group-' + f.key,
									className: 'rl-cb-exam__group',
									span: f.group,
							  }
							: null;
					if ( f.extra ) {
						group = f.group;
					}
					const row = {
						key: f.key,
						attrs: { 'data-field': f.key },
						cells: {
							setting: <label htmlFor={ id }>{ f.label }</label>,
							value: (
								<>
									{ control }
									{ f.help ? (
										<p className="rl-cb-muted">
											{ f.help }
										</p>
									) : null }
									{ 'allow_back' === f.key &&
									scope.adaptive &&
									notes &&
									notes.adaptive ? (
										<p
											className="rl-cb-muted"
											data-note="adaptive"
										>
											{ notes.adaptive }
										</p>
									) : null }
								</>
							),
							lock: f.lockable && (
								<label
									className="rl-cb-lock"
									htmlFor={ id + '-lock' }
								>
									<input
										id={ id + '-lock' }
										type="checkbox"
										checked={ layer.locks.includes(
											f.key
										) }
										disabled={ ! editable }
										onChange={ ( e ) =>
											lock( f.key, e.target.checked )
										}
									/>{ ' ' }
									{ __(
										'Lock for organisations',
										'rooster-lms'
									) }
								</label>
							),
						},
					};
					return head ? [ head, row ] : [ row ];
				} ) }
			/>
			<Notice tone="destructive">{ error }</Notice>
			<p className="rl-cb-links">
				<a href={ quiz.links.results }>
					{ __( 'Preview results', 'rooster-lms' ) }
				</a>
				<a href={ quiz.links.timing }>
					{ __( 'Timing report', 'rooster-lms' ) }
				</a>
			</p>
		</div>
	);
}

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Exams( { api } ) {
	const state = useSection( api, 'exams' );
	const [ open, setOpen ] = useState( {} );
	return (
		<Loaded state={ state }>
			{ ( x ) =>
				x.quizzes.length ? (
					<>
						<p className="rl-cb-section__desc">
							{ __(
								"Per quiz in this course: the exam window, when learners see results, timing and retakes. Each rule inherits the quiz's own unless you change it here; organisations may change it for their learners unless you lock it.",
								'rooster-lms'
							) }
						</p>
						{ x.quizzes.map( ( q ) => (
							<details
								key={ q.item_id }
								className="rl-cb-exam__quiz"
								open={ !! open[ q.item_id ] }
								onToggle={ ( e ) =>
									setOpen( ( o ) => ( {
										...o,
										[ q.item_id ]: e.target.open,
									} ) )
								}
							>
								<summary>
									<strong>
										{ q.title ||
											__( 'Quiz', 'rooster-lms' ) }
									</strong>{ ' ' }
									<span className="rl-cb-muted">
										{ q.summary }
									</span>
									{ q.sealed > 0 && (
										<span className="rl-cb-muted">
											{ ' · ' +
												sprintf(
													/* translators: %s: number of attempts. */
													_n(
														'%s attempt waits for its results',
														'%s attempts wait for their results',
														q.sealed,
														'rooster-lms'
													),
													q.sealed.toLocaleString()
												) }
										</span>
									) }
								</summary>
								{ open[ q.item_id ] && (
									<QuizRules
										api={ api }
										quiz={ q }
										fields={ x.fields }
										texts={ x.warnings || {} }
										zone={ x.zone }
										notes={ x.notes || {} }
									/>
								) }
							</details>
						) ) }
					</>
				) : (
					<p className="rl-cb-muted">
						{ __(
							'No quizzes in this course yet: add one in the curriculum.',
							'rooster-lms'
						) }
					</p>
				)
			}
		</Loaded>
	);
}
