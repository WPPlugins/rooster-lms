/**
 * Search materials (W2 cb1; COURSE-BUILDER-PLAN §5.1 screenshot 2; lazy chunk course-builder-materials): existing
 * lessons, quizzes and assignments found by title in every language (R275), a type filter, multi-select, then
 * "Add N to Section X" (R274, by the Curriculum tab). Units this course places already are left out.
 *
 * Keys: type to search (250 ms pause), ↓ from the field to the results, Space ticks a result, Enter adds.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ROUTES } from './contract';
import { KindIcon } from './curriculum/outline';
import { Button, Dialog, FormError } from '../kit/ui';
import { kitClass } from '../kit/chrome-kit';

/** Pause after typing before searching (ms). */
export const SEARCH_AFTER = 250;

/**
 * The search query string of R275.
 *
 * @param {Object} q        Query.
 * @param {string} q.text   Text.
 * @param {string} q.kind   Kind ('' = all).
 * @param {number} q.course Course to leave out.
 * @param {number} q.page   Page.
 * @param {string} [q.lang] Language shown ('' = default).
 * @return {string} Path.
 */
export function searchPath( { text, kind, course, page, lang } ) {
	const args = new URLSearchParams();
	if ( text ) {
		args.set( 'q', text );
	}
	if ( kind ) {
		args.set( 'kind', kind );
	}
	args.set( 'not_in_course', String( course ) );
	args.set( 'page', String( page ) );
	if ( lang ) {
		args.set( 'lang', lang );
	}
	return ROUTES.R275() + '?' + args.toString();
}

/**
 * The dialog.
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.api      CourseBuilderApi.
 * @param {Object}      props.kinds    kind → label.
 * @param {Object|null} props.section  Section asked for.
 * @param {Array}       props.sections Sections.
 * @param {Function}    props.onAdd    ( unitIds, section ).
 * @param {Function}    props.onClose  ().
 * @return {Element} Dialog.
 */
export default function SearchMaterials( {
	api,
	kinds,
	section,
	sections,
	onAdd,
	onClose,
} ) {
	const [ text, setText ] = useState( '' );
	const [ kind, setKind ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ found, setFound ] = useState( { items: [], more: false } );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ picked, setPicked ] = useState( () => new Map() );
	const [ target, setTarget ] = useState( section ? section.id : 0 );
	const timer = useRef( null );
	const asked = useRef( 0 );
	const list = useRef( null );

	useEffect( () => {
		clearTimeout( timer.current );
		timer.current = setTimeout(
			() => {
				const ticket = ++asked.current;
				setBusy( true );
				setError( '' );
				api.rest(
					searchPath( {
						text: text.trim(),
						kind,
						course: api.course ? api.course.id : 0,
						page,
					} )
				)
					.then(
						( answer ) => {
							if ( ticket !== asked.current ) {
								return;
							}
							setFound( ( prev ) => ( {
								items:
									1 === page
										? answer.items
										: [ ...prev.items, ...answer.items ],
								more: !! answer.more,
							} ) );
							api.say(
								sprintf(
									/* translators: %d: number of results. */
									_n(
										'%d result',
										'%d results',
										answer.items.length,
										'rooster-lms'
									),
									answer.items.length
								)
							);
						},
						( e ) =>
							ticket === asked.current &&
							setError(
								( e && e.message ) ||
									__(
										'The search did not answer.',
										'rooster-lms'
									)
							)
					)
					.finally(
						() => ticket === asked.current && setBusy( false )
					);
			},
			1 === page ? SEARCH_AFTER : 0
		);
		return () => clearTimeout( timer.current );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the query only.
	}, [ text, kind, page ] );

	const toggle = ( item ) =>
		setPicked( ( prev ) => {
			const next = new Map( prev );
			if ( next.has( item.unit_id ) ) {
				next.delete( item.unit_id );
			} else {
				next.set( item.unit_id, item );
			}
			return next;
		} );
	const add = () => {
		if ( picked.size ) {
			onAdd(
				Array.from( picked.keys() ),
				sections.find( ( s ) => s.id === target ) || null
			);
		}
	};
	const sectionName =
		( sections.find( ( s ) => s.id === target ) || {} ).title ||
		__( 'no section', 'rooster-lms' );
	const filters = [
		'',
		'text',
		'video',
		'audio',
		'pdf',
		'live',
		'stream',
		'quiz',
		'assignment',
		'scorm',
		'external',
	];

	return (
		<Dialog
			title={ __( 'Search materials', 'rooster-lms' ) }
			size="wide"
			onClose={ () => onClose() }
			initialFocus=".rl-cb-search__text"
			footer={
				<>
					<label
						className="rl-cb-picker__section"
						htmlFor="rl-cb-search-to"
					>
						{ __( 'Add to', 'rooster-lms' ) }{ ' ' }
						<select
							id="rl-cb-search-to"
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
					<Button variant="outline" onClick={ () => onClose() }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						className="rl-cb-search__add"
						disabled={ ! picked.size }
						onClick={ add }
					>
						{ picked.size
							? sprintf(
									/* translators: 1: number of lessons, quizzes and assignments, 2: section title. */
									_n(
										'Add %1$d item to %2$s',
										'Add %1$d items to %2$s',
										picked.size,
										'rooster-lms'
									),
									picked.size,
									sectionName
							  )
							: __( 'Add', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<div className="rl-cb-search">
				<input
					className={ kitClass(
						'rooster-lms-input rl-cb-search__text'
					) }
					type="search"
					value={ text }
					placeholder={ __(
						'Search by title, in any language',
						'rooster-lms'
					) }
					aria-label={ __( 'Search by title', 'rooster-lms' ) }
					onChange={ ( e ) => {
						setText( e.target.value );
						setPage( 1 );
					} }
					onKeyDown={ ( e ) => {
						if ( 'ArrowDown' === e.key && list.current ) {
							const first = list.current.querySelector( 'input' );
							if ( first ) {
								e.preventDefault();
								first.focus();
							}
						} else if ( 'Enter' === e.key ) {
							e.preventDefault();
							add();
						}
					} }
				/>
				<select
					className={ kitClass(
						'rooster-lms-select rl-cb-search__kind'
					) }
					data-rl-native=""
					aria-label={ __( 'Type', 'rooster-lms' ) }
					value={ kind }
					onChange={ ( e ) => {
						setKind( e.target.value );
						setPage( 1 );
					} }
				>
					{ filters.map( ( k ) => (
						<option key={ k } value={ k }>
							{ k
								? kinds[ k ] || k
								: __( 'Every type', 'rooster-lms' ) }
						</option>
					) ) }
				</select>
			</div>
			<FormError>{ error }</FormError>
			{ /* Owner 2026-10-20: with no search text the list is the recent materials, the last edited first. */ }
			{ ! text && found.items.length > 0 && (
				<p className="rl-cb-search__head" id="rl-cb-search-recent">
					{ __( 'Recent materials', 'rooster-lms' ) }
				</p>
			) }
			<ul
				className="rl-cb-search__list"
				ref={ list }
				aria-busy={ busy || undefined }
				aria-labelledby={
					! text && found.items.length > 0
						? 'rl-cb-search-recent'
						: undefined
				}
			>
				{ found.items.map( ( item ) => (
					<li key={ item.unit_id } className="rl-cb-search__item">
						<label htmlFor={ 'rl-cb-search-' + item.unit_id }>
							<input
								id={ 'rl-cb-search-' + item.unit_id }
								type="checkbox"
								checked={ picked.has( item.unit_id ) }
								onChange={ () => toggle( item ) }
								onKeyDown={ ( e ) => {
									if ( 'Enter' === e.key ) {
										e.preventDefault();
										add();
									}
								} }
							/>
							<span
								className={
									'rl-cb-kind rl-cb-kind--' + item.kind
								}
							>
								<KindIcon kind={ item.kind } />
							</span>
							<span className="rl-cb-search__title">
								{ item.title }
							</span>
							<span className="rl-cb-search__meta">
								{ kinds[ item.kind ] || item.kind }
								{ 'publish' !== item.status
									? ' · ' + __( 'Draft', 'rooster-lms' )
									: '' }
								{ item.courses
									? ' · ' +
									  sprintf(
											/* translators: %d: number of courses. */
											_n(
												'in %d course',
												'in %d courses',
												item.courses,
												'rooster-lms'
											),
											item.courses
									  )
									: '' }
							</span>
						</label>
					</li>
				) ) }
			</ul>
			{ ! busy && ! found.items.length && ! error && (
				<p className="rl-obp-muted">
					{ text
						? __(
								'Nothing found. Try another word, or another type.',
								'rooster-lms'
						  )
						: __( 'No other lessons yet.', 'rooster-lms' ) }
				</p>
			) }
			{ found.more && (
				<Button
					size="sm"
					variant="ghost"
					disabled={ busy }
					onClick={ () => setPage( page + 1 ) }
				>
					{ __( 'More', 'rooster-lms' ) }
				</Button>
			) }
		</Dialog>
	);
}
