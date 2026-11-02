/**
 * SB-P: the onboarding checklist's body (§2.2: a checklist, not a wizard) — eight steps, each opening the right place,
 * nothing blocking. Done-states come from checklist.js (computed from the model, never stored); "hidden" is stored
 * (SB-D17: the builder prefs, `/admin/ui-prefs` key `builder`, best effort; this browser remembers it too) and the
 * optional steps' "Skip" (this browser, per organisation). SB-FX: loaded with the lazy `org-builder-ui` chunk
 * (parts.js; plan §6 budget); checklist.js renders it only while it is shown.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Button, cx } from './panels/ui';
import { applyTemplate, pasteUnits } from './panels/flows';
import {
	can,
	modelOf,
	openUnitTab,
	orgIdOf,
	realUnits,
	rest,
	rootOf,
	say,
	selectNode,
	useApi,
} from './panels/common';
import {
	checklistItems,
	checklistViewer,
	isShown,
	readList,
	setChecklistOpen,
	useChecklistOpen,
	viewerId,
	writeList,
} from './checklist';

/**
 * The state of a step for screen readers.
 *
 * @param {Object} item A step.
 * @return {string} Words.
 */
function stateWord( item ) {
	if ( item.skipped ) {
		return __( 'Skipped', 'rooster-lms' );
	}
	return item.done
		? __( 'Done', 'rooster-lms' )
		: __( 'To do', 'rooster-lms' );
}

/**
 * The checklist (slot).
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {Element|null} Checklist.
 */
export default function Checklist( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const orgId = orgIdOf( api );
	const open = useChecklistOpen();
	const skipKey = 'rl-obp-skip-' + orgId;
	const [ skipped, setSkipped ] = useState( () => readList( skipKey ) );
	useEffect( () => {
		setSkipped( readList( skipKey ) );
	}, [ skipKey ] );

	if ( 'template' === model.mode || ! orgId || ! checklistViewer( model ) ) {
		return null;
	}
	const items = checklistItems( model, viewerId( api ), skipped );
	const done = items.filter( ( i ) => i.done ).length;
	const shown = isShown( open, model, orgId, items );
	if ( ! shown ) {
		return null;
	}
	const root = rootOf( model );
	const orgCan = ( model.org && model.org.can ) || {};
	const firstUnit = () => {
		const cur = api && api.current;
		if ( cur && 'unit' === cur.kind ) {
			return cur.id;
		}
		const units = realUnits( model );
		return units.length ? units[ 0 ].id : root && root.id;
	};

	const hide = () => {
		setChecklistOpen( false );
		const list = readList( 'rl-obp-hidden' )
			.map( Number )
			.filter( ( id ) => id !== orgId );
		writeList( 'rl-obp-hidden', [ ...list, orgId ] );
		const stored = ( ( model.prefs && model.prefs.dismissed ) || [] )
			.map( Number )
			.filter( ( id ) => id !== orgId );
		rest( 'admin/ui-prefs', {
			method: 'POST',
			data: {
				key: 'builder',
				value: { dismissed: [ ...stored, orgId ].slice( -20 ) },
			},
		} ).catch( () => null );
		say(
			api,
			__(
				'Checklist hidden. Open it again from "Set-up" at the top.',
				'rooster-lms'
			)
		);
	};
	const skip = ( id ) => {
		const next = Array.from( new Set( [ ...skipped, id ] ) );
		setSkipped( next );
		writeList( skipKey, next );
	};
	const focusLevels = () => {
		if ( api && 'function' === typeof api.focusLevels ) {
			api.focusLevels();
			return;
		}
		const pane = document.querySelector( '.rl-obp-levels' );
		if ( pane ) {
			pane.scrollIntoView( { block: 'nearest' } );
			const target =
				pane.querySelector( 'button, [tabindex="0"]' ) || pane;
			target.focus();
		}
	};

	const actions = {
		// SB-FIX UX-2: never under an apparent root unit (the template is the whole organisation's).
		template:
			orgCan.template &&
			! ( model.apparentRoot && model.apparentRoot.unit_id )
				? () => applyTemplate( api )
				: null,
		levels: focusLevels,
		units:
			root && root.can && root.can.add && can( api, 'paste' )
				? () => pasteUnits( api, root.id )
				: null,
		managers: () => openUnitTab( api, firstUnit(), 'people' ),
		seats: can( api, 'seats' )
			? () => openUnitTab( api, firstUnit(), 'seats' )
			: null,
		courses: can( api, 'courses' )
			? () => openUnitTab( api, firstUnit(), 'courses' )
			: null,
		invite:
			can( api, 'invite' ) && api && 'function' === typeof api.openDialog
				? () => api.openDialog( 'invite', { unit: firstUnit() } )
				: null,
		look: can( api, 'looks' )
			? () => {
					if ( root ) {
						selectNode( api, {
							kind: 'org',
							id: root.id,
							data: root,
						} );
					}
					if ( api && 'function' === typeof api.openPanel ) {
						api.openPanel( 'look' );
					}
			  }
			: null,
	};
	const verbs = {
		template: __( 'Choose', 'rooster-lms' ),
		levels: _x( 'Open', 'action', 'rooster-lms' ),
		units: __( 'Paste a list', 'rooster-lms' ),
		managers: _x( 'Open', 'action', 'rooster-lms' ),
		seats: _x( 'Open', 'action', 'rooster-lms' ),
		courses: _x( 'Open', 'action', 'rooster-lms' ),
		invite: __( 'Invite', 'rooster-lms' ),
		look: _x( 'Open', 'action', 'rooster-lms' ),
	};

	return (
		<section
			id="rl-obp-checklist"
			className="rl-obp-checklist"
			aria-labelledby="rl-obp-checklist-title"
		>
			<div className="rl-obp-checklist__head">
				<div>
					<h2
						className="rl-obp-checklist__title"
						id="rl-obp-checklist-title"
					>
						{ __( 'Set up your organisation', 'rooster-lms' ) }
					</h2>
					<p className="rl-obp-checklist__progress">
						{ sprintf(
							/* translators: 1: steps done; 2: all steps. */
							__( '%1$d of %2$d done', 'rooster-lms' ),
							done,
							items.length
						) }
					</p>
				</div>
				<div
					className="rl-obp-checklist__bar"
					role="progressbar"
					aria-label={ __( 'Set-up progress', 'rooster-lms' ) }
					aria-valuemin={ 0 }
					aria-valuemax={ items.length }
					aria-valuenow={ done }
				>
					<span
						style={ {
							width:
								Math.round( ( done / items.length ) * 100 ) +
								'%',
						} }
					/>
				</div>
				<Button variant="ghost" size="sm" onClick={ hide }>
					{ __( 'Hide', 'rooster-lms' ) }
				</Button>
			</div>
			<ol className="rl-obp-checklist__steps">
				{ items.map( ( item, i ) => (
					<li
						key={ item.id }
						className={ cx(
							'rl-obp-step',
							item.done && 'is-done',
							item.skipped && 'is-skipped'
						) }
					>
						<span className="rl-obp-step__mark" aria-hidden="true">
							{ item.done ? '✓' : i + 1 }
						</span>
						<span className="rl-obp-step__text">
							<span className="rl-obp-step__label">
								{ item.label }
								{ item.optional && (
									<span className="rl-obp-muted">
										{ ' ' }
										{ __( '(optional)', 'rooster-lms' ) }
									</span>
								) }
								<span className="screen-reader-text">
									{ ' ' }
									{ stateWord( item ) }
								</span>
							</span>
							<span className="rl-obp-step__help">
								{ item.help }
							</span>
						</span>
						<span className="rl-obp-step__actions">
							{ actions[ item.id ] && (
								<Button
									variant={ item.done ? 'ghost' : 'outline' }
									size="sm"
									onClick={ actions[ item.id ] }
									aria-label={
										verbs[ item.id ] + ': ' + item.label
									}
								>
									{ verbs[ item.id ] }
								</Button>
							) }
							{ item.optional && ! item.done && (
								<Button
									variant="ghost"
									size="sm"
									onClick={ () => skip( item.id ) }
									aria-label={
										__( 'Skip', 'rooster-lms' ) +
										': ' +
										item.label
									}
								>
									{ __( 'Skip', 'rooster-lms' ) }
								</Button>
							) }
						</span>
					</li>
				) ) }
			</ol>
		</section>
	);
}
