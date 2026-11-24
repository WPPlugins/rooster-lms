/**
 * States and feedback (0.60.0, includes/States.php; UI-Final-Review FR1 to FR4, FR11, FR12; CONTRACT §8.4):
 *
 * - saved in place: a control with `data-ra-save` (or inside a container that has it) is sent at each change, says
 *   "Saved", and goes back to its last saved value and says why when the save is refused; `data-ra-undo` adds an Undo
 *   to the toast. The last saved value is the control's default (defaultChecked, defaultValue, defaultSelected), so
 *   what the server printed is where a refusal goes back to;
 * - a card's form (`form[data-ra-submit]`) is sent by its Save without a reload, marks its card "Unsaved" while a field
 *   differs from what was saved, and the page asks before it is left with unsaved changes or a save under way; a
 *   refusal that names fields shows the invalid state (each field's error, the summary, the focus on the first; 0.96.1:
 *   a field's closed folds opened first); 0.85.2:
 *   a long form's sticky footer (`[data-ra-dirty-footer]`) shows while it is Unsaved; a form a product's own script
 *   saves is tracked the same (`form[data-ra-dirty]`; a Discard resets it; settle( form ) after its own save);
 * - the head switch's confirmation before switching off (`data-ra-confirm-off`), "Turn on" (`data-ra-flips`), the rows
 *   and notices that follow a switch (`data-ra-master`, `data-ra-off-for`), a control that asks first
 *   (`data-ra-confirm`: the action goes on once confirmed; 0.63.1: `rooster-admin:confirm` on the control first, and a
 *   dialog's number (`data-ra-confirm-field`) checked while typed and carried with the action: a link's query argument,
 *   a form's hidden input, the event's detail; 0.84.1: the control's own consequence, `data-ra-confirm-say`, said in
 *   the dialog's place of that name);
 * - roosterAdmin.states: result( head, {count, after, facts} ) rewrites a result head; job( block, {state, value,
 *   label, result, after, facts, error, title} ) tells a job block where its job is (0.63.1: `value: null` is a
 *   progress nobody knows; its Stop shows while it runs); save(), submit(), errors(), clear(), sync(), ask().
 *
 * A product answers a save itself by listening for `rooster-admin:save` and calling `event.detail.respondWith( promise
 * )`; every save ends in `rooster-admin:saved` or `rooster-admin:save-failed` on what was saved.
 *
 * Loaded by the first builder a screen prints that needs it, after the chrome's script (roosterAdmin: toast,
 * announce, ui). Words: roosterAdminStatesL10n.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminStates ) {
		return;
	}
	const api = root.roosterAdmin || {};
	const data = root.roosterAdminChrome || {};
	const words = root.roosterAdminStatesL10n || {};
	const w = ( key ) => words[ key ] || key; // the words come with the script, in the site's language (States::words())
	const fill = ( text, value ) => String( text ).replace( '%s', String( value ) );
	const say = ( text ) => api.announce && api.announce( text );
	const toast = ( text, tone ) => ( api.toast ? api.toast( text, tone ) : null );
	const emit = ( el, name, detail ) => el.dispatchEvent( new root.CustomEvent( name, { bubbles: true, detail } ) );
	const text = ( el ) => ( el ? el.textContent.replace( /\s+/g, ' ' ).trim() : '' );
	const titleOf = ( card ) => text( card && card.querySelector( ':scope > .rooster-admin-card__head .rooster-admin-card__title' ) );
	const JOBS = [ 'not-run', 'idle', 'scheduled', 'running', 'done', 'partly', 'failed' ];

	/* ── A control's value: the current one, and its default (what was last saved) ── */
	const isBox = ( el ) => 'checkbox' === el.type || 'radio' === el.type;
	const isSelect = ( el ) => 'SELECT' === el.tagName;
	const groupOf = ( el ) => ( 'radio' === el.type && el.name ? Array.from( ( el.form || doc ).querySelectorAll( 'input[type="radio"]' ) ).filter( ( r ) => r.name === el.name ) : [ el ] );
	const firstDefault = ( el ) => Array.from( el.options ).find( ( o ) => o.defaultSelected ) || el.options[ 0 ] || null;
	const defaultOf = ( el ) => {
		if ( isBox( el ) ) {
			return el.defaultChecked;
		}
		if ( isSelect( el ) ) {
			return el.multiple ? Array.from( el.options, ( o ) => o.defaultSelected ) : ( firstDefault( el ) || {} ).value;
		}
		return el.defaultValue;
	};
	const currentOf = ( el ) => ( isBox( el ) ? el.checked : isSelect( el ) && el.multiple ? Array.from( el.options, ( o ) => o.selected ) : el.value );
	const same = ( a, b ) => ( Array.isArray( a ) ? a.join( '|' ) === b.join( '|' ) : a === b );
	const changed = ( el ) => ! same( currentOf( el ), defaultOf( el ) );
	const setCurrent = ( el, value ) => {
		if ( isBox( el ) ) {
			el.checked = !! value;
		} else if ( isSelect( el ) && el.multiple ) {
			Array.from( el.options ).forEach( ( o, i ) => ( o.selected = !! value[ i ] ) );
		} else {
			el.value = value;
		}
	};
	const commit = ( el ) => {
		if ( isBox( el ) ) {
			el.defaultChecked = el.checked;
		} else if ( isSelect( el ) ) {
			Array.from( el.options ).forEach( ( o ) => ( o.defaultSelected = o.selected ) );
		} else {
			el.defaultValue = el.value;
		}
	};
	const revert = ( el ) => groupOf( el ).forEach( ( c ) => setCurrent( c, defaultOf( c ) ) );

	/* ── What a save sends (CONTRACT §8.4) ── */
	const scopeOf = ( el ) => ( el.closest ? el.closest( '[data-ra-save]' ) : null );
	const controlsIn = ( scope ) => ( scope.matches( 'input, select, textarea' ) ? [ scope ] : Array.from( scope.querySelectorAll( 'input:not([type="hidden"]), select, textarea' ) ) );
	// A table's Columns chooser (R4, `[data-ra-columns]`) saves itself: its boxes are never the card's unsaved fields.
	const fieldsOf = ( form ) => Array.from( form.elements ).filter( ( el ) => el.name && /^(INPUT|SELECT|TEXTAREA)$/.test( el.tagName ) && 'hidden' !== el.type && ! el.disabled && ! scopeOf( el ) && ! el.closest( '[data-ra-columns]' ) );
	function extra( body, el, scope ) {
		const holder = el.closest( '[data-ra-save-data]' ) || ( scope && scope.closest( '[data-ra-save-data]' ) );
		try {
			Object.entries( holder ? JSON.parse( holder.getAttribute( 'data-ra-save-data' ) ) || {} : {} ).forEach( ( [ k, v ] ) => body.append( k, String( v ) ) );
		} catch ( e ) {}
		const card = el.closest( '.rooster-admin-card' );
		if ( card && card.id ) {
			body.append( '_ra_card', card.id );
		}
		const key = el.closest( '[data-ra-save-key]' );
		if ( key ) {
			body.append( '_ra_key', key.getAttribute( 'data-ra-save-key' ) );
		}
		return body;
	}
	function payloadOf( el, scope ) {
		const body = new root.URLSearchParams();
		const name = el.name || el.getAttribute( 'data-ra-save-key' ) || 'value';
		if ( 'checkbox' === el.type ) {
			body.append( name, el.checked ? el.value || '1' : '0' );
		} else if ( 'radio' === el.type ) {
			const hit = groupOf( el ).find( ( r ) => r.checked );
			body.append( name, hit ? hit.value : '' );
		} else if ( isSelect( el ) && el.multiple ) {
			Array.from( el.selectedOptions ).forEach( ( o ) => body.append( name, o.value ) );
		} else {
			body.append( name, el.value );
		}
		return extra( body, el, scope );
	}
	function formBody( form ) {
		const body = new root.URLSearchParams();
		const own = new Set( Array.from( form.elements ).filter( scopeOf ).map( ( el ) => el.name ) );
		new root.FormData( form ).forEach( ( value, key ) => {
			if ( 'string' === typeof value && ! own.has( key ) ) {
				body.append( key, value );
			}
		} );
		return extra( body, form, null );
	}

	/* ── Sending: a product's own answer, else the URL; one save after another ── */
	function refusal( message, errors ) {
		const error = new Error( message || w( 'network' ) );
		error.errors = errors && 'object' === typeof errors ? errors : null;
		return error;
	}
	// A page came back (options.php's redirect, an admin-post handler's): WordPress's settings errors and wp_die() say
	// whether it was stored.
	function fromPage( html, ok ) {
		const page = new root.DOMParser().parseFromString( html, 'text/html' );
		const die = page.querySelector( '.wp-die-message' );
		if ( ! ok || die ) {
			throw refusal( text( die ) || w( 'notSaved' ) );
		}
		const bad = page.querySelector( '.settings-error.notice-error, .settings-error.error' );
		if ( bad ) {
			throw refusal( text( bad ) );
		}
		return { saved: true, message: text( page.querySelector( '.settings-error' ) ) };
	}
	function request( url, body ) {
		const headers = { Accept: 'application/json, text/html;q=0.9' };
		if ( data.nonce ) {
			headers[ 'X-WP-Nonce' ] = data.nonce;
		}
		return root.fetch( url, { method: 'POST', credentials: 'same-origin', headers, body } ).then(
			( response ) => {
				if ( ( response.headers.get( 'content-type' ) || '' ).includes( 'json' ) ) {
					return response
						.json()
						.catch( () => ( {} ) )
						.then( ( json ) => {
							if ( ! response.ok || ( json && false === json.saved ) ) {
								throw refusal( json && json.message, json && ( json.errors || ( json.data && json.data.errors ) ) );
							}
							return json || {};
						} );
				}
				return response.text().then( ( html ) => fromPage( html, response.ok ) );
			},
			() => {
				throw refusal( '' );
			}
		);
	}
	let chain = Promise.resolve();
	let pending = 0;
	function send( target, url, body ) {
		let answer = null;
		const event = new root.CustomEvent( 'rooster-admin:save', {
			bubbles: true,
			cancelable: true,
			detail: { url, body, card: target.closest( '.rooster-admin-card' ), respondWith: ( p ) => ( answer = p ) },
		} );
		target.dispatchEvent( event );
		if ( ! answer && event.defaultPrevented ) {
			return null; // the product saves on its own
		}
		pending++;
		const run = () => ( answer ? Promise.resolve( 'function' === typeof answer ? answer() : answer ) : request( url, body ) );
		const done = chain.then( run, run ).then(
			( a ) => a || {},
			( e ) => {
				throw e instanceof Error ? e : refusal( e && e.message, e && e.errors );
			}
		);
		chain = done.catch( () => {} );
		return done.finally( () => pending-- );
	}

	/* ── "Saved", beside what was saved ── */
	const timers = new WeakMap();
	function status( el, words_, ok ) {
		if ( ! el ) {
			return;
		}
		root.clearTimeout( timers.get( el ) );
		el.classList.remove( 'is-fading' );
		el.classList.toggle( 'is-ok', ok );
		el.classList.toggle( 'is-error', ! ok );
		el.textContent = words_;
		if ( ok ) {
			timers.set( el, root.setTimeout( () => el.classList.add( 'is-fading' ), 2500 ) );
		}
	}
	function statusOf( el ) {
		const scope = el.closest( '.rooster-admin-headswitch, .rooster-admin-field__control, td, [data-ra-save]' );
		if ( ! scope ) {
			return null;
		}
		let s = scope.querySelector( '.rooster-admin-saved' );
		if ( ! s ) {
			s = doc.createElement( 'span' );
			s.className = 'rooster-admin-saved';
			s.setAttribute( 'role', 'status' );
			s.setAttribute( 'aria-live', 'polite' );
			scope.appendChild( s );
		}
		return s;
	}
	function formStatus( form ) {
		const card = form.closest( '.rooster-admin-card' );
		return ( card && card.querySelector( ':scope > .rooster-admin-card__footer .rooster-admin-saved' ) ) || null;
	}
	function applyValues( controls, values ) {
		if ( ! values || 'object' !== typeof values ) {
			return;
		}
		controls.forEach( ( el ) => {
			if ( Object.prototype.hasOwnProperty.call( values, el.name ) && ! isBox( el ) && ! ( isSelect( el ) && el.multiple ) ) {
				el.value = String( values[ el.name ] );
			}
		} );
	}

	/* ── Saved in place (FR1, B03): sent at each change; a refusal goes back and says why; Undo where offered ── */
	function save( el, undoing ) {
		const scope = scopeOf( el );
		if ( ! scope ) {
			return null;
		}
		const where = statusOf( el );
		const before = groupOf( el ).map( ( c ) => [ c, defaultOf( c ) ] );
		const p = send( el, scope.getAttribute( 'data-ra-save' ), payloadOf( el, scope ) );
		if ( ! p ) {
			return null;
		}
		el.setAttribute( 'aria-busy', 'true' );
		return p
			.then(
				( answer ) => {
					applyValues( [ el ], answer.values );
					groupOf( el ).forEach( commit );
					status( where, w( 'saved' ), true );
					emit( el, 'rooster-admin:saved', answer );
					if ( ! undoing && scope.hasAttribute( 'data-ra-undo' ) ) {
						offerUndo( el, before, answer.message );
					}
				},
				( error ) => {
					revert( el );
					sync();
					status( where, w( 'notSaved' ), false );
					toast( fill( w( 'failed' ), error.message ), 'destructive' );
					emit( el, 'rooster-admin:save-failed', { message: error.message, errors: error.errors } );
				}
			)
			.finally( () => el.removeAttribute( 'aria-busy' ) );
	}
	function offerUndo( el, before, message ) {
		const item = toast( message || w( 'saved' ), 'success' );
		if ( ! item ) {
			return;
		}
		const undo = doc.createElement( 'button' );
		undo.type = 'button';
		undo.className = 'rooster-admin-button rooster-admin-button--ghost rooster-admin-button--sm';
		undo.textContent = w( 'undo' );
		undo.addEventListener( 'click', () => {
			before.forEach( ( [ c, value ] ) => setCurrent( c, value ) );
			sync();
			item.remove();
			const done = save( el, true );
			if ( done ) {
				done.then( () => say( w( 'undone' ) ) );
			}
		} );
		item.insertBefore( undo, item.querySelector( '.rooster-admin-toast__x' ) );
	}

	/* ── A card's form (FR1): "Unsaved" while it differs, its Save without a reload, the invalid state (FR11) ── */
	const dirty = new Set();
	// A list in an order the form posts (0.65.0: a table's rows that move, an ordered list, each row's hidden <name>[]):
	// its order as saved is the form's too, so a new order makes the card Unsaved and its Save takes it as saved.
	const orders = new WeakMap();
	const orderOf = ( form ) =>
		Array.from( form.querySelectorAll( '[data-ra-order]' ) )
			.filter( ( list ) => list.querySelector( '[data-ra-item] input[type="hidden"][name]' ) )
			.map( ( list ) => Array.from( list.querySelectorAll( '[data-ra-item]' ), ( row ) => row.getAttribute( 'data-ra-item' ) ).join( ',' ) )
			.join( '|' );
	function check( form ) {
		if ( ! orders.has( form ) ) {
			orders.set( form, orderOf( form ) );
		}
		const is = fieldsOf( form ).some( changed ) || orderOf( form ) !== orders.get( form );
		if ( is === dirty.has( form ) ) {
			return;
		}
		const card = form.closest( '.rooster-admin-card' );
		const head = card && card.querySelector( ':scope > .rooster-admin-card__head' );
		// 0.85.2: a long form's sticky footer shows while the form is unsaved.
		const foot = card && card.querySelector( ':scope > [data-ra-dirty-footer]' );
		if ( foot ) {
			foot.hidden = ! is;
		}
		if ( is ) {
			dirty.add( form );
			if ( head && ! head.querySelector( ':scope > [data-ra-unsaved]' ) && api.ui ) {
				const badge = api.ui.badge( w( 'unsaved' ), 'warning', { sm: true, dot: true, class: 'rooster-admin-unsaved', attrs: { 'data-ra-unsaved': '' } } );
				head.insertBefore( badge, head.querySelector( ':scope > .rooster-admin-card__tools, :scope > .rooster-admin-pinbtn' ) );
			}
			say( fill( w( 'unsavedIn' ), titleOf( card ) ) );
		} else {
			dirty.delete( form );
			const badge = head && head.querySelector( ':scope > [data-ra-unsaved]' );
			if ( badge ) {
				badge.remove();
			}
		}
	}
	// A card's form, or (0.85.2) a form a product's own script saves, tracked for its Unsaved state only: data-ra-dirty.
	const tracked = ( form ) => !! form && ( form.hasAttribute( 'data-ra-submit' ) || form.hasAttribute( 'data-ra-dirty' ) );
	const formOf = ( el ) => ( el && tracked( el.form ) ? el.form : null );
	// Discard (a reset button) puts the saved values back: the form is checked once the browser has reset it.
	doc.addEventListener( 'reset', ( event ) => tracked( event.target ) && root.setTimeout( () => check( event.target ), 0 ) );
	// A product's script that saved the form without a reload: what is there now is what was saved.
	function settle( form ) {
		fieldsOf( form ).forEach( commit );
		orders.set( form, orderOf( form ) );
		check( form );
	}
	function describe( el, id, add ) {
		const ids = ( el.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( x ) => x && x !== id );
		if ( add ) {
			ids.unshift( id );
		}
		if ( ids.length ) {
			el.setAttribute( 'aria-describedby', ids.join( ' ' ) );
		} else {
			el.removeAttribute( 'aria-describedby' );
		}
	}
	function clear( form ) {
		const card = form.closest( '.rooster-admin-card' ) || form;
		card.querySelectorAll( '[data-ra-invalid]' ).forEach( ( n ) => n.remove() );
		form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( el ) => {
			el.removeAttribute( 'aria-invalid' );
			describe( el, ( el.id || el.name ) + '-error', false );
		} );
		form.querySelectorAll( '.rooster-admin-field.is-invalid' ).forEach( ( row ) => {
			row.classList.remove( 'is-invalid' );
			row.querySelectorAll( ':scope > .rooster-admin-field__error' ).forEach( ( p ) => p.remove() );
		} );
	}
	let made = 0;
	// A field's error under it, tied to it (FR6, FR11); '' takes it away.
	function fieldError( el, message ) {
		if ( ! el.id ) {
			el.id = 'rooster-admin-f' + ++made;
		}
		const row = el.closest( '.rooster-admin-field' );
		const old = row && row.querySelector( ':scope > .rooster-admin-field__error' );
		if ( old ) {
			old.remove();
		}
		if ( message ) {
			el.setAttribute( 'aria-invalid', 'true' );
		} else {
			el.removeAttribute( 'aria-invalid' );
		}
		describe( el, el.id + '-error', !! message );
		if ( ! row ) {
			return row;
		}
		row.classList.toggle( 'is-invalid', !! message );
		if ( message ) {
			const p = doc.createElement( 'p' );
			p.className = 'rooster-admin-field__error';
			p.id = el.id + '-error';
			if ( api.ui ) {
				p.appendChild( api.ui.icon( 'circle-alert', 14 ) );
			}
			p.appendChild( doc.createTextNode( message ) );
			row.insertBefore( p, row.querySelector( ':scope > .rooster-admin-field__help' ) );
		}
		return row;
	}
	// 0.92.0 (CONTRACT §8.7): a date field's posted inputs sit in its popover, closed: its error is drawn on its button,
	// the control the person sees (a range's time fields, beside the button, keep their own).
	const shown = ( el ) => {
		const box = el && el.closest && el.closest( '.rooster-admin-fc.is-ready' );
		const button = box && el.closest( '[data-ra-fc-pop]' ) && box.querySelector( '.rooster-admin-fc__button' );
		// 0.102.0 (CONTRACT §8.14): a chips field's value is its hidden store; its error goes on the input beside the chips.
		const chips = ! button && el && 'SELECT' === el.tagName && el.classList.contains( 'rooster-admin-chips__store' ) ? el.closest( '[data-ra-chips]' ) : null;
		return button || ( chips && chips.querySelector( '.rooster-admin-chips__input' ) ) || el;
	};
	// 0.96.1: a field inside a closed fold (Ui::fold(), "More filters", any <details>): every closed one around it opens,
	// so its error is seen and the focus reaches it (on a hidden field focus() did nothing: it stayed on Save).
	function reveal( el ) {
		for ( let fold = el.closest( 'details:not([open])' ); fold; fold = fold.parentElement && fold.parentElement.closest( 'details:not([open])' ) ) {
			fold.open = true;
		}
		return el;
	}
	// 0.102.0 (CONTRACT §8.14): `loose`, the summary's own lines (what no field holds: a record's root, a path with no
	// field), and a form outside a card's body (a dialog's) gets the summary at its top, in its [data-ra-summary] slot.
	function errors( form, list, loose ) {
		clear( form );
		list = list.map( ( [ el, message ] ) => [ shown( el ), message ] );
		loose = ( loose || [] ).map( String ).filter( Boolean );
		const items = [];
		let first = null;
		list.forEach( ( [ el, message ] ) => {
			if ( ! el || ! message ) {
				return;
			}
			first = first || el;
			reveal( el );
			const row = fieldError( el, message );
			const label = row ? text( row.querySelector( ':scope > .rooster-admin-field__label' ) ).replace( /\s*\*$/, '' ) : el.getAttribute( 'aria-label' ) || '';
			items.push( { id: el.id, text: ( label ? label + ': ' : '' ) + message } );
		} );
		if ( ! items.length && ! loose.length ) {
			return;
		}
		const card = form.closest( '.rooster-admin-card' );
		const body = card && card.querySelector( ':scope > .rooster-admin-card__body' );
		const slot = body ? null : form.querySelector( '[data-ra-summary]' );
		let note = null;
		if ( ( body || slot ) && api.ui ) {
			const count = items.length + loose.length;
			note = api.ui.notice( w( slot ? 'fixToSaveForm' : 'fixToSave' ), 'destructive', {
				inline: true,
				title: fill( 1 === count ? w( 'checkOne' ) : w( 'checkMany' ), count ),
				attrs: { 'data-ra-invalid': '', tabindex: '-1' },
			} );
			const detail = doc.createElement( 'div' );
			detail.className = 'rooster-admin-notice__detail';
			const ul = doc.createElement( 'ul' );
			items.forEach( ( item ) => {
				const li = doc.createElement( 'li' );
				const a = doc.createElement( 'a' );
				a.href = '#' + item.id;
				a.textContent = item.text;
				li.appendChild( a );
				ul.appendChild( li );
			} );
			loose.forEach( ( text ) => {
				const li = doc.createElement( 'li' );
				li.textContent = text;
				ul.appendChild( li );
			} );
			detail.appendChild( ul );
			note.querySelector( '.rooster-admin-notice__body' ).appendChild( detail );
			if ( slot ) {
				slot.appendChild( note );
			} else {
				body.insertBefore( note, body.querySelector( ':scope > .rooster-admin-card__desc + *' ) || body.firstChild );
			}
		}
		( first || note || form ).focus();
	}
	// A refusal's errors by field name (a rule across two fields names the second), as pairs for errors(). 0.91.0: a name
	// bare or as a list, `tags` for a field posted as `tags[]` and the other way round.
	function named( form, map ) {
		return Object.keys( map || {} ).map( ( name ) => {
			const hit =
				form.elements.namedItem( name ) ||
				form.elements.namedItem( /\[\]$/.test( name ) ? name.slice( 0, -2 ) : name + '[]' ) ||
				form.querySelector( '#' + ( root.CSS && root.CSS.escape ? root.CSS.escape( name ) : name ) ) ||
				Array.from( form.querySelectorAll( '.rooster-admin-fc [data-ra-range][name]' ) ).find( ( el ) => 0 === el.name.indexOf( name + '[' ) ); // 0.92.0: a date range by its base name
			return [ hit && 'length' in hit && ! hit.tagName ? hit[ 0 ] : hit, String( map[ name ] ) ];
		} );
	}
	function submit( form ) {
		if ( 'true' === form.getAttribute( 'aria-busy' ) ) {
			return null;
		}
		const invalid = fieldsOf( form ).filter( ( el ) => el.willValidate && ! el.checkValidity() );
		if ( invalid.length ) {
			errors( form, invalid.map( ( el ) => [ el, el.validationMessage ] ) );
			return null;
		}
		const p = send( form, form.getAttribute( 'data-ra-submit' ) || form.getAttribute( 'action' ) || '', formBody( form ) );
		if ( ! p ) {
			return null;
		}
		const where = formStatus( form );
		form.setAttribute( 'aria-busy', 'true' );
		return p
			.then(
				( answer ) => {
					const controls = fieldsOf( form );
					applyValues( controls, answer.values );
					controls.forEach( commit );
					orders.set( form, orderOf( form ) );
					clear( form );
					check( form );
					status( where, answer.message && answer.message.length <= 60 ? answer.message : w( 'saved' ), true );
					emit( form, 'rooster-admin:saved', answer );
				},
				( error ) => {
					const list = error.errors ? named( form, error.errors ).filter( ( pair ) => pair[ 0 ] ) : [];
					if ( list.length ) {
						errors( form, list );
					} else {
						toast( fill( w( 'failed' ), error.message ), 'destructive' );
					}
					status( where, w( 'notSaved' ), false );
					emit( form, 'rooster-admin:save-failed', { message: error.message, errors: error.errors } );
				}
			)
			.finally( () => form.removeAttribute( 'aria-busy' ) );
	}

	/* ── What follows a switch: dependent rows (FR4), the off notice and badge (FR3) ── */
	function on( master, value ) {
		if ( null === value ) {
			return isSelect( master ) ? '' !== master.value && '0' !== master.value : !! master.checked;
		}
		if ( 'radio' === master.type ) {
			const hit = groupOf( master ).find( ( r ) => r.checked );
			return !! hit && hit.value === value;
		}
		return isBox( master ) ? master.checked && master.value === value : master.value === value;
	}
	function sync() {
		doc.querySelectorAll( '[data-ra-master]' ).forEach( ( dep ) => {
			const master = doc.getElementById( dep.getAttribute( 'data-ra-master' ) );
			if ( master ) {
				// 0.84.3: shown for any of several values (data-ra-master-values, a JSON list).
				let any = null;
				try {
					any = JSON.parse( dep.getAttribute( 'data-ra-master-values' ) );
				} catch ( e ) {}
				dep.hidden = ! ( Array.isArray( any ) ? any.some( ( v ) => on( master, String( v ) ) ) : on( master, dep.getAttribute( 'data-ra-master-value' ) ) );
			}
		} );
		doc.querySelectorAll( '[data-ra-off-for]' ).forEach( ( el ) => {
			const master = doc.getElementById( el.getAttribute( 'data-ra-off-for' ) );
			if ( master ) {
				el.hidden = !! master.checked;
			}
		} );
	}

	/* ── Asking first (FR12): a dialog by consequence; the action goes on once confirmed ── */
	// 0.63.1: the number a dialog asks for. Its value and bounds come from the control that asked (a table's row), else
	// from what the page printed; the confirming button waits while it is not valid, and the field says why (FR7).
	const fieldOf = ( dialog ) => dialog.querySelector( '[data-ra-confirm-field]' );
	const printed = new WeakMap();
	function problem( field ) {
		const v = field.validity || {};
		const min = field.getAttribute( 'min' );
		const max = field.getAttribute( 'max' );
		if ( field.checkValidity() ) {
			return '';
		}
		if ( v.valueMissing || v.badInput ) {
			return w( 'numNone' );
		}
		if ( ( v.rangeUnderflow || v.rangeOverflow ) && min && max ) {
			return w( 'numRange' ).replace( '%1$s', min ).replace( '%2$s', max );
		}
		if ( v.rangeUnderflow || v.rangeOverflow ) {
			return fill( w( v.rangeUnderflow ? 'numMin' : 'numMax' ), v.rangeUnderflow ? min : max );
		}
		return field.validationMessage || w( 'numNone' );
	}
	function verify( field ) {
		const dialog = field.closest( 'dialog' );
		const ok = dialog && dialog.querySelector( '[data-ra-dialog-confirm]' );
		const word = dialog && dialog.querySelector( '[data-ra-confirm-word]' );
		const message = problem( field );
		fieldError( field, message );
		if ( ok ) {
			ok.disabled = !! message || !! ( word && word.value.trim() !== word.getAttribute( 'data-ra-confirm-word' ) );
			describe( ok, field.id + '-error', !! message );
		}
		return ! message;
	}
	function prime( field, trigger ) {
		if ( ! printed.has( field ) ) {
			printed.set( field, { value: field.defaultValue, min: field.getAttribute( 'min' ), max: field.getAttribute( 'max' ) } );
		}
		const was = printed.get( field );
		const own = ( key ) => ( trigger && trigger.hasAttribute( 'data-ra-confirm-' + key ) ? trigger.getAttribute( 'data-ra-confirm-' + key ) : was[ key ] );
		[ 'min', 'max' ].forEach( ( key ) => {
			const v = own( key );
			if ( null === v || '' === v ) {
				field.removeAttribute( key );
			} else {
				field.setAttribute( key, v );
			}
		} );
		field.value = own( 'value' ) || '';
		verify( field );
	}
	// The value goes with the action: a link's query argument, a submit's hidden input in its form (kept, so a
	// product's own submit handler reads it too). Gives back what puts a link as it was.
	function carry( trigger, name, value ) {
		if ( trigger.matches( 'a[href]' ) ) {
			const href = trigger.getAttribute( 'href' );
			try {
				const url = new root.URL( trigger.href );
				url.searchParams.set( name, value );
				trigger.setAttribute( 'href', url.href );
			} catch ( e ) {
				return null;
			}
			return () => trigger.setAttribute( 'href', href );
		}
		const form = 'submit' === trigger.type ? trigger.form : null;
		if ( form ) {
			let input = Array.from( form.querySelectorAll( 'input[data-ra-confirmed]' ) ).find( ( i ) => i.name === name );
			if ( ! input ) {
				input = doc.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				input.setAttribute( 'data-ra-confirmed', '' );
				form.appendChild( input );
			}
			input.value = value;
		}
		return null;
	}
	function ask( dialog, trigger ) {
		return new Promise( ( resolve ) => {
			dialog.returnValue = '';
			const word = dialog.querySelector( '[data-ra-confirm-word]' );
			if ( word ) {
				word.value = '';
				const ok = dialog.querySelector( '[data-ra-dialog-confirm]' );
				if ( ok ) {
					ok.disabled = true;
				}
			}
			const field = fieldOf( dialog );
			if ( field ) {
				prime( field, trigger );
			}
			// 0.84.1: the control's own consequence ("It replaces its 14 lines and the 3 you confirmed.") where the dialog
			// keeps a place for it: one dialog for every row of a list, each row's counts. Said as text, gone on close.
			const say = ( text ) =>
				dialog.querySelectorAll( '[data-ra-confirm-say]' ).forEach( ( place ) => {
					place.textContent = text;
					place.hidden = ! text;
				} );
			say( ( trigger && trigger.getAttribute( 'data-ra-confirm-say' ) ) || '' );
			dialog.addEventListener(
				'close',
				() => {
					say( '' );
					resolve( 'confirm' === dialog.returnValue );
				},
				{ once: true }
			);
			dialog.showModal();
			if ( field ) {
				field.focus();
				try {
					field.select();
				} catch ( e ) {}
			}
		} );
	}
	// A control in a popover (0.79.0: a row's menu, Ui::row_menu()): the popover closes as its dialog opens, and the
	// focus a Cancel gives back goes to the popover's button (the control is hidden with its popover then).
	function backTo( trigger ) {
		const pop = trigger.closest( '[popover]' );
		if ( ! pop || ! pop.id ) {
			return trigger;
		}
		const button = Array.from( doc.querySelectorAll( '[popovertarget]' ) ).find( ( b ) => b.getAttribute( 'popovertarget' ) === pop.id );
		if ( button && pop.matches( ':popover-open' ) ) {
			button.focus( { preventScroll: true } );
			pop.hidePopover();
		}
		return button || trigger;
	}
	let passing = null;
	doc.addEventListener(
		'click',
		( event ) => {
			const trigger = event.target.closest && event.target.closest( '[data-ra-confirm]' );
			if ( ! trigger || trigger === passing ) {
				return;
			}
			const dialog = doc.getElementById( trigger.getAttribute( 'data-ra-confirm' ) );
			if ( ! dialog || ! dialog.showModal ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			const back = backTo( trigger );
			ask( dialog, trigger ).then( ( ok ) => {
				if ( ! ok ) {
					back.focus();
					return;
				}
				const field = fieldOf( dialog );
				const name = field ? field.getAttribute( 'data-ra-confirm-field' ) || 'value' : '';
				const value = field ? field.value : null;
				// A script hears it on the control that asked, with the value (a row's own button: its row); a listener that
				// acts itself calls preventDefault(), and the control's own action (a link, a submit) is left undone.
				const heard = trigger.dispatchEvent( new root.CustomEvent( 'rooster-admin:confirm', { bubbles: true, cancelable: true, detail: { dialog, trigger, name, value } } ) );
				if ( ! heard ) {
					return;
				}
				const restore = field ? carry( trigger, name, value ) : null;
				passing = trigger;
				try {
					trigger.click();
				} finally {
					passing = null;
					if ( restore ) {
						restore();
					}
				}
			} );
		},
		true
	);
	// The number is checked as it is typed; Enter confirms a valid one.
	const confirmField = ( el ) => {
		const dialog = el && el.closest && el.closest( 'dialog' );
		return dialog ? fieldOf( dialog ) : null;
	};
	doc.addEventListener( 'input', ( event ) => {
		const field = confirmField( event.target );
		if ( field ) {
			verify( field );
		}
	} );
	doc.addEventListener( 'keydown', ( event ) => {
		const field = 'Enter' === event.key ? confirmField( event.target ) : null;
		if ( field && event.target === field ) {
			event.preventDefault();
			const ok = verify( field ) && field.closest( 'dialog' ).querySelector( '[data-ra-dialog-confirm]' );
			if ( ok && ! ok.disabled ) {
				ok.click();
			}
		}
	} );
	// The head switch (FR2) switched off: a duty or a status in use asks first and states the consequence.
	let switching = null;
	doc.addEventListener(
		'change',
		( event ) => {
			const sw = event.target;
			if ( ! sw.matches || ! sw.matches( '[data-ra-confirm-off]' ) || sw.checked || sw === switching ) {
				return;
			}
			event.stopImmediatePropagation();
			sw.checked = true;
			const card = sw.closest( '.rooster-admin-card' );
			const consequence = sw.getAttribute( 'data-ra-confirm-off' );
			const go = () => {
				sw.checked = false;
				switching = sw;
				try {
					sw.dispatchEvent( new root.Event( 'change', { bubbles: true } ) );
				} finally {
					switching = null;
				}
			};
			if ( ! api.ui ) {
				if ( root.confirm( consequence ) ) {
					go();
				}
				return;
			}
			const dialog = api.ui.dialog( 'rooster-admin-confirm-off', fill( w( 'offTitle' ), titleOf( card ) || sw.getAttribute( 'aria-label' ) || '' ), consequence, {
				variant: 'destructive',
				confirm: w( 'switchOff' ),
				cancel: w( 'keepOn' ),
				dialogAttrs: { 'data-ra-level': 'off' },
			} );
			doc.body.appendChild( dialog );
			ask( dialog ).then( ( ok ) => {
				dialog.remove();
				if ( ok ) {
					go();
				}
				sw.focus();
			} );
		},
		true
	);

	/* ── The events ── */
	doc.addEventListener( 'change', ( event ) => {
		const el = event.target;
		if ( ! el.matches || ! el.matches( 'input, select, textarea' ) ) {
			return;
		}
		sync();
		if ( scopeOf( el ) ) {
			save( el, false );
			return;
		}
		const form = formOf( el );
		if ( form ) {
			check( form );
		}
	} );
	doc.addEventListener( 'input', ( event ) => {
		const form = formOf( event.target );
		if ( form && ! scopeOf( event.target ) ) {
			check( form );
		}
	} );
	doc.addEventListener( 'rooster-admin:order', ( event ) => {
		const form = event.target.closest && event.target.closest( 'form[data-ra-submit]' );
		if ( form ) {
			check( form );
		}
	} );
	if ( root.jQuery ) {
		// A colour picker (wpColorPicker) changes its field through jQuery: its event is heard there.
		root.jQuery( doc ).on( 'change irischange', 'form[data-ra-submit] input', function () {
			// The form as the event finds it: a product's script may redraw the field before the timeout (Rooster
			// One's sitemap rules), and a field taken out of the page has no form.
			const form = this.form;
			root.setTimeout( () => form && check( form ), 0 );
		} );
	}
	doc.addEventListener( 'submit', ( event ) => {
		const form = event.target;
		if ( form.hasAttribute && form.hasAttribute( 'data-ra-submit' ) ) {
			event.preventDefault();
			submit( form );
		}
	} );
	doc.addEventListener( 'click', ( event ) => {
		const flip = event.target.closest && event.target.closest( '[data-ra-flips]' );
		if ( ! flip ) {
			return;
		}
		const sw = doc.getElementById( flip.getAttribute( 'data-ra-flips' ) );
		if ( ! sw || sw.disabled ) {
			return;
		}
		event.preventDefault();
		if ( ! sw.checked ) {
			sw.checked = true;
			sw.dispatchEvent( new root.Event( 'change', { bubbles: true } ) );
		}
		sw.focus();
	} );
	root.addEventListener( 'beforeunload', ( event ) => {
		if ( dirty.size || pending ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	/* ── The result head and the job block, rewritten by a product's script ── */
	function result( head, o ) {
		const p = head.querySelector( '.rooster-admin-result__text' ) || head;
		const facts = ( o.facts || [] ).map( String ).filter( Boolean );
		p.textContent = '';
		const count = doc.createElement( 'strong' );
		count.className = 'rooster-admin-result__count';
		count.textContent = o.count || '';
		p.appendChild( count );
		if ( o.after ) {
			p.appendChild( doc.createTextNode( ( /^[,.;:)]/.test( o.after ) ? '' : ' ' ) + o.after ) );
		}
		facts.forEach( ( fact, i ) => {
			if ( o.count || o.after || i ) {
				const sep = doc.createElement( 'span' );
				sep.className = 'rooster-admin-result__sep';
				sep.setAttribute( 'aria-hidden', 'true' );
				sep.textContent = '·';
				const sr = doc.createElement( 'span' );
				sr.className = 'screen-reader-text';
				sr.textContent = ', ';
				p.append( sep, sr );
			}
			const span = doc.createElement( 'span' );
			span.className = 'rooster-admin-result__fact';
			span.textContent = fact.replace( /^(\p{Lu})(?=\p{Ll}[^:]{0,40}:\s)/u, ( m ) => m.toLowerCase() );
			p.appendChild( span );
		} );
		head.hidden = ! o.count && ! facts.length && ! head.querySelector( '.rooster-admin-result__actions' );
	}
	function job( block, o ) {
		const state = JOBS.includes( o.state ) ? o.state : 'idle';
		const running = 'running' === state;
		const before = block.getAttribute( 'data-ra-job' );
		JOBS.forEach( ( k ) => block.classList.remove( 'is-' + k ) );
		block.classList.add( 'is-' + state );
		block.setAttribute( 'data-ra-job', state );
		if ( running ) {
			block.setAttribute( 'aria-busy', 'true' );
		} else {
			block.removeAttribute( 'aria-busy' );
		}
		const run = block.querySelector( '[data-ra-job-run]' );
		if ( run && 'BUTTON' === run.tagName ) {
			run.disabled = running || run.hasAttribute( 'data-ra-job-off' );
		}
		// 0.63.1: the Stop shows while the job runs; once it stops, the focus it held goes back to the Run.
		const stop = block.querySelector( '[data-ra-job-stop]' );
		if ( stop ) {
			if ( ! running && stop === doc.activeElement && run ) {
				run.focus();
			}
			stop.hidden = ! running;
		}
		const bar = block.querySelector( '.rooster-admin-job__progress' );
		if ( bar ) {
			bar.hidden = ! running;
			const meter = bar.querySelector( 'progress' );
			const shown = bar.querySelector( '.rooster-admin-progress__value' );
			const unknown = null === o.value; // 0.63.1: a progress nobody knows, the bar without a value
			if ( meter && undefined !== o.value ) {
				if ( unknown ) {
					meter.removeAttribute( 'value' );
					meter.textContent = '';
				} else {
					meter.value = Math.max( 0, Math.min( 100, Number( o.value ) || 0 ) );
					meter.textContent = Math.round( meter.value ) + '%';
				}
				if ( shown ) {
					shown.hidden = unknown;
					shown.textContent = unknown ? '' : Math.round( meter.value ) + ' %';
				}
				if ( meter.parentElement ) {
					meter.parentElement.classList.toggle( 'is-indeterminate', unknown );
				}
			}
			const label = bar.querySelector( '.rooster-admin-progress__label' );
			if ( label && o.label ) {
				label.textContent = o.label;
			}
		}
		const line = block.querySelector( '.rooster-admin-job__result' );
		if ( line && undefined !== o.result ) {
			result( line, { count: o.result, after: o.after, facts: o.facts } );
		} else if ( line && running && ( 'not-run' === before || 'scheduled' === before ) ) {
			line.hidden = true; // "Not run yet" is not true any more
		}
		const old = block.querySelector( '[data-ra-job-error]' );
		if ( old ) {
			old.remove();
		}
		if ( 'failed' === state && api.ui ) {
			block.appendChild( api.ui.notice( o.error || '', 'destructive', { inline: true, title: o.title || w( 'jobFailed' ), attrs: { 'data-ra-job-error': '' } } ) );
		}
	}

	/* ── Ready: the status regions of what saves in place exist before they are filled; a page the browser restored
	   shows its unsaved cards and its switches' rows as they are ── */
	// What a scope holds, made ready (the page at load; 0.65.5: content drawn later, through roosterAdmin.enhance()).
	function enhance( scope ) {
		const all = ( sel ) => ( scope.matches && scope.matches( sel ) ? [ scope ] : [] ).concat( Array.from( scope.querySelectorAll( sel ) ) );
		all( '[data-ra-save]' ).forEach( ( el ) => controlsIn( el ).forEach( statusOf ) );
		all( 'form[data-ra-submit]' ).forEach( ( form ) => {
			form.noValidate = true; // the summary and the errors under the fields, not the browser's bubbles
			check( form );
		} );
		sync();
	}
	enhance( doc );

	const states = { save, submit, result, job, errors: ( form, map, loose ) => errors( form, named( form, map ), loose ), clear, sync, ask, enhance, settle };
	root.roosterAdminStates = states;
	if ( root.roosterAdmin ) {
		root.roosterAdmin.states = states;
	}
} )( typeof window !== 'undefined' ? window : this );
