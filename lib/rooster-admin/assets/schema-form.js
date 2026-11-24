/**
 * The schema form (0.102.0, CONTRACT §8.14): a record's form drawn from its JSON Schema and its value, refilled for
 * each record a row opens (Rooster One Pro's «Registered data»). The product owns the dialog, the save and the server;
 * this draws the fields with the kit's twins, reads them back as typed JSON merged into the value it was given, and
 * shows the errors (the server's by JSON Pointer, the browser's own checks) through the states script.
 *
 *     const form = roosterAdmin.schemaForm.render( slot, { schema, value, languages: [ 'en', 'el' ], name: 'record', id } );
 *     form.getValue(); form.setValue( value ); form.setValue( value, { settle: false } ); form.check();
 *     form.errors( [ { path: '/inspired/el', message: 'Too long.' } ] ); form.clear(); form.settle(); form.dirty();
 *     form.busy( true ); form.element;
 *
 * The root is any node. Each node draws by its type (the contract's table): a string an input (a textarea past 160
 * characters or by hint), an enum the searchable select (its value given back in the schema's type), a list of
 * strings the chips, a list with an enum a multiple select, a boolean a switch, a number a number input, an object
 * with `x-ui.widget: languages` the language tabs, an object with properties a group, anything else a JSON box. A
 * read-only node shows its value as text; a hidden one is not drawn; neither is ever written.
 *
 * Values: a key absent from the saved value stays absent while its control shows what it showed then (the default,
 * else empty); an emptied field whose key was saved becomes null where its type allows null, else '' (a string) or
 * gone (a number that is not required). Every title, description, label, suggestion and value is set as text, never
 * parsed as HTML. Loaded by rooster_admin_schema_form_assets(); words: roosterAdminSchemaFormL10n.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const node = typeof module === 'object' && module.exports;
	const ui = root.roosterAdminUi || ( node ? require( './chrome.js' ) : null );
	if ( ! ui ) {
		return;
	}
	const chipsApi = root.roosterAdminChips || ( node ? require( './chips.js' ) : null );
	const tabsApi = root.roosterAdminTabs || ( node ? require( './tab-panels.js' ) : null );
	const api = factory( root, ui, chipsApi, tabsApi );
	if ( node ) {
		module.exports = api;
		return;
	}
	if ( root.document && ! root.roosterAdminSchemaForm ) {
		root.roosterAdminSchemaForm = api;
		if ( root.roosterAdmin ) {
			root.roosterAdmin.schemaForm = api;
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root, ui, chipsApi, tabsApi ) {
	const W = () => root.roosterAdminSchemaFormL10n || {};
	const w = ( key, fallback ) => W()[ key ] || fallback;
	const fillIn = ( text, ...values ) => {
		let n = 0;
		return String( text ).replace( /%(\d)\$[sd]|%[sd]/g, ( m, pos ) => String( values[ pos ? parseInt( pos, 10 ) - 1 : n++ ] ) );
	};
	const words = ( ...parts ) => parts.filter( Boolean ).join( ' ' );
	const has = ( obj, key ) => !! obj && 'object' === typeof obj && ! Array.isArray( obj ) && Object.prototype.hasOwnProperty.call( obj, key );
	const clone = ( v ) => ( undefined === v ? undefined : JSON.parse( JSON.stringify( v ) ) );
	const isObject = ( v ) => !! v && 'object' === typeof v && ! Array.isArray( v );
	// A value's canonical text: keys sorted, so two records that differ only in their keys' order are the same.
	function canonical( v ) {
		if ( Array.isArray( v ) ) {
			return '[' + v.map( canonical ).join( ',' ) + ']';
		}
		if ( isObject( v ) ) {
			return '{' + Object.keys( v ).sort().map( ( k ) => JSON.stringify( k ) + ':' + canonical( v[ k ] ) ).join( ',' ) + '}';
		}
		return undefined === v ? 'undefined' : JSON.stringify( v );
	}

	/* ── Paths and names ── */
	const escSeg = ( s ) => String( s ).replace( /~/g, '~0' ).replace( /\//g, '~1' );
	const unescSeg = ( s ) => String( s ).replace( /~1/g, '/' ).replace( /~0/g, '~' );
	const encKey = ( k ) => ( /[\[\]\s%]/.test( String( k ) ) ? encodeURIComponent( String( k ) ) : String( k ) );
	const decKey = ( k ) => ( /%[0-9A-Fa-f]{2}/.test( k ) ? decodeURIComponent( k ) : k );
	const pointer = ( segs ) => ( segs.length ? '/' + segs.map( escSeg ).join( '/' ) : '' );
	const segsOf = ( path ) => ( '' === path || '/' === path ? [] : String( path ).replace( /^\//, '' ).split( '/' ).map( unescSeg ) );

	/**
	 * A JSON Pointer's field name: `/inspired/el` → `record[inspired][el]`.
	 *
	 * @param {string} path The pointer.
	 * @param {string} name The names' root.
	 * @return {string} The name.
	 */
	function pathToName( path, name = 'record' ) {
		return name + segsOf( path ).map( ( s ) => '[' + encKey( s ) + ']' ).join( '' );
	}
	/**
	 * A field name's JSON Pointer: `record[inspired][el]` → `/inspired/el` (a list's `[]` is left out).
	 *
	 * @param {string} field The name.
	 * @param {string} name  The names' root.
	 * @return {string} The pointer.
	 */
	function nameToPath( field, name = 'record' ) {
		let rest = String( field );
		if ( 0 === rest.indexOf( name ) ) {
			rest = rest.slice( name.length );
		}
		const segs = [];
		rest.replace( /\[([^\]]*)\]/g, ( m, k ) => {
			if ( '' !== k ) {
				segs.push( decKey( k ) );
			}
			return m;
		} );
		return pointer( segs );
	}
	const getAt = ( obj, segs ) => segs.reduce( ( v, k ) => ( isObject( v ) && has( v, k ) ? v[ k ] : Array.isArray( v ) && /^\d+$/.test( k ) ? v[ +k ] : undefined ), obj );
	const hasAt = ( obj, segs ) => {
		let v = obj;
		for ( const k of segs ) {
			if ( ! has( v, k ) ) {
				return false;
			}
			v = v[ k ];
		}
		return true;
	};
	function setAt( obj, segs, value ) {
		let v = obj;
		segs.slice( 0, -1 ).forEach( ( k ) => {
			if ( ! isObject( v[ k ] ) ) {
				v[ k ] = {};
			}
			v = v[ k ];
		} );
		v[ segs[ segs.length - 1 ] ] = value;
	}
	function deleteAt( obj, segs ) {
		const parent = getAt( obj, segs.slice( 0, -1 ) );
		if ( isObject( parent ) ) {
			delete parent[ segs[ segs.length - 1 ] ];
		}
	}

	/* ── The schema: a node's type and what it draws ── */
	const xui = ( n ) => ( n && isObject( n[ 'x-ui' ] ) ? n[ 'x-ui' ] : {} );
	function typeOf( n ) {
		const t = n ? n.type : undefined;
		if ( Array.isArray( t ) ) {
			const real = t.filter( ( x ) => 'null' !== x );
			return { type: 1 === real.length ? real[ 0 ] : real.length ? 'mixed' : 'null', nullable: t.includes( 'null' ) };
		}
		if ( t ) {
			return { type: t, nullable: false };
		}
		if ( n && isObject( n.properties ) ) {
			return { type: 'object', nullable: false };
		}
		return { type: n && Array.isArray( n.enum ) ? 'string' : 'any', nullable: false };
	}
	function kindOf( n ) {
		const hint = xui( n ).widget;
		const { type } = typeOf( n );
		if ( 'json' === hint ) {
			return 'json';
		}
		if ( n && n.readOnly ) {
			return 'readonly';
		}
		if ( 'languages' === hint && 'object' === type ) {
			return 'languages';
		}
		if ( 'string' === type ) {
			if ( Array.isArray( n.enum ) && n.enum.length ) {
				return 'select';
			}
			return 'textarea' === hint || ( n.maxLength || 0 ) > 160 ? 'textarea' : 'text';
		}
		if ( 'integer' === type || 'number' === type ) {
			return Array.isArray( n.enum ) && n.enum.length ? 'select' : 'number';
		}
		if ( 'boolean' === type ) {
			return 'toggle';
		}
		if ( 'array' === type ) {
			const items = n.items || {};
			const it = typeOf( items ).type;
			if ( Array.isArray( items.enum ) && items.enum.length && [ 'string', 'integer', 'number' ].includes( it ) ) {
				return 'multi';
			}
			return 'string' === it ? 'chips' : 'json';
		}
		if ( 'object' === type ) {
			return isObject( n.properties ) && Object.keys( n.properties ).length ? 'group' : 'json';
		}
		return 'json';
	}
	// The keys of an object node, in x-ui.order first, then the schema's order.
	function keysOf( n ) {
		const all = Object.keys( n.properties || {} );
		const order = Array.isArray( xui( n ).order ) ? xui( n ).order.map( String ).filter( ( k ) => all.includes( k ) ) : [];
		return order.concat( all.filter( ( k ) => ! order.includes( k ) ) );
	}
	// What a control shows for a value absent: the schema's default, else empty.
	function shownForAbsent( kind, n ) {
		const d = n ? n.default : undefined;
		switch ( kind ) {
			case 'toggle':
				return !! d;
			case 'chips':
			case 'multi':
				return Array.isArray( d ) ? d : [];
			case 'json':
				return undefined === d ? '' : JSON.stringify( d, null, 2 );
			default:
				return undefined === d || null === d ? '' : String( d );
		}
	}

	/* ── Drawing ── */
	let forms = 0;
	function el( doc, tag, cls ) {
		const n = doc.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		return n;
	}
	function set( n, map ) {
		Object.keys( map ).forEach( ( k ) => {
			const v = map[ k ];
			if ( v !== false && v !== null && v !== undefined ) {
				n.setAttribute( k, true === v ? '' : String( v ) );
			}
		} );
		return n;
	}
	function widthOf( kind, n ) {
		if ( 'number' === kind ) {
			const small = ( x ) => undefined === x || Math.abs( x ) < 10000;
			return small( n.minimum ) && small( n.maximum ) && ( undefined !== n.minimum || undefined !== n.maximum ) ? { xs: true } : { short: true };
		}
		const max = n.maxLength || 0;
		if ( ! max ) {
			return {};
		}
		return max <= 6 ? { xs: true } : max <= 24 ? { short: true } : max <= 64 ? { medium: true } : {};
	}
	function languageName( code, doc ) {
		try {
			const lang = ( doc.documentElement && doc.documentElement.lang ) || 'en';
			const name = new Intl.DisplayNames( [ lang ], { type: 'language' } ).of( code );
			return name ? name.charAt( 0 ).toLocaleUpperCase( lang ) + name.slice( 1 ) : code;
		} catch ( e ) {
			return String( code ).toUpperCase();
		}
	}

	/**
	 * Draws a form for a schema and a value.
	 *
	 * @param {Element} slot The element that holds the form (its content is replaced).
	 * @param {Object}  o    schema, value, languages, name ('record'), id (the ids' prefix).
	 * @return {Object} The form's API.
	 */
	function render( slot, o = {} ) {
		const doc = slot.ownerDocument;
		const schema = o.schema || {};
		const name = o.name || 'record';
		const prefix = o.id || 'rooster-admin-sf-' + ++forms;
		const languages = Array.isArray( o.languages ) && o.languages.length ? o.languages.map( String ) : [ 'en' ];
		const entries = []; // every drawn control: { segs, kind, node, control, row, required }
		const used = new Set();
		const idFor = ( segs ) => {
			let id = segs.length ? prefix + '-' + segs.map( ( s ) => String( s ).replace( /[^A-Za-z0-9_-]+/g, '-' ) ).join( '-' ) : prefix;
			let i = 2;
			const base = id;
			while ( used.has( id ) ) {
				id = base + '-' + i++;
			}
			used.add( id );
			return id;
		};
		const nameFor = ( segs, list ) => name + segs.map( ( s ) => '[' + encKey( s ) + ']' ).join( '' ) + ( list ? '[]' : '' );

		const form = set( el( doc, 'form', 'rooster-admin-schema' ), { id: prefix + '-form', 'data-ra-dirty': true, 'data-ra-schema-form': true, novalidate: true } );
		form.addEventListener( 'submit', ( e ) => e.preventDefault() ); // the product saves; Enter in a field never posts
		const summary = set( el( doc, 'div', 'rooster-admin-schema__summary' ), { 'data-ra-summary': true } );
		form.appendChild( summary );
		const fields = el( doc, 'div', 'rooster-admin-fields rooster-admin-fields--stacked' );
		form.appendChild( fields );

		// A field row, as Ui::field_row() prints it: the label for the control, the control, the help under it.
		function row( holder, label, id, control, opts = {} ) {
			const r = set( el( doc, 'div', words( 'rooster-admin-field', opts.wide && 'is-wide' ) ), { 'data-ra-path': opts.path } );
			if ( opts.group ) {
				set( r, { role: 'group', 'aria-labelledby': id + '-label' } );
			}
			const lab = el( doc, 'div', 'rooster-admin-field__label' );
			const l = opts.group || ! id ? set( el( doc, 'span' ), { id: id ? id + '-label' : null } ) : set( el( doc, 'label' ), { for: id, id: opts.labelId ? id + '-label' : null } );
			l.textContent = label;
			if ( opts.required ) {
				l.appendChild( doc.createTextNode( ' ' ) );
				const star = set( el( doc, 'span', 'rooster-admin-field__required' ), { 'aria-hidden': 'true' } );
				star.textContent = '*';
				l.appendChild( star );
			}
			lab.appendChild( l );
			const ctl = el( doc, 'div', 'rooster-admin-field__control' );
			if ( control ) {
				ctl.appendChild( control );
			}
			r.append( lab, ctl, el( doc, 'div', 'rooster-admin-field__pin' ) );
			if ( opts.help ) {
				const p = set( el( doc, 'p', 'rooster-admin-field__help' ), { id: id + '-help' } );
				p.textContent = opts.help;
				r.appendChild( p );
			}
			holder.appendChild( r );
			return r;
		}
		const describedBy = ( id, help ) => ( help ? id + '-help' : null );

		// One control for a leaf node, named and identified; its entry noted.
		function control( n, segs, kind, opts = {} ) {
			const id = opts.id || idFor( segs );
			const help = opts.help;
			const x = xui( n );
			let c = null;
			let focus = null;
			if ( 'text' === kind || 'number' === kind ) {
				const width = widthOf( kind, n );
				c = set( el( doc, 'input', ui.classes.input( width ) ), {
					type: 'number' === kind ? 'number' : 'text',
					id,
					name: nameFor( segs ),
					placeholder: x.placeholder || null,
					maxlength: 'text' === kind && n.maxLength ? n.maxLength : null,
					minlength: 'text' === kind && n.minLength ? n.minLength : null,
					pattern: 'text' === kind && n.pattern ? n.pattern : null,
					min: 'number' === kind && undefined !== n.minimum ? n.minimum : null,
					max: 'number' === kind && undefined !== n.maximum ? n.maximum : null,
					step: 'number' === kind ? ( 'integer' === typeOf( n ).type ? '1' : 'any' ) : null,
					required: !! opts.required,
					'aria-describedby': describedBy( id, help ),
					'aria-labelledby': opts.labelledby || null,
				} );
			} else if ( 'textarea' === kind || 'json' === kind ) {
				c = set( el( doc, 'textarea', words( ui.classes.textarea(), 'json' === kind && 'is-code' ) ), {
					id,
					name: nameFor( segs ),
					rows: 'json' === kind ? 8 : 4,
					placeholder: x.placeholder || null,
					maxlength: 'textarea' === kind && n.maxLength ? n.maxLength : null,
					required: !! opts.required,
					spellcheck: 'json' === kind ? 'false' : null,
					'data-ra-json': 'json' === kind ? true : null,
					'aria-describedby': describedBy( id, help ),
					'aria-labelledby': opts.labelledby || null,
				} );
			} else if ( 'select' === kind || 'multi' === kind ) {
				const list = 'multi' === kind ? ( n.items || {} ).enum : n.enum;
				const labels = isObject( x.enumLabels ) ? x.enumLabels : isObject( ( n.items && xui( n.items ).enumLabels ) || null ) ? xui( n.items ).enumLabels : {};
				c = set( el( doc, 'select', ui.classes.select( 'multi' === kind ? {} : { medium: true } ) ), {
					id,
					name: nameFor( segs, 'multi' === kind ),
					multiple: 'multi' === kind,
					required: !! opts.required && 'select' === kind,
					'data-ra-combo': true,
					'data-placeholder': x.placeholder || null,
					'aria-describedby': describedBy( id, help ),
				} );
				if ( 'select' === kind ) {
					const blank = el( doc, 'option' );
					blank.value = '';
					blank.textContent = w( 'none', '—' );
					c.appendChild( blank );
				}
				list.forEach( ( v, i ) => {
					const opt = el( doc, 'option' );
					opt.value = String( v );
					opt.textContent = undefined !== labels[ String( v ) ] ? String( labels[ String( v ) ] ) : String( v );
					opt.setAttribute( 'data-ra-index', String( i ) );
					c.appendChild( opt );
				} );
			} else if ( 'toggle' === kind ) {
				// The row's label names it (label for): the switch gets no text of its own, or its name would be said twice.
				c = ui.toggle( { id, name: nameFor( segs ), label: '', hidden: false, doc, attrs: { 'aria-describedby': describedBy( id, help ) } } );
				focus = c.querySelector( 'input' );
			} else if ( 'chips' === kind ) {
				const items = n.items || {};
				c = ui.chips( nameFor( segs ), [], {
					id,
					doc,
					labelled: true,
					placeholder: x.placeholder || '',
					suggestions: Array.isArray( x.suggestions ) ? x.suggestions : [],
					max: n.maxItems || 0,
					unique: !! n.uniqueItems || undefined === n.uniqueItems,
					noun: Array.isArray( x.noun ) ? x.noun : undefined,
					help: help ? 1 : 0,
					required: !! opts.required,
					attrs: { 'data-ra-item-max': items.maxLength || null },
				} );
				focus = c.querySelector( '.rooster-admin-chips__input' );
			}
			const entry = { segs, kind, node: n, control: c, focus: focus || c, id, required: !! opts.required, lang: opts.lang || '' };
			entries.push( entry );
			return entry;
		}

		// A node and everything under it; `holder` is the fields grid it goes into.
		function draw( n, segs, holder, opts = {} ) {
			const x = xui( n );
			if ( x.hidden ) {
				return;
			}
			const kind = kindOf( n );
			const key = segs.length ? String( segs[ segs.length - 1 ] ) : '';
			const label = undefined !== n.title ? String( n.title ) : key;
			const help = undefined !== n.description ? String( n.description ) : '';
			const path = pointer( segs );
			if ( 'group' === kind ) {
				const required = Array.isArray( n.required ) ? n.required.map( String ) : [];
				let inner = holder;
				if ( segs.length ) {
					const set_ = set( el( doc, 'fieldset', 'rooster-admin-schema__group' ), { 'data-ra-path': path } );
					const legend = el( doc, 'legend', 'rooster-admin-schema__legend' );
					legend.textContent = label;
					set_.appendChild( legend );
					if ( help ) {
						const p = el( doc, 'p', 'rooster-admin-schema__desc' );
						p.textContent = help;
						set_.appendChild( p );
					}
					inner = el( doc, 'div', 'rooster-admin-fields rooster-admin-fields--stacked' );
					set_.appendChild( inner );
					holder.appendChild( set_ );
				}
				keysOf( n ).forEach( ( k ) => draw( n.properties[ k ], segs.concat( k ), inner, { required: required.includes( k ) } ) );
				return;
			}
			if ( 'readonly' === kind ) {
				const id = idFor( segs );
				const p = set( el( doc, 'p', 'rooster-admin-schema__value' ), { id } );
				entries.push( { segs, kind, node: n, control: p, focus: null, id, required: false, lang: '' } );
				row( holder, label, '', p, { help, path } );
				return;
			}
			if ( 'languages' === kind ) {
				const id = idFor( segs );
				const subs = languages.map( ( lang ) => {
					const sub = isObject( n.properties ) && isObject( n.properties[ lang ] ) ? n.properties[ lang ] : isObject( n.additionalProperties ) ? n.additionalProperties : { type: 'string' };
					const subKind = [ 'text', 'textarea' ].includes( kindOf( sub ) ) ? kindOf( sub ) : 'json';
					const req = ( Array.isArray( n.required ) && n.required.map( String ).includes( lang ) ) || false;
					const entry = control( sub, segs.concat( lang ), subKind, { required: req, labelledby: id + '-label ' + id + '-tabs-tab-' + lang, lang } );
					return { lang, entry };
				} );
				const tabs = tabsApi.tabPanels(
					subs.map( ( s ) => ( { id: s.lang, label: languageName( s.lang, doc ), panel: s.entry.control } ) ),
					subs.length ? subs[ 0 ].lang : '',
					{ id: id + '-tabs', sub: true, label, doc }
				);
				const r = row( holder, label, id, tabs, { help, path, group: true, required: !! opts.required } );
				entries.push( { segs, kind, node: n, control: tabs, focus: subs.length ? subs[ 0 ].entry.focus : null, id, row: r, required: !! opts.required, lang: '', subs } );
				return;
			}
			const id = idFor( segs );
			const entry = control( n, segs, kind, { id, help, required: !! opts.required, label } );
			entry.row = row( holder, label, id, entry.control, { help, path, required: !! opts.required, wide: 'json' === kind || 'textarea' === kind } );
		}

		draw( schema, [], fields, { required: false } );
		slot.textContent = '';
		slot.appendChild( form );

		/* ── Reading and writing the controls ── */
		const leaves = () => entries.filter( ( e ) => ! [ 'languages' ].includes( e.kind ) );
		function readControl( e ) {
			const c = e.control;
			switch ( e.kind ) {
				case 'text':
				case 'textarea':
				case 'number':
				case 'json':
					return c.value;
				case 'toggle':
					return e.focus.checked;
				case 'select': {
					const opt = c.selectedOptions[ 0 ];
					return opt && opt.hasAttribute( 'data-ra-index' ) ? c.value : '';
				}
				case 'multi':
					return Array.from( c.selectedOptions ).map( ( opt ) => opt.value );
				case 'chips':
					return chipsApi.values( c );
				default:
					return undefined;
			}
		}
		function writeControl( e, shown ) {
			const c = e.control;
			switch ( e.kind ) {
				case 'text':
				case 'textarea':
				case 'number':
				case 'json':
					c.value = shown;
					c.setCustomValidity && c.setCustomValidity( '' );
					break;
				case 'toggle':
					e.focus.checked = !! shown;
					break;
				case 'select':
					c.value = shown;
					if ( c.value !== shown ) {
						c.value = '';
					}
					break;
				case 'multi':
					Array.from( c.options ).forEach( ( opt ) => ( opt.selected = shown.includes( opt.value ) ) );
					break;
				case 'readonly':
					c.textContent = shown;
					break;
				default:
					break;
			}
			if ( c && c.roosterAdminCombo ) {
				c.roosterAdminCombo.refresh();
			}
		}
		// What a control shows for a value (present) or for an absent key.
		function shownFor( e, present, v ) {
			if ( ! present ) {
				return 'readonly' === e.kind ? '' : shownForAbsent( e.kind, e.node );
			}
			switch ( e.kind ) {
				case 'toggle':
					return !! v;
				case 'chips':
					return Array.isArray( v ) ? v.map( ( x ) => String( x ) ) : [];
				case 'multi':
					return Array.isArray( v ) ? v.map( String ) : [];
				case 'json':
					return undefined === v ? '' : JSON.stringify( v, null, 2 );
				case 'readonly':
					return isObject( v ) || Array.isArray( v ) ? JSON.stringify( v ) : null === v || undefined === v ? '' : String( v );
				default:
					return null === v || undefined === v ? '' : String( v );
			}
		}
		const at = ( value, e ) => ( e.segs.length ? { present: hasAt( value, e.segs ), v: getAt( value, e.segs ) } : { present: undefined !== value, v: value } );
		// Fills every control from a value; chips keep their own saved baseline (settle) or not.
		function fill( value, settleChips ) {
			leaves().forEach( ( e ) => {
				const { present, v } = at( value, e );
				const shown = shownFor( e, present, v );
				if ( 'chips' === e.kind ) {
					chipsApi.set( e.control, shown, { settle: settleChips } );
					return;
				}
				writeControl( e, shown );
			} );
		}
		// A control's value in the schema's type.
		function typed( e, raw ) {
			const t = typeOf( 'multi' === e.kind ? e.node.items || {} : e.node ).type;
			if ( 'select' === e.kind || 'multi' === e.kind ) {
				const list = 'multi' === e.kind ? ( e.node.items || {} ).enum : e.node.enum;
				const pick = ( s ) => list.find( ( x ) => String( x ) === s );
				return 'multi' === e.kind ? raw.map( pick ).filter( ( x ) => undefined !== x ) : pick( raw );
			}
			if ( 'number' === e.kind ) {
				const n = Number( raw );
				return 'integer' === t ? Math.trunc( n ) : n;
			}
			if ( 'json' === e.kind ) {
				return JSON.parse( raw );
			}
			return raw;
		}

		/* ── State ── */
		let baseline = clone( o.value );
		let current = clone( o.value );

		function getValue() {
			let out = clone( current );
			const rootLeaf = leaves().find( ( e ) => ! e.segs.length );
			if ( undefined === out || ( ! rootLeaf && ! isObject( out ) ) ) {
				out = rootLeaf ? out : {};
			}
			leaves().forEach( ( e ) => {
				if ( 'readonly' === e.kind ) {
					return;
				}
				const raw = readControl( e );
				const saved = at( baseline, e );
				const empty = '' === raw || ( Array.isArray( raw ) && ! raw.length );
				const atAbsent = canonical( raw ) === canonical( shownForAbsent( e.kind, e.node ) );
				let value;
				let write = true;
				if ( ! saved.present && atAbsent && ! ( e.required && undefined !== e.node.default ) ) {
					write = false; // absent, and the control shows what it showed for absent
				} else if ( ! saved.present && atAbsent && e.required ) {
					value = clone( e.node.default ); // a required key absent at the fill: its default
				} else if ( empty && [ 'text', 'textarea', 'number', 'select', 'json' ].includes( e.kind ) ) {
					const t = typeOf( e.node );
					if ( t.nullable ) {
						value = null; // the type allows it
					} else if ( 'text' === e.kind || 'textarea' === e.kind || ( 'select' === e.kind && 'string' === t.type ) ) {
						value = '';
					} else if ( e.required ) {
						return; // left as it was: the browser's check says it is missing
					} else {
						write = false; // a number, a JSON box: gone
					}
				} else {
					try {
						value = typed( e, raw );
					} catch ( err ) {
						return; // a JSON box that does not parse keeps what it held (check() says so)
					}
				}
				if ( ! e.segs.length ) {
					out = write ? value : undefined;
					return;
				}
				if ( write && undefined !== value ) {
					setAt( out, e.segs, value );
				} else {
					deleteAt( out, e.segs );
				}
			} );
			return out;
		}

		const states = () => ( root.roosterAdmin && root.roosterAdmin.states ) || root.roosterAdminStates || null;
		// What is shown now is what was saved: every control's default, the chips' store.
		function commit() {
			const s = states();
			if ( s && s.settle ) {
				s.settle( form );
				return;
			}
			form.querySelectorAll( 'input, select, textarea' ).forEach( ( c ) => {
				if ( 'checkbox' === c.type || 'radio' === c.type ) {
					c.defaultChecked = c.checked;
				} else if ( 'SELECT' === c.tagName ) {
					Array.from( c.options ).forEach( ( opt ) => ( opt.defaultSelected = opt.selected ) );
				} else {
					c.defaultValue = c.value;
				}
			} );
		}
		function setValue( value, opts = {} ) {
			const settle = false !== opts.settle;
			current = clone( value );
			clear();
			if ( settle ) {
				baseline = clone( value );
				fill( baseline, true );
				commit();
			} else {
				fill( baseline, true ); // the saved values become the controls' defaults, then the record's are shown
				commit();
				fill( current, false );
			}
			badge();
		}
		function settle() {
			baseline = getValue();
			current = clone( baseline );
			fill( baseline, true );
			commit();
			badge();
		}
		const dirty = () => canonical( getValue() ) !== canonical( baseline );

		/* ── Errors ── */
		const reveal = ( c ) => {
			for ( let p = c && c.closest( '[role="tabpanel"][hidden]' ); p; p = p.parentElement && p.parentElement.closest( '[role="tabpanel"][hidden]' ) ) {
				const holder = p.closest( '[data-ra-tabpanels]' );
				const tab = doc.getElementById( p.getAttribute( 'aria-labelledby' ) );
				if ( holder && tab ) {
					tabsApi.select( holder, tab, { quiet: true } );
				}
			}
		};
		// The entry that holds a path, and what of the path is left over («item 4»).
		function entryFor( segs ) {
			const all = entries.filter( ( e ) => 'readonly' !== e.kind );
			for ( let i = segs.length; i >= 0; i-- ) {
				const head = segs.slice( 0, i );
				const hit = all.find( ( e ) => e.segs.length === head.length && e.segs.every( ( s, j ) => s === head[ j ] ) );
				if ( hit ) {
					return { entry: hit, rest: segs.slice( i ) };
				}
			}
			return { entry: null, rest: segs };
		}
		const restText = ( rest ) =>
			rest
				.map( ( s ) => ( /^\d+$/.test( s ) ? fillIn( w( 'item', 'item %d' ), +s + 1 ) : s ) )
				.join( ', ' );
		// The element an error goes on: a language row's first language, a chips field's input, a switch's box.
		const target = ( e ) => ( 'languages' === e.kind ? ( e.subs[ 0 ] || {} ).entry : e );
		// Each language with an error carries its tab's marker; a set whose shown language has none shows the first that has.
		function mark( list ) {
			entries.filter( ( e ) => 'languages' === e.kind ).forEach( ( e ) => {
				const holder = e.control;
				const bad = e.subs.filter( ( s ) => list.some( ( x ) => x.entry === s.entry ) );
				e.subs.forEach( ( s ) => tabsApi.mark( holder, s.lang, bad.includes( s ) ? 'destructive' : null, w( 'hasError', 'has an error' ) ) );
				const shownSub = e.subs.find( ( s ) => ! s.entry.control.closest( '[role="tabpanel"]' ).hidden );
				if ( bad.length && ! bad.includes( shownSub ) ) {
					tabsApi.select( holder, bad[ 0 ].lang, { quiet: true } );
				}
			} );
		}
		/**
		 * The server's errors, by JSON Pointer: under their fields, the rest in the summary; the focus on the first.
		 *
		 * @param {Object[]} list [{path, message}].
		 */
		function errors( list ) {
			clear();
			const placed = [];
			const loose = [];
			( list || [] ).forEach( ( item ) => {
				const message = String( ( item && item.message ) || '' );
				if ( ! message ) {
					return;
				}
				const segs = segsOf( ( item && item.path ) || '' );
				const { entry, rest } = entryFor( segs );
				const rootObject = ! segs.length && ! entry;
				if ( ! entry || rootObject ) {
					loose.push( rest.length ? restText( rest ) + ': ' + message : message );
					return;
				}
				const t = target( entry );
				placed.push( { entry: t, message: rest.length ? restText( rest ) + ': ' + message : message } );
			} );
			showErrors( placed, loose );
		}
		function showErrors( placed, loose ) {
			// Several errors on one field are said together; the fields in the form's order.
			const merged = [];
			placed.forEach( ( p ) => {
				const had = merged.find( ( m ) => m.entry === p.entry );
				if ( had ) {
					had.message += ' ' + p.message;
				} else {
					merged.push( { ...p } );
				}
			} );
			merged.sort( ( a, b ) => ( a.entry.focus && b.entry.focus && a.entry.focus.compareDocumentPosition( b.entry.focus ) & 2 ? 1 : -1 ) );
			mark( merged );
			if ( merged.length ) {
				reveal( merged[ 0 ].entry.focus );
			}
			const s = states();
			const map = {};
			merged.forEach( ( m ) => {
				const f = m.entry.focus;
				// The control the person sees: a searchable select's own input (it has no name: by its id), a chips
				// field's input (by its id), else the control by its name.
				const shown = f.roosterAdminCombo ? f.roosterAdminCombo.input : f;
				map[ shown === f && f.name && 'chips' !== m.entry.kind ? f.name : shown.id ] = m.message;
			} );
			if ( s && s.errors ) {
				s.errors( form, map, loose ); // the summary's own lines: what no field holds
			}
		}
		function clear() {
			const s = states();
			if ( s && s.clear ) {
				s.clear( form );
			}
			mark( [] );
		}
		/**
		 * The browser's own checks (required, lengths, pattern, bounds) and the JSON boxes; false draws the errors.
		 *
		 * @return {boolean} Whether every field passes.
		 */
		function check() {
			const placed = [];
			leaves().forEach( ( e ) => {
				const c = e.focus;
				if ( ! c || ! c.willValidate ) {
					return;
				}
				if ( 'json' === e.kind && '' !== c.value.trim() ) {
					try {
						JSON.parse( c.value );
						c.setCustomValidity( '' );
					} catch ( err ) {
						c.setCustomValidity( fillIn( w( 'notJson', 'Not valid JSON: %s' ), err.message ) );
					}
				}
				if ( ! c.checkValidity() ) {
					placed.push( { entry: e, message: c.validationMessage } );
				}
			} );
			if ( ! placed.length ) {
				clear();
				return true;
			}
			showErrors( placed, [] );
			return false;
		}
		function busy( on ) {
			form.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			form.inert = !! on;
		}

		/* ── Unsaved, in the dialog's head; asking before a dialog with changes closes ── */
		const dialog = slot.closest ? slot.closest( 'dialog' ) : null;
		function badge() {
			const head = dialog && dialog.querySelector( '.rooster-admin-dialog__header' );
			if ( ! head ) {
				return;
			}
			const is = dirty();
			const old = head.querySelector( ':scope > [data-ra-unsaved]' );
			if ( is && ! old && ui.badge ) {
				head.insertBefore( ui.badge( w( 'unsaved', 'Unsaved' ), 'warning', { sm: true, dot: true, class: 'rooster-admin-unsaved', attrs: { 'data-ra-unsaved': '' }, doc } ), head.querySelector( ':scope > .rooster-admin-dialog__x' ) );
			} else if ( ! is && old ) {
				old.remove();
			}
		}
		form.addEventListener( 'input', badge );
		form.addEventListener( 'change', ( event ) => {
			const t = event.target;
			if ( t && t.hasAttribute && t.hasAttribute( 'data-ra-json' ) ) {
				// A JSON box is checked as it changes: its error under it, or gone.
				let message = '';
				if ( '' !== t.value.trim() ) {
					try {
						JSON.parse( t.value );
					} catch ( err ) {
						message = fillIn( w( 'notJson', 'Not valid JSON: %s' ), err.message );
					}
				}
				t.setCustomValidity( message );
				const s = states();
				if ( s && s.errors && message ) {
					s.errors( form, { [ t.name ]: message } );
				} else if ( s && s.clear && ! message && 'true' === t.getAttribute( 'aria-invalid' ) ) {
					s.clear( form );
				}
			}
			badge();
		} );
		form.addEventListener( 'rooster-admin:chips', badge );
		if ( dialog && ! dialog.raSchemaGuard ) {
			dialog.raSchemaGuard = true;
			const guarded = ( event ) => {
				const live = dialog.raSchemaForm;
				return live && live.dirty() && ! dialog.raDiscarding;
			};
			const ask = () => {
				const askDialog = ui.dialog( dialog.id + '-discard', w( 'discardTitle', 'Discard the changes?' ), [ w( 'discardBody', 'The changes you made are not saved.' ) ], {
					confirm: w( 'discard', 'Discard changes' ),
					cancel: w( 'keep', 'Keep editing' ),
					variant: 'destructive',
					doc,
				} );
				( dialog.parentNode || doc.body ).appendChild( askDialog );
				const done = ( yes ) => {
					askDialog.remove();
					if ( yes ) {
						dialog.raDiscarding = true;
						dialog.raSchemaForm.setValue( dialog.raSchemaForm.saved() );
						dialog.close();
						dialog.raDiscarding = false;
					}
				};
				const s = states();
				if ( s && s.ask ) {
					s.ask( askDialog ).then( done ); // it opens the question itself
				} else {
					askDialog.addEventListener( 'close', () => done( 'confirm' === askDialog.returnValue ), { once: true } );
					if ( askDialog.showModal ) {
						askDialog.showModal();
					}
				}
			};
			dialog.addEventListener(
				'click',
				( event ) => {
					const closer = event.target === dialog || ( event.target.closest && event.target.closest( '[data-ra-dialog-close]' ) );
					if ( closer && event.target.closest( 'dialog' ) === dialog && guarded( event ) ) {
						event.preventDefault();
						event.stopPropagation();
						ask();
					}
				},
				true
			);
			dialog.addEventListener( 'cancel', ( event ) => {
				if ( guarded( event ) ) {
					event.preventDefault();
					ask();
				}
			} );
		}

		const instance = {
			element: form,
			getValue,
			setValue,
			check,
			errors,
			clear,
			settle,
			dirty,
			busy,
			saved: () => clone( baseline ),
		};
		if ( dialog ) {
			dialog.raSchemaForm = instance;
		}
		setValue( o.value );
		return instance;
	}

	return { render, pathToName, nameToPath };
} );
