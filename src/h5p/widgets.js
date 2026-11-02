/**
 * Interactive widgets for native questions (QT S7; QT-PLAN §5 W1–W2): the browser side of H5P\QuestionWidgets.
 *
 * Runs after the vendored core (a classic script in the footer, registered by H5P\Player). Each native question the
 * server rendered through a content type carries its spec in `data-rl-widget` ({id, widget, library, params, map})
 * and its native fields, hidden, inside `.rooster-lms-quiz__widget-fields`. This script registers the spec with
 * `H5PIntegration.contents` (so the core's own init, or ours for a question the router brought later, renders it in
 * the page), seeds the widget with the stored answer (the hidden fields; the localStorage draft of the attempt when
 * it has one) and, on every interaction and before a submit, reads the widget's xAPI response and writes it into the
 * hidden fields in the native shape: the quiz store posts them as it always did. The pure helpers mirror
 * H5P\Responses::to_native() and are unit-tested (widgets.test.js).
 */

import { guardFocus } from './focus-guard';
import { lazyStart, isHeld, STARTED } from './lazy-start';

const SELECTOR = '[data-rl-widget]';
const FIELDS = '.rooster-lms-quiz__widget-fields';
const STORE = '[data-wp-interactive="rooster-lms/quiz"]';
const SEPARATOR = '[,]';
const DRAFT_PREFIX = 'rooster-lms-quiz:';

/**
 * The parts of an xAPI list response ('' kept, so positions hold).
 *
 * @param {string} response Response.
 * @return {string[]} Parts.
 */
export function splitResponse( response ) {
	const text = String(
		response === undefined || response === null ? '' : response
	);
	return text === '' ? [] : text.split( SEPARATOR );
}

/**
 * The native response of a widget's xAPI response through its map (H5P\Responses::to_native()): {o: uuid},
 * {o: [uuids]} or {g: {gap: text}}; null for no answer.
 *
 * @param {string} kind     choice | true-false | fill-in.
 * @param {string} response The response.
 * @param {Object} map      The map (options / gaps / multi).
 * @return {Object|null} Native response.
 */
export function parseResponse( kind, response, map ) {
	const options = Array.isArray( map && map.options ) ? map.options : [];
	if ( kind === 'choice' ) {
		const uuids = [];
		for ( const part of splitResponse( response ) ) {
			const id = part.trim();
			const uuid = /^\d{1,4}$/.test( id )
				? options[ Number( id ) ]
				: undefined;
			if ( uuid && ! uuids.includes( uuid ) ) {
				uuids.push( uuid );
			}
		}
		if ( uuids.length === 0 ) {
			return null;
		}
		return map.multi ? { o: uuids } : { o: uuids[ 0 ] };
	}
	if ( kind === 'true-false' ) {
		const value = String( response || '' )
			.trim()
			.toLowerCase();
		let uuid;
		if ( value === 'true' ) {
			uuid = options[ 0 ];
		} else if ( value === 'false' ) {
			uuid = options[ 1 ];
		}
		return uuid ? { o: uuid } : null;
	}
	if ( kind === 'sequencing' ) {
		// S8: the items in the learner's order, by their index in the parameters.
		const uuids = [];
		for ( const part of splitResponse( response ) ) {
			const id = part.trim();
			const uuid = /^\d{1,4}$/.test( id )
				? options[ Number( id ) ]
				: undefined;
			if ( uuid && ! uuids.includes( uuid ) ) {
				uuids.push( uuid );
			}
		}
		return uuids.length ? { o: uuids } : null;
	}
	if ( kind === 'matching' ) {
		// S8: `source[.]target` pairs (`target[.]source` when the map says swap: H5P.DragQuestion).
		const targets = Array.isArray( map && map.targets ) ? map.targets : [];
		const m = {};
		let any = false;
		for ( const part of splitResponse( response ) ) {
			const pair = part.split( '[.]' ).map( ( p ) => p.trim() );
			if ( pair.length !== 2 ) {
				continue;
			}
			const a = map.swap ? pair[ 1 ] : pair[ 0 ];
			const b = map.swap ? pair[ 0 ] : pair[ 1 ];
			const left = /^\d{1,4}$/.test( a )
				? options[ Number( a ) ]
				: undefined;
			const right = /^\d{1,4}$/.test( b )
				? targets[ Number( b ) ]
				: undefined;
			if ( left && right ) {
				m[ left ] = right;
				any = true;
			}
		}
		return any ? { m } : null;
	}
	if ( kind === 'fill-in' ) {
		const gaps = Array.isArray( map && map.gaps ) ? map.gaps : [];
		const g = {};
		let any = false;
		splitResponse( response ).forEach( ( text, i ) => {
			if ( gaps[ i ] && text.trim() !== '' ) {
				g[ gaps[ i ] ] = text;
				any = true;
			}
		} );
		return any ? { g } : null;
	}
	return null;
}

/**
 * The native response held by a widget's hidden fields (one question): {o}, {g} or null.
 *
 * @param {Array<{name: string, type: string, value: string, checked: boolean}>} fields Fields.
 * @param {Object}                                                               map    The map.
 * @return {Object|null} Native response.
 */
export function nativeOfFields( fields, map ) {
	if ( map.kind === 'sequencing' ) {
		const o = fields
			.filter( ( f ) => /\[o\]\[\]$/.test( f.name ) && f.value )
			.map( ( f ) => String( f.value ) );
		return o.length ? { o } : null;
	}
	if ( map.kind === 'matching' ) {
		const m = {};
		let any = false;
		for ( const field of fields ) {
			const mm = /\[m\]\[([^\]]+)\]$/.exec( field.name );
			if ( mm && String( field.value || '' ) !== '' ) {
				m[ mm[ 1 ] ] = String( field.value );
				any = true;
			}
		}
		return any ? { m } : null;
	}
	if ( map.kind === 'fill-in' ) {
		const g = {};
		let any = false;
		for ( const field of fields ) {
			const m = /\[g\]\[([^\]]+)\]$/.exec( field.name );
			if ( m && String( field.value || '' ).trim() !== '' ) {
				g[ m[ 1 ] ] = String( field.value );
				any = true;
			}
		}
		return any ? { g } : null;
	}
	const chosen = fields
		.filter( ( field ) => field.checked && field.value !== '' )
		.map( ( field ) => String( field.value ) );
	if ( chosen.length === 0 ) {
		return null;
	}
	return map.multi ? { o: chosen } : { o: chosen[ 0 ] };
}

/**
 * The content type's saved state (what the core hands it as previousState) for a native response, or null:
 * MultiChoice {answers: [indexes]}, TrueFalse {answer: 'true' | 'false'}, Blanks [texts], DragText
 * [{draggable, droppable}] (a draggable's initial index is its place in the map's word list), SortParagraphs
 * {order: [indexes]}, DragQuestion {answers: [per draggable: [{x, y, dz}]]} (the zone's place from the map).
 *
 * @param {string}      widget choice | truefalse | blanks | dragtext.
 * @param {Object|null} native The native response.
 * @param {Object}      map    The map.
 * @return {Object|Array|null} State.
 */
export function stateFor( widget, native, map ) {
	if ( ! native ) {
		return null;
	}
	const options = Array.isArray( map && map.options ) ? map.options : [];
	if ( widget === 'choice' ) {
		const chosen = Array.isArray( native.o ) ? native.o : [ native.o ];
		const answers = chosen
			.map( ( uuid ) => options.indexOf( uuid ) )
			.filter( ( i ) => i >= 0 );
		return answers.length ? { answers } : null;
	}
	if ( widget === 'sortparagraphs' ) {
		const chosen = Array.isArray( native.o ) ? native.o : [];
		const order = chosen
			.map( ( uuid ) => options.indexOf( uuid ) )
			.filter( ( i ) => i >= 0 );
		return options.length && order.length === options.length
			? { order }
			: null;
	}
	if ( widget === 'dragquestion' ) {
		const targets = Array.isArray( map && map.targets ) ? map.targets : [];
		const zones = Array.isArray( map && map.zones ) ? map.zones : [];
		const answers = [];
		let any = false;
		options.forEach( ( left, i ) => {
			const right = native.m ? native.m[ left ] : undefined;
			const dz = right ? targets.indexOf( right ) : -1;
			if ( dz >= 0 ) {
				const zone = zones[ dz ] || { x: 52, y: 0 };
				answers[ i ] = [ { x: zone.x, y: zone.y, dz } ];
				any = true;
			}
		} );
		return any ? { answers } : null;
	}
	if ( widget === 'truefalse' ) {
		const i = options.indexOf( native.o );
		if ( i === 0 ) {
			return { answer: 'true' };
		}
		return i === 1 ? { answer: 'false' } : null;
	}
	const gaps = Array.isArray( map && map.gaps ) ? map.gaps : [];
	const texts = gaps.map( ( uuid ) =>
		native.g && typeof native.g[ uuid ] === 'string' ? native.g[ uuid ] : ''
	);
	if ( ! texts.some( ( text ) => text !== '' ) ) {
		return null;
	}
	if ( widget === 'blanks' ) {
		return texts;
	}
	if ( widget === 'dragtext' ) {
		const words = Array.isArray( map.words ) ? map.words : [];
		const used = new Set();
		const state = [];
		texts.forEach( ( text, droppable ) => {
			if ( text === '' ) {
				return;
			}
			const draggable = words.findIndex(
				( word, i ) => word === text && ! used.has( i )
			);
			if ( draggable >= 0 ) {
				used.add( draggable );
				state.push( { draggable, droppable } );
			}
		} );
		return state.length ? state : null;
	}
	return null;
}

/**
 * Applies a draft's fields to a widget's hidden fields (the store's draft shape: radios and checkboxes as the list
 * of checked values by name, other fields as their value). Returns whether the draft knew any of them.
 *
 * @param {HTMLInputElement[]} inputs Hidden fields.
 * @param {Object|null}        draft  draft.fields.
 * @return {boolean} Whether anything was applied.
 */
export function applyDraft( inputs, draft ) {
	if ( ! draft || typeof draft !== 'object' ) {
		return false;
	}
	let any = false;
	for ( const input of inputs ) {
		const saved = draft[ input.name ];
		if ( saved === undefined ) {
			continue;
		}
		any = true;
		if ( input.type === 'radio' || input.type === 'checkbox' ) {
			input.checked =
				Array.isArray( saved ) &&
				saved.includes( String( input.value ) );
		} else {
			input.value = typeof saved === 'string' ? saved : '';
		}
	}
	return any;
}

/**
 * Writes a native response into a widget's hidden fields; returns whether any field changed.
 *
 * @param {HTMLInputElement[]} inputs Hidden fields.
 * @param {Object|null}        native The native response.
 * @return {boolean} Changed.
 */
export function writeFields( inputs, native ) {
	let changed = false;
	// S8: the ordering fields take the learner's order (the rest keep their place after it).
	const ordered = inputs.filter( ( input ) =>
		/\[o\]\[\]$/.test( input.name )
	);
	if ( ordered.length ) {
		const o = native && Array.isArray( native.o ) ? native.o : [];
		const current = ordered.map( ( input ) => String( input.value ) );
		const next = o
			.filter( ( uuid ) => current.includes( uuid ) )
			.concat( current.filter( ( uuid ) => ! o.includes( uuid ) ) );
		ordered.forEach( ( input, i ) => {
			if ( input.value !== next[ i ] ) {
				input.value = next[ i ];
				changed = true;
			}
		} );
	}
	for ( const input of inputs ) {
		if ( /\[o\]\[\]$/.test( input.name ) ) {
			continue;
		}
		if ( input.type === 'radio' || input.type === 'checkbox' ) {
			let chosen = [];
			if ( native && Array.isArray( native.o ) ) {
				chosen = native.o;
			} else if ( native && native.o ) {
				chosen = [ native.o ];
			}
			const checked = chosen.includes( String( input.value ) );
			if ( input.checked !== checked ) {
				input.checked = checked;
				changed = true;
			}
			continue;
		}
		const pair = /\[m\]\[([^\]]+)\]$/.exec( input.name );
		if ( pair ) {
			// S8: a matching field takes the target chosen for its item.
			const target =
				native && native.m && typeof native.m[ pair[ 1 ] ] === 'string'
					? native.m[ pair[ 1 ] ]
					: '';
			if ( input.value !== target ) {
				input.value = target;
				changed = true;
			}
			continue;
		}
		const m = /\[g\]\[([^\]]+)\]$/.exec( input.name );
		const value =
			m && native && native.g && typeof native.g[ m[ 1 ] ] === 'string'
				? native.g[ m[ 1 ] ]
				: '';
		if ( input.value !== value ) {
			input.value = value;
			changed = true;
		}
	}
	return changed;
}

( function () {
	if ( typeof document === 'undefined' ) {
		return;
	}
	guardFocus( window ); // Census 3: H5P content takes no focus before the visitor acts (focus-guard.js).
	lazyStart( window ); // Each question starts as it nears the view (lazy-start.js).
	const integration = window.H5PIntegration;
	if ( ! integration ) {
		return;
	}
	integration.contents = integration.contents || {};

	/**
	 * Whether an element sits inside a widget (a content type's own control).
	 *
	 * @param {Element|null} el Element.
	 * @return {boolean} Whether it does.
	 */
	function fromWidget( el ) {
		return !! ( el && el.closest && el.closest( SELECTOR ) );
	}

	/**
	 * The content type's buttons without a type become plain buttons: inside our form they would submit it.
	 *
	 * @param {Element} root Root.
	 */
	function quietButtons( root ) {
		const list = root.matches && root.matches( 'button' ) ? [ root ] : [];
		root.querySelectorAll( 'button' ).forEach( ( b ) => list.push( b ) );
		list.forEach( ( button ) => {
			if ( ! button.getAttribute( 'type' ) ) {
				button.setAttribute( 'type', 'button' );
			}
		} );
	}

	/**
	 * The spec of a widget node, or null.
	 *
	 * @param {Element} node Node.
	 * @return {Object|null} Spec.
	 */
	function specOf( node ) {
		try {
			const spec = JSON.parse( node.getAttribute( 'data-rl-widget' ) );
			return spec && spec.id && spec.library && spec.map ? spec : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * The hidden native fields of a widget.
	 *
	 * @param {Element} node Node.
	 * @return {HTMLInputElement[]} Inputs.
	 */
	function inputsOf( node ) {
		const holder = node.querySelector( FIELDS );
		return holder ? Array.from( holder.querySelectorAll( 'input' ) ) : [];
	}

	/**
	 * The attempt's draft (the quiz store's localStorage entry), or null.
	 *
	 * @param {Element} node Node.
	 * @return {Object|null} draft.fields.
	 */
	function draftOf( node ) {
		const root = node.closest( STORE );
		if ( ! root ) {
			return null;
		}
		try {
			const context = JSON.parse(
				root.getAttribute( 'data-wp-context' ) || '{}'
			);
			if ( ! context.token ) {
				return null;
			}
			const raw = window.localStorage.getItem(
				DRAFT_PREFIX + context.token
			);
			const draft = raw ? JSON.parse( raw ) : null;
			return draft && draft.fields ? draft.fields : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * Registers a widget's content entry (once): its parameters and the saved state from the fields and the draft.
	 *
	 * @param {Element} node Node.
	 */
	function register( node ) {
		const spec = specOf( node );
		// A node already set up keeps its entry; a fresh node for the same question (the Designer's preview opened
		// again after an edit) registers its own parameters.
		if (
			! spec ||
			( integration.contents[ 'cid-' + spec.id ] && node.dataset.rlBound )
		) {
			return;
		}
		const inputs = inputsOf( node );
		applyDraft( inputs, draftOf( node ) );
		const state = stateFor(
			spec.widget,
			nativeOfFields( inputs, spec.map ),
			spec.map
		);
		integration.contents[ 'cid-' + spec.id ] = {
			library: spec.library,
			jsonContent: JSON.stringify( spec.params || {} ),
			fullScreen: 0,
			exportUrl: '',
			embedCode: '',
			resizeCode: '',
			title: '',
			displayOptions: {
				frame: false,
				export: false,
				embed: false,
				copyright: false,
				icon: false,
				copy: false,
			},
			contentUserData: [
				{ state: state === null ? false : JSON.stringify( state ) },
			],
			metadata: { title: '' },
			url: '',
		};
	}

	/**
	 * The running instance of a widget (the last one made for its id).
	 *
	 * @param {string} id Content id.
	 * @return {Object|null} Instance.
	 */
	function instanceOf( id ) {
		const list = ( window.H5P && window.H5P.instances ) || [];
		for ( let i = list.length - 1; i >= 0; i-- ) {
			if ( String( list[ i ].contentId ) === String( id ) ) {
				return list[ i ];
			}
		}
		return null;
	}

	/**
	 * Reads the widget's response and writes the native fields; an 'input' event tells the store to save its draft.
	 *
	 * @param {Element} node     Node.
	 * @param {Object}  spec     Spec.
	 * @param {Object}  instance Instance.
	 */
	function sync( node, spec, instance ) {
		let response = '';
		try {
			const data = instance.getXAPIData();
			const result = data && data.statement && data.statement.result;
			response =
				result && result.response ? String( result.response ) : '';
		} catch ( e ) {
			return;
		}
		const changed = writeFields(
			inputsOf( node ),
			parseResponse( spec.map.kind, response, spec.map )
		);
		if ( changed ) {
			node.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}
	}

	/**
	 * Renders a widget that is not rendered yet and binds its events.
	 *
	 * @param {Element} node Node.
	 */
	function bind( node ) {
		const spec = specOf( node );
		const content = node.querySelector( '.h5p-content' );
		if ( ! spec || ! content || ! window.H5P || ! window.H5P.init ) {
			return;
		}
		register( node );
		// A theme that delays classic scripts (Rooster Zero, C7 rule 14) can run the core's own start-up before this
		// script registered the question: the core marks the node initialised, finds no data and renders nothing.
		// Without an instance, the mark goes and the question starts again.
		if (
			content.classList.contains( 'h5p-initialized' ) &&
			! isHeld( content ) &&
			! instanceOf( spec.id )
		) {
			content.classList.remove( 'h5p-initialized' );
		}
		if ( ! content.classList.contains( 'h5p-initialized' ) ) {
			window.H5P.init( node );
		}
		if ( node.dataset.rlBound ) {
			return;
		}
		// A question held until it nears the view (lazy-start.js) binds when it starts; its fields keep the stored
		// answer until then.
		if ( isHeld( content ) ) {
			if ( ! node.dataset.rlHeld ) {
				node.dataset.rlHeld = '1';
				content.addEventListener( STARTED, () => bind( node ), {
					once: true,
				} );
			}
			return;
		}
		const instance = instanceOf( spec.id );
		if ( ! instance ) {
			return;
		}
		node.dataset.rlBound = '1';
		// Read again after a content type's animation (SortParagraphs swaps its items after the click).
		const later = () => {
			window.setTimeout( () => sync( node, spec, instance ), 30 );
			window.setTimeout( () => sync( node, spec, instance ), 450 );
		};
		if ( typeof instance.on === 'function' ) {
			instance.on( 'xAPI', later );
		}
		[ 'change', 'input', 'pointerup', 'keyup', 'touchend' ].forEach(
			( type ) => content.addEventListener( type, later )
		);
		node.rlSync = () => sync( node, spec, instance );
		quietButtons( node );
		// S8: the fields follow the widget's first state too (an ordering shows an order from the start).
		later();
	}

	/**
	 * Registers and binds every widget under a root.
	 *
	 * @param {Element|Document} root Root.
	 */
	function setup( root ) {
		root.querySelectorAll( SELECTOR ).forEach( bind );
	}

	// The widgets in the page now: their entries before the core's own init at DOM ready; the binding after it.
	// Item 18: deferred, this script runs before the document is parsed but after its "loading" state; the core
	// starts once it is (Player::start_code() sets H5P.rlParsed), with the libraries that come after this script.
	document.querySelectorAll( SELECTOR ).forEach( register );
	const ready = () => setup( document );
	if (
		document.readyState === 'loading' ||
		( window.H5P && window.H5P.preventInit && ! window.H5P.rlParsed )
	) {
		document.addEventListener( 'DOMContentLoaded', ready );
	} else {
		ready();
	}
	// One question at a time: the router renders each step without a reload. The widgets of nodes added later are
	// set up when they appear (the store's rooster-lms:question-shown event is taken too, when it reaches the document).
	if ( window.MutationObserver && document.body ) {
		let pending = false;
		const observer = new window.MutationObserver( ( mutations ) => {
			if ( pending ) {
				return;
			}
			for ( const mutation of mutations ) {
				for ( const node of mutation.addedNodes ) {
					if ( node.nodeType === 1 && fromWidget( node ) ) {
						quietButtons( node );
					}
					if (
						node.nodeType === 1 &&
						( node.matches( SELECTOR ) ||
							node.querySelector( SELECTOR ) )
					) {
						pending = true;
						window.requestAnimationFrame( () => {
							pending = false;
							setup( document );
						} );
						return;
					}
				}
			}
		} );
		observer.observe( document.body, { childList: true, subtree: true } );
	}
	document.addEventListener( 'rooster-lms:question-shown', ( event ) => {
		const target =
			event.target && event.target.querySelectorAll
				? event.target
				: document;
		setup( target );
	} );
	// The fields are final before the store reads them (its submit handler runs after this capture listener). A
	// content type's own button inside the quiz form (SortParagraphs' Up / Down, a dialog's OK) never submits it: the
	// event stops here, before the form's handlers.
	document.addEventListener(
		'submit',
		( event ) => {
			const form = event.target;
			if ( ! form || ! form.querySelectorAll ) {
				return;
			}
			if ( fromWidget( event.submitter ) ) {
				event.preventDefault();
				event.stopPropagation();
				return;
			}
			form.querySelectorAll( SELECTOR ).forEach( ( node ) => {
				if ( typeof node.rlSync === 'function' ) {
					node.rlSync();
				}
			} );
		},
		true
	);
	window.roosterLmsH5PWidgets = { setup, parseResponse, stateFor };
} )();
