/**
 * SB-P: "Move to…" (Ctrl+Shift+M; §2.3) — a searchable list of the places the selected units may go (the client
 * pre-check of the drop rules: not into their own subtree, the depth limit, the type rules, `can.add` on the target;
 * the server re-checks). Props {ids}; resolves {parent, position} (the end of the target's children) or null.
 * Lazy chunk org-builder-move-to.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Dialog, Empty, FieldBox, cx } from '../panels/ui';
import {
	ancestorsOf,
	childTypes,
	childrenOf,
	isTypeMode,
	modelOf,
	nameOf,
	sameId,
	unitById,
	unitsOf,
} from '../panels/common';
import { byName } from '../collate';
import { fold } from '../fold';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The height of a unit's subtree (1 = a leaf).
 *
 * @param {Object}        model Model.
 * @param {number|string} id    Unit.
 * @return {number} Height.
 */
function height( model, id ) {
	const kids = childrenOf( model, id );
	return (
		1 +
		( kids.length
			? Math.max( ...kids.map( ( k ) => height( model, k.id ) ) )
			: 0 )
	);
}

/**
 * The places where all the given units may go: [{unit, path, current}].
 *
 * @param {Object}               model Model.
 * @param {Array<number|string>} ids   Units to move.
 * @return {Array<Object>} Targets.
 */
export function moveTargets( model, ids ) {
	const moving = ids.map( ( id ) => unitById( model, id ) ).filter( Boolean );
	if ( ! moving.length ) {
		return [];
	}
	const blocked = new Set();
	moving.forEach( ( u ) => {
		blocked.add( String( u.id ) );
		unitsOf( model ).forEach( ( other ) => {
			if (
				ancestorsOf( model, other.id ).some( ( a ) =>
					sameId( a.id, u.id )
				)
			) {
				blocked.add( String( other.id ) );
			}
		} );
	} );
	const tallest = Math.max( ...moving.map( ( u ) => height( model, u.id ) ) );
	const maxDepth = Number( model.maxDepth ) || 6;
	const typed = isTypeMode( model );
	const targets = unitsOf( model )
		.filter(
			( t ) =>
				2 !== Number( t.state ) &&
				! t.context &&
				! blocked.has( String( t.id ) )
		)
		.filter( ( t ) => !! ( t.can && t.can.add ) )
		.filter( ( t ) => Number( t.depth ) + tallest <= maxDepth )
		.filter( ( t ) => {
			if ( ! typed ) {
				return true;
			}
			const allowed = childTypes( model, t ).map( ( x ) =>
				String( x.id )
			);
			return moving.every( ( u ) =>
				allowed.includes( String( u.type_id ) )
			);
		} )
		.map( ( t ) => ( {
			unit: t,
			path: ancestorsOf( model, t.id )
				.map( ( a ) => nameOf( model, a ) )
				.join( ' › ' ),
			current: moving.every( ( u ) => sameId( u.parent_id, t.id ) ),
		} ) );
	// SB-FX: alphabetical in the viewer's language by the place's path ("Hotel A › Kitchen" right after "Hotel A"), the
	// organisation itself first.
	return byName(
		targets,
		( t ) =>
			0 === Number( t.unit.depth )
				? ''
				: [ t.path, nameOf( model, t.unit ) ]
						.filter( Boolean )
						.join( ' › ' ),
		model
	);
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Object}   props.props   {ids}.
 * @param {Function} props.onClose ( {parent, position} | null ).
 * @return {Element} Dialog.
 */
export default function MoveToDialog( { api, props, onClose } ) {
	const model = modelOf( api );
	const ids = useMemo( () => ( props && props.ids ) || [], [ props ] );
	const [ query, setQuery ] = useState( '' );
	const [ chosen, setChosen ] = useState( null );
	const targets = useMemo( () => moveTargets( model, ids ), [ model, ids ] );
	const shown = targets.filter( ( t ) => {
		// SB-FIX I18N-9: accents, case and final sigma do not matter («ηρακλειο» finds «Ηράκλειο»).
		const q = fold( query ).trim();
		return (
			! q ||
			fold(
				nameOf( model, t.unit ) + ' ' + t.path + ' #' + t.unit.id
			).includes( q )
		);
	} );
	const first = unitById( model, ids[ 0 ] );
	const title =
		1 === ids.length && first
			? sprintf(
					/* translators: %s: a unit's name. */
					__( 'Move %s to…', 'rooster-lms' ),
					nameOf( model, first )
			  )
			: sprintf(
					/* translators: %d: number of units. */
					_n(
						'Move %d unit to…',
						'Move %d units to…',
						ids.length,
						'rooster-lms'
					),
					ids.length
			  );
	const done = () => {
		if ( ! chosen ) {
			return;
		}
		const target = unitById( model, chosen );
		const siblings = childrenOf( model, chosen ).filter(
			( c ) => ! ids.some( ( id ) => sameId( id, c.id ) )
		);
		onClose( { parent: target.id, position: siblings.length + 1 } );
	};
	const onKeyDown = ( event ) => {
		if (
			! [ 'ArrowDown', 'ArrowUp', 'Home', 'End' ].includes( event.key ) ||
			! shown.length
		) {
			return;
		}
		event.preventDefault();
		const pool = shown.filter( ( t ) => ! t.current );
		if ( ! pool.length ) {
			return;
		}
		let i = pool.findIndex( ( t ) => sameId( t.unit.id, chosen ) );
		if ( 'Home' === event.key ) {
			i = 0;
		} else if ( 'End' === event.key ) {
			i = pool.length - 1;
		} else {
			i = Math.max(
				0,
				Math.min(
					pool.length - 1,
					i + ( 'ArrowDown' === event.key ? 1 : -1 )
				)
			);
		}
		setChosen( pool[ i ].unit.id );
	};
	return (
		<Dialog
			title={ title }
			onClose={ onClose }
			size="wide"
			footer={
				<>
					<Button variant="outline" onClick={ () => onClose( null ) }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! chosen }
						onClick={ done }
					>
						{ __( 'Move here', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<FieldBox
				label={ __( 'Find a place', 'rooster-lms' ) }
				htmlFor="rl-obp-move-search"
			>
				<input
					id="rl-obp-move-search"
					className={ kitClass( 'rooster-lms-input' ) }
					type="search"
					value={ query }
					aria-controls="rl-obp-move-list"
					onChange={ ( e ) => setQuery( e.target.value ) }
					onKeyDown={ onKeyDown }
				/>
			</FieldBox>
			{ shown.length ? (
				<ul
					id="rl-obp-move-list"
					className="rl-obp-targets"
					role="listbox"
					tabIndex={ 0 }
					aria-label={ __( 'Places', 'rooster-lms' ) }
					aria-activedescendant={
						chosen ? 'rl-obp-move-' + chosen : undefined
					}
					onKeyDown={ onKeyDown }
				>
					{ shown.map( ( t ) => (
						// The list owns the keyboard (aria-activedescendant); options take a click.
						// eslint-disable-next-line jsx-a11y/click-events-have-key-events
						<li
							key={ t.unit.id }
							id={ 'rl-obp-move-' + t.unit.id }
							role="option"
							aria-selected={ sameId( chosen, t.unit.id ) }
							aria-disabled={ t.current || undefined }
							className={ cx(
								'rl-obp-targets__row',
								sameId( chosen, t.unit.id ) && 'is-active',
								t.current && 'is-current'
							) }
							style={ {
								paddingInlineStart:
									8 + Number( t.unit.depth ) * 16 + 'px',
							} }
							onClick={ () =>
								! t.current && setChosen( t.unit.id )
							}
						>
							<span className="rl-obp-targets__name">
								{ nameOf( model, t.unit ) }
							</span>
							{ t.path && (
								<span className="rl-obp-muted">{ t.path }</span>
							) }
							{ t.current && (
								<span className="rl-obp-muted">
									{ __( '(where it is now)', 'rooster-lms' ) }
								</span>
							) }
						</li>
					) ) }
				</ul>
			) : (
				<Empty
					title={
						query
							? sprintf(
									/* translators: %s: the search text. */
									__( 'No unit matches “%s”', 'rooster-lms' ),
									query
							  )
							: __( 'There is no place it may go', 'rooster-lms' )
					}
				/>
			) }
		</Dialog>
	);
}
