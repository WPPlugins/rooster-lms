/**
 * SB-P: the ask-first dialog (SB-D09) with R136's numbers — archive a unit with people, delete permanently, remove a
 * type, apply a template, a flag that units use (refused: it says why). Props {op, title, impact?, load?, quiet?,
 * text?, confirm?, undoable?}; without `impact` it asks `load()` or api.impact( op ) itself (a dialog without numbers
 * when that fails); `quiet( impact )` true closes it as confirmed (SB-FIX BR-4: nothing to ask). The focus
 * starts on Cancel; resolves true (go on) or null (Cancel, Escape). Lazy chunk org-builder-confirm-impact.
 */
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Dialog, Notice } from '../panels/ui';
import { num } from '../panels/common';
import { neutralTitle } from '../titles';

/**
 * The sentences of an impact (R136), in the dialog's order; add-on lines last, as the add-ons wrote them.
 *
 * @param {Object} impact  Impact.
 * @param {Object} [title] The neutral manager title (SB-FIX UX-11: the roles counted lie in the whole subtree, under
 *                         several units' titles, so they are named by the neutral one).
 * @return {Array<{key: string, text: string}>} Lines.
 */
export function impactLines( impact, title = null ) {
	if ( ! impact || 'object' !== typeof impact ) {
		return [];
	}
	const out = [];
	const n = ( key ) => Math.max( 0, Number( impact[ key ] ) || 0 );
	const subtree = Math.max( n( 'members_subtree' ), n( 'members' ) );
	if ( subtree > 0 ) {
		out.push( {
			key: 'members',
			text: sprintf(
				/* translators: %s: number of people. */
				_n(
					'%s person is placed here or in a unit below.',
					'%s people are placed here or in the units below.',
					subtree,
					'rooster-lms'
				),
				num( subtree )
			),
		} );
	}
	if (
		impact.moves_members_to &&
		impact.moves_members_to.label &&
		subtree > 0
	) {
		out.push( {
			key: 'moves',
			text: sprintf(
				/* translators: %s: a unit's name. */
				__( 'They move to %s.', 'rooster-lms' ),
				impact.moves_members_to.label
			),
		} );
	}
	if ( n( 'extras' ) > 0 ) {
		out.push( {
			key: 'extras',
			text: sprintf(
				/* translators: %s: number of placements. */
				_n(
					'%s extra placement ends.',
					'%s extra placements end.',
					n( 'extras' ),
					'rooster-lms'
				),
				num( n( 'extras' ) )
			),
		} );
	}
	if ( n( 'managers' ) > 0 ) {
		out.push( {
			key: 'managers',
			text: title
				? sprintf(
						/* translators: 1: the neutral manager title, plural ("Managers"); 2: number of role assignments. */
						_n(
							'%1$s: %2$s role here or below ends.',
							'%1$s: %2$s roles here or below end.',
							n( 'managers' ),
							'rooster-lms'
						),
						title.plural,
						num( n( 'managers' ) )
				  )
				: sprintf(
						/* translators: %s: number of role assignments. */
						_n(
							"%s manager's role here ends.",
							"%s managers' roles here end.",
							n( 'managers' ),
							'rooster-lms'
						),
						num( n( 'managers' ) )
				  ),
		} );
	}
	if ( n( 'cohorts_open' ) > 0 ) {
		out.push( {
			key: 'cohorts',
			text: sprintf(
				/* translators: %s: number of course intakes. */
				_n(
					'%s open course intake is here or below.',
					'%s open course intakes are here or below.',
					n( 'cohorts_open' ),
					'rooster-lms'
				),
				num( n( 'cohorts_open' ) )
			),
		} );
	}
	if ( n( 'offerings_open' ) > 0 ) {
		out.push( {
			key: 'offerings',
			text: sprintf(
				/* translators: %s: number of offerings. */
				_n(
					'%s open offering is here or below.',
					'%s open offerings are here or below.',
					n( 'offerings_open' ),
					'rooster-lms'
				),
				num( n( 'offerings_open' ) )
			),
		} );
	}
	if ( n( 'pools' ) > 0 ) {
		out.push( {
			key: 'pools',
			text: sprintf(
				/* translators: %s: number of seat pools. */
				_n(
					'%s seat pool is set here or below.',
					'%s seat pools are set here or below.',
					n( 'pools' ),
					'rooster-lms'
				),
				num( n( 'pools' ) )
			),
		} );
	}
	const units = Array.isArray( impact.units_affected )
		? impact.units_affected.length
		: 0;
	if ( units > 1 ) {
		out.push( {
			key: 'units',
			text: sprintf(
				/* translators: %s: number of units. */
				_n(
					'%s unit is affected.',
					'%s units are affected.',
					units,
					'rooster-lms'
				),
				num( units )
			),
		} );
	}
	( Array.isArray( impact.addons ) ? impact.addons : [] ).forEach(
		( line, i ) => {
			if ( line && line.label && Number( line.count ) > 0 ) {
				out.push( {
					key: 'addon-' + ( line.key || i ),
					text: String( line.label ),
				} );
			}
		}
	);
	return out;
}

/**
 * Why R136 refuses, for people.
 *
 * @param {Object} refused {reason, count?, …}.
 * @return {string} Sentence.
 */
export function refusedText( refused ) {
	if ( ! refused ) {
		return '';
	}
	const count = Math.max( 0, Number( refused.count ) || 0 );
	switch ( refused.reason ) {
		case 'type_in_use':
			return sprintf(
				/* translators: %s: number of units. */
				_n(
					'%s unit uses this type: change its type first.',
					'%s units use this type: change their type first.',
					count,
					'rooster-lms'
				),
				num( count )
			);
		case 'type_flags':
			return sprintf(
				/* translators: %s: number of units. */
				_n(
					'%s unit of this type still uses what you want to take away (members, managers or a seat pool). Move them or remove it there first.',
					'%s units of this type still use what you want to take away (members, managers or a seat pool). Move them or remove it there first.',
					count,
					'rooster-lms'
				),
				num( count )
			);
		case 'cascade_too_big':
			return sprintf(
				/* translators: %s: number of units. */
				__(
					'This branch has %s units: archive it branch by branch (at most 100 at a time).',
					'rooster-lms'
				),
				num( count )
			);
		case 'in_use':
			return __(
				'It is still in use: archive it instead.',
				'rooster-lms'
			);
		default:
			return __( 'This step is not possible here.', 'rooster-lms' );
	}
}

/**
 * The closing sentence and the confirm button of an op kind.
 *
 * @param {string}  kind     Op name.
 * @param {boolean} undoable Whether the step can be undone (default: archive only).
 * @return {{tail: string, confirm: string, danger: boolean}} Words.
 */
export function wordsOf( kind, undoable ) {
	switch ( kind ) {
		case 'unit.archive':
			return {
				tail: __(
					'You can undo this right after (Ctrl+Z).',
					'rooster-lms'
				),
				confirm: __( 'Archive', 'rooster-lms' ),
				danger: true,
			};
		case 'unit.delete':
			return {
				tail: __( "This can't be undone.", 'rooster-lms' ),
				confirm: __( 'Delete permanently', 'rooster-lms' ),
				danger: true,
			};
		case 'type.remove':
			return {
				tail: __(
					"This can't be undone; the type's number is never used again.",
					'rooster-lms'
				),
				confirm: __( 'Remove type', 'rooster-lms' ),
				danger: true,
			};
		case 'template.apply':
			return {
				tail: __(
					"Applying a template can't be undone.",
					'rooster-lms'
				),
				confirm: __( 'Apply template', 'rooster-lms' ),
				danger: false,
			};
		default:
			return {
				tail: undoable
					? ''
					: __( "This can't be undone.", 'rooster-lms' ),
				confirm: __( 'Continue', 'rooster-lms' ),
				danger: false,
			};
	}
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Object}   props.props   {op, title, impact?, text?, confirm?, undoable?}.
 * @param {Function} props.onClose ( true | null ).
 * @return {Element} Dialog.
 */
export default function ConfirmImpactDialog( { api, props, onClose } ) {
	const args = props || {};
	const op = args.op || {};
	const textId = useId();
	const [ impact, setImpact ] = useState( args.impact || null );
	// SB-FIX BR-4: `load` (a function answering the impact) lets a caller open the dialog at once and fill it in.
	const own = 'function' === typeof args.load;
	const [ loading, setLoading ] = useState(
		! args.impact &&
			( own ||
				( !! api &&
					'function' === typeof api.impact &&
					!! op.op &&
					0 !== String( op.op ).indexOf( 'mode.' ) ) )
	);
	useEffect( () => {
		if ( ! loading ) {
			return undefined;
		}
		let live = true;
		Promise.resolve( own ? args.load() : api.impact( op ) )
			.then( ( answer ) => {
				if ( ! live ) {
					return;
				}
				// `quiet`: nothing worth asking (e.g. an empty unit) — go on without the question.
				if (
					'function' === typeof args.quiet &&
					args.quiet( answer )
				) {
					live = false;
					onClose( true );
					return;
				}
				setImpact( answer || null );
			} )
			.catch( () => live && setImpact( null ) )
			.finally( () => live && setLoading( false ) );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once.
	}, [] );

	const words = wordsOf( op.op, args.undoable );
	const lines = impactLines( impact, neutralTitle( api && api.model ) );
	const refused =
		impact && impact.refused ? refusedText( impact.refused ) : '';
	const footer = refused ? (
		<Button
			data-cancel=""
			variant="primary"
			onClick={ () => onClose( null ) }
		>
			{ __( 'Close', 'rooster-lms' ) }
		</Button>
	) : (
		<>
			<Button
				data-cancel=""
				variant="outline"
				onClick={ () => onClose( null ) }
			>
				{ __( 'Cancel', 'rooster-lms' ) }
			</Button>
			<Button
				variant={ words.danger ? 'destructive' : 'primary' }
				disabled={ loading }
				onClick={ () => onClose( true ) }
			>
				{ args.confirm || words.confirm }
			</Button>
		</>
	);
	return (
		<Dialog
			title={ args.title || __( 'Are you sure?', 'rooster-lms' ) }
			onClose={ onClose }
			footer={ footer }
			initialFocus="[data-cancel]"
			describedBy={ textId }
			role="alertdialog"
			className="rl-obp-confirm"
		>
			<div id={ textId }>
				{ args.text && <p>{ args.text }</p> }
				{ loading && (
					<p className="rl-obp-meta" role="status">
						{ __(
							'Checking what this would change…',
							'rooster-lms'
						) }
					</p>
				) }
				{ refused && (
					<Notice tone="warning" live={ false }>
						{ refused }
					</Notice>
				) }
				{ ! refused && lines.length > 0 && (
					<ul className="rl-obp-impact">
						{ lines.map( ( line ) => (
							<li key={ line.key }>{ line.text }</li>
						) ) }
					</ul>
				) }
				{ ! refused &&
					! loading &&
					! lines.length &&
					impact &&
					'unit.archive' === op.op && (
						<p>
							{ __(
								'Nobody is placed there and nothing else depends on it.',
								'rooster-lms'
							) }
						</p>
					) }
				{ ! refused && words.tail && (
					<p className="rl-obp-help">{ words.tail }</p>
				) }
			</div>
		</Dialog>
	);
}
