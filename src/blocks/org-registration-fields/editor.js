/**
 * The Registration fields tab in the browser (REGF §3.8, RF-4), on both surfaces: the wp-admin card and the portal
 * tab render the same markup (Blocks\Render\OrgRegistrationFields::editor()); this module mounts on every
 * `[data-rl-regf]`. It moves rows (Move up / Move down, drag handles), shows the `above` box of a required level,
 * opens the Add / Edit dialog, asks R159 for a field's stored values when Delete opens, runs "Update fields from
 * template" (R157 preview, then apply), and builds R35 PATCH `registration` (collect()). The portal saves through the
 * store's saveRegistration (org-store.js); wp-admin saves here (save()). Hidden levels of an apparent root are never
 * rendered, so never sent.
 */
import {
	buildBody,
	dialogProblems,
	fieldFromDialog,
	formatCount,
	keyFollows,
	keyOf,
	mergeOrder,
	refusalLines,
	savedFields,
	syncGroups,
} from './helpers';

/**
 * The editor's configuration (data-rl-regf-config).
 *
 * @param {Element} root The editor.
 * @return {Object} Configuration.
 */
export function configOf( root ) {
	if ( ! root.rlRegf ) {
		let cfg = {};
		try {
			cfg = JSON.parse(
				root.getAttribute( 'data-rl-regf-config' ) || '{}'
			);
		} catch ( e ) {
			cfg = {};
		}
		root.rlRegf = {
			labels: {},
			reasons: {},
			order: [],
			...cfg,
			dirty: false,
			seq: 0,
		};
	}
	return root.rlRegf;
}

/**
 * A row's view data.
 *
 * @param {Element} li The row.
 * @return {Object} Data.
 */
function defOf( li ) {
	if ( ! li.rlDef ) {
		try {
			li.rlDef = JSON.parse( li.getAttribute( 'data-def' ) || '{}' );
		} catch ( e ) {
			li.rlDef = {};
		}
	}
	return li.rlDef;
}

/**
 * Stores a row's view data.
 *
 * @param {Element} li  The row.
 * @param {Object}  def Data.
 */
function setDef( li, def ) {
	li.rlDef = def;
	li.setAttribute( 'data-def', JSON.stringify( def ) );
}

/**
 * The rows of a section, in order.
 *
 * @param {Element} root    The editor.
 * @param {string}  section people | units | extras.
 * @return {Array<Element>} Rows.
 */
function rowsOf( root, section ) {
	const list = root.querySelector( `[data-rl-regf-list="${ section }"]` );
	return list
		? Array.from( list.children ).filter( ( el ) =>
				el.matches( 'li[data-key]' )
		  )
		: [];
}

/**
 * A row's mode (its checked radio; E-mail is always required).
 *
 * @param {Element} li The row.
 * @return {string} Mode.
 */
function modeOf( li ) {
	const checked = li.querySelector(
		'.rooster-lms-regf__modes input[type="radio"]:checked'
	);
	return checked ? checked.value : defOf( li ).mode || 'required';
}

/**
 * R35 PATCH `registration` from the rows the tab shows (the visible list, in the order to send).
 *
 * @param {Element} root The editor.
 * @return {Object} Body.
 */
export function collect( root ) {
	const cfg = configOf( root );
	const sections = {};
	const sectionOf = {};
	const byKey = {};
	[ 'people', 'units', 'extras' ].forEach( ( name ) => {
		sections[ name ] = rowsOf( root, name ).map( ( li ) => {
			const key = li.getAttribute( 'data-key' );
			byKey[ key ] = li;
			return key;
		} );
	} );
	( cfg.order || [] ).forEach( ( key ) => {
		sectionOf[ key ] =
			Object.keys( sections ).find( ( name ) =>
				sections[ name ].includes( key )
			) || ( /^x/.test( key ) ? 'extras' : '' );
	} );
	const order = mergeOrder( cfg.order || [], sectionOf, sections );
	const rows = order.map( ( key ) => {
		const li = byKey[ key ];
		const above = li.querySelector( '[data-rl-regf-above] input' );
		return {
			def: defOf( li ),
			mode: modeOf( li ),
			above: !! ( above && above.checked ),
		};
	} );
	const place = root.querySelector( '[data-rl-regf-place] input:checked' );
	return buildBody( cfg.rev, place ? place.value : '', rows );
}

/**
 * Sheet key => label shown, for the refusal and R157 sentences.
 *
 * @param {Element} root The editor.
 * @return {Object<string, string>} Names.
 */
export function namesOf( root ) {
	const out = {};
	root.querySelectorAll( 'li[data-key]' ).forEach( ( li ) => {
		const label = li.querySelector( '[data-rl-regf-label]' );
		out[ li.getAttribute( 'data-key' ) ] = label ? label.textContent : '';
	} );
	return out;
}

/**
 * Marks the editor changed (or saved).
 *
 * @param {Element} root  The editor.
 * @param {boolean} dirty Whether there are unsaved changes.
 */
function setDirty( root, dirty ) {
	configOf( root ).dirty = dirty;
	root.classList.toggle( 'is-dirty', dirty );
	// The vocabulary's rule 2: edited and not saved yet.
	if ( dirty ) {
		root.setAttribute( 'data-state', 'changed' );
	} else {
		root.removeAttribute( 'data-state' );
	}
}

/**
 * The status line.
 *
 * @param {Element} root  The editor.
 * @param {string}  text  Text.
 * @param {boolean} error Whether it is an error.
 */
function status( root, text, error = false ) {
	const el = root.querySelector( '[data-rl-regf-status]' );
	if ( el ) {
		el.textContent = text;
		el.classList.toggle( 'is-error', error );
		el.setAttribute( 'role', error ? 'alert' : 'status' );
	}
}

/**
 * A rooster-lms/v1 request with the REST nonce (and the portal's apparent root).
 *
 * @param {Element}     root   The editor.
 * @param {string}      method Method.
 * @param {string}      path   Path relative to the namespace.
 * @param {Object|null} body   JSON body.
 * @return {Promise<{ok: boolean, status: number, data: Object|null}>} Answer.
 */
export async function rest( root, method, path, body = null ) {
	const cfg = configOf( root );
	let url = ( cfg.restUrl || '' ) + path;
	const init = {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': cfg.nonce || '' },
	};
	const ar = document.querySelector( '[data-rl-ar]' );
	if ( ar && ar.getAttribute( 'data-rl-ar' ) ) {
		init.headers[ 'X-Rooster-Apparent-Root' ] =
			ar.getAttribute( 'data-rl-ar' );
	}
	if ( method === 'GET' ) {
		url +=
			( url.includes( '?' ) ? '&' : '?' ) +
			'lang=' +
			encodeURIComponent( cfg.lang || '' );
	} else {
		init.headers[ 'Content-Type' ] = 'application/json';
		init.body = JSON.stringify( {
			lang: cfg.lang || '',
			...( body || {} ),
		} );
	}
	const response = await fetch( url, init );
	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		data = null;
	}
	return { ok: response.ok, status: response.status, data };
}

/**
 * After a saved answer (R35's `registration`): the new rev, the new rows' IDs and slugs, the slugs that followed a
 * renamed label, the warnings; no unsaved changes.
 *
 * @param {Element} root The editor.
 * @param {Object}  view The answer's registration view.
 */
export function applySaved( root, view ) {
	if ( ! view || ! Array.isArray( view.fields ) ) {
		return;
	}
	const cfg = configOf( root );
	cfg.rev = Number( view.rev ) || 0;
	const rev = root.querySelector( '[data-rl-regf-rev]' );
	if ( rev ) {
		rev.value = String( cfg.rev );
	}
	const saved = savedFields( view.fields );
	rowsOf( root, 'extras' ).forEach( ( li, i ) => {
		const row = saved[ i ];
		if ( ! row ) {
			return;
		}
		const def = { ...defOf( li ), ...row, values: !! defOf( li ).values };
		delete def.shownSlug;
		delete def.autoKey;
		setDef( li, def );
		li.setAttribute( 'data-key', row.key );
		const order = li.querySelector( 'input[name="order[]"]' );
		if ( order ) {
			order.value = row.key;
		}
		li.querySelectorAll(
			'.rooster-lms-regf__modes input[type="radio"]'
		).forEach( ( input ) => {
			input.name = `mode[${ row.key }]`;
		} );
		const slug = li.querySelector( '[data-rl-regf-slug]' );
		if ( slug ) {
			slug.textContent = row.slug;
		}
	} );
	cfg.order = view.fields.map( ( row ) => row.key );
	renderWarnings( root, view.warnings || [] );
	setDirty( root, false );
}

/**
 * The reg_reach warnings after a save.
 *
 * @param {Element}       root     The editor.
 * @param {Array<Object>} warnings {reason, type, why}.
 */
function renderWarnings( root, warnings ) {
	const box = root.querySelector( '[data-rl-regf-warnings]' );
	if ( ! box ) {
		return;
	}
	const cfg = configOf( root );
	box.textContent = '';
	warnings.forEach( ( w ) => {
		const name = ( cfg.types || {} )[ 't' + w.type ];
		const tpl =
			w.why === 'placeable'
				? cfg.labels.reachPlaceable
				: cfg.labels.reachNameable;
		if ( ! name || ! tpl ) {
			return;
		}
		const attrs = {
			'data-warning': 'reg_reach',
			'data-type': String( w.type ),
		};
		const kit = window.roosterAdmin && window.roosterAdmin.ui;
		if ( kit ) {
			// Under the admin chrome: the kit's inline notice, as the server prints it there (UI-PLAN Phase 4's tail).
			box.appendChild(
				kit.notice( tpl.replace( '%s', name ), 'warning', {
					inline: true,
					attrs,
				} )
			);
			return;
		}
		const p = document.createElement( 'p' );
		p.className = 'rooster-lms-notice rooster-lms-notice--warning';
		p.setAttribute( 'data-warning', attrs[ 'data-warning' ] );
		p.setAttribute( 'data-type', attrs[ 'data-type' ] );
		p.textContent = tpl.replace( '%s', name );
		box.appendChild( p );
	} );
}

/**
 * Where a dialog's error line takes its words: the admin chrome kit's notice keeps its icon and puts them in its text
 * (the server prints that notice under the chrome); our line is the paragraph itself.
 *
 * @param {Element} line The [data-rl-regf-dialog-error] element.
 * @return {Element} The element whose text is the error.
 */
function errorWords( line ) {
	return line.querySelector( '.rooster-admin-notice__text' ) || line;
}

/**
 * Shows a refused or failed save.
 *
 * @param {Element} root The editor.
 * @param {Object}  res  The answer.
 * @return {string} The sentences shown.
 */
export function showRefusal( root, res ) {
	const cfg = configOf( root );
	const data = ( res && res.data ) || {};
	let text = '';
	if ( data.code === 'rest_cookie_invalid_nonce' ) {
		text = cfg.labels.expired;
	} else {
		const extra = data.data || {};
		const reasons = { ...cfg.reasons };
		if ( res && res.status === 409 && ! extra.reason ) {
			extra.reason = 'stale';
		}
		text =
			refusalLines(
				{ ...data, data: extra },
				reasons,
				namesOf( root )
			).join( ' ' ) || cfg.labels.error;
	}
	status( root, text, true );
	return text;
}

/**
 * wp-admin's save: R35 PATCH `registration`, then the answer applied in place.
 *
 * @param {Element} root The editor.
 * @return {Promise<boolean>} Whether it saved.
 */
export async function save( root ) {
	const cfg = configOf( root );
	if ( cfg.busy ) {
		return false;
	}
	cfg.busy = true;
	status( root, cfg.labels.saving || '' );
	let res;
	try {
		res = await rest( root, 'PATCH', `orgs/${ cfg.orgId }/settings`, {
			registration: collect( root ),
		} );
	} catch ( e ) {
		res = { ok: false, status: 0, data: null };
	}
	cfg.busy = false;
	if ( ! res.ok || ! res.data || ! res.data.registration ) {
		showRefusal( root, res );
		return false;
	}
	applySaved( root, res.data.registration );
	status( root, cfg.labels.saved || '' );
	return true;
}

/**
 * Moves a row up or down within its section.
 *
 * @param {Element} li  The row.
 * @param {number}  dir -1 up, 1 down.
 */
function move( li, dir ) {
	const list = li.parentElement;
	const rows = Array.from( list.children ).filter(
		( el ) => el.matches( 'li[data-key]' ) && ! el.hidden
	);
	const i = rows.indexOf( li );
	const j = i + dir;
	if ( i < 0 || j < 0 || j >= rows.length ) {
		return;
	}
	if ( dir < 0 ) {
		list.insertBefore( li, rows[ j ] );
	} else {
		list.insertBefore( li, rows[ j ].nextSibling );
	}
	const button = li.querySelector(
		`[data-move="${ dir < 0 ? 'up' : 'down' }"]`
	);
	if ( button ) {
		button.focus();
	}
}

/**
 * Shows or hides the parts that depend on a level's mode (the `above` box, the "no unit of this type" warning).
 *
 * @param {Element} li The row.
 */
function syncRow( li ) {
	const def = defOf( li );
	const required = modeOf( li ) === 'required';
	const above = li.querySelector( '[data-rl-regf-above]' );
	if ( above ) {
		above.hidden = ! required;
	}
	const none = li.querySelector( '[data-warning="no_units"]' );
	if ( none ) {
		none.hidden = ! (
			required &&
			def.entry === 'level' &&
			Number( def.units ) === 0
		);
	}
}

/**
 * Opens a dialog (showModal where the browser has it).
 *
 * @param {HTMLDialogElement} dialog Dialog.
 */
function openDialog( dialog ) {
	const error = dialog.querySelector( '[data-rl-regf-dialog-error]' );
	if ( error ) {
		error.hidden = true;
		errorWords( error ).textContent = '';
	}
	if ( typeof dialog.showModal === 'function' ) {
		if ( ! dialog.open ) {
			dialog.showModal();
		}
	} else {
		dialog.setAttribute( 'open', '' );
	}
}

/**
 * Closes a dialog.
 *
 * @param {HTMLDialogElement} dialog Dialog.
 */
function closeDialog( dialog ) {
	if ( typeof dialog.close === 'function' && dialog.open ) {
		dialog.close();
	} else {
		dialog.removeAttribute( 'open' );
	}
}

/**
 * A dialog's error line.
 *
 * @param {Element} dialog Dialog.
 * @param {string}  text   Text ('' hides it).
 */
function dialogError( dialog, text ) {
	const el = dialog.querySelector( '[data-rl-regf-dialog-error]' );
	if ( el ) {
		errorWords( el ).textContent = text;
		el.hidden = ! text;
	}
}

/**
 * Shows the dialog's settings of a kind (data-kinds lists the kinds a part belongs to).
 *
 * @param {Element} dialog Dialog.
 */
function showKind( dialog ) {
	const kind = dialog.querySelector( '[name="kind"]' ).value;
	dialog.querySelectorAll( '[data-kinds]' ).forEach( ( el ) => {
		el.hidden = ! el
			.getAttribute( 'data-kinds' )
			.split( ' ' )
			.includes( kind );
	} );
}

/**
 * Adds a choice row to the dialog.
 *
 * @param {Element} dialog Dialog.
 * @param {Object}  opt    {id, key, label, retired}.
 * @return {Element} The row.
 */
function addOption( dialog, opt ) {
	const tpl = dialog.querySelector( 'template[data-rl-regf-opt]' );
	const li = tpl.content.firstElementChild.cloneNode( true );
	li.rlOpt = { id: Number( opt.id ) || 0, key: opt.key || '' };
	li.querySelector( '[data-rl-regf-opt-label]' ).value = opt.label || '';
	li.querySelector( '[data-rl-regf-opt-retired]' ).checked = !! opt.retired;
	dialog.querySelector( '[data-rl-regf-opts]' ).appendChild( li );
	return li;
}

/**
 * Fills the Add / Edit dialog.
 *
 * @param {Element}     root   The editor.
 * @param {Element}     dialog Dialog.
 * @param {Object|null} def    The field (null = new).
 */
function fillFieldDialog( root, dialog, def ) {
	const cfg = configOf( root );
	const d = def || {
		kind: 'text',
		label: '',
		slug: '',
		help: '',
		max: 190,
		unique: false,
		options: [],
	};
	const set = ( name, value ) => {
		const el = dialog.querySelector( `[name="${ name }"]` );
		if ( el ) {
			if ( el.type === 'checkbox' ) {
				el.checked = !! value;
			} else {
				el.value =
					value === undefined || value === null
						? ''
						: String( value );
			}
		}
	};
	dialog.querySelector( '[data-rl-regf-dialog-title]' ).textContent = def
		? cfg.labels.editField
		: cfg.labels.addField;
	set( 'label', d.label );
	set( 'key', d.shownSlug || d.slug || '' );
	set( 'kind', d.kind );
	set( 'help', d.help );
	set( 'max', d.kind === 'text' ? d.max || 190 : 190 );
	set( 'min_date', d.kind === 'date' ? d.min : '' );
	set( 'max_date', d.kind === 'date' ? d.max : '' );
	set( 'unique', d.unique );
	set( 'ordered', d.ordered );
	// The kind cannot change while members have values (reg_kind_values).
	dialog.querySelector( '[name="kind"]' ).disabled = !! ( def && def.values );
	const opts = dialog.querySelector( '[data-rl-regf-opts]' );
	opts.textContent = '';
	( d.options || [] ).forEach( ( opt ) => addOption( dialog, opt ) );
	const key = dialog.querySelector( '[name="key"]' );
	// The key follows the label until it is typed by hand (Slug::follows()).
	key.rlFollows = ! def || keyFollows( def.slug, def.label );
	key.rlLabel = d.label;
	showKind( dialog );
}

/**
 * The dialog's values.
 *
 * @param {Element} dialog Dialog.
 * @return {Object} Values for fieldFromDialog().
 */
function dialogValues( dialog ) {
	const val = ( name ) => {
		const el = dialog.querySelector( `[name="${ name }"]` );
		if ( ! el ) {
			return '';
		}
		return el.type === 'checkbox' ? el.checked : el.value;
	};
	return {
		label: val( 'label' ),
		key: val( 'key' ),
		kind: val( 'kind' ),
		help: val( 'help' ),
		max: val( 'max' ),
		min_date: val( 'min_date' ),
		max_date: val( 'max_date' ),
		unique: val( 'unique' ),
		ordered: val( 'ordered' ),
		options: Array.from(
			dialog.querySelectorAll( '[data-rl-regf-opts] > li' )
		).map( ( li ) => ( {
			id: ( li.rlOpt && li.rlOpt.id ) || 0,
			key: ( li.rlOpt && li.rlOpt.key ) || '',
			label: li.querySelector( '[data-rl-regf-opt-label]' ).value,
			retired: li.querySelector( '[data-rl-regf-opt-retired]' ).checked,
		} ) ),
	};
}

/**
 * Writes a field into its row (a new row from the template when $li is null).
 *
 * @param {Element}      root The editor.
 * @param {Element|null} li   The row.
 * @param {Object}       def  The field.
 * @return {Element} The row.
 */
function writeRow( root, li, def ) {
	const cfg = configOf( root );
	let row = li;
	if ( ! row ) {
		const tpl = root.querySelector( 'template[data-rl-regf-new]' );
		row = tpl.content.firstElementChild.cloneNode( true );
		cfg.seq += 1;
		const key = 'new' + cfg.seq;
		row.setAttribute( 'data-key', key );
		row.querySelectorAll(
			'.rooster-lms-regf__modes input[type="radio"]'
		).forEach( ( input ) => {
			input.name = `mode[${ key }]`;
		} );
		root.querySelector( '[data-rl-regf-list="extras"]' ).appendChild( row );
		const empty = root.querySelector( '[data-rl-regf-empty]' );
		if ( empty ) {
			empty.hidden = true;
		}
	}
	setDef( row, def );
	row.querySelector( '[data-rl-regf-label]' ).textContent = def.label;
	const kind = row.querySelector( '[data-rl-regf-kind]' );
	if ( kind ) {
		kind.textContent = ( cfg.labels.kinds || {} )[ def.kind ] || def.kind;
	}
	const slug = row.querySelector( '[data-rl-regf-slug]' );
	if ( slug ) {
		slug.textContent = def.shownSlug || def.slug || '';
	}
	return row;
}

/**
 * Wires one editor.
 *
 * @param {Element} root The editor.
 */
export function mount( root ) {
	if ( root.rlMounted ) {
		return;
	}
	root.rlMounted = true;
	// The portal store's saveRegistration borrows these (org-store.js stays free of this module).
	root.rlRegfApi = {
		collect: () => collect( root ),
		applySaved: ( view ) => applySaved( root, view ),
	};
	const cfg = configOf( root );
	const form = root.querySelector( '[data-rl-regf-form]' );
	const fieldDialog = root.querySelector( '[data-rl-regf-field-dialog]' );
	const deleteDialog = root.querySelector( '[data-rl-regf-delete-dialog]' );
	const syncDialog = root.querySelector( '[data-rl-regf-sync-dialog]' );
	let editing = null;
	let deleting = null;
	let syncPreview = null;

	root.querySelectorAll( 'li[data-key]' ).forEach( syncRow );

	root.addEventListener( 'change', ( event ) => {
		const li = event.target.closest( 'li[data-key]' );
		if ( li && form.contains( li ) ) {
			syncRow( li );
		}
		if ( form.contains( event.target ) ) {
			setDirty( root, true );
		}
	} );

	root.addEventListener( 'click', ( event ) => {
		const target = event.target.closest( 'button' );
		if ( ! target || ! root.contains( target ) ) {
			return;
		}
		const li = target.closest( 'li[data-key]' );
		if ( target.hasAttribute( 'data-move' ) && li ) {
			move( li, target.getAttribute( 'data-move' ) === 'up' ? -1 : 1 );
			setDirty( root, true );
		} else if ( target.hasAttribute( 'data-rl-regf-add' ) && fieldDialog ) {
			editing = null;
			fillFieldDialog( root, fieldDialog, null );
			openDialog( fieldDialog );
		} else if (
			target.hasAttribute( 'data-rl-regf-edit' ) &&
			li &&
			fieldDialog
		) {
			editing = li;
			fillFieldDialog( root, fieldDialog, defOf( li ) );
			openDialog( fieldDialog );
		} else if (
			target.hasAttribute( 'data-rl-regf-delete' ) &&
			li &&
			deleteDialog
		) {
			deleting = li;
			openDelete( li );
		} else if ( target.hasAttribute( 'data-rl-regf-sync' ) && syncDialog ) {
			openSync();
		} else if ( target.hasAttribute( 'data-rl-regf-cancel' ) ) {
			closeDialog( target.closest( 'dialog' ) );
		} else if ( target.hasAttribute( 'data-rl-regf-opt-add' ) ) {
			addOption( fieldDialog, { label: '' } )
				.querySelector( 'input' )
				.focus();
		} else if ( target.hasAttribute( 'data-opt-move' ) ) {
			const opt = target.closest( 'li' );
			const up = target.getAttribute( 'data-opt-move' ) === 'up';
			const sibling = up
				? opt.previousElementSibling
				: opt.nextElementSibling;
			if ( sibling ) {
				opt.parentElement.insertBefore(
					opt,
					up ? sibling : sibling.nextSibling
				);
				target.focus();
			}
		}
	} );

	// Drag and drop within a section (the handles; Move up / Move down are the keyboard way).
	let dragged = null;
	root.addEventListener( 'dragstart', ( event ) => {
		const handle =
			event.target.closest &&
			event.target.closest( '[data-rl-regf-handle]' );
		if ( ! handle ) {
			return;
		}
		dragged = handle.closest( 'li[data-key]' );
		dragged.classList.add( 'is-dragging' );
		dragged.setAttribute( 'data-state', 'dragging' );
		if ( event.dataTransfer ) {
			event.dataTransfer.effectAllowed = 'move';
			event.dataTransfer.setData(
				'text/plain',
				dragged.getAttribute( 'data-key' )
			);
		}
	} );
	root.addEventListener( 'dragover', ( event ) => {
		const over =
			event.target.closest && event.target.closest( 'li[data-key]' );
		if (
			! dragged ||
			! over ||
			over === dragged ||
			over.parentElement !== dragged.parentElement
		) {
			return;
		}
		event.preventDefault();
		const box = over.getBoundingClientRect();
		const after = event.clientY > box.top + box.height / 2;
		over.parentElement.insertBefore(
			dragged,
			after ? over.nextSibling : over
		);
	} );
	root.addEventListener( 'dragend', () => {
		if ( dragged ) {
			dragged.classList.remove( 'is-dragging' );
			dragged.removeAttribute( 'data-state' );
			dragged = null;
			setDirty( root, true );
		}
	} );

	if ( fieldDialog ) {
		const label = fieldDialog.querySelector( '[name="label"]' );
		const key = fieldDialog.querySelector( '[name="key"]' );
		label.addEventListener( 'input', () => {
			if ( key.rlFollows ) {
				key.value = keyOf( label.value );
			}
		} );
		key.addEventListener( 'input', () => {
			key.rlFollows =
				key.value === '' || key.value === keyOf( label.value );
		} );
		fieldDialog
			.querySelector( '[name="kind"]' )
			.addEventListener( 'change', () => showKind( fieldDialog ) );
		fieldDialog
			.querySelector( 'form' )
			.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				const values = dialogValues( fieldDialog );
				if ( key.rlFollows && editing ) {
					// A key that follows is the server's to derive (FieldInput::key()).
					values.key = defOf( editing ).slug;
				}
				const def = fieldFromDialog(
					values,
					editing ? defOf( editing ) : null
				);
				const others = Array.from(
					root.querySelectorAll( 'li[data-key]' )
				)
					.filter( ( li ) => li !== editing )
					.map( ( li ) => {
						const el = li.querySelector( '[data-rl-regf-label]' );
						return el ? el.textContent : '';
					} );
				const problems = dialogProblems( def, others, cfg.labels );
				if ( problems.length ) {
					dialogError( fieldDialog, problems.join( ' ' ) );
					return;
				}
				const row = writeRow( root, editing, def );
				syncRow( row );
				setDirty( root, true );
				closeDialog( fieldDialog );
				const focus = row.querySelector( '[data-rl-regf-edit]' );
				if ( focus ) {
					focus.focus();
				}
			} );
	}

	/**
	 * Opens Delete with the field's stored values (R159; a new field has none).
	 *
	 * @param {Element} li The row.
	 */
	async function openDelete( li ) {
		const text = deleteDialog.querySelector( '[data-rl-regf-delete-text]' );
		const def = defOf( li );
		openDialog( deleteDialog );
		if ( ! ( Number( def.id ) > 0 ) ) {
			text.textContent = cfg.labels.deleteNone;
			return;
		}
		text.textContent = cfg.labels.counting || text.textContent;
		try {
			const res = await rest(
				root,
				'GET',
				`orgs/${ cfg.orgId }/registration/fields/${ def.id }/values`
			);
			const count =
				res.ok && res.data ? Number( res.data.count ) || 0 : -1;
			if ( count < 0 ) {
				text.textContent = cfg.labels.error;
			} else {
				text.textContent = count
					? cfg.labels.deleteCount.replace(
							'%s',
							formatCount( count, cfg.lang )
					  )
					: cfg.labels.deleteNone;
			}
		} catch ( e ) {
			text.textContent = cfg.labels.error;
		}
	}

	if ( deleteDialog ) {
		deleteDialog
			.querySelector( 'form' )
			.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				if ( deleting ) {
					deleting.remove();
					deleting = null;
					setDirty( root, true );
					const empty = root.querySelector( '[data-rl-regf-empty]' );
					if ( empty ) {
						empty.hidden = rowsOf( root, 'extras' ).length > 0;
					}
				}
				closeDialog( deleteDialog );
			} );
	}

	/**
	 * Opens "Update fields from template": R157's preview (the only place the template body is read).
	 */
	async function openSync() {
		const body = syncDialog.querySelector( '[data-rl-regf-sync-body]' );
		const confirm = syncDialog.querySelector( '[data-rl-regf-confirm]' );
		syncPreview = null;
		confirm.disabled = true;
		openDialog( syncDialog );
		if ( cfg.dirty ) {
			body.textContent = cfg.labels.unsaved;
			return;
		}
		const res = await rest(
			root,
			'POST',
			`orgs/${ cfg.orgId }/registration/sync`,
			{ preview: true }
		).catch( () => null );
		body.textContent = '';
		if ( ! res || ! res.ok || ! res.data ) {
			dialogError( syncDialog, cfg.labels.error );
			return;
		}
		const groups = syncGroups( res.data, cfg.labels, namesOf( root ) );
		if ( ! groups.length ) {
			const p = document.createElement( 'p' );
			p.textContent = cfg.labels.nothing;
			body.appendChild( p );
			return;
		}
		groups.forEach( ( group ) => {
			const h = document.createElement( 'h3' );
			h.textContent = group.title;
			const ul = document.createElement( 'ul' );
			group.items.forEach( ( item ) => {
				const li = document.createElement( 'li' );
				li.textContent = item;
				ul.appendChild( li );
			} );
			body.appendChild( h );
			body.appendChild( ul );
		} );
		syncPreview = res.data;
		confirm.disabled = false;
	}

	if ( syncDialog ) {
		syncDialog
			.querySelector( 'form' )
			.addEventListener( 'submit', async ( event ) => {
				event.preventDefault();
				if ( ! syncPreview ) {
					closeDialog( syncDialog );
					return;
				}
				const res = await rest(
					root,
					'POST',
					`orgs/${ cfg.orgId }/registration/sync`,
					{ preview: false }
				).catch( () => null );
				if ( ! res || ! res.ok ) {
					dialogError(
						syncDialog,
						( res && showRefusal( root, res ) ) || cfg.labels.error
					);
					return;
				}
				// The server renders the updated list.
				window.location.reload();
			} );
	}

	if ( cfg.surface === 'admin' && form ) {
		// wp-admin: R35 PATCH in place (refusals inline, nothing lost); without JavaScript the form posts to admin-post.
		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			save( root );
		} );
	}
}

/**
 * Mounts every editor of the page.
 */
export function mountAll() {
	document.querySelectorAll( '[data-rl-regf]' ).forEach( mount );
}

if ( typeof document !== 'undefined' ) {
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mountAll );
	} else {
		mountAll();
	}
}
