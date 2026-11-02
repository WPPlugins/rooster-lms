/**
 * SB-P: the top bar (§2.1), one sticky row — the organisation's name (site-wide users: the organisation switcher when
 * the app offers one), the checklist chip ("Set-up 4 of 8"), search, Active / Archived, Expand all / Collapse to
 * level, Undo with the step's name, and the Saved indicator (a polite status region, §2.8). Template mode (Pro): the
 * template's name, its kind badge and "Restore original" for a customised library template; with boot.head (admin
 * cards round 2) the name and the badge are the page header's, kept current here (syncHead()).
 *
 * The tree's own controls (search, view, expand / collapse, organisation switch) call optional members of the
 * BuilderApi (`setSearch`, `setView`, `expandAll`, `collapseTo`, `switchOrg`); a control whose member the app lacks
 * is not shown. When the app renders its own tree toolbar (it exposes `api.components`: SB-T's search box, Undo and
 * Saved indicator), those four stay there and the top bar keeps the title, the set-up chip and the view switch.
 * Rendered through slots.js SLOTS.Topbar with {api}.
 */
import { levelsBelowTop } from './model';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Button, cx } from './panels/ui';
import {
	checklistItems,
	checklistViewer,
	isShown,
	setChecklistOpen,
	useChecklistOpen,
	viewerId,
} from './checklist';
import { kindLabel, modelOf, num, useApi } from './panels/common';
import { byName } from './collate';
import { OrgFinder, useOrgSearch, withCurrent } from './org-finder';
import { BADGE_TONES, kitClass } from '../kit/chrome-kit';

/**
 * SB-FX: switches the builder to another organisation — its own screen when the boot gives one (wp-admin: the
 * organisation's Structure tab, so the page's title and tabs follow), else in place (api.switchOrg: R134 again).
 *
 * @param {Object}   api        BuilderApi.
 * @param {Array}    orgs       boot.orgs.
 * @param {number}   orgId      The chosen organisation.
 * @param {Function} [navigate] ( url ) opens a page (tests).
 */
export function switchTo(
	api,
	orgs,
	orgId,
	navigate = ( url ) => window.location.assign( url )
) {
	const target = orgs.find( ( o ) => Number( o.id ) === Number( orgId ) );
	if ( target && target.url ) {
		navigate( target.url );
		return;
	}
	if ( api && 'function' === typeof api.switchOrg ) {
		api.switchOrg( Number( orgId ) );
	}
}

/**
 * The Saved indicator's words (§2.8).
 *
 * @param {string} state   SAVED_STATES.
 * @param {number} waiting Steps in the queue.
 * @param {string} reason  The last refusal (error).
 * @return {string} Words.
 */
export function savedText( state, waiting, reason ) {
	switch ( state ) {
		case 'saving':
			return __( 'Saving…', 'rooster-lms' );
		case 'saved':
			return __( 'Saved', 'rooster-lms' );
		case 'offline':
			return sprintf(
				/* translators: %d: number of changes waiting to be saved. */
				_n(
					'Offline — %d change waiting',
					'Offline — %d changes waiting',
					waiting,
					'rooster-lms'
				),
				waiting
			);
		case 'error':
			return reason
				? sprintf(
						/* translators: %s: why a change was not saved. */
						__( "Couldn't save: %s", 'rooster-lms' ),
						reason
				  )
				: __( "Couldn't save", 'rooster-lms' );
		default:
			return __( 'All changes saved', 'rooster-lms' );
	}
}

/**
 * The Saved indicator (role=status, polite). "Saving…" shows only after 300 ms in flight (§2.8).
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {Element} Indicator.
 */
export function SavedIndicator( { api } ) {
	const state = ( api && api.saved ) || 'idle';
	const waiting = Number( api && api.waiting ) || 0;
	const [ shown, setShown ] = useState( 'saving' === state ? 'idle' : state );
	const timer = useRef( 0 );
	useEffect( () => {
		clearTimeout( timer.current );
		if ( 'saving' === state ) {
			timer.current = setTimeout( () => setShown( 'saving' ), 300 );
		} else {
			setShown( state );
		}
		return () => clearTimeout( timer.current );
	}, [ state ] );
	const reason = ( api && api.savedError ) || '';
	return (
		<span className={ cx( 'rl-obp-saved', 'rl-obp-saved--' + shown ) }>
			<span className="rl-obp-saved__dot" aria-hidden="true" />
			<span role="status" aria-live="polite">
				{ savedText( shown, waiting, reason ) }
			</span>
			{ 'error' === shown && (
				<Button
					variant="ghost"
					size="sm"
					onClick={ () => window.location.reload() }
				>
					{ __( 'Reload', 'rooster-lms' ) }
				</Button>
			) }
		</span>
	);
}

/**
 * SB-FIX UX-5 / BR-2 (plan §2.1): "Restore original" of a customised library template — asks first (the builder's
 * own dialog), then runs the template.restore op through the adapter (one step; not undoable).
 *
 * @param {Object} api BuilderApi.
 * @return {Promise<*>} The step's result, or null when cancelled.
 */
export function restoreOriginal( api ) {
	const ask =
		api && 'function' === typeof api.openDialog
			? api.openDialog( 'confirmImpact', {
					op: { op: 'template.restore' },
					impact: {},
					title: __(
						'Restore the original template?',
						'rooster-lms'
					),
					text: __(
						"This site's changes to the template are deleted and the original comes back.",
						'rooster-lms'
					),
					confirm: __( 'Restore original', 'rooster-lms' ),
			  } )
			: true;
	return Promise.resolve( ask ).then( ( ok ) =>
		ok
			? api.apply( {
					label: __( 'Restore original', 'rooster-lms' ),
					ops: [ { op: 'template.restore' } ],
			  } )
			: null
	);
}

/**
 * Admin cards round 2 (ADMIN-CARDS-CONTRACT §12.3): with boot.head the page's header card shows the template's name
 * and kind badge, so the top bar shows neither and keeps the header's copies current after a rename, the first edit
 * of a library template or Restore original. Sets the title's own words (the first non-blank text node of
 * #head.title: the admin chrome's head puts the page's icon before them) to the name, and the text and
 * the `rooster-lms-badge--<tone>` class of #head.badge from head.labels / head.tones (the kit's `is-<tone>` when the
 * header printed the kit's badge, on a chrome screen); a missing element changes nothing.
 *
 * @param {Object}   head  boot.head: { title, badge, labels, tones }.
 * @param {string}   name  The template's name.
 * @param {string}   kind  Its kind (library, customised, custom…).
 * @param {Document} [doc] Document (tests).
 */
export function syncHead( head, name, kind, doc = document ) {
	if ( ! head || ! doc ) {
		return;
	}
	const title = head.title ? doc.getElementById( head.title ) : null;
	if ( title && name ) {
		const words = Array.from( title.childNodes ).find(
			( node ) => 3 === node.nodeType && '' !== node.nodeValue.trim()
		);
		if ( words ) {
			if ( words.nodeValue !== name ) {
				words.nodeValue = name;
			}
		} else {
			const icon =
				title.firstElementChild &&
				'svg' === title.firstElementChild.localName
					? title.firstElementChild
					: null;
			title.insertBefore(
				doc.createTextNode( name ),
				icon ? icon.nextSibling : title.firstChild
			);
		}
	}
	const badge = head.badge ? doc.getElementById( head.badge ) : null;
	if ( badge && kind ) {
		const labels = head.labels || {};
		const tones = head.tones || {};
		const label = labels[ kind ] || kindLabel( kind );
		const tone = tones[ kind ] || 'secondary';
		if ( badge.textContent !== label ) {
			badge.textContent = label;
		}
		if ( badge.classList.contains( 'rooster-admin-badge' ) ) {
			// On a chrome screen the header prints the kit's badge: its `is-<tone>` (secondary is its mono).
			[ 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ]
				.filter( ( t ) => badge.classList.contains( 'is-' + t ) )
				.forEach( ( t ) => badge.classList.remove( 'is-' + t ) );
			badge.classList.add( 'is-' + ( BADGE_TONES[ tone ] || 'mono' ) );
			return;
		}
		Array.from( badge.classList )
			.filter(
				( c ) =>
					0 === c.indexOf( 'rooster-lms-badge--' ) &&
					'rooster-lms-badge--sm' !== c
			)
			.forEach( ( c ) => badge.classList.remove( c ) );
		badge.classList.add( 'rooster-lms-badge--' + tone );
	}
}

/**
 * The slot.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {Element} Top bar.
 */
export default function Topbar( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const open = useChecklistOpen();
	const [ query, setQuery ] = useState( ( api && api.search ) || '' );
	const template = 'template' === model.mode;
	const org = model.org || {};
	const boot = ( api && api.boot ) || {};
	const has = ( name ) => !! api && 'function' === typeof api[ name ];
	// The app's tree toolbar already holds search, expand / collapse, Undo and Saved (SB-T): no duplicates.
	const own = ! ( api && api.components );
	const stack = ( api && api.undoStack ) || [];
	const last = stack.length ? stack[ stack.length - 1 ] : null;
	// SB-FIX UX-7: the set-up chip for the organisation-wide editors only (as the checklist).
	const items =
		template || ! checklistViewer( model )
			? []
			: checklistItems( model, viewerId( api ) );
	const done = items.filter( ( i ) => i.done ).length;
	const shown = isShown( open, model, Number( org.id ) || 0, items );
	// SB-FX: the organisations this viewer may build (boot.orgs; the server's order is already the viewer's collation).
	// AP-3: beyond the list (boot.orgsMore) a search finds the others; the switcher then shows what it found.
	const [ orgText, setOrgText, orgsFound ] = useOrgSearch( boot );
	const orgs = byName(
		withCurrent(
			Array.isArray( boot.orgs ) ? boot.orgs : [],
			orgsFound,
			org
		),
		( o ) => o.name,
		model
	);
	const canSwitch = orgs.some( ( o ) => o.url ) || has( 'switchOrg' );
	const view = ( api && api.view ) || 'active';
	const maxDepth = Number( model.maxDepth ) || 6;
	const tpl = boot.template || null;
	// SB-FIX UX-5 / BR-2: the template's identity from the model (the adapter keeps it current after a rename, the first
	// edit of a library template and Restore original); boot.template is only the page's first state.
	const kind = template ? org.kind || ( tpl && tpl.kind ) || '' : '';
	// §12.3: the page's header card holds the name and the badge (boot.head); the top bar keeps them current.
	const head = template && boot.head ? boot.head : null;
	const name = template ? org.name || ( tpl && tpl.name ) || '' : '';
	useEffect( () => {
		syncHead( head, name, kind );
	}, [ head, name, kind ] );

	return (
		<div className="rl-obp-topbar">
			<div className="rl-obp-topbar__title">
				{ ! template &&
				( orgs.length > 1 || boot.orgsMore ) &&
				canSwitch ? (
					<span className="rl-obp-topbar__switch">
						<select
							aria-label={ __( 'Organisation', 'rooster-lms' ) }
							// The bar's 28 px select: select.js leaves it native (a 40 px combobox broke the row).
							data-rl-native=""
							className={ kitClass(
								'rooster-lms-select rl-obp-select--sm'
							) }
							value={ String( org.id || '' ) }
							onChange={ ( e ) =>
								switchTo( api, orgs, e.target.value )
							}
						>
							{ orgs.map( ( o ) => (
								<option key={ o.id } value={ String( o.id ) }>
									{ o.name }
								</option>
							) ) }
						</select>
						{ boot.orgsMore && (
							<OrgFinder
								text={ orgText }
								onChange={ setOrgText }
								found={ orgsFound }
							/>
						) }
					</span>
				) : (
					! head && (
						<h2 className="rl-obp-topbar__name">
							{ template ? name : org.name }
						</h2>
					)
				) }
				{ template && kind && ! head && (
					<Badge
						tone={ 'customised' === kind ? 'warning' : 'secondary' }
					>
						{ kindLabel( kind ) }
					</Badge>
				) }
				{ template &&
					'customised' === kind &&
					api &&
					'function' === typeof api.apply && (
						<Button
							variant="ghost"
							size="sm"
							onClick={ () => restoreOriginal( api ) }
						>
							{ __( 'Restore original', 'rooster-lms' ) }
						</Button>
					) }
				{ ! template && items.length > 0 && (
					<Button
						variant="outline"
						size="sm"
						className={ cx(
							'rl-obp-chip',
							done === items.length && 'is-complete'
						) }
						aria-expanded={ shown }
						aria-controls={ shown ? 'rl-obp-checklist' : undefined }
						onClick={ () => setChecklistOpen( ! shown ) }
					>
						<span className="rl-obp-chip__label">
							{ __( 'Set-up', 'rooster-lms' ) }
						</span>
						<span>
							{ sprintf(
								/* translators: 1: steps done; 2: all steps. */
								__( '%1$s of %2$s', 'rooster-lms' ),
								num( done ),
								num( items.length )
							) }
						</span>
					</Button>
				) }
			</div>
			<div className="rl-obp-topbar__tools">
				{ own && has( 'setSearch' ) && (
					<input
						className={ kitClass(
							'rooster-lms-input rl-obp-topbar__search'
						) }
						type="search"
						value={ query }
						placeholder={ __( 'Search units', 'rooster-lms' ) }
						aria-label={ __(
							'Search units (names, addresses, IDs)',
							'rooster-lms'
						) }
						data-rl-obp-search=""
						onChange={ ( e ) => {
							setQuery( e.target.value );
							api.setSearch( e.target.value );
						} }
					/>
				) }
				{ has( 'setView' ) && ! template && (
					<span
						className="rl-obp-seg"
						role="group"
						aria-label={ __( 'View', 'rooster-lms' ) }
					>
						<button
							type="button"
							className="rl-obp-seg__btn"
							aria-pressed={ 'archived' !== view }
							onClick={ () => api.setView( 'active' ) }
						>
							{ __( 'Active', 'rooster-lms' ) }
						</button>
						<button
							type="button"
							className="rl-obp-seg__btn"
							aria-pressed={ 'archived' === view }
							onClick={ () => api.setView( 'archived' ) }
						>
							{ __( 'Archived', 'rooster-lms' ) }
						</button>
					</span>
				) }
				{ own && has( 'expandAll' ) && (
					<Button
						variant="ghost"
						size="sm"
						onClick={ () => api.expandAll() }
					>
						{ __( 'Expand all', 'rooster-lms' ) }
					</Button>
				) }
				{ own && has( 'collapseTo' ) && (
					<span className="rl-obp-topbar__collapse">
						<select
							aria-label={ __(
								'Collapse to level',
								'rooster-lms'
							) }
							data-rl-native=""
							className={ kitClass(
								'rooster-lms-select rl-obp-select--sm'
							) }
							value=""
							onChange={ ( e ) =>
								e.target.value &&
								api.collapseTo( Number( e.target.value ) )
							}
						>
							<option value="">
								{ __( 'Collapse to level…', 'rooster-lms' ) }
							</option>
							{ Array.from(
								// SB-FIX BR-12: the tree's own levels.
								{
									length: Math.min(
										maxDepth,
										levelsBelowTop( model )
									),
								},
								( v, i ) => i + 1
							).map( ( n ) => (
								<option key={ n } value={ String( n ) }>
									{ sprintf(
										/* translators: %d: a level number. */
										__( 'Level %d', 'rooster-lms' ),
										n
									) }
								</option>
							) ) }
						</select>
					</span>
				) }
				{ /* Undo once there is a step to undo (the library's FR7: no control disabled without saying why). */ }
				{ own && has( 'undo' ) && last && (
					<Button
						variant="outline"
						size="sm"
						className="rl-obp-undo"
						aria-keyshortcuts="Control+Z"
						title={ __( 'Undo (Ctrl+Z)', 'rooster-lms' ) }
						onClick={ () => api.undo() }
					>
						{ sprintf(
							/* translators: %s: the name of the step to undo, e.g. "Move Kitchen". */
							__( 'Undo: %s', 'rooster-lms' ),
							last.label
						) }
					</Button>
				) }
				{ own && <SavedIndicator api={ api } /> }
			</div>
		</div>
	);
}
