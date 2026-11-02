/**
 * Owner 2026-10-20 ("preview a single question, answer it and see if we have it correct"): the preview dialog of ONE
 * question (R396). It shows the question as learners see it — the front end's markup (Blocks\QuizMarkup) under the
 * quiz block's styles — at its current version or the one picked (newest first), in a language of the quiz's
 * translations, its options shuffled as the quiz says or as the "Shuffle" switch says. The staff member answers and
 * presses "Check": the server grades with the same Grader against that version's key as a dry run (nothing stored);
 * the dialog shows the verdict, the points, which options or gaps were right, the correct answer and the explanation.
 * "Try again" resets it. Essays: "Graded by a person".
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Button, Dialog, Notice, Switch } from '../kit/ui';
import { kitClass } from '../kit/chrome-kit';

/**
 * R396's path.
 *
 * @param {number} unit Quiz unit.
 * @return {string} Path.
 */
export function previewRoute( unit ) {
	return '/rooster-lms/v1/quizzes/' + unit + '/preview';
}

/**
 * The learner's answer of one question from the form's fields (the names QuizMarkup gives them: q[uuid], q[uuid][],
 * q[uuid][g][gap], q[uuid][t], q[uuid][m][option], q[uuid][o][], q[uuid][r]).
 *
 * @param {Element} form The form.
 * @param {string}  uuid The question.
 * @return {Object} {o} | {o: []} | {g} | {t} | {m} | {r} (merged when several are present).
 */
export function responseOf( form, uuid ) {
	const out = {};
	const base = 'q[' + uuid + ']';
	Array.from( form.elements || [] ).forEach( ( el ) => {
		const name = String( el.name || '' );
		if ( ! name.startsWith( base ) || el.disabled ) {
			return;
		}
		if (
			( 'radio' === el.type || 'checkbox' === el.type ) &&
			! el.checked
		) {
			return;
		}
		const rest = name.slice( base.length );
		let m;
		if ( '' === rest ) {
			out.o = el.value;
		} else if ( '[]' === rest ) {
			out.o = ( Array.isArray( out.o ) ? out.o : [] ).concat( el.value );
		} else if ( '[o][]' === rest ) {
			out.o = ( Array.isArray( out.o ) ? out.o : [] ).concat( el.value );
		} else if ( '[t]' === rest ) {
			out.t = el.value;
		} else if ( '[r]' === rest ) {
			out.r = Number( el.value );
		} else if ( ( m = /^\[g\]\[([^\]]+)\]$/.exec( rest ) ) ) {
			out.g = { ...( out.g || {} ), [ m[ 1 ] ]: el.value };
		} else if ( ( m = /^\[m\]\[([^\]]+)\]$/.exec( rest ) ) ) {
			if ( '' !== el.value ) {
				out.m = { ...( out.m || {} ), [ m[ 1 ] ]: el.value };
			}
		}
	} );
	return out;
}

/**
 * The label of an option in the rendered question (its text).
 *
 * @param {Element} root The question's markup.
 * @param {string}  uuid Option UUID.
 * @return {string} Text.
 */
function labelOf( root, uuid ) {
	const input = root.querySelector( 'input[value="' + uuid + '"]' );
	const label = input && input.closest( 'label' );
	const text = label && label.querySelector( '.rooster-lms-quiz__label' );
	if ( text ) {
		return text.textContent.trim();
	}
	const option = root.querySelector( 'option[value="' + uuid + '"]' );
	return option ? option.textContent.trim() : '';
}

/**
 * The correct answer as lines of text (labels from the rendered question, the order's items, the accepted answers).
 *
 * @param {Element} root   The question's markup.
 * @param {Object}  data   R396 GET's answer (type, order).
 * @param {Object}  result R396 POST's answer (correct).
 * @return {Array<string>} Lines.
 */
export function correctLines( root, data, result ) {
	const key = ( result && result.correct ) || {};
	const items = ( ( data && data.order ) || {} )[ data && data.question ];
	const itemLabel = ( uuid ) =>
		( ( items || [] ).find( ( i ) => i.uuid === uuid ) || {} ).label || '';
	switch ( data && data.type ) {
		case 'single':
		case 'truefalse':
		case 'multiple':
			return ( key.options || [] ).map( ( u ) => labelOf( root, u ) );
		case 'order':
			return ( key.order || [] ).map(
				( u, i ) => i + 1 + '. ' + itemLabel( u )
			);
		case 'match': {
			const pairs = key.pairs || {};
			return Object.keys( pairs ).map( ( left ) => {
				const select = root.querySelector(
					'select[name$="[m][' + left + ']"]'
				);
				const dt =
					select &&
					root.querySelector( 'label[for="' + select.id + '"]' );
				return (
					( dt ? dt.textContent.trim() : '' ) +
					' → ' +
					labelOf( root, pairs[ left ] )
				);
			} );
		}
		case 'gaps':
			return ( key.gaps || [] ).map( ( g, i ) =>
				sprintf(
					/* translators: 1: gap number, 2: accepted answers. */
					__( 'Gap %1$d: %2$s', 'rooster-lms' ),
					i + 1,
					( g.answers || [] )
						.concat( g.number ? [ String( g.number.value ) ] : [] )
						.join( ' · ' )
				)
			);
		case 'short':
			return [
				( key.answers || [] )
					.concat( key.number ? [ String( key.number.value ) ] : [] )
					.join( ' · ' ),
			];
		default:
			return [];
	}
}

/**
 * Fills the ordering lists of the rendered question (the front end fills them with its interactivity runtime): one
 * item per entry with its hidden field and up / down buttons.
 *
 * @param {Element} root The question's markup.
 * @param {Object}  data R396 GET's answer (order).
 */
function fillOrders( root, data ) {
	root.querySelectorAll(
		'ol.rooster-lms-quiz__order[data-question]'
	).forEach( ( ol ) => {
		const uuid = ol.getAttribute( 'data-question' );
		const entries = ( data.order || {} )[ uuid ] || [];
		ol.textContent = '';
		entries.forEach( ( entry ) => {
			const li = ol.ownerDocument.createElement( 'li' );
			li.className = 'rooster-lms-quiz__order-item';
			li.setAttribute( 'data-uuid', entry.uuid );
			const label = ol.ownerDocument.createElement( 'span' );
			label.className = 'rooster-lms-quiz__order-label';
			label.textContent = entry.label;
			const input = ol.ownerDocument.createElement( 'input' );
			input.type = 'hidden';
			input.name = 'q[' + uuid + '][o][]';
			input.value = entry.uuid;
			const buttons = ol.ownerDocument.createElement( 'span' );
			buttons.className = 'rooster-lms-quiz__order-buttons';
			[
				[ 'up', __( 'Move up', 'rooster-lms' ), '↑' ],
				[ 'down', __( 'Move down', 'rooster-lms' ), '↓' ],
			].forEach( ( [ dir, name, glyph ] ) => {
				const b = ol.ownerDocument.createElement( 'button' );
				b.type = 'button';
				b.className = kitClass( 'rooster-lms-button' );
				b.setAttribute( 'data-rl-move', dir );
				b.setAttribute( 'aria-label', name );
				b.textContent = glyph;
				buttons.appendChild( b );
			} );
			li.append( label, input, buttons );
			ol.appendChild( li );
		} );
	} );
}

/**
 * Marks the answer given: options, ordering items, gaps and pairs as right or wrong, the right options as the key.
 *
 * @param {Element} root   The question's markup.
 * @param {Object}  result R396 POST's answer.
 */
function mark( root, result ) {
	const options = result.options || {};
	Object.keys( options ).forEach( ( uuid ) => {
		const verdict = options[ uuid ] ? 'correct' : 'wrong';
		const input = root.querySelector( 'input[value="' + uuid + '"]' );
		const li = input && input.closest( 'li' );
		if ( li ) {
			li.setAttribute( 'data-rl-mark', verdict );
		}
		const item = root.querySelector( 'li[data-uuid="' + uuid + '"]' );
		if ( item ) {
			item.setAttribute( 'data-rl-mark', verdict );
		}
		const select = root.querySelector(
			'select[name$="[m][' + uuid + ']"]'
		);
		if ( select ) {
			select.setAttribute( 'data-rl-mark', verdict );
		}
	} );
	const gaps = result.gaps || {};
	Object.keys( gaps ).forEach( ( uuid ) => {
		const input = root.querySelector( 'input[name$="[g][' + uuid + ']"]' );
		if ( input ) {
			input.setAttribute(
				'data-rl-mark',
				gaps[ uuid ] ? 'correct' : 'wrong'
			);
		}
	} );
	( ( result.correct && result.correct.options ) || [] ).forEach(
		( uuid ) => {
			const input = root.querySelector( 'input[value="' + uuid + '"]' );
			const li = input && input.closest( 'li' );
			if ( li ) {
				li.setAttribute( 'data-rl-key', '1' );
			}
		}
	);
	const short = root.querySelector( 'input.rooster-lms-quiz__short' );
	if ( short && ! result.essay ) {
		short.setAttribute(
			'data-rl-mark',
			'correct' === result.verdict ? 'correct' : 'wrong'
		);
	}
}

/** The verdict's tone. */
const TONES = {
	correct: 'success',
	partial: 'warning',
	wrong: 'destructive',
};

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {number}   props.unit    Quiz unit.
 * @param {string}   props.uuid    Question UUID.
 * @param {string}   [props.title] The question's name ("Question 3").
 * @param {Function} props.onClose () closes it.
 * @param {Function} [props.fetch] apiFetch (tests).
 * @return {Element} Dialog.
 */
export function PreviewDialog( {
	unit,
	uuid,
	title,
	onClose,
	fetch = apiFetch,
} ) {
	const [ ask, setAsk ] = useState( { version: 0, lang: '', shuffle: '' } );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ round, setRound ] = useState( 0 );
	const form = useRef( null );

	useEffect( () => {
		let live = true;
		setError( '' );
		const query = new URLSearchParams( {
			question: uuid,
			version: String( ask.version || 0 ),
			lang: ask.lang,
			shuffle: ask.shuffle,
		} );
		fetch( { path: previewRoute( unit ) + '?' + query.toString() } ).then(
			( answer ) => {
				if ( live ) {
					setData( answer );
					setResult( null );
				}
			},
			( e ) =>
				live &&
				setError(
					( e && e.message ) ||
						__( 'The site did not answer.', 'rooster-lms' )
				)
		);
		return () => {
			live = false;
		};
	}, [ unit, uuid, ask, fetch ] );

	// The markup is the server's (QuizMarkup, escaped there); its ordering lists are filled here.
	useEffect( () => {
		if ( form.current && data ) {
			fillOrders( form.current, data );
		}
	}, [ data, round ] );

	const onMove = ( e ) => {
		const button = e.target.closest && e.target.closest( '[data-rl-move]' );
		if ( ! button || result ) {
			return;
		}
		const li = button.closest( 'li' );
		if ( 'up' === button.getAttribute( 'data-rl-move' ) ) {
			if ( li.previousElementSibling ) {
				li.parentNode.insertBefore( li, li.previousElementSibling );
			}
		} else if ( li.nextElementSibling ) {
			li.parentNode.insertBefore( li.nextElementSibling, li );
		}
		button.focus();
	};

	useEffect( () => {
		const el = form.current;
		if ( ! el ) {
			return undefined;
		}
		el.addEventListener( 'click', onMove );
		return () => el.removeEventListener( 'click', onMove );
	} );

	const check = ( e ) => {
		if ( e ) {
			e.preventDefault();
		}
		if ( ! data || busy || result ) {
			return;
		}
		setBusy( true );
		fetch( {
			path: previewRoute( unit ),
			method: 'POST',
			data: {
				question: uuid,
				version: data.version,
				response: responseOf( form.current, data.question ),
			},
		} ).then(
			( answer ) => {
				setBusy( false );
				setResult( answer );
				mark( form.current, answer );
			},
			( err ) => {
				setBusy( false );
				setError(
					( err && err.message ) ||
						__( 'The site did not answer.', 'rooster-lms' )
				);
			}
		);
	};

	const again = () => {
		setResult( null );
		setRound( ( r ) => r + 1 );
		if ( form.current ) {
			form.current.reset();
			form.current
				.querySelectorAll( '[data-rl-mark], [data-rl-key]' )
				.forEach( ( el ) => {
					el.removeAttribute( 'data-rl-mark' );
					el.removeAttribute( 'data-rl-key' );
				} );
		}
	};

	const lines =
		result && form.current
			? correctLines( form.current, data, result )
			: [];
	const explanation =
		( data && data.explanation_html ) ||
		( result && result.explanation_html ) ||
		'';
	return (
		<Dialog
			title={
				title
					? sprintf(
							/* translators: %s: the question's name ("Question 3"). */
							__( 'Preview: %s', 'rooster-lms' ),
							title
					  )
					: __( 'Preview', 'rooster-lms' )
			}
			size="wide"
			className="rl-qd-preview"
			onClose={ onClose }
			footer={
				<>
					<Button variant="outline" onClick={ onClose }>
						{ __( 'Close', 'rooster-lms' ) }
					</Button>
					{ result ? (
						<Button
							variant="primary"
							className="rl-qd-preview__again"
							onClick={ again }
						>
							{ __( 'Try again', 'rooster-lms' ) }
						</Button>
					) : (
						<Button
							variant="primary"
							className="rl-qd-preview__check"
							disabled={ ! data || busy }
							onClick={ () => check() }
						>
							{ __( 'Check', 'rooster-lms' ) }
						</Button>
					) }
				</>
			}
		>
			{ data && (
				<div className="rl-qd-preview__tools">
					{ data.versions && data.versions.length > 1 && (
						<label
							className="rl-qd-preview__tool"
							htmlFor={ 'rl-qd-pv-version-' + uuid }
						>
							<span>{ __( 'Version', 'rooster-lms' ) }</span>
							<select
								id={ 'rl-qd-pv-version-' + uuid }
								className={ kitClass( 'rooster-lms-select' ) }
								value={ String( data.version ) }
								onChange={ ( e ) =>
									setAsk( {
										...ask,
										version: Number( e.target.value ),
									} )
								}
							>
								{ data.versions.map( ( v ) => (
									<option
										key={ v.id }
										value={ String( v.id ) }
									>
										{ sprintf(
											/* translators: 1: version number, 2: date. */
											__(
												'Version %1$d · %2$s',
												'rooster-lms'
											),
											v.no,
											v.at
										) +
											( v.current
												? ' ' +
												  __(
														'(current)',
														'rooster-lms'
												  )
												: '' ) }
									</option>
								) ) }
							</select>
						</label>
					) }
					{ data.langs && data.langs.length > 1 && (
						<label
							className="rl-qd-preview__tool"
							htmlFor={ 'rl-qd-pv-lang-' + uuid }
						>
							<span>{ __( 'Language', 'rooster-lms' ) }</span>
							<select
								id={ 'rl-qd-pv-lang-' + uuid }
								className={ kitClass( 'rooster-lms-select' ) }
								value={ data.lang }
								onChange={ ( e ) =>
									setAsk( { ...ask, lang: e.target.value } )
								}
							>
								{ data.langs.map( ( l ) => (
									<option
										key={ l.code || 'default' }
										value={ l.code }
									>
										{ l.name }
									</option>
								) ) }
							</select>
						</label>
					) }
					<Switch
						className="rl-qd-preview__tool"
						id={ 'rl-qd-pv-shuffle-' + uuid }
						checked={ !! data.shuffle }
						onChange={ ( e ) =>
							setAsk( {
								...ask,
								shuffle: e.target.checked ? '1' : '0',
							} )
						}
						label={ __( 'Shuffle', 'rooster-lms' ) }
					/>
				</div>
			) }
			<Notice tone="destructive">{ error }</Notice>
			{ ! data && ! error && (
				<p className="rl-cb-muted">
					{ __( 'Loading…', 'rooster-lms' ) }
				</p>
			) }
			{ data && (
				<form
					key={ data.version + ':' + data.lang + ':' + round }
					ref={ form }
					className={
						'rooster-lms rooster-lms-quiz rl-qd-preview__form' +
						( result ? ' is-checked' : '' )
					}
					onSubmit={ check }
					// The question as learners see it: QuizMarkup's escaped markup (R396).
					dangerouslySetInnerHTML={ { __html: data.html } }
				/>
			) }
			{ result && (
				<div className="rl-qd-preview__result" role="status">
					<p className="rl-qd-preview__verdict">
						<Badge tone={ TONES[ result.verdict ] || 'secondary' }>
							{ result.label }
						</Badge>{ ' ' }
						{ ! result.essay && result.points_text }
					</p>
					{ lines.length > 0 && (
						<div className="rl-qd-preview__key">
							<strong>
								{ __( 'The correct answer', 'rooster-lms' ) }
							</strong>
							<ul>
								{ lines.map( ( line, i ) => (
									<li key={ i }>{ line }</li>
								) ) }
							</ul>
						</div>
					) }
					{ explanation && (
						<div
							className="rl-qd-preview__explanation"
							// Kses-cleaned by the server (wp_kses_post).
							dangerouslySetInnerHTML={ { __html: explanation } }
						/>
					) }
				</div>
			) }
		</Dialog>
	);
}
