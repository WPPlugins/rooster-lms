/**
 * SB-P: "Invite people…" at a unit (SB-Q4: the default) — accounts created at the unit through R69 (POST
 * /orgs/{org}/registrations/batch, ≤ 50 rows per invite), with Rooster's welcome e-mail and its set-password link
 * only when asked (`notify`, opt-in per invite). Existing accounts are skipped. A background answer (202 {run_id}) is
 * followed on R41 (/runs/{id}) until it ends. Props {unit}; resolves {created} or null. Lazy chunk org-builder-invite.
 *
 * REGF (RF-7b, plan §3.7): on open the dialog reads the organisation's registration list from R158 (GET
 * /orgs/{org}/registration/fields: one request, never on page load; open to unit managers, can_manage_members). It asks
 * the asked names and the required fields of the organisation's own; the optional ones (and an optional job role) sit
 * behind "More fields". The invite's unit fixes the levels at and above it; a required level that the branch rule
 * binds below it is a column of the units of that type under the unit. The rows are checked with the grid's rules
 * (portal-helpers rowCodes()) and carry `fields`. Without R158 (an older server, a refusal) the dialog asks names and
 * e-mail as before.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Dialog, FieldBox, Notice, Toggle } from '../panels/ui';
import { managerTitle } from '../titles';
import {
	allows,
	errorText,
	isEmail,
	modelOf,
	nameOf,
	num,
	orgIdOf,
	rest,
	say,
	unitById,
	unitsOf,
	withQuery,
} from '../panels/common';
import { FLAGS } from '../contract';
import {
	fieldsOf,
	fieldsPayload,
	levelMissing,
	rowCodes,
} from '../../../blocks/shared/portal-helpers';
import { chromeUi, kitClass } from '../../kit/chrome-kit';
import { Table } from '../../kit/table';

/**
 * Most rows of one invite (R69 answers inline up to 50).
 */
export const MAX_ROWS = 50;

/**
 * Good outcomes of R69 (an account placed here).
 */
const GOOD = [ 'created', 'updated', 'moved', 'added' ];

/**
 * An empty row.
 *
 * @return {Object} Row.
 */
const blank = () => ( { first_name: '', last_name: '', email: '' } );

/**
 * Rows from pasted text: one person per line, "e-mail", "First Last e-mail", "e-mail, First, Last" or tab separated
 * (a spreadsheet's columns), in any order around the address.
 *
 * @param {string} text Text.
 * @return {Array<Object>} Rows.
 */
export function rowsFromText( text ) {
	return String( text || '' )
		.split( /\r?\n/ )
		.map( ( line ) => line.trim() )
		.filter( Boolean )
		.map( ( line ) => {
			const parts = line
				.split( /[\t,;]+|\s+/ )
				.map( ( p ) => p.trim().replace( /^<|>$/g, '' ) )
				.filter( Boolean );
			const email = parts.find( ( p ) => isEmail( p ) ) || '';
			const names = parts.filter( ( p ) => p !== email );
			return {
				first_name: names[ 0 ] || '',
				last_name: names.slice( 1 ).join( ' ' ),
				email,
			};
		} );
}

/**
 * Whether a row holds anything typed or chosen.
 *
 * @param {Object} row Row.
 * @return {boolean} Whether.
 */
function isFilled( row ) {
	return Object.keys( row ).some(
		( key ) =>
			'' !== String( row[ key ] ?? '' ).trim() &&
			'0' !== String( row[ key ] )
	);
}

/**
 * REGF: the scope's tree of the builder's model as the grid's helpers read it: unit ID => {parent, depth, type,
 * members} (type mode: the type ID; levels mode: the depth); the organisation's own row is left out (an apparent
 * root unit heading the tree is in).
 *
 * @param {Object} model Model.
 * @return {Object<string, Object>} Tree.
 */
export function inviteTree( model ) {
	const typed = 'types' === ( model && model.structure );
	const out = {};
	const units = unitsOf( model ).filter(
		( u ) => Number( u.depth ) > 0 && 2 !== Number( u.state ) && ! u.context
	);
	for ( const u of units ) {
		out[ String( u.id ) ] = {
			parent: Number( u.parent_id ) || 0,
			depth: Number( u.depth ) || 0,
			type: typed ? Number( u.type_id ) || 0 : Number( u.depth ) || 0,
			members: allows( model, u, FLAGS.MEMBERS ),
		};
	}
	return out;
}

/**
 * REGF: what the dialog asks, from R158's list and the invite's unit: the names' modes, the job role (when asked and
 * R158 names its choices), the required levels the branch rule binds below the unit (each with the units of its type
 * under the unit) and the fields of the organisation's own, required ones first in the row, optional ones behind "More
 * fields". Null without a list (the dialog of names and e-mail).
 *
 * @param {Object|null} spec R158 {place, fields, job_roles?}.
 * @param {Object}      tree inviteTree().
 * @param {number}      unit The invite's unit (0 = the organisation).
 * @return {Object|null} {names: {first_name, last_name}, jobRole, levels, required, optional}.
 */
export function inviteAsks( spec, tree, unit ) {
	if ( ! spec || ! Array.isArray( spec.fields ) ) {
		return null;
	}
	const names = { first_name: '', last_name: '' };
	let jobRole = null;
	const levels = [];
	const place = 'required' === spec.place;
	for ( const def of spec.fields ) {
		if ( ! def ) {
			continue;
		}
		if ( 'core' === def.entry && undefined !== names[ def.core ] ) {
			names[ def.core ] = String( def.mode );
		} else if ( 'core' === def.entry && 'job_role' === def.core ) {
			const choices = Array.isArray( def.options )
				? def.options
				: spec.job_roles || [];
			if ( choices.length ) {
				jobRole = {
					mode: String( def.mode ),
					label: String( def.label || '' ),
					options: choices.map( ( c ) => ( {
						id: Number( c.id ),
						name: String( c.name || c.label || '' ),
					} ) ),
				};
			}
		} else if (
			'level' === def.entry &&
			'required' === def.mode &&
			levelMissing( def, String( unit || 0 ), tree, place )
		) {
			const type = Number(
				undefined !== def.type ? def.type : def.depth
			);
			const options = Object.keys( tree )
				.filter( ( id ) => Number( tree[ id ].type ) === type )
				.filter( ( id ) => {
					let cursor = String( tree[ id ].parent );
					for ( let hops = 0; hops < 16 && tree[ cursor ]; hops++ ) {
						if ( cursor === String( unit ) ) {
							return true;
						}
						cursor = String( tree[ cursor ].parent );
					}
					return ! ( Number( unit ) > 0 );
				} )
				.map( ( id ) => Number( id ) );
			levels.push( {
				def,
				type,
				key: 'unit_' + type,
				label: String( def.label || '' ),
				options,
			} );
		}
	}
	const fields = fieldsOf( spec );
	return {
		names,
		jobRole,
		levels,
		required: fields.filter( ( def ) => 'required' === def.mode ),
		optional: fields.filter( ( def ) => 'required' !== def.mode ),
	};
}

/**
 * The unit a row is placed at: the deepest unit chosen in a level column, else the invite's unit (0 for the
 * organisation itself).
 *
 * @param {Object} row  Row.
 * @param {Object} tree inviteTree().
 * @param {number} unit The invite's unit.
 * @return {number} Unit ID.
 */
export function rowUnit( row, tree, unit ) {
	let best = Number( unit ) > 0 ? Number( unit ) : 0;
	let depth = tree[ String( best ) ]
		? Number( tree[ String( best ) ].depth )
		: -1;
	for ( const key of Object.keys( row ) ) {
		const id = String( row[ key ] );
		if ( /^unit_\d+$/.test( key ) && tree[ id ] ) {
			if ( Number( tree[ id ].depth ) > depth ) {
				depth = Number( tree[ id ].depth );
				best = Number( id );
			}
		}
	}
	return best;
}

/**
 * REGF: the dialog's columns, in order: the asked names, E-mail, the job role (required, or optional behind "More
 * fields"), the required levels below the unit, the required fields, then (with "More fields") the optional ones.
 * Without a list: First name, Last name, E-mail.
 *
 * @param {Object|null} asks  inviteAsks().
 * @param {boolean}     more  Whether "More fields" is open.
 * @param {Object}      model Model (unit names).
 * @return {Array<Object>} Columns {key, label, required, type: name|email|select|field, options?, def?}.
 */
export function inviteColumns( asks, more, model ) {
	const out = [];
	for ( const core of [ 'first_name', 'last_name' ] ) {
		if ( ! asks || '' !== asks.names[ core ] ) {
			out.push( {
				key: core,
				label:
					'first_name' === core
						? __( 'First name', 'rooster-lms' )
						: __( 'Last name', 'rooster-lms' ),
				required: Boolean( asks ) && 'required' === asks.names[ core ],
				type: 'name',
			} );
		}
	}
	out.push( {
		key: 'email',
		label: __( 'E-mail', 'rooster-lms' ),
		required: Boolean( asks ),
		type: 'email',
	} );
	if ( ! asks ) {
		return out;
	}
	if ( asks.jobRole && ( more || 'required' === asks.jobRole.mode ) ) {
		out.push( {
			key: 'job_role_id',
			label: asks.jobRole.label || __( 'Job role', 'rooster-lms' ),
			required: 'required' === asks.jobRole.mode,
			type: 'select',
			options: asks.jobRole.options,
		} );
	}
	for ( const level of asks.levels ) {
		out.push( {
			key: level.key,
			label: level.label,
			required: true,
			type: 'select',
			options: level.options.map( ( id ) => ( {
				id,
				name: nameOf( model, unitById( model, id ) ),
			} ) ),
		} );
	}
	for ( const def of [
		...asks.required,
		...( more ? asks.optional : [] ),
	] ) {
		out.push( {
			key: 'x' + Number( def.id ),
			label: String( def.label || '' ),
			required: 'required' === def.mode,
			type: 'field',
			def,
		} );
	}
	return out;
}

/**
 * REGF: one cell's control: a name or e-mail input, a select of choices (job role, a level's units), or a field of
 * the organisation's own by kind (text, number, date, select, yes / no).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.col      Column (inviteColumns()).
 * @param {string}   props.value    Value.
 * @param {string}   props.label    Accessible name.
 * @param {string}   props.problem  ID of the row's problem text ('' = none; the e-mail cell).
 * @param {Function} props.onChange ( value ).
 * @return {Element} Control.
 */
function InviteControl( { col, value, label, problem, onChange } ) {
	const common = {
		'aria-label': label,
		onChange: ( e ) => onChange( e.target.value ),
	};
	const def = col.def || {};
	const kind = 'field' === col.type ? String( def.kind || 'text' ) : '';
	if ( 'select' === col.type || 'select' === kind || 'yesno' === kind ) {
		let choices = [];
		if ( 'select' === col.type ) {
			choices = [
				{ value: '0', text: __( 'None', 'rooster-lms' ) },
				...( col.options || [] ).map( ( o ) => ( {
					value: String( o.id ),
					text: o.name,
				} ) ),
			];
		} else if ( 'select' === kind ) {
			const opts = ( Array.isArray( def.options ) ? def.options : [] )
				.filter( ( o ) => ! o.retired )
				.slice();
			if ( ! def.ordered ) {
				opts.sort( ( a, b ) =>
					String( a.label ).localeCompare( String( b.label ) )
				);
			}
			choices = [
				{ value: '', text: __( 'None', 'rooster-lms' ) },
				...opts.map( ( o ) => ( {
					value: String( o.key ),
					text: String( o.label ),
				} ) ),
			];
		} else {
			choices = [
				{ value: '', text: __( 'Not specified', 'rooster-lms' ) },
				{ value: '1', text: __( 'Yes', 'rooster-lms' ) },
				{ value: '0', text: __( 'No', 'rooster-lms' ) },
			];
		}
		return (
			<select
				className={ kitClass( 'rooster-lms-select' ) }
				value={ String(
					value ?? ( 'select' === col.type ? '0' : '' )
				) }
				{ ...common }
			>
				{ choices.map( ( c ) => (
					<option key={ c.value } value={ c.value }>
						{ c.text }
					</option>
				) ) }
			</select>
		);
	}
	const attrs = { type: 'text', maxLength: 100 };
	if ( 'email' === col.type ) {
		attrs.type = 'email';
	} else if ( 'date' === kind ) {
		attrs.type = 'date';
		attrs.min = String( def.min || '' ) || '1900-01-01';
		attrs.max = String( def.max || '' ) || '2100-12-31';
		delete attrs.maxLength;
	} else if ( 'number' === kind ) {
		attrs.inputMode = 'decimal';
		attrs.maxLength = 24;
	} else if ( 'field' === col.type ) {
		attrs.maxLength = Number( def.max ) > 0 ? Number( def.max ) : 190;
	}
	return (
		<input
			className={ kitClass( 'rooster-lms-input' ) }
			{ ...attrs }
			aria-invalid={ problem ? true : undefined }
			aria-describedby={ problem || undefined }
			value={ String( value ?? '' ) }
			{ ...common }
		/>
	);
}

/**
 * The problems of the rows before sending: {index: message}; blank rows are ignored. REGF: with R158's list ($spec)
 * the rows also follow the grid's rules (rowCodes(): required names, job role and fields, kinds, the branch rule of
 * required levels below the unit); the message names what to check.
 *
 * @param {Array<Object>} rows   Rows.
 * @param {Object|null}   spec   REGF: R158's list (null = names and e-mail only).
 * @param {Object}        [tree] REGF: inviteTree().
 * @param {number}        [unit] REGF: the invite's unit.
 * @return {Object<number, string>} Problems.
 */
export function rowProblems( rows, spec = null, tree = {}, unit = 0 ) {
	const out = {};
	const seen = new Set();
	const labels = {
		first_name: __( 'First name', 'rooster-lms' ),
		last_name: __( 'Last name', 'rooster-lms' ),
		job_role: __( 'Job role', 'rooster-lms' ),
		place: __( 'Unit', 'rooster-lms' ),
		unit: __( 'Unit', 'rooster-lms' ),
	};
	for ( const def of ( spec && spec.fields ) || [] ) {
		if ( def && 'level' === def.entry ) {
			labels[
				'level.t' +
					Number( undefined !== def.type ? def.type : def.depth )
			] = String( def.label || '' );
		} else if ( def && 'field' === def.entry ) {
			labels[ 'x' + Number( def.id ) ] = String( def.label || '' );
			labels[ 'x' + Number( def.id ) + '.kind' ] = sprintf(
				/* translators: %s: a registration field's name. */
				__( '%s: not a valid value', 'rooster-lms' ),
				String( def.label || '' )
			);
		}
	}
	rows.forEach( ( row, i ) => {
		if ( ! isFilled( row ) ) {
			return;
		}
		const key = String( row.email ).trim().toLowerCase();
		if ( ! isEmail( row.email ) ) {
			out[ i ] = __( 'Enter a valid e-mail address.', 'rooster-lms' );
		} else if ( seen.has( key ) ) {
			out[ i ] = __(
				'This e-mail address is in the list twice.',
				'rooster-lms'
			);
		} else if ( spec ) {
			const codes = rowCodes(
				{ ...row, location_id: String( rowUnit( row, tree, unit ) ) },
				spec,
				tree
			).filter( ( code ) => 'email' !== code );
			if ( codes.length ) {
				out[ i ] = sprintf(
					/* translators: %s: the fields to check, separated by commas. */
					__( 'Check: %s', 'rooster-lms' ),
					codes.map( ( code ) => labels[ code ] || code ).join( ', ' )
				);
			}
		}
		seen.add( key );
	} );
	return out;
}

/**
 * The outcome words of R69 (RegistrationResult::OUTCOMES).
 *
 * @param {Object} [title] SB-SL: managerTitle() of the organisation (its own managers' title names `own_manager`).
 * @return {Object<string, string>} Outcome → words.
 */
export function outcomeLabels( title ) {
	return {
		created: __( 'Accounts created', 'rooster-lms' ),
		updated: __( 'Updated', 'rooster-lms' ),
		unchanged: __( 'Already here', 'rooster-lms' ),
		exists_elsewhere: __(
			'Already in another organisation',
			'rooster-lms'
		),
		protected: __( 'Protected accounts', 'rooster-lms' ),
		own_manager:
			title && title.named
				? title.plural
				: __( 'Managers of this organisation', 'rooster-lms' ),
		invalid: __( 'Not valid', 'rooster-lms' ),
		skipped: __( 'Skipped (account exists)', 'rooster-lms' ),
		moved: __( 'Moved here', 'rooster-lms' ),
		added: __( 'Added here', 'rooster-lms' ),
	};
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Object}   props.props   {unit}.
 * @param {Function} props.onClose ( {created} | null ).
 * @return {Element} Dialog.
 */
export default function InviteDialog( { api, props, onClose } ) {
	const model = modelOf( api );
	const unit = unitById( model, props && props.unit );
	const orgId = orgIdOf( api );
	const base = unit && Number( unit.depth ) > 0 ? Number( unit.id ) : 0;
	// REGF: R158's list (undefined while it loads, null without it) and what it makes the dialog ask.
	const [ spec, setSpec ] = useState( undefined );
	const [ more, setMore ] = useState( false );
	const tree = useRef( null );
	if ( null === tree.current ) {
		tree.current = inviteTree( model );
	}
	const asks = inviteAsks( spec || null, tree.current, base );
	const [ rows, setRows ] = useState( [ blank(), blank(), blank() ] );
	const [ notify, setNotify ] = useState( false );
	const [ bulk, setBulk ] = useState( '' );
	const [ showBulk, setShowBulk ] = useState( false );
	const [ problems, setProblems ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ job, setJob ] = useState( null );
	const timer = useRef( 0 );
	const where = nameOf( model, unit );

	useEffect( () => () => clearTimeout( timer.current ), [] );

	useEffect( () => {
		let live = true;
		const lang =
			'undefined' !== typeof document
				? String( document.documentElement.lang || '' )
				: '';
		Promise.resolve()
			.then( () =>
				rest(
					withQuery( `orgs/${ orgId }/registration/fields`, {
						lang: lang.split( '-' )[ 0 ],
					} )
				)
			)
			.then( ( data ) => {
				if ( live ) {
					setSpec(
						data && Array.isArray( data.fields ) ? data : null
					);
				}
			} )
			.catch( () => {
				if ( live ) {
					setSpec( null );
				}
			} );
		return () => {
			live = false;
		};
	}, [ orgId ] );

	const filled = rows.filter( isFilled );
	const set = ( i, field, value ) => {
		const next = rows.slice();
		next[ i ] = { ...next[ i ], [ field ]: value };
		setRows( next );
		if ( problems[ i ] ) {
			setProblems( { ...problems, [ i ]: undefined } );
		}
	};
	const addRows = ( list ) => {
		const kept = rows.filter( isFilled );
		const next = [ ...kept, ...list ];
		if ( next.length > MAX_ROWS ) {
			setError(
				sprintf(
					/* translators: %d: the most people. */
					__(
						'At most %d people per invite: the rest were left out.',
						'rooster-lms'
					),
					MAX_ROWS
				)
			);
		}
		setRows(
			next
				.slice( 0, MAX_ROWS )
				.concat( next.length < MAX_ROWS ? [ blank() ] : [] )
		);
	};

	const follow = ( id ) => {
		rest( `runs/${ id }` )
			.then( ( run ) => {
				setJob( run );
				if (
					[ 'queued', 'running', 'paused' ].includes(
						run && run.status
					)
				) {
					timer.current = setTimeout( () => follow( id ), 2000 );
					return;
				}
				const outcomes =
					( run && run.totals && run.totals.outcomes ) || {};
				// The run handled every row: the per-row outcomes stay in its report (Imports), the list empties.
				setResult( { totals: outcomes, rows: [] } );
				setRows( [] );
				setBusy( false );
			} )
			.catch( ( e ) => {
				setError( errorText( e ) );
				setBusy( false );
			} );
	};

	const send = () => {
		const found = rowProblems( rows, spec || null, tree.current, base );
		setProblems( found );
		if ( ! filled.length ) {
			setError( __( 'Add at least one person.', 'rooster-lms' ) );
			return;
		}
		if ( Object.keys( found ).length ) {
			setError( __( 'Correct the marked rows first.', 'rooster-lms' ) );
			return;
		}
		setError( '' );
		setBusy( true );
		rest( `orgs/${ orgId }/registrations/batch`, {
			method: 'POST',
			parse: false,
			data: {
				rows: filled.slice( 0, MAX_ROWS ).map( ( r ) => {
					const out = {
						first_name: String( r.first_name || '' ).trim(),
						last_name: String( r.last_name || '' ).trim(),
						email: String( r.email || '' ).trim(),
						location_id: rowUnit( r, tree.current, base ),
					};
					// REGF: the job role and the fields of the organisation's own, only when asked and given.
					if ( asks && asks.jobRole && Number( r.job_role_id ) > 0 ) {
						out.job_role_id = Number( r.job_role_id );
					}
					const values = spec ? fieldsPayload( r, spec ) : null;
					if ( values ) {
						out.fields = values;
					}
					return out;
				} ),
				on_existing: 'skip',
				notify,
			},
		} )
			.then( ( response ) =>
				response
					.json()
					.then( ( body ) => ( { status: response.status, body } ) )
			)
			.then( ( { status, body } ) => {
				if ( 202 === status || Number( body && body.run_id ) > 0 ) {
					setJob( { id: body.run_id, status: 'queued' } );
					follow( body.run_id );
					return;
				}
				setResult( body || {} );
				setBusy( false );
				const failed = ( ( body && body.rows ) || [] ).filter(
					( r ) => ! GOOD.includes( r.outcome )
				);
				const keep = new Set(
					failed.map( ( r ) => Number( r.index ) )
				);
				setRows( filled.filter( ( r, i ) => keep.has( i ) ) );
				const created =
					( ( body && body.rows ) || [] ).length - failed.length;
				say(
					api,
					sprintf(
						/* translators: 1: number of people; 2: a unit's name. */
						_n(
							'%1$d person placed at %2$s',
							'%1$d people placed at %2$s',
							created,
							'rooster-lms'
						),
						created,
						where
					)
				);
			} )
			.catch( ( e ) => {
				// apiFetch with parse: false rejects with the Response on an HTTP error.
				if ( e && 'function' === typeof e.json ) {
					e.json()
						.then( ( body ) => setError( errorText( body ) ) )
						.catch( () => setError( errorText( null ) ) );
				} else {
					setError( errorText( e ) );
				}
				setBusy( false );
			} );
	};

	const cols = inviteColumns( asks, more, model );
	const hasMore = inviteColumns( asks, true, model ).length > cols.length;
	const totals = ( result && result.totals ) || {};
	const labels = outcomeLabels( managerTitle( model, null ) );
	const created = GOOD.reduce(
		( n, k ) => n + ( Number( totals[ k ] ) || 0 ),
		0
	);
	const failedRows = ( ( result && result.rows ) || [] ).filter(
		( r ) => ! GOOD.includes( r.outcome )
	);
	const finished = !! result;

	return (
		<Dialog
			title={ sprintf(
				/* translators: %s: a unit's name. */
				__( 'Invite people to %s', 'rooster-lms' ),
				where
			) }
			onClose={ () => onClose( finished ? { created } : null ) }
			size="wide"
			footer={
				finished && ! rows.length ? (
					<Button
						variant="primary"
						onClick={ () => onClose( { created } ) }
					>
						{ __( 'Done', 'rooster-lms' ) }
					</Button>
				) : (
					<>
						<Button
							variant="outline"
							onClick={ () =>
								onClose( finished ? { created } : null )
							}
						>
							{ finished
								? __( 'Close', 'rooster-lms' )
								: __( 'Cancel', 'rooster-lms' ) }
						</Button>
						<Button
							variant="primary"
							disabled={ busy || ! filled.length }
							onClick={ send }
						>
							{ busy
								? __( 'Inviting…', 'rooster-lms' )
								: sprintf(
										/* translators: %d: number of people. */
										_n(
											'Invite %d person',
											'Invite %d people',
											filled.length,
											'rooster-lms'
										),
										filled.length
								  ) }
						</Button>
					</>
				)
			}
		>
			<p className="rl-obp-help">
				{ sprintf(
					/* translators: %d: the most people. */
					__(
						'Each person gets an account placed here. Accounts that already exist are left as they are. Up to %d people at a time.',
						'rooster-lms'
					),
					MAX_ROWS
				) }
			</p>
			{ finished && (
				<div className="rl-obp-result" role="status">
					<p className="rl-obp-result__lead">
						{ sprintf(
							/* translators: %s: number of people. */
							_n(
								'%s person placed here.',
								'%s people placed here.',
								created,
								'rooster-lms'
							),
							num( created )
						) }
					</p>
					<ul className="rl-obp-result__totals">
						{ Object.keys( totals )
							.filter( ( k ) => Number( totals[ k ] ) > 0 )
							.map( ( k ) => (
								<li key={ k }>
									{ ( labels[ k ] || k ) +
										': ' +
										num( totals[ k ] ) }
								</li>
							) ) }
					</ul>
					{ failedRows.length > 0 && (
						<p className="rl-obp-help">
							{ __(
								'The people below were not invited; correct them and try again.',
								'rooster-lms'
							) }
						</p>
					) }
				</div>
			) }
			{ job && ! finished && (
				<p className="rl-obp-meta" role="status">
					{ __(
						'Inviting in the background… this list updates by itself.',
						'rooster-lms'
					) }
				</p>
			) }
			{ ( ! finished || rows.length > 0 ) && (
				<>
					<Table
						className="rooster-lms-table--compact rl-obp-invite"
						caption={ __( 'People to invite', 'rooster-lms' ) }
						cards
						columns={ [
							...cols.map( ( col ) => ( {
								key: col.key,
								label: col.label,
								type: 'html',
								head: (
									<>
										{ col.label }
										{ col.required && (
											<abbr
												className="rooster-lms-required"
												title={ __(
													'required',
													'rooster-lms'
												) }
											>
												{ ' *' }
											</abbr>
										) }
									</>
								),
							} ) ),
							{
								key: 'remove',
								label: __( 'Remove', 'rooster-lms' ),
								srOnly: true,
								type: 'html',
							},
						] }
						rows={ rows.map( ( row, i ) => {
							const failed = failedRows.find(
								( r ) => r.email && r.email === row.email
							);
							const problem =
								problems[ i ] ||
								( failed &&
									( labels[ failed.outcome ] ||
										failed.outcome ) );
							const number = sprintf(
								/* translators: %d: a row number. */
								__( 'Row %d', 'rooster-lms' ),
								i + 1
							);
							const cellsOf = {};
							cols.forEach( ( col ) => {
								cellsOf[ col.key ] = (
									<>
										<InviteControl
											col={ col }
											value={ row[ col.key ] }
											label={ number + ': ' + col.label }
											problem={
												'email' === col.key && problem
													? 'rl-obp-invite-p' + i
													: ''
											}
											onChange={ ( value ) =>
												set( i, col.key, value )
											}
										/>
										{ 'email' === col.key && problem && (
											<span
												className={
													chromeUi()
														? 'rooster-admin-edit__error'
														: 'rooster-lms-field__error'
												}
												id={ 'rl-obp-invite-p' + i }
											>
												{ problem }
											</span>
										) }
									</>
								);
							} );
							cellsOf.remove = (
								<Button
									variant="ghost"
									size="sm"
									aria-label={ sprintf(
										/* translators: %d: a row number. */
										__( 'Remove row %d', 'rooster-lms' ),
										i + 1
									) }
									onClick={ () =>
										setRows(
											rows.filter( ( r, j ) => j !== i )
										)
									}
								>
									<span aria-hidden="true">×</span>
								</Button>
							);
							// A row with a problem is in the destructive tone (the library's row tone; the LMS's
							// is-invalid off the chrome).
							return {
								key: i,
								tone: problem ? 'destructive' : undefined,
								className: problem ? 'is-invalid' : undefined,
								cells: cellsOf,
							};
						} ) }
					/>
					{ hasMore && (
						<p className="rl-obp-actions">
							<Button
								variant="ghost"
								size="sm"
								aria-expanded={ more }
								onClick={ () => setMore( ! more ) }
							>
								{ more
									? __( 'Fewer fields', 'rooster-lms' )
									: __( 'More fields', 'rooster-lms' ) }
							</Button>
						</p>
					) }
					<p className="rl-obp-actions">
						<Button
							variant="outline"
							size="sm"
							disabled={ rows.length >= MAX_ROWS }
							onClick={ () => setRows( [ ...rows, blank() ] ) }
						>
							{ __( 'Add a row', 'rooster-lms' ) }
						</Button>
						<Button
							variant="ghost"
							size="sm"
							aria-expanded={ showBulk }
							onClick={ () => setShowBulk( ! showBulk ) }
						>
							{ __( 'Paste a list…', 'rooster-lms' ) }
						</Button>
					</p>
					{ showBulk && (
						<FieldBox
							label={ __(
								'One person per line: e-mail, first name, last name',
								'rooster-lms'
							) }
							htmlFor="rl-obp-invite-bulk"
						>
							<textarea
								id="rl-obp-invite-bulk"
								className={ kitClass( 'rooster-lms-textarea' ) }
								rows={ 5 }
								value={ bulk }
								onChange={ ( e ) => setBulk( e.target.value ) }
							/>
							<p className="rl-obp-actions">
								<Button
									size="sm"
									variant="primary"
									disabled={ ! bulk.trim() }
									onClick={ () => {
										addRows( rowsFromText( bulk ) );
										setBulk( '' );
										setShowBulk( false );
									} }
								>
									{ __( 'Add to the list', 'rooster-lms' ) }
								</Button>
							</p>
						</FieldBox>
					) }
					<Toggle
						label={ __(
							'Send each new person a welcome e-mail with a link to set their password',
							'rooster-lms'
						) }
						help={ __(
							'Off: the accounts are created without an e-mail; you can send it later.',
							'rooster-lms'
						) }
						checked={ notify }
						onChange={ setNotify }
					/>
				</>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</Dialog>
	);
}
