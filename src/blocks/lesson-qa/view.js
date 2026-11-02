/**
 * The lesson's Q&A tab (Learn\QaView): tabs (arrow keys move between them), pages of questions (R352), a question's
 * replies (R353), asking and replying (R231), editing, deleting and the staff's pin / approve / hide / answer (R233,
 * R234). The server renders every fragment; this script fetches and swaps them.
 */
import { ask } from '../shared/ask';
import { call, readConfig, say } from '../shared/learn-api';

/**
 * Loads a tab into its shell (R352 with full); a viewer who may not read the Q&A (404) loses the shell.
 *
 * @param {Element} root The block's root.
 */
async function qa( root ) {
	const body = root.querySelector( '[data-rl-qa-body]' );
	if ( ! body ) {
		return;
	}
	const cfg = readConfig( root, 'data-rl-qa' );
	try {
		const res = await call( cfg, 'items/' + cfg.item + '/qa?full=1' );
		body.innerHTML = res.html; // Rendered and escaped by the server (QaView::tab()).
	} catch ( e ) {
		// The viewer may not read the Q&A: its panel goes too.
		( root.closest( '[data-rl-qa-panel]' ) || root ).remove();
		return;
	}
	const meta = body.querySelector( '[data-rl-qa-meta]' );
	Object.assign( cfg, meta ? readConfig( meta, 'data-rl-qa-meta' ) : {} );
	root.removeAttribute( 'aria-busy' );
	bind( root, cfg );
	count( root );
}

/**
 * The panel button's count: the questions' total of the loaded tab (none shown while there are none).
 *
 * @param {Element} root The block's root.
 */
function count( root ) {
	const holder = root.closest( '[data-rl-qa-panel]' );
	const badge = holder ? holder.querySelector( '[data-rl-qa-count]' ) : null;
	if ( ! badge ) {
		return;
	}
	const total = root.querySelector( '[data-rl-qa-total]' );
	const n = total ? String( total.textContent || '' ).trim() : '';
	badge.textContent = n;
	badge.hidden = '' === n || '0' === n;
}

/**
 * The side panel (owner 2026-10-21): the floating button opens a dialog at the side; Escape, the close button and
 * the backdrop close it; the focus stays inside while it is open and goes back to the button.
 *
 * @param {Element} panel The panel.
 */
function sidePanel( panel ) {
	document.body.appendChild( panel ); // Out of any transformed container, so the fixed position holds.
	const open = panel.querySelector( '[data-rl-qa-open]' );
	const drawer = panel.querySelector( '[role="dialog"]' );
	if ( ! open || ! drawer ) {
		return;
	}
	const backdrop = panel.querySelector( '.rooster-lms-qa-panel__backdrop' );
	function show() {
		drawer.hidden = false;
		if ( backdrop ) {
			backdrop.hidden = false;
		}
		panel.classList.add( 'is-open' );
		open.setAttribute( 'aria-expanded', 'true' );
		drawer.focus();
	}
	function hide() {
		drawer.hidden = true;
		if ( backdrop ) {
			backdrop.hidden = true;
		}
		panel.classList.remove( 'is-open' );
		open.setAttribute( 'aria-expanded', 'false' );
		open.focus();
	}
	open.addEventListener( 'click', () => ( drawer.hidden ? show() : hide() ) );
	panel
		.querySelectorAll( '[data-rl-qa-close]' )
		.forEach( ( el ) => el.addEventListener( 'click', hide ) );
	drawer.addEventListener( 'keydown', ( event ) => {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			hide();
			return;
		}
		if ( 'Tab' !== event.key ) {
			return;
		}
		const items = Array.from(
			drawer.querySelectorAll(
				'a[href], button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
			)
		).filter( ( el ) => ! el.closest( '[hidden]' ) );
		if ( ! items.length ) {
			event.preventDefault();
			return;
		}
		const first = items[ 0 ];
		const last = items[ items.length - 1 ];
		const active = drawer.ownerDocument.activeElement;
		if ( event.shiftKey && ( active === first || active === drawer ) ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && active === last ) {
			event.preventDefault();
			first.focus();
		}
	} );
}

/**
 * The loaded tab's behaviour.
 *
 * @param {Element} root The block's root.
 * @param {Object}  cfg  Configuration with the tab's meta.
 */
function bind( root, cfg ) {
	const t = cfg.i18n || {};
	const live = root.querySelector( '[data-rl-qa-say]' );
	const list = root.querySelector( '[data-rl-qa-list]' );
	const total = root.querySelector( '[data-rl-qa-total]' );
	const tabs = Array.from( root.querySelectorAll( '[data-rl-qa-tab]' ) );
	let page = 1;

	function select( tab, focus ) {
		tabs.forEach( ( other ) => {
			const on = other === tab;
			other.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			other.tabIndex = on ? 0 : -1;
			const panel = root.querySelector(
				'[data-rl-qa-panel="' +
					other.getAttribute( 'data-rl-qa-tab' ) +
					'"]'
			);
			if ( panel ) {
				panel.hidden = ! on;
			}
		} );
		if ( focus ) {
			tab.focus();
		}
	}
	tabs.forEach( ( tab, i ) => {
		tab.addEventListener( 'click', () => select( tab, false ) );
		tab.addEventListener( 'keydown', ( e ) => {
			let next = null;
			if ( e.key === 'ArrowRight' ) {
				next = tabs[ ( i + 1 ) % tabs.length ];
			} else if ( e.key === 'ArrowLeft' ) {
				next = tabs[ ( i - 1 + tabs.length ) % tabs.length ];
			} else if ( e.key === 'Home' ) {
				next = tabs[ 0 ];
			} else if ( e.key === 'End' ) {
				next = tabs[ tabs.length - 1 ];
			}
			if ( next ) {
				e.preventDefault();
				select( next, true );
			}
		} );
	} );

	async function load( n ) {
		say( live, t.loading || '' );
		try {
			const res = await call(
				cfg,
				'items/' + cfg.item + '/qa?page=' + encodeURIComponent( n )
			);
			list.innerHTML = res.html; // Rendered and escaped by the server (QaView).
			page = res.page || 1;
			if ( total ) {
				total.textContent = String( res.total );
			}
			say( live, '' );
		} catch ( e ) {
			say( live, e.message || t.failed || '' );
		}
	}

	async function thread( id, box ) {
		try {
			const res = await call( cfg, 'discussions/' + id + '/thread' );
			box.innerHTML = res.html; // Rendered and escaped by the server.
			box.hidden = false;
		} catch ( e ) {
			say( live, e.message || t.failed || '' );
		}
	}

	async function submit( form ) {
		const field = form.querySelector( 'textarea[name="body"]' );
		const msg = form.querySelector( '[data-rl-qa-msg]' );
		const body = field ? field.value.trim() : '';
		if ( body === '' ) {
			say( msg, t.empty || '' );
			if ( field ) {
				field.focus();
			}
			return;
		}
		const parent = Number( form.getAttribute( 'data-rl-qa-form' ) ) || 0;
		// Client brief 2026-10-27: a question only its author and the course staff read.
		const tick = form.querySelector( 'input[name="private"]' );
		const button = form.querySelector( 'button[type="submit"]' );
		if ( button ) {
			button.disabled = true;
		}
		try {
			const res = await call(
				cfg,
				'courses/' + cfg.course + '/discussions',
				{
					method: 'POST',
					json:
						parent > 0
							? { parent_id: parent, body }
							: {
									unit_id: cfg.unit,
									body,
									private: !! ( tick && tick.checked ),
							  },
				}
			);
			field.value = '';
			if ( tick ) {
				tick.checked = false;
			}
			const done = res.state === 'pending' ? t.pending : t.posted;
			const said = res.private && parent === 0 ? t.private : done;
			say( msg, said );
			if ( parent > 0 ) {
				const box = form.closest( '[data-rl-qa-thread]' );
				if ( box ) {
					await thread( parent, box );
				}
			} else {
				await load( 1 );
				const first = tabs[ 0 ];
				if ( first ) {
					select( first, false );
				}
				say( live, res.state === 'pending' ? t.pending : t.posted );
			}
		} catch ( e ) {
			say( msg, e.message || t.failed || '' );
		}
		if ( button ) {
			button.disabled = false;
		}
	}

	async function patch( id, data ) {
		return call( cfg, 'discussions/' + id, {
			method: 'PATCH',
			json: data,
		} );
	}

	async function refreshAround( el ) {
		const box = el.closest( '[data-rl-qa-thread]' );
		if ( box ) {
			const question = box.closest( '[data-rl-qa-post]' );
			if ( question ) {
				await thread( question.getAttribute( 'data-rl-qa-post' ), box );
				return;
			}
		}
		await load( page );
	}

	function edit( post ) {
		const body = post.querySelector( '[data-rl-qa-body]' );
		const raw = post.querySelector( '[data-rl-qa-raw]' );
		if (
			! body ||
			! raw ||
			post.querySelector( '.rooster-lms-lesson-qa__editing' )
		) {
			return;
		}
		const id = post.getAttribute( 'data-rl-qa-post' );
		const form = document.createElement( 'form' );
		form.className = 'rooster-lms-lesson-qa__editing';
		const area = document.createElement( 'textarea' );
		area.className = 'rooster-lms-textarea';
		area.rows = 4;
		area.value = raw.value;
		area.setAttribute( 'aria-label', t.save || '' );
		form.appendChild( area );
		if ( cfg.held ) {
			const help = document.createElement( 'p' );
			help.className = 'rooster-lms-field__help';
			help.textContent = t.editHelp || '';
			form.appendChild( help );
		}
		const save = document.createElement( 'button' );
		save.type = 'submit';
		save.className =
			'rooster-lms-button rooster-lms-button--primary rooster-lms-button--sm';
		save.textContent = t.save || '';
		const cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className =
			'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm';
		cancel.textContent = t.cancel || '';
		const msg = document.createElement( 'p' );
		msg.className = 'rooster-lms-message';
		msg.setAttribute( 'role', 'alert' );
		form.appendChild( save );
		form.appendChild( cancel );
		form.appendChild( msg );
		body.hidden = true;
		body.after( form );
		area.focus();
		cancel.addEventListener( 'click', () => {
			form.remove();
			body.hidden = false;
		} );
		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			if ( area.value.trim() === '' ) {
				say( msg, t.empty || '' );
				return;
			}
			save.disabled = true;
			try {
				const res = await patch( id, { body: area.value } );
				say(
					live,
					res.state === 'pending' && cfg.held ? t.reheld : t.edited
				);
				await refreshAround( post );
			} catch ( err ) {
				say( msg, err.message || t.failed || '' );
				save.disabled = false;
			}
		} );
	}

	root.addEventListener( 'submit', ( e ) => {
		const form = e.target.closest( '[data-rl-qa-form]' );
		if ( form ) {
			e.preventDefault();
			submit( form );
		}
	} );

	root.addEventListener( 'click', async ( e ) => {
		const target = e.target.closest( 'button' );
		if ( ! target || ! root.contains( target ) ) {
			return;
		}
		if ( target.hasAttribute( 'data-rl-qa-page' ) ) {
			await load(
				Number( target.getAttribute( 'data-rl-qa-page' ) ) || 1
			);
			return;
		}
		const post = target.closest( '[data-rl-qa-post]' );
		if ( ! post ) {
			return;
		}
		const id = () => post.getAttribute( 'data-rl-qa-post' );
		if ( target.hasAttribute( 'data-rl-qa-replies' ) ) {
			const box = post.querySelector( ':scope > [data-rl-qa-thread]' );
			if ( ! box ) {
				return;
			}
			const open = target.getAttribute( 'aria-expanded' ) === 'true';
			target.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
			if ( open ) {
				box.hidden = true;
			} else {
				await thread( id(), box );
			}
		} else if ( target.hasAttribute( 'data-rl-qa-edit' ) ) {
			edit( post );
		} else if ( target.hasAttribute( 'data-rl-qa-delete' ) ) {
			// FB10: the site's dialog.
			const sure = await ask( {
				question: t.confirm || '',
				confirm: t.delete || '',
				cancel: t.cancel || '',
				tone: 'destructive',
			} );
			if ( ! sure ) {
				return;
			}
			try {
				await call( cfg, 'discussions/' + id(), { method: 'DELETE' } );
				say( live, t.deleted || '' );
				await refreshAround( post );
			} catch ( err ) {
				say( live, err.message || t.failed || '' );
			}
		} else if ( target.hasAttribute( 'data-rl-qa-set' ) ) {
			const parts = target.getAttribute( 'data-rl-qa-set' ).split( ':' );
			const data = {};
			data[ parts[ 1 ] ] =
				parts[ 1 ] === 'state' ? parts[ 2 ] : parts[ 2 ] === '1';
			try {
				await patch( parts[ 0 ], data );
				await refreshAround( post );
			} catch ( err ) {
				say( live, err.message || t.failed || '' );
			}
		}
	} );
}

function init() {
	document.querySelectorAll( '[data-rl-qa-panel]' ).forEach( sidePanel );
	document.querySelectorAll( '[data-rl-qa]' ).forEach( qa );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
