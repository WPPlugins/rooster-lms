/**
 * Rooster LMS → Notifications: the notification centre (S1-D26). Plain script, no build step; data from the root's
 * data-rl-centre attribute (R114 list), writes through R114 / R115 with wp.apiFetch.
 */
( function () {
	'use strict';

	const root = document.querySelector( '[data-rl-centre]' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const api = window.wp.apiFetch;
	let data;
	try {
		data = JSON.parse( root.getAttribute( 'data-rl-centre' ) || '{}' );
	} catch ( e ) {
		return;
	}
	const t = data.i18n || {};
	const app = root.querySelector( '[data-rl-centre-app]' );
	const base = '/rooster-lms/v1/notifications/';
	const state = {
		side: 'learner',
		search: '',
		filter: data.filter || 'all',
		current: null,
		lang: data.lang || '',
		rows: data.templates || [],
		settings: false,
		focus: null,
		mode: 'visual',
	};

	/**
	 * A DOM element.
	 *
	 * @param {string} tag      Tag.
	 * @param {Object} attrs    Attributes (on* = listeners, text = textContent, html = trusted markup).
	 * @param {Array}  children Children (nodes or strings).
	 * @return {HTMLElement} Element.
	 */
	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			const value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 0 === key.indexOf( 'on' ) && 'function' === typeof value ) {
				node.addEventListener( key.slice( 2 ), value );
			} else if ( 'text' === key ) {
				node.textContent = value;
			} else if ( 'value' === key ) {
				node.value = value;
			} else if ( 'checked' === key ) {
				node.checked = !! value;
			} else {
				node.setAttribute( key, true === value ? '' : String( value ) );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			node.appendChild(
				'string' === typeof child
					? document.createTextNode( child )
					: child
			);
		} );
		return node;
	}

	const status = el( 'p', {
		class: 'rooster-lms-centre__status',
		role: 'status',
		'aria-live': 'polite',
	} );

	function say( text, bad ) {
		// On a chrome screen the chrome's toast says it (its own live region), not the status line (UI-PLAN Phase 4).
		const toast = window.roosterAdmin && window.roosterAdmin.toast;
		if ( toast && text ) {
			toast( text, bad ? 'destructive' : 'success' );
			status.textContent = '';
			return;
		}
		status.textContent = text || '';
		status.classList.toggle( 'is-error', !! bad );
	}

	function fail( error ) {
		say( ( error && error.message ) || t.error, true );
	}

	/**
	 * DEL (DEL-PLAN 3.12): a delete the server refused. While invitations use the message the refusal (rooster_lms
	 * in_use, 409) carries the server's own sentence ("“Welcome” is still in use: used by 2 invitations."), shown
	 * as it is, never a text built here; the row and its editor stay (switching it off is its archive). The status
	 * line sits above the list, so it is brought into view.
	 *
	 * @param {Object} error The apiFetch error ({ code, message, data }).
	 */
	function refused( error ) {
		fail( error );
		if ( 'function' === typeof status.scrollIntoView ) {
			status.scrollIntoView( { block: 'nearest' } );
		}
	}

	function clock() {
		const svg = document.createElementNS(
			'http://www.w3.org/2000/svg',
			'svg'
		);
		svg.setAttribute( 'viewBox', '0 0 20 20' );
		svg.setAttribute( 'width', '14' );
		svg.setAttribute( 'height', '14' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'class', 'rooster-lms-centre__clock' );
		svg.innerHTML =
			'<circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M10 5.5V10l3 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>';
		return el(
			'span',
			{ class: 'rooster-lms-centre__timed', title: t.timedRow },
			[
				svg,
				el( 'span', { class: 'screen-reader-text', text: t.timedRow } ),
			]
		);
	}

	// On a screen under the Rooster admin chrome the centre draws the chrome kit's markup with its builders
	// (window.roosterAdmin.ui, library 0.54.0; CentreView prints the same first paint; UI-PLAN Phase 4's tail, the
	// owner's markup ruling: the kit's markup, not ours redrawn by an alias), elsewhere ours. Read when the centre
	// boots: the chrome's script is deferred as this one is, so it is asked once the document is parsed.
	let kit = null;

	/**
	 * A button: the kit's on a chrome screen (kit: its options, the kit's variant), ours elsewhere (ours: the
	 * attributes el() takes, our classes among them, as before).
	 *
	 * @param {string}   label   Label.
	 * @param {Object}   kitOpts The kit builder's options (variant, size, type, attrs).
	 * @param {Object}   ours    Our attributes (class, type, data-*; onclick: its click listener, on both sides).
	 * @param {Function} onClick Click listener (or ours.onclick).
	 * @return {HTMLElement} Button.
	 */
	function button( label, kitOpts, ours, onClick ) {
		const click = onClick || ours.onclick;
		const node = kit
			? kit.button( label, kitOpts )
			: el(
					'button',
					Object.assign( { type: 'button' }, ours, {
						text: label,
						onclick: null,
					} )
			  );
		if ( click ) {
			node.addEventListener( 'click', click );
		}
		return node;
	}

	/**
	 * A text-like input (or a textarea): the kit's class on a chrome screen, ours elsewhere.
	 *
	 * @param {string} tag   input or textarea.
	 * @param {Object} attrs Attributes (el()).
	 * @param {string} ours  Our classes.
	 * @param {Object} o     The kit's widths: short (a number), medium (a search, an address).
	 * @return {HTMLElement} Control.
	 */
	function control( tag, attrs, ours, o ) {
		let cls = ours;
		if ( kit ) {
			cls =
				'textarea' === tag
					? kit.classes.textarea()
					: kit.classes.input( o || {} );
		}
		return el( tag, Object.assign( { class: cls }, attrs ) );
	}

	/**
	 * A native select: the kit's class on a chrome screen (the chrome's script makes it its combobox), ours elsewhere.
	 *
	 * @param {Object} attrs    Attributes (el()).
	 * @param {Array}  children Options.
	 * @return {HTMLSelectElement} Select.
	 */
	function select( attrs, children ) {
		return el(
			'select',
			Object.assign(
				{ class: kit ? kit.classes.select() : 'rooster-lms-select' },
				attrs
			),
			children
		);
	}

	/**
	 * A switch's label around its input: the kit's track and words on a chrome screen, ours elsewhere.
	 *
	 * @param {HTMLInputElement} input  The checkbox (role switch).
	 * @param {string}           label  Its words.
	 * @param {boolean}          hidden Whether the words are for screen readers only.
	 * @param {string}           ours   Our label's classes (off the chrome).
	 * @return {HTMLElement} Label.
	 */
	function switchLabel( input, label, hidden, ours ) {
		if ( kit ) {
			const wrap = kit.toggle( {
				label,
				labelHidden: hidden,
				checked: input.checked,
			} );
			// Our input (its listener, its state) in the kit's place.
			const theirs = wrap.querySelector( 'input' );
			input.className = theirs.className;
			theirs.replaceWith( input );
			return wrap;
		}
		return el( 'label', { class: ours }, [
			input,
			el( 'span', {
				class: hidden
					? 'screen-reader-text'
					: 'rooster-lms-toggle__label',
				text: label,
			} ),
		] );
	}

	function toggle( label, checked, onChange ) {
		const input = el( 'input', {
			class: 'rooster-lms-toggle__input',
			type: 'checkbox',
			role: 'switch',
			checked,
			onchange: onChange,
		} );
		return switchLabel(
			input,
			label,
			true,
			'rooster-lms-toggle rooster-lms-toggle--sm'
		);
	}

	let fieldIds = 0;

	/**
	 * A stacked field of the kit (Ui::field_row()'s markup: the label above its control, the help under it), for a
	 * chrome screen. A control that is one element is the label's target; several are a labelled group.
	 *
	 * @param {string}            label    Label.
	 * @param {HTMLElement|Array} controls Control(s).
	 * @param {string}            help     Help ('' = none).
	 * @param {string}            extra    More classes on the row (a layout hook of the centre).
	 * @return {HTMLElement} Field row.
	 */
	function kitField( label, controls, help, extra ) {
		const list = Array.isArray( controls ) ? controls : [ controls ];
		const one =
			1 === list.length && list[ 0 ].matches( 'input, select, textarea' );
		const id =
			one && list[ 0 ].id
				? list[ 0 ].id
				: 'rooster-lms-centre-f' + ++fieldIds;
		if ( one ) {
			list[ 0 ].id = id;
		}
		const row = el(
			'div',
			Object.assign(
				{ class: kit.classes.field( { class: extra || '' } ) },
				one ? {} : { role: 'group', 'aria-labelledby': id + '-label' }
			),
			[
				el( 'div', { class: 'rooster-admin-field__label' }, [
					one
						? el( 'label', { for: id, text: label } )
						: el( 'span', { id: id + '-label', text: label } ),
				] ),
				el( 'div', { class: 'rooster-admin-field__control' }, list ),
				el( 'div', { class: 'rooster-admin-field__pin' } ),
				help
					? el( 'p', {
							class: 'rooster-admin-field__help',
							id: id + '-help',
							text: help,
					  } )
					: null,
			]
		);
		if ( one && help ) {
			list[ 0 ].setAttribute( 'aria-describedby', id + '-help' );
		}
		return row;
	}

	/**
	 * A check box with its sentence: the kit's check on a chrome screen, a bare label elsewhere (as before).
	 *
	 * @param {HTMLInputElement} box   The check box.
	 * @param {string}           words Its sentence.
	 * @return {HTMLElement} Label.
	 */
	function check( box, words ) {
		if ( kit ) {
			box.removeAttribute( 'class' );
			return el( 'label', { class: kit.classes.check() }, [
				box,
				el( 'span', { text: words } ),
			] );
		}
		return el( 'label', {}, [ box, ' ' + words ] );
	}

	function replaceRow( row ) {
		let found = false;
		state.rows = state.rows.map( function ( r ) {
			if ( r.id === row.id ) {
				found = true;
				return Object.assign( {}, r, row );
			}
			return r;
		} );
		if ( ! found ) {
			state.rows.push( row );
		}
	}

	function visible( row ) {
		if ( row.side !== state.side ) {
			return false;
		}
		if ( 'timed' === state.filter && ! row.timed ) {
			return false;
		}
		if ( 'event' === state.filter && row.timed ) {
			return false;
		}
		if (
			row.parent_id > 0 ||
			( 'site' !== row.scope_type &&
				! row.is_default &&
				'custom' !== row.msg_key )
		) {
			return false;
		}
		const q = state.search.trim().toLowerCase();
		return (
			'' === q ||
			-1 !== String( row.name ).toLowerCase().indexOf( q ) ||
			-1 !== String( row.subject ).toLowerCase().indexOf( q )
		);
	}

	function toolbar() {
		const sides = el( 'div', {
			class: 'rooster-lms-centre__sides',
			role: 'tablist',
			'aria-label': t.learner + ' / ' + t.staff,
		} );
		[ 'learner', 'staff' ].forEach( function ( side ) {
			const on = state.side === side;
			const attrs = {
				role: 'tab',
				'aria-selected': on ? 'true' : 'false',
				'data-rl-side': side,
			};
			sides.appendChild(
				button(
					t[ side ],
					{
						variant: on ? 'primary' : 'outline',
						size: 'sm',
						attrs,
					},
					{
						role: 'tab',
						class:
							'rooster-lms-button rooster-lms-button--sm ' +
							( on
								? 'rooster-lms-button--primary'
								: 'rooster-lms-button--outline' ),
						'aria-selected': attrs[ 'aria-selected' ],
						'data-rl-side': side,
					},
					function () {
						state.side = side;
						state.current = null;
						render();
					}
				)
			);
		} );
		const search = control(
			'input',
			{
				type: 'search',
				placeholder: t.search,
				'aria-label': t.search,
				value: state.search,
				oninput( e ) {
					state.search = e.target.value;
					renderList();
				},
			},
			'rooster-lms-input',
			{ medium: true }
		);
		const filter = select(
			{
				'aria-label': t.timing,
				onchange( e ) {
					state.filter = e.target.value;
					renderList();
				},
			},
			[
				el( 'option', { value: 'all', text: t.all } ),
				el( 'option', { value: 'event', text: t.onEvent } ),
				el( 'option', { value: 'timed', text: t.timed } ),
			]
		);
		filter.value = state.filter;
		return el( 'div', { class: 'rooster-lms-centre__toolbar' }, [
			sides,
			search,
			filter,
			button(
				t.add,
				{
					// The fields' 32 px, as the server's toolbar (CentreView) and the library's table toolbar.
					variant: 'outline',
					attrs: { 'data-rl-add': '1' },
				},
				{
					class: 'rooster-lms-button rooster-lms-button--secondary',
					'data-rl-add': '1',
					onclick: addCustom,
				}
			),
			button(
				t.settings,
				{
					variant: 'ghost',
					attrs: {
						'aria-expanded': state.settings ? 'true' : 'false',
					},
				},
				{
					class: 'rooster-lms-button rooster-lms-button--ghost',
					'aria-expanded': state.settings ? 'true' : 'false',
				},
				function () {
					state.settings = ! state.settings;
					render();
				}
			),
		] );
	}

	const listBox = el( 'div', { class: 'rooster-lms-centre__list' } );
	const editorBox = el( 'div', { class: 'rooster-lms-centre__editor' } );

	function renderList() {
		listBox.replaceChildren();
		let any = false;
		Object.keys( data.groups || {} ).forEach( function ( group ) {
			const rows = state.rows.filter( function ( r ) {
				return r.group === group && visible( r );
			} );
			if ( ! rows.length ) {
				return;
			}
			any = true;
			const ul = el( 'ul', { class: 'rooster-lms-centre__rows' } );
			rows.forEach( function ( row ) {
				ul.appendChild(
					el(
						'li',
						{
							class:
								'rooster-lms-centre__row' +
								( state.current && state.current.id === row.id
									? ' is-current'
									: '' ),
							'data-rl-row': row.id,
						},
						[
							el(
								'button',
								{
									type: 'button',
									class: 'rooster-lms-centre__open',
									'aria-current':
										state.current &&
										state.current.id === row.id
											? 'true'
											: null,
									onclick() {
										open( row.id );
									},
								},
								[
									el( 'span', {
										class: 'rooster-lms-centre__name',
										text: row.name,
									} ),
									row.timed ? clock() : null,
								]
							),
							toggle( row.name, row.enabled, function ( e ) {
								const on = e.target.checked;
								api( {
									path: base + 'templates/' + row.id,
									method: 'PATCH',
									data: { enabled: on },
								} )
									.then( function ( saved ) {
										replaceRow( saved );
										say( t.saved );
									} )
									.catch( function ( error ) {
										e.target.checked = ! on;
										fail( error );
									} );
							} ),
						]
					)
				);
			} );
			listBox.appendChild(
				el( 'h3', {
					class: 'rooster-lms-centre__group',
					text: data.groups[ group ],
				} )
			);
			listBox.appendChild( ul );
		} );
		if ( ! any ) {
			listBox.appendChild(
				el( 'p', { class: 'rooster-lms-muted', text: t.empty } )
			);
		}
	}

	function open( id ) {
		api( {
			path:
				base +
				'templates/' +
				id +
				( state.lang
					? '?lang=' + encodeURIComponent( state.lang )
					: '' ),
		} )
			.then( function ( row ) {
				state.current = row;
				state.mode = 'html' === row.body_format ? 'visual' : 'text';
				say( '' );
				renderList();
				renderEditor();
			} )
			.catch( fail );
	}

	function addCustom() {
		api( {
			path: base + 'templates',
			method: 'POST',
			data: {
				custom_name: t.newName,
				side: state.side,
				trigger_key: 'course_enrolled',
				timing: 'on_event',
				enabled: false,
				subject: '{{ course.title }}',
				body: '<p>{{ recipient.first_name }},</p><p></p>',
				body_format: 'html',
				staff_roles: 'staff' === state.side ? [ 'trainers' ] : [],
			},
		} )
			.then( function ( row ) {
				replaceRow( row );
				open( row.id );
			} )
			.catch( fail );
	}

	function field( label, input, help ) {
		if ( kit ) {
			return kitField( label, input, help );
		}
		return el( 'div', { class: 'rooster-lms-field' }, [
			el( 'label', { class: 'rooster-lms-field__label' }, [
				label,
				input,
			] ),
			help
				? el( 'p', { class: 'rooster-lms-field__help', text: help } )
				: null,
		] );
	}

	function insert( token ) {
		const target = state.focus;
		if ( ! target ) {
			return;
		}
		if ( target.isContentEditable ) {
			target.focus();
			document.execCommand( 'insertText', false, token );
			return;
		}
		const start = target.selectionStart || 0;
		const end = target.selectionEnd || 0;
		target.value =
			target.value.slice( 0, start ) + token + target.value.slice( end );
		target.focus();
		target.selectionStart = target.selectionEnd = start + token.length;
	}

	function placeholderPicker( row ) {
		const groups =
			( data.keys[ row.msg_key ] &&
				data.keys[ row.msg_key ].placeholders ) ||
			Object.keys( data.placeholders || {} );
		const box = el( 'div', { class: 'rooster-lms-centre__placeholders' }, [
			el( 'h4', { text: t.placeholders } ),
		] );
		groups.forEach( function ( group ) {
			const def = data.placeholders[ group ];
			if ( ! def ) {
				return;
			}
			const buttons = el( 'div', {
				class: 'rooster-lms-centre__tokens',
			} );
			Object.keys( def.fields ).forEach( function ( name ) {
				const token = '{{ ' + group + '.' + name + ' }}';
				const chip = button(
					def.fields[ name ],
					{ variant: 'outline', size: 'sm', attrs: { title: token } },
					{
						class: 'rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm',
						title: token,
					},
					function () {
						insert( token );
					}
				);
				chip.addEventListener( 'mousedown', function ( e ) {
					e.preventDefault();
				} );
				buttons.appendChild( chip );
			} );
			box.appendChild(
				el( 'details', {}, [
					el( 'summary', { text: def.label } ),
					buttons,
				] )
			);
		} );
		return box;
	}

	function unitOf( minutes ) {
		if ( minutes > 0 && 0 === minutes % 1440 ) {
			return [ minutes / 1440, 1440 ];
		}
		if ( minutes > 0 && 0 === minutes % 60 ) {
			return [ minutes / 60, 60 ];
		}
		return [ minutes, 1 ];
	}

	function renderEditor() {
		editorBox.replaceChildren();
		const row = state.current;
		if ( ! row ) {
			editorBox.appendChild(
				el( 'p', { class: 'rooster-lms-muted', text: t.choose } )
			);
			return;
		}
		const custom = 'custom' === row.msg_key;
		const key = data.keys[ row.msg_key ] || {};
		const editable = custom || false !== key.editable;
		const form = el( 'form', {
			class: 'rooster-lms-centre__form',
			'data-rl-editor': row.id,
			onsubmit( e ) {
				e.preventDefault();
				save();
			},
		} );
		const head = el( 'div', { class: 'rooster-lms-centre__head' }, [
			el( 'h3', { text: row.name } ),
			kit
				? kit.badge(
						row.default_text ? t.defaultText : t.editedText,
						row.default_text ? 'mono' : 'info',
						{ sm: true }
				  )
				: el( 'span', {
						class:
							'rooster-lms-badge rooster-lms-badge--sm ' +
							( row.default_text
								? 'rooster-lms-badge--secondary'
								: 'rooster-lms-badge--info' ),
						text: row.default_text ? t.defaultText : t.editedText,
				  } ),
			row.counts && row.counts.sent
				? el( 'span', {
						class: 'rooster-lms-muted',
						text: t.sent + ': ' + row.counts.sent,
				  } )
				: null,
		] );
		form.appendChild( head );
		if ( key.description ) {
			form.appendChild(
				el( 'p', { class: 'description', text: key.description } )
			);
		}
		if ( ! editable ) {
			form.appendChild(
				kit
					? kit.notice( t.notEditable, 'info', { inline: true } )
					: el( 'p', {
							class: 'rooster-lms-notice rooster-lms-notice--info',
							text: t.notEditable,
					  } )
			);
			editorBox.appendChild( form );
			return;
		}
		// On a chrome screen the fields stand in the kit's stacked fields, the form's head above them.
		const fields = kit
			? form.appendChild( el( 'div', { class: kit.classes.fields() } ) )
			: form;
		// The texts are edited in the page's language: the switch in the header card is the screen's only language
		// control (ADMIN-CARDS-CONTRACT §11 L1, L2); state.lang is the language the server rendered the page in.
		const inputs = {};
		if ( custom ) {
			inputs.custom_name = control(
				'input',
				{
					type: 'text',
					maxlength: 190,
					value: row.edit_name || row.custom_name,
				},
				'rooster-lms-input'
			);
			fields.appendChild( field( t.name, inputs.custom_name ) );
		}
		inputs.subject = control(
			'input',
			{
				type: 'text',
				maxlength: 255,
				value: row.edit_subject,
				onfocus( e ) {
					state.focus = e.target;
				},
			},
			'rooster-lms-input'
		);
		fields.appendChild( field( t.subject, inputs.subject ) );

		const html = 'html' === row.body_format;
		const textarea = el( 'textarea', {
			class: kit
				? kit.classes.textarea() + ' rooster-lms-centre__code'
				: 'rooster-lms-textarea rooster-lms-centre__code',
			rows: 12,
			onfocus( e ) {
				state.focus = e.target;
			},
		} );
		textarea.value = row.edit_body;
		const visual = el( 'div', {
			class: 'rooster-lms-centre__visual',
			contenteditable: 'true',
			role: 'textbox',
			'aria-multiline': 'true',
			'aria-label': t.body,
			onfocus( e ) {
				state.focus = e.target;
			},
		} );
		visual.innerHTML = row.edit_body;
		const modes = el( 'div', {
			class: 'rooster-lms-centre__modes',
			role: 'group',
			'aria-label': t.body,
		} );
		function setMode( mode ) {
			if ( 'visual' === mode && 'html' === state.mode ) {
				visual.innerHTML = textarea.value;
			}
			if ( 'html' === mode && 'visual' === state.mode ) {
				textarea.value = visual.innerHTML;
			}
			state.mode = mode;
			visual.hidden = 'visual' !== mode;
			textarea.hidden = 'visual' === mode;
			Array.prototype.forEach.call( modes.children, function ( b ) {
				b.setAttribute(
					'aria-pressed',
					b.getAttribute( 'data-mode' ) === mode ? 'true' : 'false'
				);
			} );
		}
		[
			[ 'visual', t.visual ],
			[ 'html', t.html ],
			[ 'text', t.plain ],
		].forEach( function ( m ) {
			modes.appendChild(
				button(
					m[ 1 ],
					{
						variant: 'ghost',
						size: 'sm',
						attrs: { 'data-mode': m[ 0 ] },
					},
					{
						class: 'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm',
						'data-mode': m[ 0 ],
					},
					function () {
						setMode( m[ 0 ] );
					}
				)
			);
		} );
		fields.appendChild(
			kit
				? kitField( t.body, [ modes, visual, textarea ], '' )
				: el( 'div', { class: 'rooster-lms-field' }, [
						el( 'span', {
							class: 'rooster-lms-field__label',
							text: t.body,
						} ),
						modes,
						visual,
						textarea,
				  ] )
		);
		setMode( html ? state.mode : 'text' );
		inputs.body = function () {
			return 'visual' === state.mode ? visual.innerHTML : textarea.value;
		};
		fields.appendChild( placeholderPicker( row ) );

		if ( 'staff' === row.side ) {
			// The kit: a labelled group of checks; ours: a fieldset.
			const roles = kit
				? el( 'div', { class: kit.classes.checks() } )
				: el( 'fieldset', { class: 'rooster-lms-fieldset' }, [
						el( 'legend', { text: t.whichStaff } ),
				  ] );
			inputs.roles = [];
			// NS-2: only the ticks this row offers (its key's choices; e.g. the
			// reviewers of an admissions flow only on the admissions keys).
			( row.staff_choices || Object.keys( data.roles || {} ) )
				.filter( function ( slug ) {
					return !! ( data.roles || {} )[ slug ];
				} )
				.forEach( function ( slug ) {
					const box = el( 'input', {
						type: 'checkbox',
						class: 'rooster-lms-check',
						value: slug,
						checked:
							-1 !== ( row.staff_roles || [] ).indexOf( slug ),
					} );
					inputs.roles.push( box );
					roles.appendChild( check( box, data.roles[ slug ] ) );
				} );
			fields.appendChild(
				kit ? kitField( t.whichStaff, [ roles ], '' ) : roles
			);
		}

		if ( custom ) {
			const trigger = select( {}, [
				el( 'option', { value: 'live_lesson', text: t.liveLesson } ),
			] );
			Object.keys( data.events || {} ).forEach( function ( type ) {
				trigger.appendChild(
					el( 'option', { value: type, text: data.events[ type ] } )
				);
			} );
			trigger.value = row.trigger_key || 'live_lesson';
			inputs.trigger = trigger;
			fields.appendChild( field( t.trigger, trigger ) );
		}
		if ( row.timed || custom ) {
			const timing = select( {} );
			( custom
				? [
						[ 'on_event', t.onEvent ],
						[ 'before', t.before ],
						[ 'after', t.afterEvent ],
						[ 'at_time', t.atTime ],
				  ]
				: [
						[ 'before', t.before ],
						[ 'after', t.after ],
						[ 'at_time', t.atTime ],
				  ]
			).forEach( function ( o ) {
				timing.appendChild(
					el( 'option', { value: o[ 0 ], text: o[ 1 ] } )
				);
			} );
			timing.value = row.timing;
			const split = unitOf( Math.abs( row.offset_min ) );
			const amount = control(
				'input',
				{
					type: 'number',
					min: 0,
					step: 1,
					value:
						'at_time' === row.timing
							? Math.abs( row.offset_min ) / 1440
							: split[ 0 ],
				},
				'rooster-lms-input rooster-lms-centre__num',
				{ short: true }
			);
			const unit = select( {}, [
				el( 'option', { value: 1, text: t.minutes } ),
				el( 'option', { value: 60, text: t.hours } ),
				el( 'option', { value: 1440, text: t.days } ),
			] );
			unit.value = String( split[ 1 ] );
			const at = control(
				'input',
				{ type: 'time', value: row.at_time || '09:00' },
				'rooster-lms-input'
			);
			const lead = control(
				'input',
				{
					type: 'number',
					min: 0,
					max: 10080,
					step: 1,
					value: row.min_lead_min,
				},
				'rooster-lms-input rooster-lms-centre__num',
				{ short: true }
			);
			const atLabel = el( 'span', { text: t.daysBefore + ' ' + t.at } );
			const sync = function () {
				const atTime = 'at_time' === timing.value;
				unit.hidden = atTime || 'on_event' === timing.value;
				amount.hidden = 'on_event' === timing.value;
				at.hidden = ! atTime;
				atLabel.hidden = ! atTime;
			};
			timing.addEventListener( 'change', sync );
			inputs.timing = timing;
			inputs.offset = function () {
				const n = Math.max( 0, parseInt( amount.value, 10 ) || 0 );
				if ( 'at_time' === timing.value ) {
					return -n * 1440;
				}
				return 'on_event' === timing.value
					? 0
					: n * parseInt( unit.value, 10 );
			};
			inputs.at = at;
			inputs.lead = lead;
			const parts = [ timing, amount, unit, atLabel, at ];
			fields.appendChild(
				kit
					? kitField(
							t.timing,
							[
								el(
									'div',
									{ class: 'rooster-lms-centre__timing' },
									parts
								),
							],
							''
					  )
					: el(
							'div',
							{
								class: 'rooster-lms-field rooster-lms-centre__timing',
							},
							[
								el( 'span', {
									class: 'rooster-lms-field__label',
									text: t.timing,
								} ),
							].concat( parts )
					  )
			);
			fields.appendChild( field( t.minLead, lead ) );
			sync();
		}
		if ( custom ) {
			const scope = select( {}, [
				el( 'option', { value: 'site', text: t.scopeSite } ),
				el( 'option', { value: 'course', text: t.scopeCourse } ),
				el( 'option', { value: 'category', text: t.scopeCategory } ),
				el( 'option', { value: 'lesson', text: t.scopeLesson } ),
			] );
			scope.value = row.scope_type;
			const ids = control(
				'input',
				{
					type: 'text',
					inputmode: 'numeric',
					value: ( row.scope_ids || [] ).join( ', ' ),
					'aria-label': t.scope,
				},
				'rooster-lms-input',
				{ medium: true }
			);
			const only = el( 'input', {
				type: 'checkbox',
				class: 'rooster-lms-check',
				checked: row.only_this,
			} );
			inputs.scope = scope;
			inputs.ids = ids;
			inputs.only = only;
			fields.appendChild(
				kit
					? kitField(
							t.scope,
							[
								el(
									'div',
									{ class: 'rooster-lms-centre__timing' },
									[ scope, ids ]
								),
							],
							''
					  )
					: el( 'div', { class: 'rooster-lms-field' }, [
							el( 'span', {
								class: 'rooster-lms-field__label',
								text: t.scope,
							} ),
							scope,
							ids,
					  ] )
			);
			fields.appendChild(
				kit
					? el( 'div', { class: kit.classes.checks() }, [
							check( only, t.onlyThis ),
					  ] )
					: check( only, t.onlyThis )
			);
		}

		function values() {
			const out = {
				subject: inputs.subject.value,
				body: inputs.body(),
				body_format: 'text' === state.mode ? 'text' : 'html',
			};
			if ( state.lang ) {
				out.lang = state.lang;
			}
			if ( inputs.custom_name ) {
				out.custom_name = inputs.custom_name.value;
			}
			if ( inputs.roles ) {
				out.staff_roles = inputs.roles
					.filter( function ( b ) {
						return b.checked;
					} )
					.map( function ( b ) {
						return b.value;
					} );
			}
			if ( inputs.trigger ) {
				out.trigger_key = inputs.trigger.value;
			}
			if ( inputs.timing ) {
				out.timing = inputs.timing.value;
				out.offset_min = inputs.offset();
				out.at_time =
					'at_time' === inputs.timing.value ? inputs.at.value : '';
				out.min_lead_min = parseInt( inputs.lead.value, 10 ) || 0;
			}
			if ( inputs.scope ) {
				out.scope_type = inputs.scope.value;
				out.scope_ids = inputs.ids.value
					.split( /[^0-9]+/ )
					.filter( Boolean )
					.map( Number );
				out.only_this = inputs.only.checked;
			}
			return out;
		}

		function save() {
			api( {
				path: base + 'templates/' + row.id,
				method: 'PATCH',
				data: values(),
			} )
				.then( function ( saved ) {
					replaceRow( saved );
					state.current = saved;
					say( t.saved );
					renderList();
					renderEditor();
				} )
				.catch( fail );
		}

		const frame = el( 'iframe', {
			class: 'rooster-lms-mail-preview',
			sandbox: '',
			title: t.previewTitle,
			hidden: true,
		} );
		const testTo = control(
			'input',
			{
				type: 'email',
				placeholder: t.testTo,
				'aria-label': t.testTo,
			},
			'rooster-lms-input',
			{ medium: true }
		);
		const actions = el( 'div', { class: 'rooster-lms-centre__actions' }, [
			button(
				t.save,
				{ variant: 'primary', type: 'submit' },
				{
					type: 'submit',
					class: 'rooster-lms-button rooster-lms-button--primary',
				}
			),
			button(
				t.preview,
				{ variant: 'outline' },
				{ class: 'rooster-lms-button rooster-lms-button--outline' },
				function () {
					const v = values();
					api( {
						path: base + 'templates/' + row.id + '/preview',
						method: 'POST',
						data: {
							subject: v.subject,
							body: v.body,
							body_format: v.body_format,
							lang: state.lang,
						},
					} )
						.then( function ( out ) {
							frame.hidden = false;
							frame.setAttribute( 'srcdoc', out.html );
						} )
						.catch( fail );
				}
			),
			testTo,
			button(
				t.test,
				{ variant: 'outline', attrs: { 'data-rl-test': '1' } },
				{
					class: 'rooster-lms-button rooster-lms-button--outline',
					'data-rl-test': '1',
				},
				function () {
					const payload = { lang: state.lang };
					if ( testTo.value ) {
						payload.email = testTo.value;
					}
					api( {
						path: base + 'templates/' + row.id + '/test',
						method: 'POST',
						data: payload,
					} )
						.then( function ( out ) {
							say( out.message, ! out.sent );
						} )
						.catch( fail );
				}
			),
			custom
				? null
				: button(
						t.reset,
						{ variant: 'ghost' },
						{
							class: 'rooster-lms-button rooster-lms-button--ghost',
						},
						function () {
							// eslint-disable-next-line no-alert -- a plain confirmation, as admin.js.
							if ( window.confirm( t.resetConfirm ) ) {
								api( {
									path:
										base + 'templates/' + row.id + '/reset',
									method: 'POST',
								} )
									.then( function ( saved ) {
										replaceRow( saved );
										open( row.id );
									} )
									.catch( fail );
							}
						}
				  ),
			button(
				t.duplicate,
				{ variant: 'ghost' },
				{ class: 'rooster-lms-button rooster-lms-button--ghost' },
				function () {
					api( {
						path: base + 'templates/' + row.id + '/duplicate',
						method: 'POST',
					} )
						.then( function ( copy ) {
							replaceRow( copy );
							open( copy.id );
						} )
						.catch( fail );
				}
			),
			custom || row.parent_id > 0
				? button(
						t.delete,
						{ variant: 'destructive' },
						{
							class: 'rooster-lms-button rooster-lms-button--destructive',
						},
						function () {
							// eslint-disable-next-line no-alert -- a plain confirmation, as admin.js.
							if ( window.confirm( t.deleteConfirm ) ) {
								api( {
									path: base + 'templates/' + row.id,
									method: 'DELETE',
								} )
									.then( function () {
										state.rows = state.rows.filter(
											function ( r ) {
												return r.id !== row.id;
											}
										);
										state.current = null;
										render();
									} )
									.catch( refused );
							}
						}
				  )
				: null,
		] );
		form.appendChild( actions );
		form.appendChild( frame );
		if ( 'live' === row.group && 'learner' === row.side ) {
			form.appendChild(
				el( 'p', { class: 'description', text: t.sharedSwitch } )
			);
		}
		editorBox.appendChild( form );
	}

	function settingsPanel() {
		const s = Object.assign( {}, data.settings );
		const hours = function ( value ) {
			const hour = select( {} );
			for ( let h = 0; h < 24; h++ ) {
				hour.appendChild(
					el( 'option', {
						value: h,
						text: ( h < 10 ? '0' : '' ) + h + ':00',
					} )
				);
			}
			hour.value = String( value );
			return hour;
		};
		const track = el( 'input', {
			type: 'checkbox',
			class: 'rooster-lms-toggle__input',
			role: 'switch',
			checked: s.msg_track,
		} );
		const quiet = el( 'input', {
			type: 'checkbox',
			class: 'rooster-lms-toggle__input',
			role: 'switch',
			checked: s.msg_quiet_hours,
		} );
		const from = hours( s.msg_quiet_from );
		const to = hours( s.msg_quiet_to );
		const num = ( attrs ) =>
			control(
				'input',
				Object.assign( { type: 'number' }, attrs ),
				'rooster-lms-input rooster-lms-centre__num',
				{ short: true }
			);
		const inactive = num( {
			min: 0,
			max: 365,
			value: s.learner_inactive_days,
		} );
		const delay = num( {
			min: 1,
			max: 1440,
			value: s.notify_delay_minutes,
		} );
		const weeklyCap = num( {
			min: 0,
			max: 14,
			value: s.offers_weekly_cap,
		} );
		const numbers = [
			field( t.inactive, inactive ),
			field( t.delay, delay ),
			field( t.weeklyCap, weeklyCap ),
		];
		return el(
			'form',
			{
				// The kit's card on a chrome screen, ours elsewhere.
				class: kit
					? 'rooster-admin-card rooster-lms-centre__settings'
					: 'rooster-lms-card rooster-lms-centre__settings',
				onsubmit( e ) {
					e.preventDefault();
					api( {
						path: base + 'settings',
						method: 'PUT',
						data: {
							msg_track: track.checked,
							msg_quiet_hours: quiet.checked,
							msg_quiet_from: parseInt( from.value, 10 ),
							msg_quiet_to: parseInt( to.value, 10 ),
							learner_inactive_days:
								parseInt( inactive.value, 10 ) || 0,
							notify_delay_minutes: Math.max(
								1,
								parseInt( delay.value, 10 ) || 1
							),
							offers_weekly_cap: Math.min(
								14,
								Math.max(
									0,
									parseInt( weeklyCap.value, 10 ) || 0
								)
							),
						},
					} )
						.then( function ( out ) {
							data.settings = out;
							say( t.saved );
						} )
						.catch( fail );
				},
			},
			[
				el(
					'div',
					{
						class: kit
							? 'rooster-admin-card__body'
							: 'rooster-lms-card__body',
					},
					[
						el( 'p', {}, [
							switchLabel(
								track,
								t.track,
								false,
								'rooster-lms-toggle'
							),
						] ),
						el( 'p', {}, [
							switchLabel(
								quiet,
								t.quiet,
								false,
								'rooster-lms-toggle'
							),
							' ',
							t.from,
							' ',
							from,
							' ',
							t.to,
							' ',
							to,
							' (' + ( s.timezone || '' ) + ')',
						] ),
					].concat(
						kit
							? [
									el(
										'div',
										{ class: kit.classes.fields() },
										numbers
									),
							  ]
							: numbers,
						[
							el( 'p', {
								class: 'description',
								text: t.rooster,
							} ),
							button(
								t.save,
								{
									variant: 'primary',
									size: 'sm',
									type: 'submit',
								},
								{
									type: 'submit',
									class: 'rooster-lms-button rooster-lms-button--primary rooster-lms-button--sm',
								}
							),
						]
					)
				),
			]
		);
	}

	function render() {
		app.replaceChildren(
			toolbar(),
			state.settings ? settingsPanel() : el( 'span' ),
			status,
			el( 'div', { class: 'rooster-lms-centre__grid' }, [
				listBox,
				editorBox,
			] )
		);
		renderList();
		renderEditor();
	}

	// CG: the "+ Create" group's "New notification" (…&new=1) focuses the "+ Notification" button; nothing is created
	// until the user clicks it (SEC-1: a create URL carries no nonce, so opening it never writes). The argument leaves
	// the address bar.
	function focusNew() {
		let url;
		try {
			url = new URL( window.location.href );
		} catch ( e ) {
			return;
		}
		if ( '1' !== url.searchParams.get( 'new' ) ) {
			return;
		}
		url.searchParams.delete( 'new' );
		window.history.replaceState( null, '', url.toString() );
		const add = app.querySelector( '[data-rl-add]' );
		if ( add ) {
			add.focus();
			if ( add.scrollIntoView ) {
				add.scrollIntoView( { block: 'center' } );
			}
		}
	}

	// The first draw: on a chrome screen once the chrome's script has run (both deferred; the server printed the same
	// first paint, so nothing moves), elsewhere at once or when the document is parsed.
	function boot() {
		kit = ( window.roosterAdmin && window.roosterAdmin.ui ) || null;
		render();
		focusNew();
	}
	if (
		window.roosterAdmin ||
		! document.body.classList.contains( 'rooster-admin-has-chrome' ) ||
		'complete' === document.readyState
	) {
		boot();
	} else {
		document.addEventListener( 'DOMContentLoaded', boot );
	}
} )();
