/**
 * The FAQ tab (lazy chunk course-builder-faq; W2 cb3, COURSE-BUILDER-PLAN §5.1, MS-ALIGN §4.1): the questions the
 * course page shows, in order — single FAQs and whole groups (a group's FAQs shown live, in the library's order).
 *
 * - Drag a row by its grip, or Alt+↑ / Alt+↓ on it: the order saves at once (R217 PUT) with Undo.
 * - "Write a question": question and answer (small rich-text field) written here, created in the group named after
 *   the course (made on first use by those who may make groups), or a chosen group, then linked (R211, R214, R217);
 *   Undo deletes it again.
 * - "Add from the library": search every question, browse the groups, link single FAQs or whole groups.
 * - Edit in place: the question and the answer save as you type (R215 PATCH, in the language shown). An FAQ used in
 *   other places asks first: edit it everywhere, or (a single link) edit a copy for this course only.
 * - Unlink with Undo; a draft can be published from here; each FAQ names the languages it still lacks.
 * In another language than the default only the texts are editable (their translations); links and order are not.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { RichTextField } from '../../kit/rich-text';
import { TextInput, langState } from '../../kit/fields';
import { SortableList, moveItem } from '../../kit/reorder-list';
import { Badge, Button, Dialog, FormError, Notice, cx } from '../../kit/ui';
import { Empty } from '../../kit/frame';
import { restPath } from '../contract';
import { bindRev, currentRev, holdGroup, seenRevs } from '../group-revs';
import { kitClass } from '../../kit/chrome-kit';

/** The FAQ links' rev group (RevGuard: R217 PUT faq-links/course/{id}). */
const GROUP = 'faq_links';

const ROOT = '/rooster-lms/v1/';

/**
 * A link's key.
 *
 * @param {{kind: string, id: number}} l Link.
 * @return {string} Key.
 */
export function linkKey( l ) {
	return l.kind + ':' + l.id;
}

/**
 * The links with some added at the end (those already there kept once, in place).
 *
 * @param {Array} links Links.
 * @param {Array} add   Links to add.
 * @return {Array} Links.
 */
export function addLinks( links, add ) {
	const seen = new Set( links.map( linkKey ) );
	const out = links.slice();
	add.forEach( ( l ) => {
		if ( ! seen.has( linkKey( l ) ) ) {
			seen.add( linkKey( l ) );
			out.push( { kind: l.kind, id: l.id } );
		}
	} );
	return out;
}

/**
 * The links without one.
 *
 * @param {Array}  links Links.
 * @param {string} key   linkKey().
 * @return {Array} Links.
 */
export function dropLink( links, key ) {
	return links.filter( ( l ) => linkKey( l ) !== key );
}

/**
 * The links with one replaced in place.
 *
 * @param {Array}  links Links.
 * @param {string} key   linkKey() of the old one.
 * @param {Object} next  New link.
 * @return {Array} Links.
 */
export function swapLink( links, key, next ) {
	return links.map( ( l ) => ( linkKey( l ) === key ? next : l ) );
}

/**
 * The links with one placed after another ('' / null = first); null when it is not there.
 *
 * @param {Array}       links Links.
 * @param {string}      key   linkKey() of the one to place.
 * @param {string|null} after linkKey() of the one before it.
 * @param {number}      [at]  Its index when `after` is gone.
 * @return {Array|null} Links.
 */
export function placeLink( links, key, after, at = 0 ) {
	const link = links.find( ( l ) => linkKey( l ) === key );
	if ( ! link ) {
		return null;
	}
	return insertLink(
		links.filter( ( l ) => linkKey( l ) !== key ),
		link,
		after,
		at
	);
}

/**
 * The links with one inserted after another (null = first; at `at` when that one is gone).
 *
 * @param {Array}       links Links.
 * @param {Object}      link  Link.
 * @param {string|null} after linkKey() of the one before it.
 * @param {number}      at    Fallback index.
 * @return {Array} Links.
 */
function insertLink( links, link, after, at ) {
	let pos = 0;
	if ( after ) {
		const i = links.findIndex( ( l ) => linkKey( l ) === after );
		pos = i >= 0 ? i + 1 : Math.min( at, links.length );
	}
	return [
		...links.slice( 0, pos ),
		{ kind: link.kind, id: link.id },
		...links.slice( pos ),
	];
}

/**
 * W2 review C-3: the Undo of a change of the links (old → next) on the links as they are now: what it added goes,
 * what it removed comes back after the link it followed, a link it moved goes back after the one it followed; other
 * editors' links stay.
 *
 * @param {Array} list The links now.
 * @param {Array} old  Before the change.
 * @param {Array} next After the change.
 * @return {Array} Links.
 */
export function undoLinks( list, old, next ) {
	const was = old.map( linkKey );
	const is = next.map( linkKey );
	let out = list.filter(
		( l ) => was.includes( linkKey( l ) ) || ! is.includes( linkKey( l ) )
	);
	const both = ( keys ) =>
		keys.filter( ( k ) => was.includes( k ) && is.includes( k ) );
	const a = both( was );
	const b = both( is );
	const seq = ( keys, without ) =>
		keys.filter( ( k ) => k !== without ).join( '|' );
	if ( a.join( '|' ) !== b.join( '|' ) ) {
		const moved = b.find( ( k ) => seq( a, k ) === seq( b, k ) );
		const at = was.indexOf( moved );
		if ( moved ) {
			out =
				placeLink( out, moved, at > 0 ? was[ at - 1 ] : null, at ) ||
				out;
		}
	}
	old.forEach( ( l, i ) => {
		const k = linkKey( l );
		if ( ! is.includes( k ) && ! out.some( ( x ) => linkKey( x ) === k ) ) {
			out = insertLink( out, l, i > 0 ? was[ i - 1 ] : null, i );
		}
	} );
	return out;
}

/**
 * The group a new question goes to: the chosen one ('course' = the group named after the course, made when missing
 * and allowed; 0 = no group).
 *
 * @param {Object} data   Tab data.
 * @param {*}      choice 'course' | group id.
 * @return {{id: number, make: boolean}} The group, or make one named after the course.
 */
export function targetGroup( data, choice ) {
	if ( 'course' !== choice ) {
		return { id: Number( choice ) || 0, make: false };
	}
	if ( data.course_group ) {
		return { id: data.course_group, make: false };
	}
	return { id: 0, make: !! data.can_groups && !! data.course_title };
}

/**
 * The words of the languages an FAQ lacks.
 *
 * @param {Array} missing Codes.
 * @return {string} "EL, DE".
 */
function codes( missing ) {
	return ( missing || [] ).join( ', ' ).toUpperCase();
}

/**
 * Plain text of HTML (the default answer as a hint).
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
function plain( html ) {
	return String( html || '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * The message of a refused request.
 *
 * @param {Object} e Error.
 * @return {string} Message.
 */
function messageOf( e ) {
	return (
		( e && e.message ) ||
		__( 'That did not save. Please try again.', 'rooster-lms' )
	);
}

/**
 * One FAQ: its question, badges and actions; open, its editor.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.api        CourseBuilderApi.
 * @param {Object}   props.faq        FAQ.
 * @param {Object}   [props.link]     Its own link (a single FAQ), else shown through a group.
 * @param {boolean}  props.open       Editor open.
 * @param {Function} props.onToggle   Open / close.
 * @param {Function} props.onSet      ( id, changes ) local change.
 * @param {Function} [props.onUnlink] Unlink (single FAQs).
 * @param {boolean}  props.linksOk    Links may change (default language, may link).
 * @return {Element} FAQ.
 */
function FaqItem( {
	api,
	faq,
	link,
	open,
	onToggle,
	onSet,
	onUnlink,
	linksOk,
} ) {
	const path = restPath( ROOT + 'faqs/' + faq.id, api.lang );
	const translating = langState( api.lang, true ).translating;
	const save = ( field, value, label ) => {
		const old = faq[ field ];
		onSet( faq.id, { [ field ]: value } );
		return api
			.save( {
				label,
				method: 'PATCH',
				path,
				data: { [ field ]: value },
				undo: { method: 'PATCH', path, data: { [ field ]: old } },
				revert: () => onSet( faq.id, { [ field ]: old } ),
				coalesce: 'faq-' + field + '-' + faq.id,
			} )
			.catch( ( e ) => {
				onSet( faq.id, { [ field ]: old } );
				throw e;
			} );
	};
	const draft = 'published' !== faq.state;
	return (
		<div className={ cx( 'rl-cb-faq', draft && 'is-draft' ) }>
			<div className="rl-cb-faq__head">
				<button
					type="button"
					className="rl-cb-faq__q"
					aria-expanded={ open }
					onClick={ onToggle }
				>
					{ faq.question }
				</button>
				<span className="rl-cb-faq__badges">
					{ draft && (
						<Badge tone="warning">
							{ __( 'Draft: not shown', 'rooster-lms' ) }
						</Badge>
					) }
					{ faq.uses > 1 && (
						<Badge tone="info">
							{ sprintf(
								/* translators: %d: places. */
								_n(
									'Used in %d place',
									'Used in %d places',
									faq.uses,
									'rooster-lms'
								),
								faq.uses
							) }
						</Badge>
					) }
					{ faq.missing && faq.missing.length > 0 && (
						<Badge
							tone="secondary"
							title={ __(
								'Languages without a translation',
								'rooster-lms'
							) }
						>
							{ sprintf(
								/* translators: %s: language codes. */
								__( 'Not in %s', 'rooster-lms' ),
								codes( faq.missing )
							) }
						</Badge>
					) }
				</span>
				<span className="rl-cb-faq__actions">
					<Button
						size="sm"
						variant="ghost"
						aria-expanded={ open }
						onClick={ onToggle }
					>
						{ open
							? __( 'Close', 'rooster-lms' )
							: __( 'Edit', 'rooster-lms' ) }
					</Button>
					{ link && linksOk && (
						<Button size="sm" variant="ghost" onClick={ onUnlink }>
							{ __( 'Unlink', 'rooster-lms' ) }
						</Button>
					) }
				</span>
			</div>
			{ open && (
				<div className="rl-cb-faq__editor">
					{ ! faq.editable && (
						<Notice tone="info">
							{ __(
								'Only its author or a course editor can change this question.',
								'rooster-lms'
							) }
						</Notice>
					) }
					<TextInput
						label={ __( 'Question', 'rooster-lms' ) }
						name={ 'faq-question-' + faq.id }
						value={ faq.question }
						lang={ api.lang }
						translatable
						hint={ faq.default_question }
						maxLength={ 500 }
						required
						readOnly={ ! faq.editable }
						onCommit={ ( v ) =>
							save(
								'question',
								v,
								__( 'Change a question', 'rooster-lms' )
							)
						}
					/>
					<RichTextField
						label={ __( 'Answer', 'rooster-lms' ) }
						name={ 'faq-answer-' + faq.id }
						value={ faq.answer }
						lang={ api.lang }
						translatable
						hint={ plain( faq.default_answer ) }
						readOnly={ ! faq.editable }
						onCommit={ ( v ) =>
							save(
								'answer',
								v,
								__( 'Change an answer', 'rooster-lms' )
							)
						}
					/>
					{ draft && faq.editable && ! translating && (
						<Button
							size="sm"
							variant="outline"
							onClick={ () =>
								save(
									'state',
									'published',
									__( 'Publish a question', 'rooster-lms' )
								).catch( () => {} )
							}
						>
							{ __( 'Publish this question', 'rooster-lms' ) }
						</Button>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * Writing a new question: question, answer, group; "Add question".
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.data     Tab data.
 * @param {Function} props.onAdd    ( {question, answer, group} ) → Promise.
 * @param {Function} props.onCancel Close.
 * @return {Element} Form.
 */
function NewFaq( { data, onAdd, onCancel } ) {
	const [ question, setQuestion ] = useState( '' );
	const [ group, setGroup ] = useState( 'course' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const answer = useRef( '' );
	const first = useRef( null );
	useEffect( () => {
		if ( first.current ) {
			first.current.focus();
		}
	}, [] );
	const courseGroup = targetGroup( data, 'course' );
	const submit = ( e ) => {
		e.preventDefault();
		if ( ! question.trim() ) {
			setError( __( 'Write the question first.', 'rooster-lms' ) );
			return;
		}
		setBusy( true );
		setError( '' );
		onAdd( {
			question: question.trim(),
			answer: answer.current,
			group,
		} ).then(
			() => setBusy( false ),
			( err ) => {
				setBusy( false );
				setError( messageOf( err ) );
			}
		);
	};
	return (
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- Escape closes the form.
		<form
			className="rl-cb-faq-new"
			onSubmit={ submit }
			onKeyDown={ ( e ) => {
				if ( 'Escape' === e.key ) {
					e.stopPropagation();
					onCancel();
				}
			} }
		>
			<h3 className="rl-cb-faq-new__title">
				{ __( 'Write a question', 'rooster-lms' ) }
			</h3>
			<label className="rl-cb-label" htmlFor="rl-cb-faq-new-q">
				{ __( 'Question', 'rooster-lms' ) }
			</label>
			<input
				id="rl-cb-faq-new-q"
				ref={ first }
				className={ kitClass( 'rooster-lms-input' ) }
				type="text"
				maxLength={ 500 }
				value={ question }
				onChange={ ( e ) => setQuestion( e.target.value ) }
			/>
			<RichTextField
				label={ __( 'Answer', 'rooster-lms' ) }
				name="faq-new-answer"
				value=""
				onCommit={ ( html ) => {
					answer.current = html;
				} }
			/>
			<label className="rl-cb-label" htmlFor="rl-cb-faq-new-g">
				{ __( 'Keep it in the library under', 'rooster-lms' ) }
			</label>
			<select
				id="rl-cb-faq-new-g"
				className={ kitClass( 'rooster-lms-select' ) }
				data-rl-native=""
				value={ group }
				onChange={ ( e ) => setGroup( e.target.value ) }
			>
				{ ( courseGroup.id > 0 || courseGroup.make ) && (
					<option value="course">
						{ courseGroup.make
							? sprintf(
									/* translators: %s: course title. */
									__( 'A new group “%s”', 'rooster-lms' ),
									data.course_title_shown || data.course_title
							  )
							: sprintf(
									/* translators: %s: course title. */
									__( 'The group “%s”', 'rooster-lms' ),
									data.course_title_shown || data.course_title
							  ) }
					</option>
				) }
				<option value="0">{ __( 'No group', 'rooster-lms' ) }</option>
				{ ( data.groups || [] )
					.filter(
						( g ) => ! g.archived && g.id !== data.course_group
					)
					.map( ( g ) => (
						<option key={ g.id } value={ String( g.id ) }>
							{ '— '.repeat( g.depth ) + g.name }
						</option>
					) ) }
			</select>
			<FormError>{ error }</FormError>
			<div className="rl-cb-faq-new__actions">
				<Button type="submit" variant="primary" disabled={ busy }>
					{ __( 'Add question', 'rooster-lms' ) }
				</Button>
				<Button variant="ghost" onClick={ onCancel }>
					{ __( 'Cancel', 'rooster-lms' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * The library picker: search every question, browse the groups, pick FAQs and groups, link them.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     CourseBuilderApi.
 * @param {Object}   props.data    Tab data.
 * @param {Function} props.onLink  ( links ) → Promise.
 * @param {Function} props.onClose Close.
 * @return {Element} Dialog.
 */
export function LibraryPicker( { api, data, onLink, onClose } ) {
	const [ term, setTerm ] = useState( '' );
	const [ group, setGroup ] = useState( null );
	const [ list, setList ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ picked, setPicked ] = useState( [] );
	const linked = useMemo(
		() => new Set( ( data.links || [] ).map( linkKey ) ),
		[ data.links ]
	);
	const cache = useRef( {} );
	useEffect( () => {
		const q = term.trim();
		let key = null !== group ? 'g:' + group : '';
		if ( q ) {
			key = 's:' + q;
		}
		if ( ! key ) {
			setList( null );
			return undefined;
		}
		if ( cache.current[ key ] ) {
			setList( cache.current[ key ] );
			return undefined;
		}
		const t = setTimeout(
			() => {
				setError( '' );
				api.rest(
					ROOT +
						'faqs?' +
						( q
							? 'search=' + encodeURIComponent( q )
							: 'group=' + group )
				).then(
					( answer ) => {
						cache.current[ key ] = answer.items || [];
						setList( cache.current[ key ] );
					},
					( e ) => setError( messageOf( e ) )
				);
			},
			q ? 300 : 0
		);
		return () => clearTimeout( t );
	}, [ term, group, api ] );
	const fold = ( s ) =>
		String( s || '' )
			.toLocaleLowerCase()
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' );
	const groups = ( data.groups || [] ).filter(
		( g ) =>
			! g.archived &&
			( ! term.trim() || fold( g.name ).includes( fold( term.trim() ) ) )
	);
	const toggle = ( l ) =>
		setPicked( ( p ) =>
			p.some( ( x ) => linkKey( x ) === linkKey( l ) )
				? p.filter( ( x ) => linkKey( x ) !== linkKey( l ) )
				: [ ...p, l ]
		);
	const isPicked = ( l ) =>
		picked.some( ( x ) => linkKey( x ) === linkKey( l ) );
	// A checkbox row (a render function, not a component: the rows keep their focus across renders).
	const pick = ( l, children ) => {
		const done = linked.has( linkKey( l ) );
		const id = 'rl-cb-pick-' + l.kind + '-' + l.id;
		return (
			<label
				className={ cx( 'rl-cb-pick', done && 'is-linked' ) }
				htmlFor={ id }
			>
				<input
					id={ id }
					type="checkbox"
					checked={ done || isPicked( l ) }
					disabled={ done }
					onChange={ () => toggle( l ) }
				/>
				<span className="rl-cb-pick__text">{ children }</span>
				{ done && (
					<Badge tone="secondary">
						{ __( 'Linked', 'rooster-lms' ) }
					</Badge>
				) }
			</label>
		);
	};
	return (
		<Dialog
			title={ __( 'Add from the FAQ library', 'rooster-lms' ) }
			size="wide"
			onClose={ onClose }
			initialFocus=".rl-cb-picker__search"
			footer={
				<>
					<Button variant="outline" onClick={ onClose }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! picked.length }
						onClick={ () => onLink( picked ) }
					>
						{ sprintf(
							/* translators: %d: items picked. */
							_n(
								'Link %d item',
								'Link %d items',
								picked.length,
								'rooster-lms'
							),
							picked.length
						) }
					</Button>
				</>
			}
		>
			<input
				type="search"
				className={ kitClass(
					'rooster-lms-input rl-cb-picker__search'
				) }
				aria-label={ __(
					'Search the questions and groups',
					'rooster-lms'
				) }
				placeholder={ __( 'Search questions…', 'rooster-lms' ) }
				value={ term }
				onChange={ ( e ) => setTerm( e.target.value ) }
			/>
			<div className="rl-cb-picker">
				<div
					className="rl-cb-picker__groups"
					role="group"
					aria-label={ __( 'Groups', 'rooster-lms' ) }
				>
					{ ! groups.length && (
						<p className="rl-cb-muted">
							{ __( 'No groups match.', 'rooster-lms' ) }
						</p>
					) }
					{ groups.map( ( g ) => (
						<div
							key={ g.id }
							className={ cx(
								'rl-cb-picker__group',
								group === g.id && 'is-open'
							) }
							style={ { paddingInlineStart: g.depth * 12 } }
						>
							{ pick(
								{ kind: 'group', id: g.id },
								<>
									{ g.name }{ ' ' }
									<span className="rl-cb-muted">
										{ sprintf(
											/* translators: %d: questions. */
											_n(
												'%d question',
												'%d questions',
												g.count,
												'rooster-lms'
											),
											g.count
										) }
									</span>
								</>
							) }
							<button
								type="button"
								className="rl-ob-link"
								aria-pressed={ group === g.id }
								onClick={ () => {
									setTerm( '' );
									setGroup( g.id );
								} }
							>
								{ __( 'Show its questions', 'rooster-lms' ) }
							</button>
						</div>
					) ) }
					{ data.ungrouped > 0 && (
						<button
							type="button"
							className="rl-ob-link"
							aria-pressed={ 0 === group }
							onClick={ () => {
								setTerm( '' );
								setGroup( 0 );
							} }
						>
							{ sprintf(
								/* translators: %d: questions. */
								__(
									'Questions without a group (%d)',
									'rooster-lms'
								),
								data.ungrouped
							) }
						</button>
					) }
				</div>
				<div
					className="rl-cb-picker__faqs"
					role="group"
					aria-label={ __( 'Questions', 'rooster-lms' ) }
					aria-live="polite"
				>
					{ error && <Notice tone="warning">{ error }</Notice> }
					{ null === list && ! error && (
						<p className="rl-cb-muted">
							{ __(
								'Search above, or show a group’s questions.',
								'rooster-lms'
							) }
						</p>
					) }
					{ list && ! list.length && (
						<p className="rl-cb-muted">
							{ __( 'No questions found.', 'rooster-lms' ) }
						</p>
					) }
					{ ( list || [] ).map( ( f ) => (
						<div key={ f.id }>
							{ pick(
								{ kind: 'faq', id: f.id },
								<>
									{ f.question }
									{ 'published' !== f.state && (
										<>
											{ ' ' }
											<Badge tone="warning">
												{ __( 'Draft', 'rooster-lms' ) }
											</Badge>
										</>
									) }
								</>
							) }
						</div>
					) ) }
				</div>
			</div>
		</Dialog>
	);
}

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer ({data: {links, faqs, groups, …}}): CommunityTabs::faq().
 * @return {Element} Tab.
 */
export default function FaqTab( { api, answer } ) {
	const data = answer.data || {};
	const links = data.links || [];
	const [ open, setOpen ] = useState( {} );
	const [ adding, setAdding ] = useState( false );
	const [ picking, setPicking ] = useState( false );
	const [ shared, setShared ] = useState( null );
	const asked = useRef( new Set() );
	const byId = useMemo( () => {
		const m = new Map();
		( data.faqs || [] ).forEach( ( f ) => m.set( f.id, f ) );
		return m;
	}, [ data.faqs ] );
	const groupsById = useMemo( () => {
		const m = new Map();
		( data.groups || [] ).forEach( ( g ) => m.set( g.id, g ) );
		return m;
	}, [ data.groups ] );
	const other = langState( api.lang, false ).readOnly;
	const linksOk = !! data.can_link && ! other;
	const linksPath = restPath(
		ROOT + 'faq-links/course/' + api.course.id,
		api.lang
	);
	const reload = () => api.load( 'faq', true ).catch( () => {} );
	const patch = ( fn ) => api.patchData( 'faq', fn );
	const setFaq = ( id, changes ) =>
		patch( ( d ) => ( {
			...d,
			faqs: ( d.faqs || [] ).map( ( f ) =>
				f.id === id ? { ...f, ...changes } : f
			),
		} ) );
	const setLinks = ( next ) => patch( ( d ) => ( { ...d, links: next } ) );

	// The links as they are now (the tab's data, not this render's).
	const latestLinks = () => {
		const now = api.peek ? api.peek( 'faq' ) : null;
		return ( now && now.data && now.data.links ) || links;
	};
	const takeRevs = ( a ) => {
		if ( a && a.revs ) {
			seenRevs( api, a.revs );
			patch( ( d ) => ( {
				...d,
				revs: { ...( d.revs || {} ), ...a.revs },
			} ) );
		}
	};
	// The server's links after the writes on their way answered.
	const serverLinks = () =>
		( api.idle ? api.idle() : Promise.resolve() )
			.then( () => api.load( 'faq', true ) )
			.then( ( a ) => ( a && a.data ) || {} );

	// One change of the course's links (order, unlink, link): optimistic, with Undo; `fresh` reloads the tab
	// afterwards (new FAQs or groups to show, use counts). W2 review C-3: the links' rev goes with the change and its
	// Undo (a stale write answers 409); `change( links )` is the change itself (null = it no longer applies), so
	// "Keep mine" makes it again on the links as they are now and the Undo reverses only it (undoLinks()).
	const putLinks = ( change, label, opts = {} ) => {
		const old = links;
		const next = change( links );
		if ( ! next ) {
			return Promise.resolve( null );
		}
		setLinks( next );
		const body = bindRev( api, GROUP, data.revs, { links: next } );
		const done = holdGroup( GROUP );
		let back = old;
		const undo = opts.undo || {
			method: 'PUT',
			path: linksPath,
			data: () => {
				back = undoLinks( latestLinks(), old, next );
				return { links: back, rev: currentRev( api, GROUP ) };
			},
			rebase: () =>
				serverLinks().then( ( d ) => {
					const again = undoLinks( d.links || [], old, next );
					return {
						label,
						method: 'PUT',
						path: linksPath,
						data: {
							links: again,
							rev: ( d.revs || {} )[ GROUP ] || '',
						},
						tab: 'faq',
						prepare: () => setLinks( again ),
						apply: takeRevs,
					};
				} ),
		};
		const write = {
			label,
			method: 'PUT',
			path: linksPath,
			data: body,
			undo,
			tab: 'faq',
			revert: ( a ) => {
				takeRevs( a );
				return opts.fresh ? reload() : setLinks( back );
			},
			apply: ( a ) => {
				takeRevs( a );
				if ( opts.fresh ) {
					reload();
				}
			},
			toast: !! opts.toast,
		};
		write.rebase = () =>
			serverLinks().then( ( d ) => {
				const again = change( d.links || [] );
				return again
					? {
							...write,
							data: {
								links: again,
								rev: ( d.revs || {} )[ GROUP ] || '',
							},
							prepare: () => setLinks( again ),
					  }
					: null;
			} );
		return api.save( write ).then(
			( a ) => {
				done();
				return a;
			},
			( e ) => {
				done();
				setLinks( old );
				throw e;
			}
		);
	};
	const has = ( list, key ) => list.some( ( l ) => linkKey( l ) === key );

	const toggle = ( key, faq, link ) => {
		const isOpen = !! open[ key ];
		if (
			! isOpen &&
			faq &&
			faq.editable &&
			faq.uses > 1 &&
			! asked.current.has( faq.id )
		) {
			setShared( { key, faq, link } );
			return;
		}
		setOpen( ( o ) => ( { ...o, [ key ]: ! isOpen } ) );
	};

	const add = ( { question, answer: html, group } ) => {
		const target = targetGroup( data, group );
		const made = target.make
			? api
					.rest( ROOT + 'faq-groups', {
						method: 'POST',
						data: { name: data.course_title },
					} )
					.then( ( g ) => g.id )
			: Promise.resolve( target.id );
		return made
			.then( ( groupId ) =>
				api.rest( ROOT + 'faqs', {
					method: 'POST',
					data: { question, answer: html, group_id: groupId },
				} )
			)
			.then( ( faq ) =>
				putLinks(
					( list ) =>
						addLinks( list, [ { kind: 'faq', id: faq.id } ] ),
					__( 'Add a question', 'rooster-lms' ),
					{
						fresh: true,
						undo: {
							method: 'DELETE',
							path: restPath( ROOT + 'faqs/' + faq.id, api.lang ),
						},
					}
				).then( () => {
					setAdding( false );
					api.say( __( 'The question is added.', 'rooster-lms' ) );
				} )
			);
	};

	const copyForCourse = ( faq, key ) =>
		api
			.rest( ROOT + 'faqs', {
				method: 'POST',
				// The copy in the default language (only offered there): the stored texts, in the course's group or none.
				data: {
					question: faq.default_question || faq.question,
					answer: faq.default_answer ?? faq.answer,
					group_id: data.course_group || 0,
					state: faq.state,
				},
			} )
			.then( ( copy ) =>
				putLinks(
					( list ) =>
						has( list, key )
							? swapLink( list, key, {
									kind: 'faq',
									id: copy.id,
							  } )
							: null,
					__( 'Make a copy for this course', 'rooster-lms' ),
					{ fresh: true }
				).then( () =>
					setOpen( ( o ) => ( { ...o, [ 'faq:' + copy.id ]: true } ) )
				)
			)
			.catch( ( e ) => api.toast( messageOf( e ), { tone: 'error' } ) );

	const rows = links.map( ( l ) => {
		const key = linkKey( l );
		if ( 'faq' === l.kind ) {
			const f = byId.get( l.id );
			return {
				key,
				link: l,
				label: f ? f.question : key,
			};
		}
		const g = groupsById.get( l.id );
		return { key, link: l, label: g ? g.name : key };
	} );
	const missingCount = ( data.faqs || [] ).filter(
		( f ) => f.missing && f.missing.length
	).length;

	const renderRow = ( row ) => {
		const l = row.link;
		if ( 'faq' === l.kind ) {
			const f = byId.get( l.id );
			if ( ! f ) {
				return null;
			}
			return (
				<FaqItem
					api={ api }
					faq={ f }
					link={ l }
					open={ !! open[ row.key ] }
					onToggle={ () => toggle( row.key, f, l ) }
					onSet={ setFaq }
					linksOk={ linksOk }
					onUnlink={ () =>
						putLinks(
							( list ) =>
								has( list, row.key )
									? dropLink( list, row.key )
									: null,
							__( 'Unlink a question', 'rooster-lms' ),
							{ toast: true }
						).catch( () => {} )
					}
				/>
			);
		}
		const g = groupsById.get( l.id ) || {
			id: l.id,
			name: '',
			archived: true,
		};
		const inGroup = ( data.faqs || [] ).filter(
			( f ) => f.group_id === l.id
		);
		return (
			<div
				className={ cx(
					'rl-cb-faqgroup',
					g.archived && 'is-archived'
				) }
			>
				<div className="rl-cb-faq__head">
					<span className="rl-cb-faqgroup__name">
						<Badge tone="info">
							{ __( 'Question group', 'rooster-lms' ) }
						</Badge>{ ' ' }
						{ g.name }
					</span>
					<span className="rl-cb-faq__badges">
						{ g.archived && (
							<Badge tone="warning">
								{ __( 'Archived: not shown', 'rooster-lms' ) }
							</Badge>
						) }
						{ g.uses > 1 && (
							<Badge tone="info">
								{ sprintf(
									/* translators: %d: places. */
									_n(
										'Used in %d place',
										'Used in %d places',
										g.uses,
										'rooster-lms'
									),
									g.uses
								) }
							</Badge>
						) }
					</span>
					<span className="rl-cb-faq__actions">
						{ data.library_url && (
							<a
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
								) }
								href={ data.library_url + '&group=' + l.id }
							>
								{ __( 'Open in the library', 'rooster-lms' ) }
							</a>
						) }
						{ linksOk && (
							<Button
								size="sm"
								variant="ghost"
								onClick={ () =>
									putLinks(
										( list ) =>
											has( list, row.key )
												? dropLink( list, row.key )
												: null,
										__( 'Unlink a group', 'rooster-lms' ),
										{ toast: true }
									).catch( () => {} )
								}
							>
								{ __( 'Unlink', 'rooster-lms' ) }
							</Button>
						) }
					</span>
				</div>
				<p className="rl-cb-muted">
					{ __(
						'Its questions show live, in the library’s order: questions added to the group appear here too.',
						'rooster-lms'
					) }
				</p>
				{ inGroup.length ? (
					<ul className="rl-cb-faqgroup__list">
						{ inGroup.map( ( f ) => {
							const key = row.key + '/' + f.id;
							return (
								<li key={ f.id }>
									<FaqItem
										api={ api }
										faq={ f }
										open={ !! open[ key ] }
										onToggle={ () =>
											toggle( key, f, null )
										}
										onSet={ setFaq }
										linksOk={ linksOk }
									/>
								</li>
							);
						} ) }
					</ul>
				) : (
					<p className="rl-cb-muted">
						{ __(
							'This group has no questions yet.',
							'rooster-lms'
						) }
					</p>
				) }
			</div>
		);
	};

	const tools = (
		<div className="rl-cb-faq-tools">
			{ data.can_write && data.can_link && ! other && (
				<Button
					size="sm"
					variant="primary"
					aria-expanded={ adding }
					onClick={ () => setAdding( true ) }
				>
					{ __( 'Write a question', 'rooster-lms' ) }
				</Button>
			) }
			{ linksOk && data.can_write && (
				<Button
					size="sm"
					variant="outline"
					onClick={ () => setPicking( true ) }
				>
					{ __( 'Add from the library', 'rooster-lms' ) }
				</Button>
			) }
			{ data.library_url && (
				<a
					className={ kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
					) }
					href={ data.library_url }
				>
					{ __( 'FAQ library', 'rooster-lms' ) }
				</a>
			) }
		</div>
	);

	return (
		<section className="rl-cb-section" aria-labelledby="rl-cb-faq-title">
			<div className="rl-cb-section__bar">
				<h2 className="rl-cb-section__title" id="rl-cb-faq-title">
					{ __( 'FAQ', 'rooster-lms' ) }{ ' ' }
					<span className="rl-cb-section__count">
						{ sprintf(
							/* translators: %d: questions shown. */
							_n(
								'%d question',
								'%d questions',
								( data.faqs || [] ).length,
								'rooster-lms'
							),
							( data.faqs || [] ).length
						) }
					</span>
				</h2>
				{ tools }
			</div>
			<p className="rl-cb-section__desc">
				{ __(
					'The questions and answers on the course page. Link single questions or whole groups of the FAQ library; drag to reorder.',
					'rooster-lms'
				) }
				{ missingCount > 0 &&
					' ' +
						sprintf(
							/* translators: %d: questions. */
							_n(
								'%d question still lacks a translation.',
								'%d questions still lack a translation.',
								missingCount,
								'rooster-lms'
							),
							missingCount
						) }
			</p>
			{ adding && (
				<NewFaq
					data={ data }
					onAdd={ add }
					onCancel={ () => setAdding( false ) }
				/>
			) }
			{ ! rows.length && ! adding ? (
				<Empty
					title={ __( 'No questions yet', 'rooster-lms' ) }
					text={ __(
						'Write the questions learners ask before they enrol, or link ones from the FAQ library.',
						'rooster-lms'
					) }
					action={ tools }
				/>
			) : (
				<SortableList
					items={ rows }
					label={ __( 'The course’s questions', 'rooster-lms' ) }
					readOnly={ ! linksOk }
					nameOf={ ( r ) => r.label }
					renderItem={ renderRow }
					onMove={ ( from, to ) =>
						putLinks(
							( list ) => {
								// The moved link after the one it now follows, on any list.
								const moved = moveItem( links, from, to );
								return placeLink(
									list,
									linkKey( moved[ to ] ),
									to > 0 ? linkKey( moved[ to - 1 ] ) : null,
									to
								);
							},
							__( 'Reorder the questions', 'rooster-lms' )
						).catch( () => {} )
					}
				/>
			) }
			{ picking && (
				<LibraryPicker
					api={ api }
					data={ data }
					onClose={ () => setPicking( false ) }
					onLink={ ( picked ) => {
						setPicking( false );
						putLinks(
							( list ) => addLinks( list, picked ),
							__( 'Link from the library', 'rooster-lms' ),
							{ fresh: true }
						).catch( () => {} );
					} }
				/>
			) }
			{ shared && (
				<Dialog
					title={ __( 'This question is shared', 'rooster-lms' ) }
					role="alertdialog"
					onClose={ () => setShared( null ) }
					footer={
						<>
							<Button
								variant="outline"
								onClick={ () => setShared( null ) }
							>
								{ __( 'Cancel', 'rooster-lms' ) }
							</Button>
							{ shared.link && linksOk && data.can_write && (
								<Button
									variant="outline"
									onClick={ () => {
										const s = shared;
										setShared( null );
										copyForCourse( s.faq, s.key );
									} }
								>
									{ __(
										'Edit a copy for this course',
										'rooster-lms'
									) }
								</Button>
							) }
							<Button
								variant="primary"
								className="rl-cb-shared-everywhere"
								onClick={ () => {
									const s = shared;
									asked.current.add( s.faq.id );
									setShared( null );
									setOpen( ( o ) => ( {
										...o,
										[ s.key ]: true,
									} ) );
								} }
							>
								{ __( 'Edit it everywhere', 'rooster-lms' ) }
							</Button>
						</>
					}
				>
					<p>
						{ sprintf(
							/* translators: %d: places. */
							_n(
								'This question shows in %d place. A change here changes it there too.',
								'This question shows in %d places. A change here changes it in all of them.',
								shared.faq.uses,
								'rooster-lms'
							),
							shared.faq.uses
						) }
					</p>
				</Dialog>
			) }
		</section>
	);
}
