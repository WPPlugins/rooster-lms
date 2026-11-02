/**
 * Pure helpers of the portal's A2 features (A2-PLAN 2): the registration grid (G-22, G-24), the catalogue tree
 * (G-34), the dissolution summary (G-16) and the portal memory (G-10); since HC (HC-PLAN 6) the grid's unit columns,
 * one per level of the organisation's structure. No DOM, no store: unit-tested with Jest.
 */

/**
 * The name rule of the staff import (Orgs\NameUtils::NAME_REGEX): letters, digits, spaces, - ' _ .
 */
export const NAME_PATTERN = /^[\p{L}\p{N}\s\-'_.]+$/u;

/**
 * The strict e-mail rule (Orgs\NameUtils::EMAIL_REGEX).
 */
export const EMAIL_PATTERN =
	/^[A-Za-z0-9._+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/;

/**
 * The fields of a grid row and what each one maps to in R69.
 */
const TEXT_FIELDS = [ 'first_name', 'last_name', 'email', 'active_until' ];

/**
 * The fields a problem code of a row marks in the grid (StaffImport and Registration codes): the unit's codes
 * (level_{d}, unit, scope) mark the row's unit (bad.location, every unit column).
 */
const GRID_FIELDS = [
	'email',
	'first_name',
	'last_name',
	'job_role',
	'location',
	'status',
	'active_until',
];

/**
 * An empty grid row; with level columns (an organisation with several levels of units: the store's options.depths),
 * one choice per level (unit_{type}; depth mode: the type ID is the depth) beside location_id.
 *
 * HC-1.1 a2 (CT-10): with several units per member (the store's options.multiUnit), extra_ids: the "Also at" cell.
 * REGF (RF-7b): one cell x{id} per asked field of the organisation's own (the store's options.fields).
 *
 * @param {number}        key    Row key.
 * @param {Array<number>} depths The grid's level columns by type ID ([] or none = the one unit column).
 * @param {boolean}       multi  HC-1.1 a2: whether the organisation places members at several units.
 * @param {Object}        spec   REGF: options.fields ({place, fields}; optional).
 * @return {Object} Row.
 */
export function gridRow( key, depths, multi = false, spec = null ) {
	const row = {
		key,
		first_name: '',
		last_name: '',
		email: '',
		job_role_id: '0',
		location_id: '0',
		is_manager: false,
		is_instructor: false,
		status: '',
		active_until: '',
		bad: {},
		message: '',
	};
	for ( const depth of Array.isArray( depths ) ? depths : [] ) {
		row[ 'unit_' + Number( depth ) ] = '0';
	}
	if ( multi ) {
		row.extra_ids = [];
	}
	for ( const def of fieldsOf( spec ) ) {
		row[ 'x' + Number( def.id ) ] = '';
	}
	return row;
}

/**
 * The level columns a row has (its unit_{type} fields), by type ID.
 *
 * @param {Object} row Grid row.
 * @return {Array<number>} Depths.
 */
function rowDepths( row ) {
	return Object.keys( row || {} )
		.map( ( key ) => /^unit_(\d+)$/.exec( key ) )
		.filter( Boolean )
		.map( ( match ) => Number( match[ 1 ] ) )
		.sort( ( a, b ) => a - b );
}

/**
 * A unit of the scope's tree by ID, or null (only numeric IDs: never a property of the object itself).
 *
 * @param {Object}        units "ID" => {parent, depth, members}.
 * @param {string|number} id    Unit.
 * @return {Object|null} The unit.
 */
function unitIn( units, id ) {
	const key = String( id );
	return units && /^[1-9]\d*$/.test( key ) && units[ key ]
		? units[ key ]
		: null;
}

/**
 * A unit's type (REGF: the map's `type`; type mode: its type ID, depth mode: the depth; a map without it: the depth).
 *
 * @param {Object} unit Unit of the scope's tree.
 * @return {number} Type ID.
 */
function typeOf( unit ) {
	if ( ! unit ) {
		return 0;
	}
	return Number(
		undefined !== unit.type && null !== unit.type ? unit.type : unit.depth
	);
}

/**
 * The ancestors of a unit and the unit itself, by type, from the scope's tree (units outside it are absent; a type
 * met twice on the chain names the nearer unit).
 *
 * @param {string} id    Unit.
 * @param {Object} units "ID" => {parent, depth, type, members}.
 * @return {Object<number, string>} Type ID => unit ID.
 */
function chainOf( id, units ) {
	const chain = {};
	let cursor = String( id || '0' );
	for ( let hops = 0; hops < 16 && unitIn( units, cursor ); hops++ ) {
		const unit = unitIn( units, cursor );
		if ( undefined === chain[ typeOf( unit ) ] ) {
			chain[ typeOf( unit ) ] = cursor;
		}
		cursor = String( unit.parent || '0' );
	}
	return chain;
}

/**
 * Whether a unit lies strictly below another one in the scope's tree.
 *
 * @param {string|number} id    Unit.
 * @param {string|number} anc   The ancestor.
 * @param {Object}        units "ID" => {parent, …}.
 * @return {boolean} Whether.
 */
function isUnder( id, anc, units ) {
	const want = String( anc );
	const unit = unitIn( units, id );
	let cursor = unit ? String( unit.parent || '0' ) : '0';
	for ( let hops = 0; hops < 16 && unitIn( units, cursor ); hops++ ) {
		if ( cursor === want ) {
			return true;
		}
		cursor = String( unitIn( units, cursor ).parent || '0' );
	}
	return false;
}

/**
 * A row's unit fields after a choice in the column of a level (HC-PLAN 6; REGF: columns by type, so the asked levels
 * may skip a type, School + Class): the chosen unit's ancestors fill the columns of their types, the other columns
 * keep a unit only when it lies under the new choice, and location_id becomes the deepest unit chosen. Choosing none
 * ('0') clears the column and the columns whose unit lay under the cleared one, and keeps the others. A row without
 * level columns (one level of units) takes the unit as its location_id.
 *
 * @param {Object}        row    Grid row.
 * @param {number}        column Type ID of the column (depth mode: the depth).
 * @param {string|number} id     Unit chosen ('0' = none).
 * @param {Object}        units  The scope's tree: "ID" => {parent, depth, type, members}.
 * @return {Object} The changed fields: unit_{type} of every level column and location_id.
 */
export function chooseUnit( row, column, id, units ) {
	const tree = units || {};
	const chosen = unitIn( tree, id ) ? String( id ) : '0';
	const was = String( row[ 'unit_' + Number( column ) ] || '0' );
	const chain = '0' === chosen ? {} : chainOf( chosen, tree );
	const columns = rowDepths( row );
	const out = {};
	for ( const c of columns ) {
		const key = 'unit_' + c;
		const current = String( row[ key ] || '0' );
		if ( c === Number( column ) ) {
			out[ key ] = chosen;
		} else if ( '0' === chosen ) {
			out[ key ] =
				'0' !== was && '0' !== current && isUnder( current, was, tree )
					? '0'
					: current;
		} else if ( undefined !== chain[ c ] ) {
			out[ key ] = chain[ c ];
		} else {
			out[ key ] =
				'0' !== current && isUnder( current, chosen, tree )
					? current
					: '0';
		}
	}
	let deepest = columns.length ? '0' : chosen;
	let depth = -1;
	for ( const c of columns ) {
		const unit = unitIn( tree, out[ 'unit_' + c ] );
		if ( unit && Number( unit.depth ) > depth ) {
			depth = Number( unit.depth );
			deepest = out[ 'unit_' + c ];
		}
	}
	out.location_id = deepest;
	return out;
}

/**
 * The grid marks of a row's problem codes: field => true (the unit's codes mark bad.location).
 *
 * @param {Array<string>} codes Problem codes.
 * @return {Object<string, boolean>} Marks.
 */
export function badOf( codes ) {
	const bad = {};
	for ( const code of Array.isArray( codes ) ? codes : [] ) {
		const text = String( code );
		const field = /^(x[1-9]\d*)(?:\.(?:kind|unique))?$/.exec( text );
		if ( GRID_FIELDS.includes( code ) ) {
			bad[ code ] = true;
		} else if ( field ) {
			// REGF: a field of the organisation's own (blank, not a valid value, another member's value).
			bad[ field[ 1 ] ] = true;
		} else if ( 'job_role_ambiguous' === text ) {
			bad.job_role = true;
		} else if (
			'unit' === code ||
			'scope' === code ||
			// HC-1.1 a2 (CT-10): the problems of several units mark the row's unit too.
			'several_units' === code ||
			'also_at' === code ||
			'placement' === code ||
			/^level_\d+$/.test( text ) ||
			// REGF (design/REGF-CONTRACT.md §6.2): a required level, a level cell that names no unit, the placement,
			// the branch and the path problems.
			/^(?:level|unit)\.t\d+$/.test( text ) ||
			[ 'place', 'branches', 'ambiguous', 'path' ].includes( text )
		) {
			bad.location = true;
		}
	}
	return bad;
}

/**
 * Whether a grid row is empty (every text field blank, nothing chosen).
 *
 * @param {Object} row Row.
 * @return {boolean} Empty.
 */
export function isBlankRow( row ) {
	return (
		TEXT_FIELDS.every( ( f ) => ! String( row[ f ] || '' ).trim() ) &&
		String( row.job_role_id || '0' ) === '0' &&
		String( row.location_id || '0' ) === '0' &&
		! row.status &&
		! row.is_manager &&
		! row.is_instructor
	);
}

// ---- REGF (RF-7b; design/REGF-CONTRACT.md §6.2, §7.3; plan §3.2 point 5, §3.7): the organisation's registration
// list (options.fields / R158: {place, fields: [{key, entry, mode, label, core? | type? / depth?, above? | id, slug,
// kind, help, unique, max?, min?, ordered?, options?}]}).

/**
 * The asked fields of the organisation's own of a list (entry "field").
 *
 * @param {Object|null} spec {place, fields}.
 * @return {Array<Object>} Field rows.
 */
export function fieldsOf( spec ) {
	const list = spec && Array.isArray( spec.fields ) ? spec.fields : [];
	return list.filter(
		( def ) => def && 'field' === def.entry && Number( def.id ) > 0
	);
}

/**
 * The entry of a core field of a list, or null when it is not asked.
 *
 * @param {Object} spec {place, fields}.
 * @param {string} core Core field.
 * @return {Object|null} Entry.
 */
function coreOf( spec, core ) {
	return (
		( spec && Array.isArray( spec.fields ) ? spec.fields : [] ).find(
			( def ) => def && 'core' === def.entry && core === def.core
		) || null
	);
}

/**
 * The type ID of a level entry (type mode: `type`; depth mode: `depth`, which is the type ID there).
 *
 * @param {Object} def Level entry.
 * @return {number} Type ID.
 */
function levelType( def ) {
	return Number( undefined !== def.type ? def.type : def.depth ) || 0;
}

/**
 * The canonical number of a typed decimal ("12,5" → "12.5"; at most four places, |x| < 10¹²), or null.
 *
 * @param {string} value Typed value.
 * @return {string|null} Canonical number.
 */
export function numberOf( value ) {
	const text = String( value || '' ).replace( /\s+/g, '' );
	const m = /^([+-]?)(\d{1,12})(?:[.,](\d{1,4}))?$/.exec( text );
	if ( ! m ) {
		return null;
	}
	return (
		( '-' === m[ 1 ] ? '-' : '' ) + m[ 2 ] + ( m[ 3 ] ? '.' + m[ 3 ] : '' )
	);
}

/**
 * The option of a select field a value names: its key, its ID or its label (folded), or null.
 *
 * @param {Object} def   Field row (kind select).
 * @param {*}      value Value.
 * @return {Object|null} Option {id, key, label}.
 */
export function optionOf( def, value ) {
	const want = fold( value );
	if ( ! want ) {
		return null;
	}
	return (
		( Array.isArray( def && def.options ) ? def.options : [] ).find(
			( opt ) =>
				String( opt.key ) === String( value ).trim() ||
				String( opt.id ) === want ||
				fold( opt.label ) === want
		) || null
	);
}

/**
 * The problem code of one field value (§3.1 kinds), or '' when it is fine; a blank value is fine here.
 *
 * @param {Object} def   Field row.
 * @param {string} value Value as entered (trimmed).
 * @return {string} '' | 'x{id}.kind'.
 */
function fieldProblem( def, value ) {
	if ( '' === value ) {
		return '';
	}
	const kind = String( def.kind || 'text' );
	const bad = 'x' + Number( def.id ) + '.kind';
	if ( 'number' === kind ) {
		return null === numberOf( value ) ? bad : '';
	}
	if ( 'date' === kind ) {
		const min = String( def.min || '' ) || '1900-01-01';
		const max = String( def.max || '' ) || '2100-12-31';
		return /^\d{4}-\d{2}-\d{2}$/.test( value ) &&
			value >= min &&
			value <= max
			? ''
			: bad;
	}
	if ( 'select' === kind ) {
		return optionOf( def, value ) ? '' : bad;
	}
	if ( 'yesno' === kind ) {
		return [ '1', '0' ].includes( value ) ? '' : bad;
	}
	const max = Number( def.max ) > 0 ? Number( def.max ) : 190;
	return value.length > max ? bad : '';
}

/**
 * The types below each unit of the scope's tree, and below the organisation ('0'): unit ID => Set of type IDs
 * (computed once per tree object).
 *
 * @type {WeakMap<Object, Map<string, Set<number>>>}
 */
const BELOW = new WeakMap();

/**
 * The types that occur below a unit of the scope's tree ('0' = anywhere in it).
 *
 * @param {Object} units "ID" => {parent, depth, type, members}.
 * @param {string} id    Unit ('0' = the organisation).
 * @return {Set<number>} Type IDs.
 */
function typesBelow( units, id ) {
	let map = BELOW.get( units );
	if ( ! map ) {
		map = new Map( [ [ '0', new Set() ] ] );
		for ( const key of Object.keys( units ) ) {
			const unit = unitIn( units, key );
			if ( ! unit ) {
				continue;
			}
			const type = typeOf( unit );
			map.get( '0' ).add( type );
			let cursor = String( unit.parent || '0' );
			for ( let hops = 0; hops < 16 && unitIn( units, cursor ); hops++ ) {
				if ( ! map.has( cursor ) ) {
					map.set( cursor, new Set() );
				}
				map.get( cursor ).add( type );
				cursor = String( unitIn( units, cursor ).parent || '0' );
			}
		}
		BELOW.set( units, map );
	}
	return map.get( String( id ) ) || new Set();
}

/**
 * The branch rule of a required level (plan §3.2 point 5, RF-D06): with U the row's unit (none: '0'), the level t is
 * missing when t is not on U's chain, U's branch has a unit of type t below U (no unit: the scope has one), and the
 * entry has no `above`, or U's type takes no members, or there is no unit while `place` is required. The scope's tree
 * is the viewer's: the server decides on the whole organisation.
 *
 * @param {Object}  def   Level entry (mode required).
 * @param {string}  unit  The row's unit ('0' = none).
 * @param {Object}  units The scope's tree.
 * @param {boolean} place Whether `place` is required.
 * @return {boolean} Whether the level is missing.
 */
export function levelMissing( def, unit, units, place ) {
	const type = levelType( def );
	const tree = units || {};
	const here = unitIn( tree, unit );
	if ( here && undefined !== chainOf( unit, tree )[ type ] ) {
		return false;
	}
	if ( ! typesBelow( tree, here ? String( unit ) : '0' ).has( type ) ) {
		return false;
	}
	return ! def.above || ( here ? ! here.members : Boolean( place ) );
}

/**
 * The problem codes of a grid row (A2-PLAN G-24; REGF: the codes of design/REGF-CONTRACT.md §6.2): the e-mail
 * address, the name rule, the required core fields, the unit (place, a unit that takes no members, the branch rule of
 * each required level: level.t{id}), the fields of the organisation's own by kind and mode (x{id}, x{id}.kind) and
 * Active until. $spec is options.fields ({place, fields}); a list of the legacy names (first_name, last_name, job_role,
 * location) is still read (the unit then needs some level chosen).
 *
 * @param {Object}               row   Row.
 * @param {Object|Array<string>} spec  options.fields, or the legacy required names.
 * @param {Object}               units The scope's tree: "ID" => {parent, depth, type, members} (optional).
 * @return {Array<string>} Codes.
 */
export function rowCodes( row, spec, units ) {
	const codes = [];
	const legacy = Array.isArray( spec );
	const required = ( core ) =>
		legacy
			? spec.includes( core )
			: 'required' === ( coreOf( spec, core ) || {} ).mode;
	const email = String( row.email || '' ).trim();
	if ( ! email || email.length > 100 || ! EMAIL_PATTERN.test( email ) ) {
		codes.push( 'email' );
	}
	for ( const field of [ 'first_name', 'last_name' ] ) {
		const value = String( row[ field ] || '' ).trim();
		if (
			( ! value && required( field ) ) ||
			( value && ! NAME_PATTERN.test( value ) )
		) {
			codes.push( field );
		}
	}
	if ( required( 'job_role' ) && String( row.job_role_id || '0' ) === '0' ) {
		codes.push( 'job_role' );
	}
	const unit = String( row.location_id || '0' );
	const place = legacy
		? spec.includes( 'location' )
		: 'required' === String( ( spec && spec.place ) || '' );
	if ( place && unit === '0' ) {
		codes.push( legacy ? 'location' : 'place' );
	}
	if (
		unit !== '0' &&
		unitIn( units, unit ) &&
		! unitIn( units, unit ).members
	) {
		codes.push( 'unit' );
	}
	if ( ! legacy && spec && Array.isArray( spec.fields ) ) {
		for ( const def of spec.fields ) {
			if (
				def &&
				'level' === def.entry &&
				'required' === def.mode &&
				units &&
				levelMissing( def, unit, units, place )
			) {
				codes.push( 'level.t' + levelType( def ) );
			}
		}
		for ( const def of fieldsOf( spec ) ) {
			const value = String( row[ 'x' + Number( def.id ) ] ?? '' ).trim();
			if ( '' === value && 'required' === def.mode ) {
				codes.push( 'x' + Number( def.id ) );
				continue;
			}
			const problem = fieldProblem( def, value );
			if ( problem ) {
				codes.push( problem );
			}
		}
	}
	const until = String( row.active_until || '' );
	if ( until && ! /^\d{4}-\d{2}-\d{2}$/.test( until ) ) {
		codes.push( 'active_until' );
	}
	return codes;
}

/**
 * The problems of a grid row as the grid marks them: field => true (rowCodes() through badOf(); the unit's codes mark
 * bad.location, a field's codes bad.x{id}).
 *
 * @param {Object}               row   Row.
 * @param {Object|Array<string>} spec  options.fields, or the legacy required names.
 * @param {Object}               units The scope's tree (optional).
 * @return {Object<string, boolean>} Problems.
 */
export function checkRow( row, spec, units ) {
	return badOf( rowCodes( row, spec, units ) );
}

/**
 * The R69 `fields` of a grid row (§7.4): x{id} => the canonical value of each asked field that is not blank (a blank
 * keeps what is stored, RF-D17): a text as typed, a number with a point, a date Y-m-d, a select's option key, yes /
 * no as 1 / 0. Null when there is none.
 *
 * @param {Object} row  Row.
 * @param {Object} spec options.fields.
 * @return {Object|null} Fields.
 */
export function fieldsPayload( row, spec ) {
	const out = {};
	for ( const def of fieldsOf( spec ) ) {
		const key = 'x' + Number( def.id );
		let value = String( row[ key ] ?? '' ).trim();
		if ( '' === value ) {
			continue;
		}
		if ( 'number' === def.kind ) {
			value = numberOf( value ) ?? value;
		} else if ( 'select' === def.kind ) {
			const opt = optionOf( def, value );
			value = opt ? String( opt.key ) : value;
		}
		out[ key ] = value.slice( 0, 190 );
	}
	return Object.keys( out ).length ? out : null;
}

/**
 * The R69 body of a grid row: the unit is location_id (the deepest level chosen); the units a row of a staff file
 * manages or teaches ride along when it has any (HC-PLAN 5.7: R69 rows take manages and teaches, unit IDs). A role
 * toggle left at null (a row of a staff file without that column, never touched: HC-1 review H-B3) is not sent, so an
 * existing member keeps the role. REGF: the asked fields' values as `fields` (only when there is one).
 *
 * @param {Object} row  Row.
 * @param {Object} spec REGF: options.fields (optional).
 * @return {Object} Row for REST.
 */
export function rowPayload( row, spec = null ) {
	const out = {
		first_name: String( row.first_name || '' ).trim(),
		last_name: String( row.last_name || '' ).trim(),
		email: String( row.email || '' ).trim(),
		job_role_id: Number( row.job_role_id || 0 ),
		location_id: Number( row.location_id || 0 ),
		is_manager: Boolean( row.is_manager ),
		is_instructor: Boolean( row.is_instructor ),
		status: String( row.status || '' ),
		active_until: String( row.active_until || '' ),
	};
	for ( const key of [ 'is_manager', 'is_instructor' ] ) {
		if ( null === row[ key ] || undefined === row[ key ] ) {
			delete out[ key ];
		}
	}
	for ( const key of [ 'manages', 'teaches' ] ) {
		const units = ( Array.isArray( row[ key ] ) ? row[ key ] : [] )
			.map( Number )
			.filter( ( id ) => Number.isInteger( id ) && id > 0 );
		if ( units.length ) {
			out[ key ] = units;
		}
	}
	// HC-1.1 a2 (CT-10): the "Also at" units ride along as unit_ids, the row's unit first (the primary).
	const extras = unitIdList( row.extra_ids );
	if ( extras.length ) {
		out.unit_ids = unitIdList( [ out.location_id, ...extras ] );
	}
	const fields = fieldsPayload( row, spec );
	if ( fields ) {
		out.fields = fields;
	}
	return out;
}

/**
 * Lower case without accents (Greek tonos included), for matching typed names.
 *
 * @param {string} text Text.
 * @return {string} Folded.
 */
export function fold( text ) {
	return String( text || '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.trim();
}

/**
 * The ID of the option a typed value names (its ID or its name, folded); '0' when none.
 *
 * @param {string}                            value   Typed value.
 * @param {Array<{id: number, name: string}>} options Options.
 * @return {string} ID.
 */
export function matchOption( value, options ) {
	const want = fold( value );
	if ( ! want ) {
		return '0';
	}
	for ( const option of options || [] ) {
		if ( String( option.id ) === want || fold( option.name ) === want ) {
			return String( option.id );
		}
	}
	return '0';
}

/**
 * Grid rows from the rows of a staff-import preview (A2-PLAN G-22, "Correct in the grid"): the sheet's values, job
 * role and unit matched to the organisation's lists, problem fields marked, at most $max rows. The unit (HC-PLAN 5.7,
 * 17.3): the row's resolved unit_id when the server sent one (with the grid's level columns filled down to it), else
 * the sheet's first-level name matched to options.locations; a unit outside the scope's tree is marked. The units the
 * row manages or teaches ({id, label}) ride along as IDs.
 *
 * REGF (RF-7b): the row's field values (R38 per row `fields` {x{id}: value}) go to their cells, a select's value as
 * its option key when an option matches (key, ID or label).
 *
 * @param {Array<Object>} rows    Preview rows {sheet_row, outcome, problems, values, unit_id?, manages?, teaches?, fields?}.
 * @param {Object}        options {jobRoles, locations, units?, depths?, fields?}.
 * @param {number}        max     Most rows.
 * @param {Object}        labels  Problem labels by code.
 * @return {Array<Object>} Grid rows.
 */
export function gridFromPreview( rows, options, max, labels ) {
	const units = ( options && options.units ) || {};
	const depths = Array.isArray( options && options.depths )
		? options.depths
		: [];
	const out = [];
	for ( const row of Array.isArray( rows ) ? rows : [] ) {
		if ( out.length >= max ) {
			break;
		}
		const v = row.values || {};
		const grid = gridRow(
			out.length + 1,
			depths,
			false,
			options && options.fields
		);
		const sent = row.fields || {};
		for ( const def of fieldsOf( options && options.fields ) ) {
			const key = 'x' + Number( def.id );
			const value = String( sent[ key ] ?? '' );
			const opt = 'select' === def.kind ? optionOf( def, value ) : null;
			grid[ key ] = opt ? String( opt.key ) : value;
		}
		grid.first_name = String( v.first_name || '' );
		grid.last_name = String( v.last_name || '' );
		grid.email = String( v.email || row.email || '' );
		grid.job_role_id = matchOption( v.job_role, options.jobRoles );
		const resolved = String( Number( row.unit_id || 0 ) || 0 );
		const unit =
			'0' !== resolved
				? resolved
				: matchOption( v.location, options.locations );
		if ( '0' !== unit && unitIn( units, unit ) ) {
			Object.assign(
				grid,
				chooseUnit(
					grid,
					Number( unitIn( units, unit ).depth ),
					unit,
					units
				)
			);
		} else if ( '0' !== unit && ! depths.length && '0' === resolved ) {
			// A tree-less list (one level of units): the matched option is the unit.
			grid.location_id = unit;
		}
		// H-B3: a column the file does not have stays "not stated" (null), so registering the row keeps the role.
		for ( const key of [ 'is_manager', 'is_instructor' ] ) {
			grid[ key ] =
				null === v[ key ] || undefined === v[ key ]
					? null
					: Boolean( v[ key ] );
		}
		grid.status = String( v.status || '' );
		grid.active_until = String( v.active_until || '' );
		for ( const key of [ 'manages', 'teaches' ] ) {
			const ids = ( Array.isArray( row[ key ] ) ? row[ key ] : [] )
				.map( ( entry ) => Number( entry && entry.id ) )
				.filter( ( id ) => Number.isInteger( id ) && id > 0 );
			if ( ids.length ) {
				grid[ key ] = ids;
			}
		}
		// HC-1.1 a2 (CT-10): the row's other units (unit_ids after the first) go to the "Also at" cell.
		if ( options && options.multiUnit ) {
			const first = String( grid.location_id || '0' );
			grid.extra_ids = unitIdList(
				( Array.isArray( row.unit_ids ) ? row.unit_ids : [] ).slice( 1 )
			)
				.map( String )
				.filter(
					( id ) =>
						id !== first &&
						unitIn( units, id ) &&
						unitIn( units, id ).members
				);
		}
		const problems = Array.isArray( row.problems ) ? row.problems : [];
		grid.bad = badOf( problems );
		const messages = problems.map(
			( code ) => ( labels && labels[ code ] ) || code
		);
		if ( v.job_role && grid.job_role_id === '0' ) {
			grid.bad.job_role = true;
		}
		if (
			( v.location || '0' !== resolved ) &&
			String( grid.location_id ) === '0'
		) {
			grid.bad.location = true;
		}
		grid.message = messages.join( ', ' );
		out.push( grid );
	}
	return out;
}

/**
 * HC-1 review H-B80: the Manages / Teaches entries of staff-file rows that name no unit ({id: 0, label: as typed}):
 * the grid has no column for them and R69 takes unit IDs only, so "Correct in the grid" cannot carry them; one line
 * per row ("Row 3: Manages Nowhere; Teaches X") for the notice that says so.
 *
 * @param {Array<Object>}         rows     Preview rows {sheet_row, manages?, teaches?}.
 * @param {Object<string,string>} labels   Labels by key (manages, teaches: the problem labels).
 * @param {string}                rowLabel "Row %s".
 * @return {Array<string>} Lines.
 */
export function leftOut( rows, labels, rowLabel ) {
	const out = [];
	for ( const row of Array.isArray( rows ) ? rows : [] ) {
		const parts = [];
		for ( const key of [ 'manages', 'teaches' ] ) {
			const typed = ( Array.isArray( row[ key ] ) ? row[ key ] : [] )
				.filter( ( entry ) => entry && ! ( Number( entry.id ) > 0 ) )
				.map( ( entry ) => String( entry.label || '' ) )
				.filter( Boolean );
			if ( typed.length ) {
				parts.push(
					( ( labels && labels[ key ] ) || key ) +
						' ' +
						typed.join( ', ' )
				);
			}
		}
		if ( parts.length ) {
			out.push(
				String( rowLabel || '%s' ).replace(
					'%s',
					String( row.sheet_row || 0 )
				) +
					': ' +
					parts.join( '; ' )
			);
		}
	}
	return out;
}

/**
 * The catalogue change of the tree (A2-PLAN G-34): courses ticked that were not in the catalogue, and courses
 * unticked that were (a course in several categories counts once).
 *
 * @param {Array<{course: number, initial: boolean, checked: boolean}>} boxes Course boxes.
 * @return {{add: Array<number>, remove: Array<number>}} Change.
 */
export function catalogueDiff( boxes ) {
	const state = new Map();
	for ( const box of boxes || [] ) {
		const id = Number( box.course );
		if ( ! Number.isInteger( id ) || id <= 0 ) {
			continue;
		}
		const was = state.get( id );
		state.set( id, {
			initial: Boolean( box.initial ),
			checked: was ? was.checked && box.checked : Boolean( box.checked ),
		} );
	}
	const add = [];
	const remove = [];
	for ( const [ id, s ] of state ) {
		if ( s.checked && ! s.initial ) {
			add.push( id );
		} else if ( ! s.checked && s.initial ) {
			remove.push( id );
		}
	}
	return {
		add: add.sort( ( a, b ) => a - b ),
		remove: remove.sort( ( a, b ) => a - b ),
	};
}

/**
 * The tri-state of a category from its course boxes: 'all', 'some' or 'none'.
 *
 * @param {Array<boolean>} checked Checked states of the courses below.
 * @return {string} State.
 */
export function triState( checked ) {
	const list = checked || [];
	const on = list.filter( Boolean ).length;
	if ( ! list.length || 0 === on ) {
		return 'none';
	}
	return on === list.length ? 'all' : 'some';
}

/**
 * The lines of the dissolution summary (R68 GET). HC-1 review (H-B65): the structure and the time axis add a line each
 * only when there is something to say, so an organisation with the default levels and no offerings reads as before:
 * units (when the structure goes deeper than the first level), unit roles, offerings, the learners in them and the
 * programme cohorts' members (a line whose label is missing is left out).
 *
 * @param {Object}                summary Summary.
 * @param {Object<string,string>} labels  Labels with %s (kept: %1$s count, %2$s names).
 * @param {Function}              format  Number formatter.
 * @return {Array<{key: string, text: string}>} Lines.
 */
export function dissolveLines( summary, labels, format ) {
	const s = summary || {};
	const fmt = format || String;
	const sub = ( template, values ) =>
		String( template || '' ).replace(
			/%(?:(\d+)\$)?s/g,
			( match, n ) => values[ n ? Number( n ) - 1 : 0 ] ?? ''
		);
	const kept = s.members_kept || { count: 0, names: [] };
	const names = ( kept.names || [] ).join( ', ' );
	const extra = [
		[ 'units', ( s.units || 0 ) > ( s.locations || 0 ) ? s.units : 0 ],
		[ 'roles', s.role_assignments || 0 ],
		[ 'offerings', s.offerings || 0 ],
		[ 'enrolled', s.offering_learners || 0 ],
		[ 'cohorts', s.cohort_members || 0 ],
	]
		.filter( ( [ key, count ] ) => count > 0 && labels[ key ] )
		.map( ( [ key, count ] ) => ( {
			key,
			text: sub( labels[ key ], [ fmt( count ) ] ),
		} ) );
	return [
		{
			key: 'members',
			text: sub( labels.members, [ fmt( s.members || 0 ) ] ),
		},
		{
			key: 'learners',
			text: sub( labels.learners, [ fmt( s.learners_only_here || 0 ) ] ),
		},
		{
			key: 'kept',
			text: sub( labels.kept, [
				fmt( kept.count || 0 ),
				names
					? `(${ names }${
							kept.count > kept.names.length ? ', …' : ''
					  })`
					: '',
			] ).trim(),
		},
		{ key: 'grants', text: sub( labels.grants, [ fmt( s.grants || 0 ) ] ) },
		{
			key: 'templates',
			text: sub( labels.templates, [ fmt( s.templates || 0 ) ] ),
		},
		{
			key: 'locations',
			text: sub( labels.locations, [ fmt( s.locations || 0 ) ] ),
		},
		...extra,
	];
}

/**
 * What the portal memory does on load (A2-PLAN G-10): 'remember' stores the organisation and tab, 'forward' goes to
 * the remembered organisation when the URL names none, 'forget' drops a remembered organisation that does not open.
 *
 * @param {string}      action  remember|forward|forget.
 * @param {string}      href    Current URL.
 * @param {Object|null} memory  {org, tab} stored, or null.
 * @param {Object}      element {org, tab} of the page (remember).
 * @return {{store: Object|null, clear: boolean, go: string}} Decision: what to store, whether to clear, where to go.
 */
export function memoryStep( action, href, memory, element ) {
	const out = { store: null, clear: false, go: '' };
	if ( 'remember' === action && element && Number( element.org ) > 0 ) {
		out.store = {
			org: Number( element.org ),
			tab: String( element.tab || '' ),
		};
		return out;
	}
	if ( 'forget' === action ) {
		out.clear = true;
		return out;
	}
	if ( 'forward' === action && memory && Number( memory.org ) > 0 ) {
		const url = new URL( href );
		if ( url.searchParams.has( 'rl_org' ) ) {
			return out;
		}
		url.searchParams.set( 'rl_org', String( Number( memory.org ) ) );
		// A tab slug: the core tabs' (either structure slug) and the add-ons' (rooster_lms_portal_tabs: a-z, 0-9, -).
		if ( memory.tab && /^[a-z0-9-]{1,40}$/.test( memory.tab ) ) {
			url.searchParams.set( 'rl_tab', memory.tab );
		}
		out.go = url.toString();
	}
	return out;
}

// ---- HC-1.1 a2 (HC11-PLAN §3.6): several units per member, "Add someone from another branch", the Structure settings.

/**
 * Positive unit IDs of a list or a "12,15" text, each once, in order.
 *
 * @param {Array|string|null} value Value.
 * @return {Array<number>} IDs.
 */
export function unitIdList( value ) {
	const list = Array.isArray( value )
		? value
		: String( value || '' ).split( ',' );
	const out = [];
	for ( const entry of list ) {
		const id = Number( String( entry ).trim() );
		if ( Number.isInteger( id ) && id > 0 && ! out.includes( id ) ) {
			out.push( id );
		}
	}
	return out;
}

/**
 * The edit dialog's units: one entry per chosen unit ({id, name, primary}), the main unit the one given when it is
 * chosen, else the first (a member has a main unit whenever they have a unit, HC11-D09).
 *
 * @param {Array<number>}          ids     Units chosen, in order.
 * @param {number}                 primary The main unit (0 = none known).
 * @param {Object<string, string>} names   Unit ID => label.
 * @return {Array<{id: number, name: string, primary: boolean}>} Units.
 */
export function editUnits( ids, primary, names ) {
	const list = unitIdList( ids );
	const main = list.includes( Number( primary ) )
		? Number( primary )
		: list[ 0 ] || 0;
	return list.map( ( id ) => ( {
		id,
		name: String( ( names && names[ id ] ) || id ),
		primary: id === main,
	} ) );
}

/**
 * DR-1: whether the edit dialog offers "no unit" (the member at the organisation itself): only to viewers of the
 * whole organisation, and never while the member holds several units (an empty set would not leave the primary
 * empty: the oldest extra would be promoted).
 *
 * @param {Array<number>} ids   The member's units in the viewer's scope.
 * @param {boolean}       whole Whether the viewer sees the whole organisation.
 * @return {boolean} Whether "none" may be chosen.
 */
export function noneAllowed( ids, whole ) {
	return Boolean( whole ) && unitIdList( ids ).length < 2;
}

/**
 * The R129 requests of an edit of a member's units (HC11-PLAN §7): viewers of the whole organisation send the full
 * set once (PUT units {unit_ids}, the main unit first) when anything changed; a unit manager sends one call per unit:
 * the units added (POST {unit_id}), the main unit (PUT primary {unit_id}) when it changed, then the units ended
 * (DELETE units/{id}), so the main unit is never ended before another one is made main.
 *
 * @param {number}                                orgId  Organisation.
 * @param {number}                                userId Member.
 * @param {{ids: Array<number>, primary: number}} before The member's units (in the viewer's scope) and main unit.
 * @param {{ids: Array<number>, primary: number}} after  The units chosen and the main unit chosen.
 * @param {boolean}                               whole  Whether the viewer sees the whole organisation.
 * @return {Array<{method: string, path: string, body: Object|null}>} Requests, in order.
 */
export function placementRequests( orgId, userId, before, after, whole ) {
	const base = `orgs/${ Number( orgId ) }/members/${ Number(
		userId
	) }/units`;
	const had = unitIdList( before && before.ids );
	const want = unitIdList( after && after.ids );
	const hadMain = had.includes( Number( before && before.primary ) )
		? Number( before.primary )
		: 0;
	const wantMain = want.includes( Number( after && after.primary ) )
		? Number( after.primary )
		: want[ 0 ] || 0;
	const added = want.filter( ( id ) => ! had.includes( id ) );
	const ended = had.filter( ( id ) => ! want.includes( id ) );
	const mainChanged = wantMain > 0 && wantMain !== hadMain;
	if ( whole ) {
		if ( ! added.length && ! ended.length && ! mainChanged ) {
			return [];
		}
		const set = wantMain
			? [ wantMain, ...want.filter( ( id ) => id !== wantMain ) ]
			: [];
		return [ { method: 'PUT', path: base, body: { unit_ids: set } } ];
	}
	const out = added.map( ( id ) => ( {
		method: 'POST',
		path: base,
		body: { unit_id: id },
	} ) );
	if ( mainChanged ) {
		out.push( {
			method: 'PUT',
			path: `${ base }/primary`,
			body: { unit_id: wantMain },
		} );
	}
	for ( const id of ended ) {
		out.push( { method: 'DELETE', path: `${ base }/${ id }`, body: null } );
	}
	return out;
}

/**
 * The body of R133 ("Add someone from another branch", Q3): the exact e-mail address or username and the unit; null
 * when either is missing.
 *
 * @param {string}        identifier E-mail address or username.
 * @param {string|number} unitId     Unit.
 * @return {{identifier: string, unit_id: number}|null} Body.
 */
export function branchBody( identifier, unitId ) {
	const who = String( identifier || '' ).trim();
	const unit = Number( unitId );
	return who && Number.isInteger( unit ) && unit > 0
		? { identifier: who, unit_id: unit }
		: null;
}

/**
 * The R122 PUT body of one switch of the Structure settings panel: exactly {multi_unit} or {multi_org} (only the
 * switch that changed; CT-6); null for another name.
 *
 * @param {string}  name multi_unit or multi_org.
 * @param {boolean} on   The new state.
 * @return {Object|null} Body.
 */
export function switchBody( name, on ) {
	if ( 'multi_unit' !== name && 'multi_org' !== name ) {
		return null;
	}
	return { [ name ]: Boolean( on ) };
}

/**
 * The panel's state from R122's answer (the GET shape): the two switches and whether multi_org may be switched now
 * (multi_org_switch.off when it is on, .on when it is off: the server's predicate, FO-5; never decided here).
 *
 * @param {Object} data R122's answer.
 * @return {{multiUnit: boolean, multiOrg: boolean, orgSwitch: boolean}} State.
 */
export function switchState( data ) {
	const d = data || {};
	const multiOrg = Boolean( d.multi_org );
	const may = d.multi_org_switch || {};
	return {
		multiUnit: Boolean( d.multi_unit ),
		multiOrg,
		orgSwitch: Boolean( multiOrg ? may.off : may.on ),
	};
}

/**
 * The words of a refused switch (R122 INVALID multi_unit_in_use / multi_org_in_use {count}, not_available, or
 * FORBIDDEN): {message, extras} where extras says whether to link to the members with several units.
 *
 * @param {Object} res    The answer {status, data}.
 * @param {Object} labels {unitInUse, orgInUse, forbidden, notReady} ("%s": the count).
 * @param {string} lang   Page language (number format).
 * @return {{message: string, extras: boolean}} Words.
 */
export function switchRefusal( res, labels, lang ) {
	const data = ( res && res.data ) || {};
	const inner = data.data || {};
	const reason = String( inner.reason || data.reason || '' );
	const count = Number( inner.count ?? data.count ?? 0 ) || 0;
	const number = new Intl.NumberFormat( lang || undefined ).format( count );
	const l = labels || {};
	if ( 'multi_unit_in_use' === reason ) {
		return {
			message: String( l.unitInUse || '' ).replace( '%s', number ),
			extras: true,
		};
	}
	if ( 'multi_org_in_use' === reason ) {
		return {
			message: String( l.orgInUse || '' ).replace( '%s', number ),
			extras: false,
		};
	}
	if ( 'not_available' === reason ) {
		return { message: String( l.notReady || '' ), extras: false };
	}
	if ( res && 403 === Number( res.status ) ) {
		return { message: String( l.forbidden || '' ), extras: false };
	}
	return { message: String( data.message || '' ), extras: false };
}

// ---- REGF (RF-7b, plan §3.9): the member dialog's registration fields and Restore.

/**
 * A field key (x{id}) from a field ID or a key ("7", 7, "x7"); '' for anything else.
 *
 * @param {*} id Field ID or key.
 * @return {string} Key.
 */
function fieldKey( id ) {
	const m = /^x?([1-9]\d{0,4})$/.exec( String( id ).trim() );
	return m ? 'x' + m[ 1 ] : '';
}

/**
 * The member's values and kept-aside values from R8 GET fields=1 (RF-7a): `fields` {x{id} | id: value} and `parked`
 * (field IDs or keys whose value another current member holds; RF-D16) or `parked` as {x{id}: value}.
 *
 * @param {Object|null} data The member answer.
 * @return {{values: Object<string, string>, parked: Object<string, string>}} Values and kept-aside values by key.
 */
export function memberFields( data ) {
	const d = data || {};
	const values = {};
	const parked = {};
	const raw = d.fields && 'object' === typeof d.fields ? d.fields : {};
	for ( const id of Object.keys( raw ) ) {
		const key = fieldKey( id );
		if ( key && null !== raw[ id ] && undefined !== raw[ id ] ) {
			values[ key ] = String( raw[ id ] );
		}
	}
	const kept = d.parked || d.fields_parked || [];
	if ( Array.isArray( kept ) ) {
		for ( const id of kept ) {
			const key = fieldKey( id );
			if ( key ) {
				parked[ key ] = values[ key ] ?? '';
			}
		}
	} else if ( kept && 'object' === typeof kept ) {
		for ( const id of Object.keys( kept ) ) {
			const key = fieldKey( id );
			if ( key ) {
				parked[ key ] = String( kept[ id ] ?? '' );
			}
		}
	}
	return { values, parked };
}

/**
 * The control value of a stored value (a select: the option's key, matched by ID, key or label; yes / no: 1 / 0).
 *
 * @param {Object} def   Field row.
 * @param {string} value Stored value.
 * @return {string} Control value.
 */
export function controlValue( def, value ) {
	const text = String( value ?? '' );
	if ( 'select' === def.kind ) {
		const opt = optionOf( def, text );
		return opt ? String( opt.key ) : '';
	}
	if ( 'yesno' === def.kind ) {
		if ( '' === text ) {
			return '';
		}
		return [ '1', 'yes', 'true' ].includes( text.toLowerCase() )
			? '1'
			: '0';
	}
	return text;
}

/**
 * How a stored value reads (a select: its option's label; yes / no: the words given).
 *
 * @param {Object} def   Field row.
 * @param {string} value Stored value.
 * @param {Object} words {yes, no}.
 * @return {string} Text.
 */
export function shownValue( def, value, words ) {
	if ( 'select' === def.kind ) {
		const opt = optionOf( def, value );
		return opt ? String( opt.label ) : String( value ?? '' );
	}
	if ( 'yesno' === def.kind && '' !== String( value ?? '' ) ) {
		return '1' === controlValue( def, value )
			? String( ( words && words.yes ) || '1' )
			: String( ( words && words.no ) || '0' );
	}
	return String( value ?? '' );
}

/**
 * R8 PATCH `fields` of the member dialog (§7.4): x{id} => the new canonical value of each asked field whose control
 * changed, null for a field emptied; null when nothing changed (required fields are not enforced on edit, §3.9).
 *
 * @param {Object}                spec   options.fields.
 * @param {Object<string,string>} before The control values when the dialog opened.
 * @param {Object<string,string>} after  The control values now.
 * @return {Object|null} Fields.
 */
export function fieldsPatch( spec, before, after ) {
	const out = {};
	for ( const def of fieldsOf( spec ) ) {
		const key = 'x' + Number( def.id );
		const was = String( ( before && before[ key ] ) ?? '' ).trim();
		const now = String( ( after && after[ key ] ) ?? '' ).trim();
		if ( was === now ) {
			continue;
		}
		if ( '' === now ) {
			out[ key ] = null;
			continue;
		}
		const one = fieldsPayload( { [ key ]: now }, { fields: [ def ] } );
		out[ key ] = one ? one[ key ] : now;
	}
	return Object.keys( out ).length ? out : null;
}
