/**
 * The type picker (W2 cb1; COURSE-BUILDER-PLAN §5.1; lazy chunk course-builder-picker): "Select lesson type", a dialog
 * of cards in two groups — Learning content (Text, Video, Audio, PDF, Stream, Live, SCORM, External tool) and
 * Assessments (Quiz, Assignment) — and the section it goes to. Live lists the meeting providers this site has set up;
 * a PRO / ADD-ON badge shows only while that tier is inactive (the tier-badge rule), and such a card cannot be picked.
 * One click creates the lesson (R273, by the Curriculum tab) and opens it in the editor.
 *
 * Keys: arrows move between the cards (a grid), Enter / Space picks, Escape closes.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { pickerCards, pickerFacts, ROUTES } from './contract';
import { KindIcon } from './curriculum/outline';
import { Dialog, cx } from '../kit/ui';
import { kitClass } from '../kit/chrome-kit';

/**
 * The picker.
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.api      CourseBuilderApi.
 * @param {Object|null} props.section  Section asked for (null = none).
 * @param {Array}       props.sections Sections.
 * @param {Function}    props.onPick   ( kind, section, provider ).
 * @param {Function}    props.onClose  ().
 * @return {Element} Dialog.
 */
export default function TypePicker( {
	api,
	section,
	sections,
	onPick,
	onClose,
} ) {
	const [ asked, setAsked ] = useState( null );
	// R282: the live providers' availability, asked when the picker opens (the tab's data leaves it out: budget).
	useEffect( () => {
		if ( api.course && api.rest ) {
			api.rest( ROUTES.R282( api.course.id ) ).then(
				( answer ) => setAsked( answer ),
				() => setAsked( {} )
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once.
	}, [] );
	const facts = { ...pickerFacts( api ), ...( asked || {} ) };
	const [ target, setTarget ] = useState( section ? section.id : 0 );
	const [ live, setLive ] = useState( false );
	const grid = useRef( null );
	const cards = pickerCards( api );
	const can = ( kind ) =>
		'quiz' === kind ? false !== facts.can_quiz : false !== facts.can_lesson;
	const providers = ( facts.providers || [] ).filter(
		( p ) => p.installed || 'meet' === p.key || 'teams' === p.key
	);
	// Unknown until R282 answers: the Live card stays open meanwhile.
	const anyLive = providers.some( ( p ) => false !== p.available );
	const pick = ( card ) => {
		if ( card.disabled || ! can( card.kind ) ) {
			return;
		}
		if ( 'live' === card.kind && ! live ) {
			setLive( true );
			return;
		}
		onPick(
			card.kind,
			sections.find( ( s ) => s.id === target ) || null,
			'stream' === card.kind ? 'stream' : ''
		);
	};
	const onKeyDown = ( e ) => {
		const buttons = Array.from(
			grid.current.querySelectorAll( 'button.rl-cb-card' )
		);
		const at = buttons.indexOf( e.target );
		if ( at < 0 ) {
			return;
		}
		const cols = Math.max(
			1,
			Math.round(
				grid.current.clientWidth / ( buttons[ 0 ].offsetWidth || 1 )
			)
		);
		const step = {
			ArrowRight: 1,
			ArrowLeft: -1,
			ArrowDown: cols,
			ArrowUp: -cols,
		}[ e.key ];
		if ( step ) {
			e.preventDefault();
			const next =
				buttons[
					Math.max( 0, Math.min( buttons.length - 1, at + step ) )
				];
			next.focus();
		}
	};
	const card = ( c ) => {
		const blocked =
			c.disabled || ! can( c.kind ) || ( 'live' === c.kind && ! anyLive );
		return (
			<button
				key={ c.kind }
				type="button"
				className={ cx( 'rl-cb-card', blocked && 'is-disabled' ) }
				aria-disabled={ blocked || undefined }
				onClick={ () => ! blocked && pick( c ) }
			>
				<span className={ 'rl-cb-kind rl-cb-kind--' + c.kind }>
					<KindIcon kind={ c.kind } />
				</span>
				<span className="rl-cb-card__label">
					{ c.label }
					{ c.badge && (
						<span
							className={ kitClass(
								'rooster-lms-badge rooster-lms-badge--sm rl-cb-card__badge'
							) }
						>
							{ c.badge }
						</span>
					) }
				</span>
				{ c.description && (
					<span className="rl-cb-card__desc">{ c.description }</span>
				) }
				{ 'live' === c.kind && ! anyLive && (
					<span className="rl-cb-card__desc">
						{ __(
							'Set up a meeting provider in Live settings first.',
							'rooster-lms'
						) }
					</span>
				) }
			</button>
		);
	};
	const group = ( key, title ) => {
		const list = cards.filter( ( c ) => c.group === key );
		return list.length ? (
			<div className="rl-cb-cards" role="group" aria-label={ title }>
				<h3 className="rl-cb-cards__title">{ title }</h3>
				<div className="rl-cb-cards__grid">{ list.map( card ) }</div>
			</div>
		) : null;
	};
	return (
		<Dialog
			title={
				live
					? __( 'Live lesson: where it meets', 'rooster-lms' )
					: __( 'Select lesson type', 'rooster-lms' )
			}
			size="wide"
			onClose={ () => onClose() }
			initialFocus=".rl-cb-card:not(.is-disabled)"
		>
			{ sections.length > 0 && ! live && (
				<label
					className="rl-cb-picker__section"
					htmlFor="rl-cb-picker-to"
				>
					{ __( 'Add to', 'rooster-lms' ) }{ ' ' }
					<select
						id="rl-cb-picker-to"
						className={ kitClass( 'rooster-lms-select' ) }
						data-rl-native=""
						value={ target }
						onChange={ ( e ) =>
							setTarget( Number( e.target.value ) )
						}
					>
						<option value={ 0 }>
							{ __( 'Without a section', 'rooster-lms' ) }
						</option>
						{ sections
							.filter( ( s ) => s.id )
							.map( ( s ) => (
								<option key={ s.id } value={ s.id }>
									{ s.title }
								</option>
							) ) }
					</select>
				</label>
			) }
			{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions -- arrow keys between the cards. */ }
			<div ref={ grid } onKeyDown={ onKeyDown }>
				{ live ? (
					<div className="rl-cb-cards">
						<p className="rl-obp-muted">
							{ __(
								'The lesson is created now; you set its date and link in the editor. Providers need their settings first.',
								'rooster-lms'
							) }
						</p>
						<div className="rl-cb-cards__grid">
							{ providers.map( ( p ) => (
								<button
									key={ p.key }
									type="button"
									className={ cx(
										'rl-cb-card',
										! p.available && 'is-disabled'
									) }
									aria-disabled={ ! p.available || undefined }
									onClick={ () => {
										if ( p.available ) {
											onPick(
												'live',
												sections.find(
													( s ) => s.id === target
												) || null,
												p.key
											);
										}
									} }
								>
									<span className="rl-cb-card__label">
										{ p.label }
										{ ! p.installed && ! facts.pro && (
											<span
												className={ kitClass(
													'rooster-lms-badge rooster-lms-badge--sm rl-cb-card__badge'
												) }
											>
												PRO
											</span>
										) }
									</span>
									{ p.installed && ! p.available && (
										<span className="rl-cb-card__desc">
											{ __(
												'Not set up yet',
												'rooster-lms'
											) }
										</span>
									) }
								</button>
							) ) }
						</div>
						<button
							type="button"
							className="rl-ob-link"
							onClick={ () => setLive( false ) }
						>
							{ __( '← All lesson types', 'rooster-lms' ) }
						</button>
					</div>
				) : (
					<>
						{ group(
							'content',
							__( 'Learning content', 'rooster-lms' )
						) }
						{ group(
							'assessment',
							__( 'Assessments', 'rooster-lms' )
						) }
					</>
				) }
			</div>
			<p className="screen-reader-text" aria-live="polite">
				{ sprintf(
					/* translators: %d: number of lesson types. */
					__(
						'%d lesson types. Arrow keys move between them.',
						'rooster-lms'
					),
					cards.length
				) }
			</p>
		</Dialog>
	);
}
