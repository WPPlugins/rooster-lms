/**
 * The Registration fields tab's pure parts (REGF §3.8, RF-4; design/REGF-CONTRACT.md §7): R35 PATCH `registration`'s
 * body from the rows the tab shows, the order across the three sections, an extra field from the Add / Edit dialog,
 * the dialog's checks, a refusal's sentences, and R157's preview lines. No DOM, no request (editor.js and the portal
 * store do those); Jest: registration-add.test.js.
 */
import { fromName, follows } from '../../admin/persons/slug';

/** The longest key (FieldDef::KEY_MAX). */
export const KEY_MAX = 32;

/** The longest label (FieldDef::LABEL_MAX). */
export const LABEL_MAX = 60;

/** The longest text value (FieldDef::TEXT_MAX). */
export const TEXT_MAX = 190;

/** The longest unique text (FieldDef::UNIQUE_MAX). */
export const UNIQUE_MAX = 64;

/** The modes (FieldDef::MODES). */
export const MODES = [ 'off', 'optional', 'required' ];

/** The kinds (FieldDef::KINDS). */
export const KINDS = [ 'text', 'number', 'date', 'select', 'yesno' ];

/**
 * The key a label gives (FieldInput::base(): Slug::from_name(), Greek transliterated; '' when nothing is left).
 *
 * @param {string} label Label.
 * @return {string} Key.
 */
export function keyOf( label ) {
	return fromName( String( label || '' ), KEY_MAX, '_' );
}

/**
 * Whether a key still follows its label (Slug::follows()).
 *
 * @param {string} key   Key.
 * @param {string} label The label it was made from.
 * @return {boolean} Whether it follows.
 */
export function keyFollows( key, label ) {
	return follows( String( key || '' ), String( label || '' ), KEY_MAX, '_' );
}

/**
 * A folded label for comparisons (case and accents ignored; spaces and _ alike, as ReservedKeys::normal()).
 *
 * @param {string} text Text.
 * @return {string} Folded.
 */
export function fold( text ) {
	return String( text || '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /[\s_]+/g, ' ' )
		.trim();
}

/**
 * The order across the sections: each section's rows may be reordered (and extras added or removed), but the rows of
 * different sections keep their interleaving in the stored list (a template may put an extra between the names). The
 * rows of a section fill that section's slots of the original order; rows beyond its slots follow at the end.
 *
 * @param {Array<string>}                 original  Keys in the order the tab was rendered (the stored order).
 * @param {Object<string, string>}        sectionOf Key => section, for the original keys.
 * @param {Object<string, Array<string>>} sections  Section => keys in their current order.
 * @return {Array<string>} Keys in the order to send.
 */
export function mergeOrder( original, sectionOf, sections ) {
	const queues = {};
	Object.keys( sections ).forEach( ( name ) => {
		queues[ name ] = sections[ name ].slice();
	} );
	const out = [];
	original.forEach( ( key ) => {
		const queue = queues[ sectionOf[ key ] ];
		if ( queue && queue.length ) {
			out.push( queue.shift() );
		}
	} );
	[ 'people', 'units', 'extras' ]
		.concat( Object.keys( queues ) )
		.forEach( ( name ) => {
			while ( queues[ name ] && queues[ name ].length ) {
				out.push( queues[ name ].shift() );
			}
		} );
	return out.filter( ( key, i ) => out.indexOf( key ) === i );
}

/**
 * One entry of R35 PATCH `registration` from a row's view data (FieldStore::view() row, or a new field from the
 * dialog) and its current mode and `above` box.
 *
 * @param {Object}  def   View row.
 * @param {string}  mode  Mode.
 * @param {boolean} above Whether the `above` box is ticked.
 * @return {Object} Entry.
 */
export function entryOf( def, mode, above = false ) {
	const m = MODES.includes( mode ) ? mode : def.mode || 'optional';
	if ( def.entry === 'core' ) {
		return { core: def.core, mode: def.core === 'email' ? 'required' : m };
	}
	if ( def.entry === 'level' ) {
		const out =
			def.depth !== undefined
				? { depth: Number( def.depth ) }
				: { type: Number( def.type ) };
		out.mode = m;
		out.above = m === 'required' && !! above;
		return out;
	}
	const out = {
		label: String( def.label || '' ),
		help: String( def.help || '' ),
		kind: KINDS.includes( def.kind ) ? def.kind : 'text',
		mode: m,
		unique: !! def.unique,
	};
	if ( Number( def.id ) > 0 ) {
		out.id = Number( def.id );
	}
	if ( def.slug && ! def.autoKey ) {
		out.key = String( def.slug );
	}
	if ( out.kind === 'text' && Number( def.max ) > 0 ) {
		out.max = Math.min( TEXT_MAX, Number( def.max ) );
	}
	if ( out.kind === 'date' ) {
		if ( def.min ) {
			out.min = String( def.min );
		}
		if ( def.max ) {
			out.max = String( def.max );
		}
	}
	if ( out.kind === 'select' ) {
		out.ordered = !! def.ordered;
		out.opts = ( def.options || [] )
			.filter( ( opt ) => String( opt.label || '' ).trim() !== '' )
			.map( ( opt ) => {
				const o = {
					label: String( opt.label ).trim(),
					retired: !! opt.retired,
				};
				if ( Number( opt.id ) > 0 ) {
					o.id = Number( opt.id );
				}
				if ( opt.key ) {
					o.key = String( opt.key );
				}
				return o;
			} );
	}
	if ( out.kind !== 'text' && out.kind !== 'number' ) {
		out.unique = false;
	}
	return out;
}

/**
 * R35 PATCH `registration`: {rev, place?, fields}.
 *
 * @param {number}                                             rev   The rev the tab read.
 * @param {string}                                             place 'optional' | 'required' | '' (no units).
 * @param {Array<{def: Object, mode: string, above: boolean}>} rows  Rows in the order to send.
 * @return {Object} Body.
 */
export function buildBody( rev, place, rows ) {
	const body = {
		rev: Number( rev ) || 0,
		fields: rows.map( ( row ) => entryOf( row.def, row.mode, row.above ) ),
	};
	if ( place === 'optional' || place === 'required' ) {
		body.place = place;
	}
	return body;
}

/**
 * An extra field's view row from the Add / Edit dialog's values (the stored row kept for its ID, origin, slug and
 * choices' IDs). The slug follows the label while it is the one the previous label gave (or empty).
 *
 * @param {Object}      values Dialog values: label, key, kind, help, max, min_date, max_date, unique, ordered,
 *                             options [{id?, key?, label, retired}].
 * @param {Object|null} was    The row being edited (null = new).
 * @return {Object} View row (entry 'field').
 */
export function fieldFromDialog( values, was = null ) {
	const label = String( values.label || '' )
		.trim()
		.slice( 0, LABEL_MAX );
	const kind = KINDS.includes( values.kind ) ? values.kind : 'text';
	const typed = String( values.key || '' ).trim();
	// The server derives a key that follows (made unique with _2); only a key typed by hand is sent as such.
	let slug = typed;
	let shown = typed;
	let auto = false;
	if ( ! was ) {
		auto = ! typed || typed === keyOf( label );
		slug = auto ? '' : typed;
		shown = auto ? keyOf( label ) : typed;
	} else if ( ! typed || typed === was.slug ) {
		slug = was.slug;
		shown =
			label !== was.label && keyFollows( was.slug, was.label )
				? keyOf( label ) || was.slug
				: was.slug;
	}
	const def = {
		...( was || {} ),
		entry: 'field',
		id: was ? Number( was.id ) || 0 : 0,
		origin: was ? was.origin || '' : '',
		label,
		slug,
		shownSlug: shown,
		autoKey: auto,
		kind,
		help: String( values.help || '' )
			.trim()
			.slice( 0, 190 ),
		unique: ( kind === 'text' || kind === 'number' ) && !! values.unique,
		mode: was ? was.mode : 'optional',
	};
	delete def.max;
	delete def.min;
	delete def.options;
	delete def.ordered;
	if ( kind === 'text' ) {
		const max = parseInt( values.max, 10 );
		def.max = max > 0 ? Math.min( TEXT_MAX, max ) : TEXT_MAX;
	}
	if ( kind === 'date' ) {
		def.min = String( values.min_date || '' );
		def.max = String( values.max_date || '' );
	}
	if ( kind === 'select' ) {
		def.ordered = !! values.ordered;
		def.options = ( values.options || [] )
			.map( ( opt ) => ( {
				id: Number( opt.id ) || 0,
				key: opt.key || '',
				label: String( opt.label || '' )
					.trim()
					.slice( 0, LABEL_MAX ),
				retired: !! opt.retired,
			} ) )
			.filter( ( opt ) => opt.label !== '' );
	}
	return def;
}

/**
 * The dialog's own checks (the server checks everything again): a label of 1–60 characters, not another field's or
 * level's; a choice list with an active choice; a unique text of at most 64 characters.
 *
 * @param {Object}        def    The field (fieldFromDialog()).
 * @param {Array<string>} others Labels of the other rows (fields and levels).
 * @param {Object}        labels Words: labelNeeded, labelTaken, optsNeeded, uniqueMax.
 * @return {Array<string>} Sentences ([] = fine).
 */
export function dialogProblems( def, others, labels ) {
	const out = [];
	if ( ! def.label ) {
		out.push( labels.labelNeeded );
	} else if (
		others.map( fold ).includes( fold( def.label ) ) &&
		labels.labelTaken
	) {
		out.push( labels.labelTaken );
	}
	if (
		def.kind === 'select' &&
		! ( def.options || [] ).some( ( opt ) => ! opt.retired )
	) {
		out.push( labels.optsNeeded );
	}
	if ( def.kind === 'text' && def.unique && Number( def.max ) > UNIQUE_MAX ) {
		out.push( labels.uniqueMax );
	}
	return out.filter( Boolean );
}

/**
 * The sentences of a refused save (R35: data.reason, data.reasons / keys / counts as parallel lists; CONFLICT stale),
 * each with the field it names when the tab shows it. Duplicates are dropped.
 *
 * @param {Object}                 body    The error answer ({code, message, data}).
 * @param {Object<string, string>} reasons Reason => sentence.
 * @param {Object<string, string>} names   Sheet key => label shown.
 * @return {Array<string>} Sentences.
 */
export function refusalLines( body, reasons, names = {} ) {
	const data = ( body && body.data ) || {};
	const list = Array.isArray( data.reasons ) ? data.reasons : [];
	const keys = Array.isArray( data.keys ) ? data.keys : [];
	const counts = Array.isArray( data.counts ) ? data.counts : [];
	const items = list.length
		? list.map( ( reason, i ) => ( {
				reason,
				key: keys[ i ] || '',
				count: Number( counts[ i ] ) || 0,
		  } ) )
		: [ { reason: String( data.reason || '' ), key: '', count: 0 } ];
	const out = [];
	items.forEach( ( item ) => {
		let text = reasons[ item.reason ] || '';
		if ( ! text ) {
			text = body && typeof body.message === 'string' ? body.message : '';
		}
		if ( ! text ) {
			return;
		}
		const name = item.key && names[ item.key ] ? names[ item.key ] : '';
		if ( name ) {
			text += ' (' + name + ( item.count ? ': ' + item.count : '' ) + ')';
		} else if ( item.count ) {
			text += ' (' + item.count + ')';
		}
		if ( ! out.includes( text ) ) {
			out.push( text );
		}
	} );
	return out;
}

/**
 * After a save: the saved extra fields in the order they were sent, so new rows learn their IDs and slugs (the answer
 * lists the visible entries in the stored order, which is the order sent).
 *
 * @param {Array<Object>} saved The answer's `registration.fields`.
 * @return {Array<Object>} Its extra fields.
 */
export function savedFields( saved ) {
	return ( saved || [] ).filter( ( row ) => row && row.entry === 'field' );
}

/**
 * R157's answer as lines: [{title, items: [string]}], or [] when nothing would change.
 *
 * @param {Object} result {added: [{key, label}], refreshed: [key], skipped: [{reason, key}], adjusted: [{reason, key}]}.
 * @param {Object} labels Words: added, refreshed, skipped, adjusted.
 * @param {Object} names  Sheet key => label shown.
 * @return {Array<{title: string, items: Array<string>}>} Groups.
 */
export function syncGroups( result, labels, names = {} ) {
	const r = result || {};
	const name = ( key ) => names[ key ] || key;
	const groups = [
		[ 'added', ( r.added || [] ).map( ( a ) => a.label || name( a.key ) ) ],
		[ 'refreshed', ( r.refreshed || [] ).map( name ) ],
		[
			'skipped',
			( r.skipped || [] ).map(
				( s ) =>
					name( s.key ) + ( s.reason ? ' (' + s.reason + ')' : '' )
			),
		],
		[
			'adjusted',
			( r.adjusted || [] ).map(
				( s ) =>
					name( s.key ) + ( s.reason ? ' (' + s.reason + ')' : '' )
			),
		],
	];
	return groups
		.filter( ( g ) => g[ 1 ].length )
		.map( ( g ) => ( {
			title: labels[ g[ 0 ] ] || g[ 0 ],
			items: g[ 1 ],
		} ) );
}

/**
 * A count in the viewer's language.
 *
 * @param {number} n    Count.
 * @param {string} lang BCP 47 code.
 * @return {string} Formatted.
 */
export function formatCount( n, lang ) {
	try {
		return new Intl.NumberFormat( lang || undefined ).format( n );
	} catch ( e ) {
		return String( n );
	}
}
