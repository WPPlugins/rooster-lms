/**
 * The Rooster H5P player's listener (QT S3; H5P-PLAN §2.5; Pro XAPI-DECISIONS XD-33, XD-34).
 *
 * Runs after the vendored core (a classic script in the footer, registered by H5P\Player). H5P content types emit
 * xAPI-shaped events on H5P.externalDispatcher; nothing here is a statement. Each kept event is reduced to a FACT
 * ({id, verb, content_id, sub_content_id, score, completion, success, duration_sec, response, interaction_type,
 * correct_responses, choices, timestamp}), queued and posted in batches (≤ 50, after 5 s, at once on a completing
 * verb, and on pagehide / hidden by a keep-alive fetch) to the unit's results route with the signed player token the
 * page carries in H5PIntegration.rooster.contents['cid-N']. Ids are minted here once (XD-03) and re-sent until the
 * server lists them as accepted or rejected. Kept verbs: top-level attempted / answered / completed / passed / failed
 * and sub-content answered; everything else is dropped at the source (XD-34).
 */

import { verifyResponse } from './verify-response';
import { watch as watchAria } from './aria';
import { guardFocus } from './focus-guard';
import { lazyStart } from './lazy-start';
import { layerSheets } from './layered-sheets';
import { watchStages } from './stage';

const KEPT = [ 'attempted', 'answered', 'completed', 'passed', 'failed' ];
const BATCH = 50;
const QUEUE_MAX = 200;
const DELAY_MS = 5000;
const EXT_CONTENT = 'http://h5p.org/x-api/h5p-local-content-id';
const EXT_SUB = 'http://h5p.org/x-api/h5p-subContentId';

/**
 * A v4 UUID.
 *
 * @return {string} UUID.
 */
function uuid() {
	if ( window.crypto && 'function' === typeof window.crypto.randomUUID ) {
		return window.crypto.randomUUID();
	}
	const bytes = new Uint8Array( 16 );
	if ( window.crypto && window.crypto.getRandomValues ) {
		window.crypto.getRandomValues( bytes );
	} else {
		for ( let i = 0; i < 16; i++ ) {
			bytes[ i ] = Math.floor( Math.random() * 256 );
		}
	}
	bytes[ 6 ] = ( bytes[ 6 ] % 16 ) + 64; // version 4
	bytes[ 8 ] = ( bytes[ 8 ] % 64 ) + 128; // variant 10xx
	const hex = Array.from( bytes, ( b ) =>
		b.toString( 16 ).padStart( 2, '0' )
	).join( '' );
	return `${ hex.slice( 0, 8 ) }-${ hex.slice( 8, 12 ) }-${ hex.slice(
		12,
		16
	) }-${ hex.slice( 16, 20 ) }-${ hex.slice( 20 ) }`;
}

/**
 * Seconds of an ISO 8601 duration (PT1H2M3.5S), rounded.
 *
 * @param {string} iso Duration.
 * @return {number} Seconds.
 */
export function durationSeconds( iso ) {
	const m =
		/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$/.exec(
			String( iso || '' )
		);
	if ( ! m ) {
		return 0;
	}
	return Math.round(
		Number( m[ 1 ] || 0 ) * 86400 +
			Number( m[ 2 ] || 0 ) * 3600 +
			Number( m[ 3 ] || 0 ) * 60 +
			Number( m[ 4 ] || 0 )
	);
}

/**
 * The fact of a statement, or null when the event is not kept.
 *
 * @param {Object} statement The event's statement.
 * @return {Object|null} Fact.
 */
export function reduce( statement ) {
	const verb =
		statement && statement.verb && statement.verb.id
			? String( statement.verb.id ).split( '/' ).pop()
			: '';
	if ( ! KEPT.includes( verb ) ) {
		return null;
	}
	const definition =
		( statement.object && statement.object.definition ) || {};
	const extensions = definition.extensions || {};
	const contentId = Number( extensions[ EXT_CONTENT ] || 0 );
	const sub = extensions[ EXT_SUB ] ? String( extensions[ EXT_SUB ] ) : '';
	if ( ! contentId ) {
		return null;
	}
	if ( sub && 'answered' !== verb ) {
		return null;
	}
	const result = statement.result || {};
	const score = result.score || {};
	const patterns = Array.isArray( definition.correctResponsesPattern )
		? definition.correctResponsesPattern.map( String )
		: [];
	const choices = Array.isArray( definition.choices )
		? definition.choices.map( ( c ) => ( {
				id: String( c.id ),
				description: c.description
					? String(
							c.description[ 'en-US' ] ||
								Object.values( c.description )[ 0 ] ||
								''
					  )
					: '',
		  } ) )
		: [];
	return {
		id: uuid(),
		verb,
		content_id: contentId,
		// H5P's sub-content id is a UUID string (QT S15: Pro builds one statement per question of a content).
		sub_content_id: sub,
		score: {
			raw: 'number' === typeof score.raw ? score.raw : null,
			max: 'number' === typeof score.max ? score.max : null,
			scaled: 'number' === typeof score.scaled ? score.scaled : null,
		},
		completion: !! result.completion,
		success: 'boolean' === typeof result.success ? result.success : null,
		duration_sec: durationSeconds( result.duration ),
		response: result.response ? String( result.response ) : '',
		interaction_type: definition.interactionType
			? String( definition.interactionType )
			: '',
		correct_responses: patterns,
		choices,
		timestamp: new Date().toISOString(),
	};
}

// QT S12: the verbs whose top-level fact answers an H5P quiz question.
const ANSWER_VERBS = [ 'answered', 'completed', 'passed', 'failed' ];

/**
 * QT S12: an H5P quiz question's answer, from the top-level fact of its content: what the hidden field
 * q[uuid][h] carries (H5P\QuestionAnswer::clean() bounds it; `state` is the content type's own state, kept for back
 * navigation and the review's Replay).
 *
 * @param {Object} fact  The fact (reduce()).
 * @param {string} state The content's state (JSON) or ''.
 * @return {Object} Answer.
 */
export function answerOf( fact, state ) {
	return {
		raw: fact.score.raw,
		max: fact.score.max,
		scaled: fact.score.scaled,
		success: fact.success,
		completion: true,
		response: fact.response,
		pattern: fact.correct_responses,
		type: fact.interaction_type,
		choices: fact.choices,
		statement_id: fact.id,
		duration: fact.duration_sec,
		state: 'string' === typeof state ? state : '',
	};
}

/**
 * QT S12: whether a fact answers a question bound to a field (top level, an answering verb).
 *
 * @param {Object|null} fact  The fact.
 * @param {Object|null} entry The content's entry.
 * @return {boolean} Whether.
 */
export function answersField( fact, entry ) {
	return !! (
		fact &&
		entry &&
		entry.field &&
		! fact.sub_content_id &&
		ANSWER_VERBS.includes( fact.verb )
	);
}

( function () {
	guardFocus( window ); // Census 3: H5P content takes no focus before the visitor acts (focus-guard.js).
	lazyStart( window ); // Each content starts as it nears the view (lazy-start.js).
	const integration = window.H5PIntegration;
	const config = integration && integration.rooster;
	if ( config ) {
		watchStages( window, config.stage || {} ); // Part D: the box's learned height goes once the content has drawn (stage.js).
	}
	if ( config && config.layered ) {
		layerSheets( window, config.layered ); // Part D: a library's run-time sheet in rooster.vendor (layered-sheets.js).
	}
	if ( config && config.rest && window.H5P && window.H5P.jQuery ) {
		// The core's saved-state requests (H5P.jQuery.ajax) authenticate with the REST nonce header, never with a
		// nonce in the address. H5P.jQuery is WordPress's jQuery (assets/h5p/h5p-wp-bridge.js), shared with the whole
		// page: the header goes only on requests to our REST routes, never on other scripts' requests.
		window.H5P.jQuery.ajaxPrefilter( ( options, original, jqXHR ) => {
			if ( String( options.url || '' ).startsWith( config.rest ) ) {
				jqXHR.setRequestHeader( 'X-WP-Nonce', config.nonce );
			}
		} );
	}
	if ( ! config || ! config.contents ) {
		return;
	}
	// PHP's empty array arrives as a list: the contents are keyed objects (QT S12 adds entries later).
	if ( Array.isArray( config.contents ) ) {
		config.contents = {};
	}
	if ( Array.isArray( integration.contents ) ) {
		integration.contents = {};
	}
	// QT S12: the core hands a content its saved state only while it autosaves (saveFreq); a quiz question and a
	// Replay keep theirs without saving (the answer field holds it), so their top-level runnable gets it here.
	if (
		window.H5P &&
		'function' === typeof window.H5P.newRunnable &&
		! window.H5P.rlKeepsState
	) {
		const original = window.H5P.newRunnable;
		window.H5P.newRunnable = function ( ...args ) {
			const [ library, contentId, , , extras ] = args;
			const entry = config.contents[ 'cid-' + contentId ];
			if (
				entry &&
				( 'question' === entry.mode || 'review' === entry.mode ) &&
				extras &&
				extras.standalone &&
				undefined === extras.previousState &&
				library &&
				library.userDatas &&
				library.userDatas.state
			) {
				extras.previousState = library.userDatas.state;
			}
			return original.apply( this, args );
		};
		window.H5P.rlKeepsState = true;
	}
	const queues = {}; // 'cid-N' => facts waiting
	const inFlight = new Set();
	let timer = null;

	function entryOf( contentId ) {
		return config.contents[ 'cid-' + contentId ];
	}

	function flush( keepalive ) {
		Object.keys( queues ).forEach( ( key ) => {
			const entry = config.contents[ key ];
			const batch = queues[ key ].splice( 0, BATCH );
			if ( keepalive ) {
				// A keepalive request may carry 64 KiB at most: send what fits, keep the rest queued.
				while (
					batch.length > 1 &&
					JSON.stringify( batch ).length > 60000
				) {
					queues[ key ].unshift( batch.pop() );
				}
			}
			if ( ! entry || ! batch.length || inFlight.has( key ) ) {
				if ( batch.length ) {
					queues[ key ].unshift( ...batch );
				}
				return;
			}
			inFlight.add( key );
			window
				.fetch( entry.url, {
					method: 'POST',
					credentials: 'same-origin',
					keepalive: !! keepalive,
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce,
					},
					body: JSON.stringify( {
						token: entry.token,
						item: entry.item,
						cycle: entry.cycle,
						facts: batch,
					} ),
				} )
				.then( ( response ) =>
					response.ok
						? response.json()
						: Promise.reject(
								new Error( String( response.status ) )
						  )
				)
				.then( ( answer ) => {
					inFlight.delete( key );
					const settled = new Set( [
						...( answer.accepted || [] ),
						...( answer.rejected || [] ).map( ( r ) => r.id ),
					] );
					const left = batch.filter(
						( fact ) => ! settled.has( fact.id )
					);
					if ( left.length ) {
						queues[ key ].unshift( ...left );
					}
					document.dispatchEvent(
						new window.CustomEvent( 'rooster-lms:h5p-result', {
							detail: {
								contentId: Number( key.slice( 4 ) ),
								answer,
								mode: entry.mode,
							},
						} )
					);
					if ( answer.completed ) {
						const node = document.querySelector(
							'[data-rooster-h5p="' + key.slice( 4 ) + '"]'
						);
						if ( node ) {
							node.setAttribute( 'data-completed', '1' );
						}
					}
				} )
				.catch( () => {
					inFlight.delete( key );
					queues[ key ].unshift( ...batch );
					if ( queues[ key ].length > QUEUE_MAX ) {
						queues[ key ].length = QUEUE_MAX;
					}
				} );
		} );
	}

	function schedule( now ) {
		if ( now ) {
			if ( timer ) {
				window.clearTimeout( timer );
				timer = null;
			}
			flush( false );
			return;
		}
		if ( ! timer ) {
			timer = window.setTimeout( () => {
				timer = null;
				flush( false );
			}, DELAY_MS );
		}
	}

	function listen() {
		if ( ! window.H5P || ! window.H5P.externalDispatcher ) {
			return false;
		}
		window.H5P.externalDispatcher.on( 'xAPI', ( event ) => {
			const statement = event && event.data && event.data.statement;
			const fact = reduce( statement );
			if ( ! fact ) {
				return;
			}
			const entry = entryOf( fact.content_id );
			if ( answersField( fact, entry ) ) {
				// QT S12: the content type has updated its state once the event is handled.
				window.setTimeout( () => {
					writeField(
						entry.field,
						JSON.stringify( questionAnswer( fact ) )
					);
				}, 0 );
			}
			if ( ! entry || ! entry.post || ! entry.token ) {
				return;
			}
			const key = 'cid-' + fact.content_id;
			queues[ key ] = queues[ key ] || [];
			queues[ key ].push( fact );
			schedule( ! fact.sub_content_id && 'attempted' !== fact.verb );
		} );
		return true;
	}

	if ( ! listen() ) {
		document.addEventListener( 'DOMContentLoaded', listen );
	}

	/**
	 * QT S12: a content's newest instance (the router may leave an older one behind; an iframe content lives in its
	 * frame), or null.
	 *
	 * @param {number} contentId Content.
	 * @return {Object|null} Instance.
	 */
	function instanceOf( contentId ) {
		const lists = [ ( window.H5P && window.H5P.instances ) || [] ];
		document.querySelectorAll( 'iframe.h5p-iframe' ).forEach( ( f ) => {
			try {
				if ( f.contentWindow && f.contentWindow.H5P ) {
					lists.push( f.contentWindow.H5P.instances || [] );
				}
			} catch ( e ) {
				// Another origin: no instance.
			}
		} );
		for ( const list of lists ) {
			for ( let i = list.length - 1; i >= 0; i-- ) {
				if (
					list[ i ] &&
					Number( list[ i ].contentId ) === Number( contentId )
				) {
					return list[ i ];
				}
			}
		}
		return null;
	}

	/**
	 * QT S12: the state of an instance (the content type's own JSON), '' for none.
	 *
	 * @param {Object|null} instance Instance.
	 * @return {string} JSON or ''.
	 */
	function stateOf( instance ) {
		if ( ! instance || 'function' !== typeof instance.getCurrentState ) {
			return '';
		}
		try {
			const state = instance.getCurrentState();
			return undefined === state || null === state
				? ''
				: JSON.stringify( state );
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * QT S12 + S13: a question's answer from its fact: the state for back navigation and the Replay, and the response
	 * the server verifies (verifyResponse(): the types whose statement carries none).
	 *
	 * @param {Object} fact The fact.
	 * @return {Object} Answer.
	 */
	function questionAnswer( fact ) {
		const instance = instanceOf( fact.content_id );
		const content =
			( integration.contents &&
				integration.contents[ 'cid-' + fact.content_id ] ) ||
			{};
		const answer = answerOf( fact, stateOf( instance ) );
		answer.response = verifyResponse(
			content.library || '',
			instance,
			answer.response
		);
		return answer;
	}

	/**
	 * QT S12: writes a question's answer into its hidden field, so the store's draft and required rule see it.
	 *
	 * @param {string} name  Field name.
	 * @param {string} value JSON.
	 */
	function writeField( name, value ) {
		Array.from( document.getElementsByName( name ) ).forEach( ( input ) => {
			input.value = value;
			input.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
			input.dispatchEvent(
				new window.Event( 'change', { bubbles: true } )
			);
		} );
	}

	/**
	 * QT S12: registers the inline entries of a root (a question the router rendered, a Replay) and returns their
	 * players. The step's own copy replaces the page's (it carries the state saved since).
	 *
	 * @param {Element|Document} root Root.
	 * @return {Element[]} Players.
	 */
	function registerEntries( root ) {
		const players = [];
		root.querySelectorAll( 'script.rooster-lms-h5p-entry' ).forEach(
			( node ) => {
				if ( node.rlDone ) {
					return;
				}
				node.rlDone = true;
				let data = null;
				try {
					data = JSON.parse( node.textContent || '' );
				} catch ( e ) {
					data = null;
				}
				if ( ! data || ! data.id || ! data.content || ! data.rooster ) {
					return;
				}
				const key = 'cid-' + Number( data.id );
				integration.contents[ key ] = data.content;
				config.contents[ key ] = data.rooster;
				integration.libraryDirectories = Object.assign(
					{},
					integration.libraryDirectories || {},
					data.directories || {}
				);
				if ( node.parentNode ) {
					players.push( node.parentNode );
				}
			}
		);
		return players;
	}

	/**
	 * QT S12: the content type's buttons without a type become plain buttons: inside the quiz form they would submit
	 * it.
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

	function inQuestion( node ) {
		return !! (
			node &&
			node.nodeType === 1 &&
			node.closest &&
			node.closest( '.rooster-lms-quiz__h5p' )
		);
	}

	// Rooster Zero brief item 18: the libraries' markup made valid for assistive technology (aria.js).
	watchAria( document );
	// The page's entries are in the integration already (the core starts them); later ones are started here.
	registerEntries( document );
	document
		.querySelectorAll( '.rooster-lms-quiz__h5p' )
		.forEach( ( node ) => quietButtons( node ) );
	if ( window.MutationObserver && document.body ) {
		new window.MutationObserver( ( mutations ) => {
			const started = [];
			for ( const mutation of mutations ) {
				for ( const node of mutation.addedNodes ) {
					if ( node.nodeType !== 1 ) {
						continue;
					}
					if (
						inQuestion( node ) ||
						node.querySelector( '.rooster-lms-quiz__h5p' )
					) {
						quietButtons( node );
					}
					registerEntries( node.parentNode || node ).forEach( ( p ) =>
						started.push( p )
					);
				}
			}
			if (
				started.length &&
				window.H5P &&
				'function' === typeof window.H5P.init
			) {
				started.forEach( ( player ) => {
					if ( player.isConnected ) {
						window.H5P.init( player );
					}
				} );
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}
	// A content's own button never submits the quiz form, nor does Enter in one of its text fields.
	document.addEventListener(
		'submit',
		( event ) => {
			if ( inQuestion( event.submitter ) ) {
				event.preventDefault();
				event.stopPropagation();
			}
		},
		true
	);
	document.addEventListener( 'keydown', ( event ) => {
		if (
			'Enter' === event.key &&
			inQuestion( event.target ) &&
			event.target.matches( 'input' )
		) {
			event.preventDefault();
		}
	} );
	// A Replay opened late is laid out at its size.
	document.addEventListener(
		'toggle',
		( event ) => {
			if (
				event.target &&
				event.target.matches &&
				event.target.matches( 'details.rooster-lms-review__replay' ) &&
				event.target.open
			) {
				window.dispatchEvent( new window.Event( 'resize' ) );
			}
		},
		true
	);
	document.addEventListener( 'visibilitychange', () => {
		if ( 'hidden' === document.visibilityState ) {
			flush( true );
		}
	} );
	window.addEventListener( 'pagehide', () => flush( true ) );
} )();
