/**
 * "Tell earlier learners" (S1f, S1-D13): the course editor's box and the live lesson's trainer panel. Plain script, no
 * build step.
 *
 * Each [data-rl-tell] element holds {rest, nonce, unit, anchor, i18n}. When it opens (or at once when the page's hash
 * is its anchor: "Add next lesson" lands there), it posts R109 with mode=preview: the count after consent, the
 * audience courses and the default wording per language. The author edits the subject and text per language (kept in
 * memory while switching languages); "Send now" asks for confirmation and posts mode=send with every language's text.
 * Add-on fields ([data-rl-tell-option], Rooster LMS Pro's segments and "Send at") go into the options and recount.
 */
( function () {
	'use strict';

	function format( text, value ) {
		return String( text ).replace( '%s', String( value ) );
	}

	function post( cfg, body ) {
		return window
			.fetch( cfg.rest, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce,
				},
				body: JSON.stringify( body ),
			} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					if ( ! response.ok ) {
						throw new Error(
							( data && data.message ) || cfg.i18n.failed
						);
					}
					return data;
				} );
			} );
	}

	function setup( root ) {
		if ( root.getAttribute( 'data-rl-tell-ready' ) ) {
			return;
		}
		root.setAttribute( 'data-rl-tell-ready', '1' );
		let cfg;
		try {
			cfg = JSON.parse( root.getAttribute( 'data-rl-tell' ) );
		} catch ( e ) {
			return;
		}
		const count = root.querySelector( '[data-rl-tell-count]' );
		const langWrap = root.querySelector( '[data-rl-tell-langs]' );
		const langSelect = root.querySelector( '[data-rl-tell-lang]' );
		const subject = root.querySelector( '[data-rl-tell-subject]' );
		const body = root.querySelector( '[data-rl-tell-body]' );
		const send = root.querySelector( '[data-rl-tell-send]' );
		const msg = root.querySelector( '[data-rl-tell-msg]' );
		const texts = {};
		let current = '';
		let people = 0;
		let loaded = false;

		function keep() {
			if ( current ) {
				texts[ current ] = {
					subject: subject.value,
					body: body.value,
				};
			}
		}

		function show( lang ) {
			keep();
			current = lang;
			subject.value = texts[ lang ] ? texts[ lang ].subject : '';
			body.value = texts[ lang ] ? texts[ lang ].body : '';
		}

		// The add-ons' fields ([data-rl-tell-option="name"] or "group.key"): R109's options; a date is sent as UTC.
		function options() {
			const out = {};
			Array.prototype.forEach.call(
				root.querySelectorAll( '[data-rl-tell-option]' ),
				function ( field ) {
					let value = field.value;
					if ( field.type === 'checkbox' ) {
						if ( ! field.checked ) {
							return;
						}
						value = true;
					} else if ( ! value ) {
						return;
					}
					if ( field.type === 'datetime-local' ) {
						const date = new Date( value );
						if ( isNaN( date.getTime() ) ) {
							return;
						}
						value = date
							.toISOString()
							.slice( 0, 19 )
							.replace( 'T', ' ' );
					}
					const name = field.getAttribute( 'data-rl-tell-option' );
					const parts = name.split( '.' );
					if ( parts.length === 2 ) {
						out[ parts[ 0 ] ] = out[ parts[ 0 ] ] || {};
						out[ parts[ 0 ] ][ parts[ 1 ] ] = value;
					} else {
						out[ name ] = value;
					}
				}
			);
			return out;
		}

		function counted( data ) {
			people = data.count || 0;
			let text = people > 0 ? data.message : cfg.i18n.none;
			if ( data.courses && data.courses.length ) {
				text +=
					' ' +
					cfg.i18n.from +
					' ' +
					data.courses
						.map( function ( c ) {
							return c.title;
						} )
						.join( ', ' );
			}
			count.textContent = text;
			send.disabled = people <= 0;
		}

		function recount() {
			if ( ! loaded ) {
				return;
			}
			count.textContent = cfg.i18n.loading;
			post( cfg, { mode: 'preview', unit: cfg.unit, options: options() } )
				.then( counted )
				.catch( function ( e ) {
					count.textContent = e.message;
				} );
		}

		function load() {
			if ( loaded ) {
				return;
			}
			loaded = true;
			count.textContent = cfg.i18n.loading;
			post( cfg, { mode: 'preview', unit: cfg.unit, options: options() } )
				.then( function ( data ) {
					counted( data );
					( data.languages || [] ).forEach( function ( lang ) {
						texts[ lang ] = data.defaults[ lang ];
						const option = document.createElement( 'option' );
						option.value = lang;
						option.textContent =
							( data.language_names &&
								data.language_names[ lang ] ) ||
							lang;
						langSelect.appendChild( option );
					} );
					langWrap.hidden = ( data.languages || [] ).length < 2;
					if ( data.languages && data.languages.length ) {
						current = '';
						show( data.languages[ 0 ] );
					}
				} )
				.catch( function ( e ) {
					count.textContent = e.message;
					loaded = false;
				} );
		}

		langSelect.addEventListener( 'change', function () {
			show( langSelect.value );
		} );

		Array.prototype.forEach.call(
			root.querySelectorAll( '[data-rl-tell-option]' ),
			function ( field ) {
				field.addEventListener( 'change', recount );
			}
		);

		function go() {
			send.disabled = true;
			msg.textContent = '';
			post( cfg, {
				mode: 'send',
				unit: cfg.unit,
				messages: texts,
				options: options(),
			} )
				.then( function ( data ) {
					msg.textContent = data.scheduled
						? format( cfg.i18n.scheduled, data.scheduled )
						: format( cfg.i18n.sent, data.count || 0 );
				} )
				.catch( function ( e ) {
					msg.textContent = e.message || cfg.i18n.failed;
					send.disabled = false;
				} );
		}

		send.addEventListener( 'click', function () {
			keep();
			// FB10: the site's dialog, with the number of people it reaches.
			window
				.roosterLmsAsk( {
					question: format( cfg.i18n.confirm, people ),
					confirm: send.textContent.trim(),
					cancel: cfg.i18n.dismiss,
				} )
				.then( function ( yes ) {
					if ( yes ) {
						go();
					}
				} );
		} );

		root.addEventListener( 'toggle', function () {
			if ( root.open ) {
				load();
			}
		} );
		if ( window.location.hash === '#' + cfg.anchor ) {
			root.open = true;
			load();
		}
	}

	function init() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rl-tell]' ),
			setup
		);
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
