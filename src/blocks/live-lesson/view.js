/**
 * The live lesson page (Live\Lesson\LessonView): the trainer's actions (Start, End, Add material, Attach recording,
 * check-in QR, Add next lesson), the learner's check-in, and the poll of the state (R112 GET /state): every 30 s while
 * live the materials list is refreshed in place; a change of phase renders the page again once (never in a loop).
 */
import { ask } from '../shared/ask';
import {
	chunkCount,
	chunkRange,
	differsFromRendered,
	errorText,
	isRecording,
	needsReload,
	nextDelay,
	percent,
	reloadAllowed,
	signature,
	uploadId,
} from './lib';

/**
 * A REST call with the page's nonce.
 *
 * @param {Object} cfg       Config.
 * @param {string} path      Path under rooster-lms/v1/.
 * @param {Object} [options] fetch() options.
 * @return {Promise<Object>} JSON body; rejects with an Error carrying the message.
 */
async function call( cfg, path, options = {} ) {
	const headers = Object.assign(
		{ 'X-WP-Nonce': cfg.nonce },
		options.headers || {}
	);
	const response = await window.fetch( cfg.rest + path, {
		credentials: 'same-origin',
		...options,
		headers,
	} );
	let body = null;
	try {
		body = await response.json();
	} catch ( e ) {
		body = null;
	}
	if ( ! response.ok ) {
		throw new Error( errorText( body, cfg.i18n.failed ) );
	}
	return body;
}

/**
 * Writes a message in the nearest message slot of an element.
 *
 * @param {Element} el   Element.
 * @param {string}  text Text.
 */
function say( el, text ) {
	const scope = el.closest( 'section, form' ) || el;
	const slot =
		scope.querySelector( '[data-rl-lesson-msg]' ) ||
		el
			.closest( '[data-rl-lesson]' )
			.querySelector( '[data-rl-lesson-msg]' );
	if ( slot ) {
		slot.textContent = text;
	}
}

/**
 * Renders the page again (once per RELOAD_GUARD per occurrence).
 *
 * @param {Object} cfg Config.
 */
function reload( cfg ) {
	const key = 'rl-lesson-reload-' + cfg.occurrence;
	let last = null;
	try {
		last = Number( window.sessionStorage.getItem( key ) ) || null;
	} catch ( e ) {
		last = null;
	}
	if ( ! reloadAllowed( last, Date.now() ) ) {
		return;
	}
	try {
		window.sessionStorage.setItem( key, String( Date.now() ) );
	} catch ( e ) {
		// Private mode: the guard is the poll's own delay.
	}
	window.location.reload();
}

/**
 * Replaces the materials list from the poll's answer.
 *
 * @param {Element} root Root.
 * @param {Object}  cfg  Config.
 * @param {Array}   list Materials.
 */
function renderMaterials( root, cfg, list ) {
	const ul = root.querySelector( '[data-rl-lesson-materials]' );
	if ( ! ul ) {
		return;
	}
	const doc = root.ownerDocument;
	ul.textContent = '';
	list.forEach( ( m ) => {
		const li = doc.createElement( 'li' );
		li.className = 'rooster-lms-live-lesson__item';
		li.dataset.id = String( m.id );
		const a = doc.createElement( 'a' );
		a.href = m.url;
		a.textContent = m.title;
		if ( ! m.file ) {
			a.target = '_blank';
			a.rel = 'noopener nofollow';
		}
		li.appendChild( a );
		if ( cfg.trainer ) {
			const badge = doc.createElement( 'span' );
			badge.className =
				'rooster-lms-badge rooster-lms-badge--secondary rooster-lms-badge--sm';
			badge.textContent = cfg.i18n[ m.release ] || '';
			const remove = doc.createElement( 'button' );
			remove.type = 'button';
			remove.className =
				'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm';
			remove.dataset.rlLessonRemove = String( m.id );
			remove.textContent = cfg.i18n.remove;
			li.append( ' ', badge, ' ', remove );
		}
		ul.appendChild( li );
	} );
	const empty = root.querySelector( '[data-rl-lesson-empty]' );
	if ( empty ) {
		empty.hidden = list.length > 0;
	}
}

/**
 * The materials list as the page rendered it: {id, title} per item.
 *
 * @param {Element} root Root.
 * @return {Array} List.
 */
function renderedMaterials( root ) {
	const ul = root.querySelector( '[data-rl-lesson-materials]' );
	if ( ! ul ) {
		return [];
	}
	return Array.from( ul.querySelectorAll( 'li[data-id]' ) ).map( ( li ) => {
		const a = li.querySelector( 'a' );
		return { id: li.dataset.id, title: a ? a.textContent : '' };
	} );
}

/**
 * The poll loop of one root.
 *
 * @param {Element} root Root.
 * @param {Object}  cfg  Config.
 */
function poll( root, cfg ) {
	let skew = cfg.now ? cfg.now - Date.now() : 0;
	let last = null;
	let every = 30;
	const schedule = ( phase ) => {
		const delay = nextDelay( phase, Date.now() + skew, {
			openAt: cfg.openAt,
			endAt: cfg.endAt,
			poll: every,
		} );
		if ( delay !== null ) {
			window.setTimeout( tick, delay );
		}
	};
	const tick = async () => {
		if ( root.ownerDocument.hidden && cfg.phase !== 'live' ) {
			schedule( cfg.phase );
			return;
		}
		let state;
		try {
			state = await call(
				cfg,
				'live/occurrences/' +
					cfg.occurrence +
					'/state?t=' +
					encodeURIComponent( cfg.token )
			);
		} catch ( e ) {
			schedule( cfg.phase );
			return;
		}
		skew = state.now - Date.now();
		every = state.poll || 30;
		if ( needsReload( cfg.phase, state.phase ) ) {
			reload( cfg );
			return;
		}
		const sig = signature( state.materials );
		if ( sig !== last ) {
			// The first answer renders only when it differs from the page (a material added since the page loaded).
			if (
				last !== null ||
				differsFromRendered(
					renderedMaterials( root ),
					state.materials
				)
			) {
				renderMaterials( root, cfg, state.materials );
			}
			last = sig;
		}
		schedule( state.phase );
	};
	if ( cfg.occurrence && cfg.token ) {
		schedule( cfg.phase );
	}
}

/**
 * Uploads a recording in chunks, then attaches it.
 *
 * @param {Object}  cfg  Config.
 * @param {File}    file File.
 * @param {Element} bar  Progress element.
 * @return {Promise<Object>} The last answer.
 */
async function uploadRecording( cfg, file, bar ) {
	const total = chunkCount( file.size, cfg.chunk );
	const id = uploadId( window.crypto );
	let answer = null;
	bar.hidden = false;
	for ( let i = 0; i < total; i++ ) {
		const [ start, end ] = chunkRange( i, file.size, cfg.chunk );
		const form = new window.FormData();
		form.append( 'file', file.slice( start, end ), file.name );
		form.append( 'upload_id', id );
		form.append( 'chunk', String( i ) );
		form.append( 'chunks', String( total ) );
		form.append( 'name', file.name );
		answer = await call(
			cfg,
			'live/occurrences/' + cfg.occurrence + '/recording',
			{ method: 'POST', body: form }
		);
		bar.value = percent( i + 1, total );
	}
	return answer;
}

/**
 * The actions of one root.
 *
 * @param {Element} root Root.
 * @param {Object}  cfg  Config.
 */
function bind( root, cfg ) {
	// The trainer's Start button enables itself at its time (no reload).
	root.querySelectorAll( '[data-enable-at]' ).forEach( ( button ) => {
		const wait =
			Number( button.dataset.enableAt ) -
			( Date.now() + ( cfg.now - Date.now() ) );
		if ( wait > 0 && wait < 2147e6 ) {
			window.setTimeout(
				() => button.removeAttribute( 'disabled' ),
				wait
			);
		}
	} );

	root.addEventListener( 'click', async ( event ) => {
		const target = event.target.closest(
			'[data-rl-lesson-action], [data-rl-lesson-remove]'
		);
		if ( ! target || target.disabled ) {
			return;
		}
		event.preventDefault();
		const action = target.dataset.rlLessonAction;
		try {
			if ( target.dataset.rlLessonRemove ) {
				const sure = await ask( {
					question: cfg.i18n.confirmRemove,
					confirm: cfg.i18n.remove,
					cancel: cfg.i18n.keep,
					tone: 'destructive',
				} );
				if ( ! sure ) {
					return;
				}
				await call(
					cfg,
					'lessons/' +
						cfg.unit +
						'/materials/' +
						target.dataset.rlLessonRemove,
					{ method: 'DELETE' }
				);
				target.closest( 'li' ).remove();
				say( root, cfg.i18n.removed );
			} else if ( action === 'start' || action === 'end' ) {
				if (
					action === 'end' &&
					! ( await ask( {
						question: cfg.i18n.confirmEnd,
						confirm: cfg.i18n.endNow,
						cancel: cfg.i18n.keep,
						tone: 'destructive',
					} ) )
				) {
					return;
				}
				target.disabled = true;
				await call(
					cfg,
					'live/occurrences/' + cfg.occurrence + '/phase',
					{
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify( { action } ),
					}
				);
				window.location.reload();
			} else if ( action === 'detach' ) {
				const sure = await ask( {
					question: cfg.i18n.confirmDetach,
					confirm: cfg.i18n.remove,
					cancel: cfg.i18n.keep,
					tone: 'destructive',
				} );
				if ( ! sure ) {
					return;
				}
				await call(
					cfg,
					'live/occurrences/' + cfg.occurrence + '/recording',
					{ method: 'DELETE' }
				);
				window.location.reload();
			} else if ( action === 'qr' ) {
				const box = root.querySelector( '[data-rl-lesson-qr]' );
				if ( ! box.hidden ) {
					box.hidden = true;
					return;
				}
				const code = await call(
					cfg,
					'live/occurrences/' + cfg.occurrence + '/checkin-code'
				);
				const doc = new window.DOMParser().parseFromString(
					code.svg,
					'image/svg+xml'
				);
				box.textContent = '';
				box.appendChild(
					root.ownerDocument.importNode( doc.documentElement, true )
				);
				const link = root.ownerDocument.createElement( 'p' );
				link.className = 'rooster-lms-live-lesson__hint';
				link.textContent = code.url;
				box.appendChild( link );
				box.hidden = false;
			} else if ( action === 'checkin' ) {
				target.disabled = true;
				const result = await call(
					cfg,
					'live/checkin/' +
						encodeURIComponent( target.dataset.token ),
					{ method: 'POST' }
				);
				say(
					target,
					result.status === 'late'
						? cfg.i18n.late
						: cfg.i18n.checkedIn
				);
			}
		} catch ( e ) {
			target.disabled = false;
			say( target, e.message || cfg.i18n.failed );
		}
	} );

	root.addEventListener( 'submit', async ( event ) => {
		const form = event.target.closest( '[data-rl-lesson-form]' );
		if ( ! form ) {
			return;
		}
		event.preventDefault();
		const kind = form.dataset.rlLessonForm;
		const submit = form.querySelector( '[type="submit"]' );
		if ( submit ) {
			submit.disabled = true;
		}
		try {
			if ( kind === 'material' ) {
				const data = new window.FormData( form );
				const file =
					form.querySelector( 'input[type="file"]' ).files[ 0 ];
				if ( ! file && ! data.get( 'url' ) ) {
					throw new Error( cfg.i18n.pick );
				}
				if ( ! file ) {
					data.delete( 'file' );
				}
				await call( cfg, 'lessons/' + cfg.unit + '/materials', {
					method: 'POST',
					body: data,
				} );
				form.reset();
				say( form, cfg.i18n.added );
				// The list refreshes from the poll's answer at once.
				const state = await call(
					cfg,
					'live/occurrences/' +
						cfg.occurrence +
						'/state?t=' +
						encodeURIComponent( cfg.token )
				);
				renderMaterials( root, cfg, state.materials );
			} else if ( kind === 'recording' ) {
				const file =
					form.querySelector( 'input[type="file"]' ).files[ 0 ];
				const url = form.querySelector( 'input[name="url"]' ).value;
				if ( file ) {
					if ( ! isRecording( file.name ) ) {
						throw new Error( cfg.i18n.pick );
					}
					if ( file.size > cfg.maxBytes ) {
						throw new Error( cfg.i18n.tooBig );
					}
					await uploadRecording(
						cfg,
						file,
						form.querySelector( '[data-rl-lesson-progress]' )
					);
				} else if ( url ) {
					await call(
						cfg,
						'live/occurrences/' + cfg.occurrence + '/recording',
						{
							method: 'POST',
							headers: { 'Content-Type': 'application/json' },
							body: JSON.stringify( { url } ),
						}
					);
				} else {
					throw new Error( cfg.i18n.pick );
				}
				say( form, cfg.i18n.attached );
				window.location.reload();
			} else if ( kind === 'next' ) {
				const data = new window.FormData( form );
				const made = await call( cfg, 'lessons/' + cfg.unit + '/next', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						starts_local: String(
							data.get( 'starts_local' ) || ''
						),
						copy_materials: data.get( 'copy_materials' ) === '1',
					} ),
				} );
				say( form, cfg.i18n.nextAdded );
				if ( made.url ) {
					// S1f: the new lesson opens at its "Tell earlier learners" form.
					window.location.assign( made.url + '#rooster-lms-tell' );
				}
			}
		} catch ( e ) {
			say( form, e.message || cfg.i18n.failed );
		} finally {
			if ( submit ) {
				submit.disabled = false;
			}
		}
	} );
}

/**
 * Starts every live lesson root of a document.
 *
 * @param {Document} doc Document.
 */
export function init( doc ) {
	doc.querySelectorAll( '[data-rl-lesson]' ).forEach( ( root ) => {
		if ( root.dataset.rlLessonReady ) {
			return;
		}
		root.dataset.rlLessonReady = '1';
		let cfg;
		try {
			cfg = JSON.parse( root.dataset.rlLesson );
		} catch ( e ) {
			return;
		}
		bind( root, cfg );
		poll( root, cfg );
	} );
}

if ( typeof window !== 'undefined' && window.document ) {
	if ( window.document.readyState === 'loading' ) {
		window.document.addEventListener( 'DOMContentLoaded', () =>
			init( window.document )
		);
	} else {
		init( window.document );
	}
}
