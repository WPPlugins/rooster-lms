/**
 * SB-P: what the panels, dialogs, the checklist, the top bar and the Levels pane share — reading the model
 * (contract.js Model / Payload), the REST calls the panels make besides R135 (members search, courses, intakes,
 * offerings, R69, R122, R131), one user step through api.apply() (SB-D03), and the look inheritance (§3).
 *
 * Coded against contract.js only. Where the BuilderApi of the contract lacks something the panels need, the helper
 * reads an optional member (`api.selectNode`, `api.setView`, …) and the caller hides the control when it is absent
 * (listed in the SB-P report for SB-T).
 */
import { useContext } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { BuilderContext, FLAGS, LIMITS, hasCapability } from '../contract';

/**
 * The REST namespace.
 */
export const NS = '/rooster-lms/v1/';

/**
 * The builder context of a slot or panel: its `api` prop, else the context.
 *
 * @param {Object} [props] Props ({api}).
 * @return {Object} BuilderApi (may be null outside the app).
 */
export function useApi( props ) {
	const context = useContext( BuilderContext );
	return ( props && props.api ) || context || null;
}

/**
 * The model the app edits; built from the boot payload when the app gives none (SB-0's skeleton).
 *
 * @param {Object} api BuilderApi.
 * @return {Object} Model (never null).
 */
export function modelOf( api ) {
	if ( api && api.model && 'object' === typeof api.model ) {
		return api.model;
	}
	const payload = ( api && api.boot && api.boot.payload ) || {};
	const org = payload.org || {};
	return {
		mode: ( api && api.boot && api.boot.mode ) || 'org',
		rev: payload.rev || '',
		org,
		structure: org.mode || ( payload.types ? 'types' : 'levels' ),
		levels: payload.levels || [],
		types: payload.types || [],
		units: payload.units || [],
		looks: payload.looks || [],
		limits: payload.limits || {},
		maxDepth: payload.max_depth || LIMITS.max_depth,
		editingLang: payload.editing_lang || '',
		defaultLang: payload.default_lang || '',
		prefs: payload.prefs || null,
	};
}

/**
 * A limit of the model (the payload's win over the contract's defaults).
 *
 * @param {Object} model Model.
 * @param {string} name  Limit.
 * @return {number} Value.
 */
export function limitOf( model, name ) {
	const limits = ( model && model.limits ) || {};
	return Number( limits[ name ] ) > 0
		? Number( limits[ name ] )
		: LIMITS[ name ];
}

/**
 * Whether two node IDs are the same (numbers and their string forms match).
 *
 * @param {number|string} a ID.
 * @param {number|string} b ID.
 * @return {boolean} Whether.
 */
export function sameId( a, b ) {
	return String( a ) === String( b );
}

/**
 * The units of the model.
 *
 * @param {Object} model Model.
 * @return {Array<Object>} Units.
 */
export function unitsOf( model ) {
	return ( model && Array.isArray( model.units ) && model.units ) || [];
}

/**
 * A unit by ID.
 *
 * @param {Object}        model Model.
 * @param {number|string} id    ID.
 * @return {Object|null} Unit.
 */
export function unitById( model, id ) {
	return unitsOf( model ).find( ( u ) => sameId( u.id, id ) ) || null;
}

/**
 * The top row of the tree: the organisation itself (depth 0), or — SB-AR — the apparent root unit heading it with its
 * true depth (SB-FIX UX-3: the row without a parent, model.js's rule, so there is one definition of the top).
 *
 * @param {Object} model Model.
 * @return {Object|null} Root.
 */
export function rootOf( model ) {
	const units = unitsOf( model );
	return (
		units.find( ( u ) => 0 === Number( u.depth ) ) ||
		units.find( ( u ) => ! u.parent_id || 0 === Number( u.parent_id ) ) ||
		null
	);
}

/**
 * The active units below the top row (not context rows; SB-FIX UX-3: the top row excluded by ID, not by depth, so an
 * apparent root unit is not counted as a unit of its own structure).
 *
 * @param {Object} model Model.
 * @return {Array<Object>} Units.
 */
export function realUnits( model ) {
	const top = rootOf( model );
	return unitsOf( model ).filter(
		( u ) =>
			( ! top || ! sameId( u.id, top.id ) ) &&
			2 !== Number( u.state ) &&
			! u.context
	);
}

/**
 * A unit's active children, by position.
 *
 * @param {Object}        model Model.
 * @param {number|string} id    Parent ID.
 * @return {Array<Object>} Children.
 */
export function childrenOf( model, id ) {
	return unitsOf( model )
		.filter(
			( u ) =>
				sameId( u.parent_id, id ) &&
				Number( u.depth ) > 0 &&
				2 !== Number( u.state )
		)
		.sort( ( a, b ) => Number( a.position ) - Number( b.position ) );
}

/**
 * A unit's ancestors from the root's child down to its parent (the root excluded).
 *
 * @param {Object}        model Model.
 * @param {number|string} id    Unit ID.
 * @return {Array<Object>} Ancestors.
 */
export function ancestorsOf( model, id ) {
	const out = [];
	let unit = unitById( model, id );
	const seen = new Set();
	while (
		unit &&
		Number( unit.depth ) > 0 &&
		! seen.has( String( unit.id ) )
	) {
		seen.add( String( unit.id ) );
		const parent = unitById( model, unit.parent_id );
		if ( ! parent || 0 === Number( parent.depth ) ) {
			break;
		}
		out.unshift( parent );
		unit = parent;
	}
	return out;
}

/**
 * Whether the model is in type mode.
 *
 * @param {Object} model Model.
 * @return {boolean} Whether.
 */
export function isTypeMode( model ) {
	return 'types' === ( model && model.structure );
}

/**
 * A type by ID.
 *
 * @param {Object}        model Model.
 * @param {number|string} id    ID.
 * @return {Object|null} Type.
 */
export function typeById( model, id ) {
	return (
		( ( model && model.types ) || [] ).find( ( t ) =>
			sameId( t.id, id )
		) || null
	);
}

/**
 * A level by depth.
 *
 * @param {Object} model Model.
 * @param {number} depth Depth.
 * @return {Object|null} Level.
 */
export function levelAt( model, depth ) {
	return (
		( ( model && model.levels ) || [] ).find(
			( l ) => Number( l.depth ) === Number( depth )
		) || null
	);
}

/**
 * The rule a unit follows: its type (type mode) or the level of its depth (levels mode).
 *
 * @param {Object} model Model.
 * @param {Object} unit  Unit.
 * @return {{kind: string, id: (number|string), singular: string, plural: string, flags: number, children: Array, data: Object}|null} Rule.
 */
export function ruleOf( model, unit ) {
	if ( ! unit ) {
		return null;
	}
	if ( isTypeMode( model ) ) {
		const type = typeById( model, unit.type_id );
		return type
			? {
					kind: 'type',
					id: type.id,
					singular: type.singular,
					plural: type.plural,
					flags: Number( type.flags ) || 0,
					children: type.children || [],
					data: type,
			  }
			: null;
	}
	const level = levelAt( model, unit.depth );
	return level
		? {
				kind: 'level',
				id: Number( level.depth ),
				singular: level.singular,
				plural: level.plural,
				flags: Number( level.flags ) || 0,
				children: [],
				data: level,
		  }
		: null;
}

/**
 * Whether a unit's rule allows a flag (no rule: everything, as the server's defaults).
 *
 * @param {Object} model Model.
 * @param {Object} unit  Unit.
 * @param {number} flag  FLAGS bit.
 * @return {boolean} Whether.
 */
export function allows( model, unit, flag ) {
	const rule = ruleOf( model, unit );
	return ! rule || hasFlag( rule.flags, flag );
}

/**
 * Whether a FLAGS mask holds a bit.
 *
 * @param {number} flags Mask.
 * @param {number} bit   FLAGS bit.
 * @return {boolean} Whether.
 */
export function hasFlag( flags, bit ) {
	// eslint-disable-next-line no-bitwise -- FLAGS is a bit mask (Orgs\Level::ALLOWS_*).
	return ( ( Number( flags ) || 0 ) & bit ) === bit;
}

/**
 * A FLAGS mask with a bit set or cleared.
 *
 * @param {number}  flags Mask.
 * @param {number}  bit   FLAGS bit.
 * @param {boolean} on    Set (true) or clear.
 * @return {number} Mask.
 */
export function withFlag( flags, bit, on ) {
	const mask = Number( flags ) || 0;
	// eslint-disable-next-line no-bitwise -- FLAGS is a bit mask (Orgs\Level::ALLOWS_*).
	return on ? mask | bit : mask & ~bit;
}

/**
 * The types allowed under a unit (type mode): the root takes the top types, a unit its type's children.
 *
 * @param {Object} model  Model.
 * @param {Object} parent Parent unit.
 * @return {Array<Object>} Types.
 */
export function childTypes( model, parent ) {
	const types = ( model && model.types ) || [];
	if ( ! parent || 0 === Number( parent.depth ) ) {
		return types.filter( ( t ) => t.top );
	}
	const type = typeById( model, parent.type_id );
	const ids = ( ( type && type.children ) || [] ).map( String );
	return types.filter( ( t ) => ids.includes( String( t.id ) ) );
}

/**
 * The number of active units using a type.
 *
 * @param {Object}        model Model.
 * @param {number|string} id    Type ID.
 * @return {number} Count.
 */
export function unitsOfType( model, id ) {
	return realUnits( model ).filter( ( u ) => sameId( u.type_id, id ) ).length;
}

/**
 * A unit's name for people (the root: the organisation's).
 *
 * @param {Object} model Model.
 * @param {Object} unit  Unit.
 * @return {string} Name.
 */
export function nameOf( model, unit ) {
	if ( ! unit ) {
		return '';
	}
	if ( 0 === Number( unit.depth ) ) {
		return ( model && model.org && model.org.name ) || '';
	}
	return String( unit.name || '' );
}

/**
 * The singular word of a unit's type or level, else "Unit".
 *
 * @param {Object} model Model.
 * @param {Object} unit  Unit.
 * @return {string} Word.
 */
export function kindOf( model, unit ) {
	const rule = ruleOf( model, unit );
	return ( rule && rule.singular ) || __( 'Unit', 'rooster-lms' );
}

/**
 * The look a unit inherits (§3): the nearest ancestor with its own look, else the organisation's, else the site's.
 *
 * @param {Object}        model  Model.
 * @param {number|string} unitId Unit ID (0 or the root: the organisation's own inheritance).
 * @return {{key: string, from: string, unit: (Object|null)}} key '' = the site's look; from: unit | org | site.
 */
export function inheritedLook( model, unitId ) {
	const unit = unitById( model, unitId );
	if ( unit && Number( unit.depth ) > 0 ) {
		const chain = ancestorsOf( model, unit.id ).reverse();
		for ( const ancestor of chain ) {
			if ( ancestor.ui_template ) {
				return {
					key: ancestor.ui_template,
					from: 'unit',
					unit: ancestor,
				};
			}
		}
		const org = ( model && model.org ) || {};
		if ( org.ui_template ) {
			return { key: org.ui_template, from: 'org', unit: null };
		}
	}
	return { key: '', from: 'site', unit: null };
}

/**
 * A look by key.
 *
 * @param {Object} model Model.
 * @param {string} key   Key.
 * @return {Object|null} Look.
 */
export function lookByKey( model, key ) {
	return (
		( ( model && model.looks ) || [] ).find( ( l ) => l.key === key ) ||
		null
	);
}

/**
 * The label of a look ('' = the site's: "Site default").
 *
 * @param {Object} model Model.
 * @param {string} key   Key.
 * @return {string} Label.
 */
export function lookLabel( model, key ) {
	if ( ! key ) {
		const site = lookByKey( model, siteLook( model ) );
		return site
			? sprintf(
					/* translators: %s: the name of a look (a UI template), e.g. "Rooster One". */
					__( 'Site default (%s)', 'rooster-lms' ),
					site.label
			  )
			: __( 'Site default', 'rooster-lms' );
	}
	const look = lookByKey( model, key );
	return look ? look.label : key;
}

/**
 * The site's look key when the payload tells it (optional `site_look`), else the first registered ("rooster-one").
 *
 * @param {Object} model Model.
 * @return {string} Key.
 */
export function siteLook( model ) {
	if ( model && model.siteLook ) {
		return model.siteLook;
	}
	const looks = ( model && model.looks ) || [];
	const one = looks.find( ( l ) => 'rooster-one' === l.key );
	return one ? one.key : ( looks[ 0 ] && looks[ 0 ].key ) || '';
}

/**
 * The words of the flags (FLAGS), in the panels' order.
 *
 * @return {Array<{bit: number, label: string, help: string}>} Flags.
 */
export function flagRows() {
	return [
		{
			bit: FLAGS.MEMBERS,
			label: __( 'Members', 'rooster-lms' ),
			help: __( 'People can be placed here.', 'rooster-lms' ),
		},
		{
			bit: FLAGS.MANAGERS,
			label: __( 'Managers', 'rooster-lms' ),
			help: __(
				'People can manage it and the units below it.',
				'rooster-lms'
			),
		},
		{
			bit: FLAGS.WALLET,
			label: __( 'Seat pool', 'rooster-lms' ),
			help: __( 'It can have its own limit of learners.', 'rooster-lms' ),
		},
		{
			bit: FLAGS.CATALOGUE,
			label: __( 'Courses', 'rooster-lms' ),
			help: __( 'Courses can be offered to its people.', 'rooster-lms' ),
		},
	];
}

/**
 * Whether the adapter has a capability (api.has() when the app gives it).
 *
 * @param {Object} api        BuilderApi.
 * @param {string} capability CAPABILITIES.
 * @return {boolean} Whether.
 */
export function can( api, capability ) {
	if ( ! api ) {
		return false;
	}
	if ( 'function' === typeof api.has ) {
		return !! api.has( capability );
	}
	return hasCapability( api.adapter, capability );
}

/**
 * The organisation ID of the builder.
 *
 * @param {Object} api BuilderApi.
 * @return {number} ID (0 in template mode).
 */
export function orgIdOf( api ) {
	const model = modelOf( api );
	return (
		Number( api && api.boot && api.boot.orgId ) ||
		Number( model.org && model.org.id ) ||
		0
	);
}

/**
 * A query string from an object (empty values dropped).
 *
 * @param {string} path Path.
 * @param {Object} args Arguments.
 * @return {string} Path with the query.
 */
export function withQuery( path, args ) {
	const parts = Object.keys( args || {} )
		.filter(
			( key ) =>
				undefined !== args[ key ] &&
				null !== args[ key ] &&
				'' !== args[ key ]
		)
		.map(
			( key ) =>
				encodeURIComponent( key ) +
				'=' +
				encodeURIComponent( String( args[ key ] ) )
		);
	return parts.length
		? path + ( path.includes( '?' ) ? '&' : '?' ) + parts.join( '&' )
		: path;
}

/**
 * One REST call of the plugin's namespace through core's wp.apiFetch (the `wp-api-fetch` dependency of
 * Admin\Builder::DEPS: its nonce middleware and nonce refresh). Read at call time, not imported, so the modules that
 * slots.js pulls in load without the package (it is an external, not in node_modules).
 *
 * @param {string} path   Path below rooster-lms/v1/.
 * @param {Object} [opts] {method, data, parse}.
 * @return {Promise<*>} Answer.
 */
export function rest( path, opts = {} ) {
	const apiFetch =
		'undefined' !== typeof window && window.wp && window.wp.apiFetch;
	if ( 'function' !== typeof apiFetch ) {
		return Promise.reject(
			new Error( __( 'The builder is not ready yet.', 'rooster-lms' ) )
		);
	}
	return apiFetch( {
		path: NS + path.replace( /^\//, '' ),
		method: opts.method || 'GET',
		data: opts.data,
		parse: false !== opts.parse,
	} );
}

/**
 * A REST refusal for people: the server's translated message, else a generic sentence.
 *
 * @param {*}      error    The rejection (WP_Error JSON, a StepError or an Error).
 * @param {string} fallback Fallback.
 * @return {string} Message.
 */
export function errorText( error, fallback ) {
	if ( error && 'string' === typeof error.message && error.message ) {
		return error.message;
	}
	return (
		fallback || __( 'That did not work. Please try again.', 'rooster-lms' )
	);
}

/**
 * Sends one user step (one request, one Undo step) through the app's queue. Resolves with the ApplyResult; rejects
 * with the refusal (the queue has reverted the model; the caller shows the reason where the person acted).
 *
 * @param {Object} api  BuilderApi.
 * @param {Object} step Step ({label, ops, announce?, optimistic?, coalesce?}).
 * @return {Promise<Object>} ApplyResult.
 */
export function applyStep( api, step ) {
	if ( ! api || 'function' !== typeof api.apply ) {
		return Promise.reject(
			new Error( __( 'The builder is not ready yet.', 'rooster-lms' ) )
		);
	}
	return Promise.resolve( api.apply( step ) );
}

/**
 * An optimistic patch of one unit's fields (Step.optimistic).
 *
 * @param {number|string} id    Unit ID.
 * @param {Object}        patch Fields.
 * @return {function(Object): Object} Model → model.
 */
export function patchUnit( id, patch ) {
	return ( model ) => ( {
		...model,
		units: unitsOf( model ).map( ( u ) =>
			sameId( u.id, id ) ? { ...u, ...patch } : u
		),
	} );
}

/**
 * An optimistic patch of the organisation node (Step.optimistic).
 *
 * @param {Object} patch Fields.
 * @return {function(Object): Object} Model → model.
 */
export function patchOrg( patch ) {
	return ( model ) => ( {
		...model,
		org: { ...( model.org || {} ), ...patch },
	} );
}

/**
 * Selects a node. Units and the organisation (its root unit) through api.select( [unit ID] ), which the tree also
 * shows; types and levels (not units) through api.selectNode( node ) when the app has it.
 *
 * @param {Object} api  BuilderApi.
 * @param {Object} node Node {kind, id, data}; for kind 'org' the id may be the root unit's.
 */
export function selectNode( api, node ) {
	if ( ! api || ! node ) {
		return;
	}
	const unitish = 'unit' === node.kind || 'org' === node.kind;
	if ( unitish && 'function' === typeof api.select ) {
		const root = 'org' === node.kind ? rootOf( modelOf( api ) ) : null;
		api.select( [ root ? root.id : node.id ] );
		return;
	}
	if ( 'function' === typeof api.selectNode ) {
		api.selectNode( node );
		return;
	}
	if ( 'function' === typeof api.select ) {
		api.select( [ node.kind + ':' + node.id ] );
	}
}

/**
 * Opens the app's node menu (§2.4) at a pointer or at the element (right-click, the Menu key, Shift+F10), when the app
 * offers api.openMenu( node, position ). Answers whether it did.
 *
 * @param {Object} api   BuilderApi.
 * @param {Object} node  Node.
 * @param {Event}  event The contextmenu or keydown event.
 * @return {boolean} Opened.
 */
export function openMenuFor( api, node, event ) {
	if ( ! api || 'function' !== typeof api.openMenu ) {
		return false;
	}
	const key = event.type === 'keydown';
	if (
		key &&
		! (
			'ContextMenu' === event.key ||
			( 'F10' === event.key && event.shiftKey )
		)
	) {
		return false;
	}
	event.preventDefault();
	const rect =
		event.currentTarget && event.currentTarget.getBoundingClientRect
			? event.currentTarget.getBoundingClientRect()
			: { left: 0, bottom: 0 };
	api.openMenu(
		node,
		key || ! event.clientX
			? { x: rect.left, y: rect.bottom }
			: { x: event.clientX, y: event.clientY }
	);
	return true;
}

/**
 * Opens a Details tab of a unit: selects it, then api.openPanel().
 *
 * @param {Object}        api BuilderApi.
 * @param {number|string} id  Unit ID.
 * @param {string}        tab Panel id.
 */
export function openUnitTab( api, id, tab ) {
	const model = modelOf( api );
	const unit = unitById( model, id );
	if ( unit ) {
		selectNode( api, {
			kind: 0 === Number( unit.depth ) ? 'org' : 'unit',
			id: unit.id,
			data: unit,
		} );
	}
	if ( api && 'function' === typeof api.openPanel ) {
		api.openPanel( tab );
	}
}

/**
 * Says something through the app's live region (wp.a11y.speak), when it has one.
 *
 * @param {Object} api        BuilderApi.
 * @param {string} message    Message.
 * @param {string} [priority] polite | assertive.
 */
export function say( api, message, priority ) {
	if ( api && 'function' === typeof api.announce && message ) {
		api.announce( message, priority || 'polite' );
	}
}

/**
 * SB-FIX UX-6: runs a node's menu item that has a keyboard shortcut (Delete: Archive…, Remove type…, Pro's Remove
 * section) when it is enabled; else says why — the item's disabled reason, or `fallback` — politely and as a toast,
 * so a key never does nothing silently.
 *
 * @param {Object}        api        BuilderApi.
 * @param {Array<Object>} items      The node's cleaned menu items (contract menuItems()).
 * @param {string}        shortcut   The key's name in the items ('Delete').
 * @param {string}        [fallback] What to say when no item has the shortcut.
 * @return {boolean} Whether an item ran.
 */
export function runShortcut( api, items, shortcut, fallback = '' ) {
	const item = ( items || [] ).find( ( i ) => shortcut === i.shortcut );
	if ( item && ! item.disabled && 'function' === typeof item.run ) {
		item.run();
		return true;
	}
	const why = ( item && item.description ) || fallback;
	if ( why ) {
		say( api, why );
		if ( api && 'function' === typeof api.toast ) {
			api.toast( why, { tone: 'info' } );
		}
	}
	return false;
}

/**
 * The display names of the managers of a unit ("Maria P., Nikos K. +2").
 *
 * @param {Array<Object>} managers Manager rows.
 * @param {number}        [max]    Most names.
 * @return {string} Text.
 */
export function managerNames( managers, max = 3 ) {
	const list = ( managers || [] ).map( ( m ) => m.display ).filter( Boolean );
	if ( list.length <= max ) {
		return list.join( ', ' );
	}
	return sprintf(
		/* translators: 1: names, comma separated; 2: how many more. */
		__( '%1$s +%2$d', 'rooster-lms' ),
		list.slice( 0, max ).join( ', ' ),
		list.length - max
	);
}

/**
 * A number in the editing language's format.
 *
 * @param {number} value Value.
 * @return {string} Text.
 */
export function num( value ) {
	try {
		return new Intl.NumberFormat(
			( document.documentElement && document.documentElement.lang ) ||
				undefined
		).format( Number( value ) || 0 );
	} catch ( e ) {
		return String( Number( value ) || 0 );
	}
}

/**
 * A link of the boot (`links.members`, …) with arguments, or ''.
 *
 * @param {Object} api  BuilderApi.
 * @param {string} name Link name.
 * @param {Object} args Query arguments.
 * @return {string} URL.
 */
export function linkOf( api, name, args ) {
	const links = ( api && api.boot && api.boot.links ) || {};
	const url = 'string' === typeof links[ name ] ? links[ name ] : '';
	return url ? withQuery( url, args || {} ) : '';
}

/**
 * The editing language when it differs from the default one, else '' (names are then written as translations,
 * I18N-NAMES; the payload's names are already in the editing language).
 *
 * @param {Object} model Model.
 * @return {string} Language code.
 */
export function textLang( model ) {
	return model && model.editingLang && model.editingLang !== model.defaultLang
		? model.editingLang
		: '';
}

/**
 * A short random ID for tmp references and element IDs.
 *
 * @param {string} prefix Prefix.
 * @return {string} ID.
 */
export function uid( prefix ) {
	uid.n = ( uid.n || 0 ) + 1;
	return (
		prefix +
		uid.n.toString( 36 ) +
		Math.random().toString( 36 ).slice( 2, 6 )
	);
}

/**
 * A text of a template body in a language: a string, or {lang: text} (English, then the first, as fallbacks).
 *
 * @param {*}      value Value.
 * @param {string} lang  Language.
 * @return {string} Text.
 */
export function textOf( value, lang ) {
	if ( 'string' === typeof value ) {
		return value;
	}
	if ( value && 'object' === typeof value ) {
		const code = String( lang || '' ).split( /[-_]/ )[ 0 ];
		return String(
			value[ lang ] ||
				value[ code ] ||
				value.en ||
				Object.values( value ).find( Boolean ) ||
				''
		);
	}
	return '';
}

/**
 * The words of a template kind (Pro's: library, customised, custom / saved / imported).
 *
 * @param {string} kind Kind.
 * @return {string} Label.
 */
export function kindLabel( kind ) {
	// SB-FIX UX-12: context-tagged, so the languages tell a site's own template from a customised library one
	// (EL «Του ιστότοπου» / «Τροποποιημένο»; the generic "Custom" of other screens stays theirs).
	if ( 'customised' === kind ) {
		return _x( 'Customised', 'structure template kind', 'rooster-lms' );
	}
	if (
		'library' === kind ||
		'builtin' === kind ||
		'' === String( kind || '' )
	) {
		return _x( 'Library', 'structure template kind', 'rooster-lms' );
	}
	return _x( 'Custom', 'structure template kind', 'rooster-lms' );
}

/**
 * Whether a string looks like an e-mail address.
 *
 * @param {string} value Text.
 * @return {boolean} Whether.
 */
export function isEmail( value ) {
	return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( String( value || '' ).trim() );
}
