/**
 * Kit (W2 cb4; COURSE-BUILDER-PLAN §5.2): the "Content" card of a course, lesson or quiz — word count, excerpt,
 * "Edit content" (the lazy content editor) and "Edit with Elementor" (a new tab; the card reads the summary again
 * when this tab gets the focus back). For cb1's lesson pane and cb2's Settings › Main.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { langCode, openContentEditor, summaryPath } from './content-editor';
import { kitClass } from './chrome-kit';

/**
 * "N words".
 *
 * @param {number} n Words.
 * @return {string} Text.
 */
export function wordsText( n ) {
	return sprintf(
		/* translators: %s: number of words. */
		_n( '%s word', '%s words', n, 'rooster-lms' ),
		Number( n ).toLocaleString()
	);
}

/**
 * The "Body" card: word count, excerpt and the ways to edit the body.
 *
 * @param {Object}        props            Props.
 * @param {Object}        [props.api]      The builder's api (status, rest, boot.surface).
 * @param {number}        props.postId     Post (any language of it).
 * @param {string|Object} [props.lang]     Language.
 * @param {Object}        [props.summary]  R290's answer when the caller has it (no request then).
 * @param {Function}      [props.onChange] ( summary ) after the editor closed with changes.
 * @param {Function}      [props.fetch]    apiFetch (tests).
 * @return {Element} Card.
 */
export function ContentCard( {
	api,
	postId,
	lang,
	summary: given,
	onChange,
	fetch = apiFetch,
} ) {
	const [ summary, setSummary ] = useState( given || null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ away, setAway ] = useState( false );
	const [ tick, setTick ] = useState( 0 );
	const code = langCode( lang );

	// Back from Elementor (a new tab): the summary is read again when this tab gets the focus.
	useEffect( () => {
		if ( ! away ) {
			return undefined;
		}
		const back = () => {
			setAway( false );
			setTick( ( t ) => t + 1 );
		};
		window.addEventListener( 'focus', back );
		return () => window.removeEventListener( 'focus', back );
	}, [ away ] );

	useEffect( () => {
		if ( given && ! tick ) {
			setSummary( given );
			return undefined;
		}
		let live = true;
		setError( '' );
		fetch( { path: summaryPath( postId, code ) } ).then(
			( s ) => live && setSummary( s ),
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
	}, [ postId, code, given, fetch, tick ] );

	const edit = () => {
		setBusy( true );
		openContentEditor( { postId, lang: code, api, fetch } ).then(
			( result ) => {
				setBusy( false );
				if ( result && result.summary ) {
					setSummary( result.summary );
					if ( result.changed && onChange ) {
						onChange( result.summary );
					}
				}
			},
			() => setBusy( false )
		);
	};

	return (
		<div className="rl-kit-content" data-field="content">
			<div className="rl-kit-content__head">
				<strong className="rl-kit-content__title">
					{ __( 'Content', 'rooster-lms' ) }
				</strong>
				{ summary && summary.exists && (
					<span className="rl-kit-content__words">
						{ summary.empty
							? __( 'Empty', 'rooster-lms' )
							: wordsText( summary.words ) }
					</span>
				) }
			</div>
			{ error && <p className="rl-kit-content__error">{ error }</p> }
			{ summary && summary.exists && summary.excerpt && (
				<p className="rl-kit-content__excerpt">{ summary.excerpt }</p>
			) }
			{ summary && ! summary.exists && (
				<p className="rl-kit-content__missing">
					{ __(
						'This language has no translation of the post yet.',
						'rooster-lms'
					) }
				</p>
			) }
			<div className="rl-kit-content__actions">
				<button
					type="button"
					className={ kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--primary rl-kit-content__edit'
					) }
					disabled={ busy || ! summary }
					onClick={ edit }
				>
					{ __( 'Edit content', 'rooster-lms' ) }
				</button>
				{ summary && summary.elementor_url ? (
					<a
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-kit-content__elementor'
						) }
						href={ summary.elementor_url }
						target="_blank"
						rel="noreferrer"
						onClick={ () => setAway( true ) }
					>
						{ __( 'Edit with Elementor', 'rooster-lms' ) }
					</a>
				) : null }
			</div>
		</div>
	);
}
