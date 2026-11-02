/**
 * The "Reminders" box of a course (edit screen) and of a live lesson (trainer side), S1-D27, R118. Plain script, no
 * build step: the state and the REST address come from the root's data-rl-reminders attribute.
 */
( function () {
	'use strict';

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
			if ( child ) {
				node.appendChild(
					'string' === typeof child
						? document.createTextNode( child )
						: child
				);
			}
		} );
		return node;
	}

	function split( minutes ) {
		const m = Math.abs( minutes );
		if ( m > 0 && 0 === m % 1440 ) {
			return [ m / 1440, 1440 ];
		}
		if ( m > 0 && 0 === m % 60 ) {
			return [ m / 60, 60 ];
		}
		return [ m, 1 ];
	}

	function mount( root ) {
		// Under the Rooster admin chrome the kit's markup (window.roosterAdmin.ui: its buttons, controls and switches;
		// UI-PLAN Phase 4's tail), ours elsewhere (the course's meta box, the live lesson's trainer panel).
		const kit = window.roosterAdmin && window.roosterAdmin.ui;
		const select = ( cls ) => ( kit ? kit.classes.select() : cls );
		const input = ( cls, o ) =>
			kit ? kit.classes.input( o || {} ) : cls;
		function button( label, variant, cls, attrs ) {
			if ( kit ) {
				return kit.button( label, {
					variant,
					size: 'sm',
					attrs: attrs || {},
				} );
			}
			return el(
				'button',
				Object.assign(
					{ type: 'button', class: cls, text: label },
					attrs
				)
			);
		}
		// A switch's label around our checkbox: the kit's track and words, or ours.
		function switchLabel( box, words, hidden, ours ) {
			if ( kit ) {
				const wrap = kit.toggle( {
					label: words,
					labelHidden: hidden,
					checked: box.checked,
				} );
				const theirs = wrap.querySelector( 'input' );
				box.className = theirs.className;
				theirs.replaceWith( box );
				return wrap;
			}
			return el( 'label', { class: ours }, [
				box,
				el( 'span', {
					class: hidden
						? 'screen-reader-text'
						: 'rooster-lms-toggle__label',
					text: words,
				} ),
			] );
		}
		let config;
		try {
			config = JSON.parse(
				root.getAttribute( 'data-rl-reminders' ) || '{}'
			);
		} catch ( e ) {
			return;
		}
		const t = config.i18n || {};
		let state = config.state || { inherited: [], own: [] };
		const status = el( 'p', {
			class: 'rooster-lms-reminders__status',
			role: 'status',
			'aria-live': 'polite',
		} );

		function ownRow( row, list ) {
			const side = el(
				'select',
				{
					class: select( 'rooster-lms-select' ),
					'aria-label': t.learner + ' / ' + t.staff,
				},
				[
					el( 'option', { value: 'learner', text: t.learner } ),
					el( 'option', { value: 'staff', text: t.staff } ),
				]
			);
			side.value = row.side || 'learner';
			const timing = el(
				'select',
				{ class: select( 'rooster-lms-select' ) },
				[
					el( 'option', { value: 'before', text: t.before } ),
					el( 'option', { value: 'after', text: t.after } ),
					el( 'option', { value: 'at_time', text: t.atTime } ),
				]
			);
			timing.value = row.timing || 'before';
			const parts = split( row.offset_min || 60 );
			const amount = el( 'input', {
				type: 'number',
				class: input( 'rooster-lms-input rooster-lms-reminders__num', {
					short: true,
				} ),
				min: 0,
				step: 1,
				value:
					'at_time' === row.timing
						? Math.abs( row.offset_min || 0 ) / 1440
						: parts[ 0 ],
			} );
			const unit = el(
				'select',
				{ class: select( 'rooster-lms-select' ) },
				[
					el( 'option', { value: 1, text: t.minutes } ),
					el( 'option', { value: 60, text: t.hours } ),
					el( 'option', { value: 1440, text: t.days } ),
				]
			);
			unit.value = String( parts[ 1 ] );
			const at = el( 'input', {
				type: 'time',
				class: input( 'rooster-lms-input' ),
				value: row.at_time || '09:00',
			} );
			const only = el( 'input', {
				type: 'checkbox',
				checked: row.only_this,
			} );
			const on = el( 'input', {
				type: 'checkbox',
				class: 'rooster-lms-toggle__input',
				role: 'switch',
				checked: false !== row.enabled,
			} );
			const sync = function () {
				unit.hidden = 'at_time' === timing.value;
				at.hidden = 'at_time' !== timing.value;
			};
			timing.addEventListener( 'change', sync );
			sync();
			const li = el(
				'li',
				{
					class: 'rooster-lms-reminders__own',
					'data-rl-own': row.id || 0,
				},
				[
					switchLabel(
						on,
						row.name || t.add,
						true,
						'rooster-lms-toggle rooster-lms-toggle--sm'
					),
					side,
					amount,
					unit,
					timing,
					at,
					el( 'label', { class: 'rooster-lms-reminders__only' }, [
						only,
						' ' + t.onlyThis,
					] ),
					( function () {
						const remove = button(
							t.remove,
							'ghost',
							'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm'
						);
						remove.addEventListener( 'click', function () {
							li.remove();
						} );
						return remove;
					} )(),
				]
			);
			li.value_of = function () {
				const n = Math.max( 0, parseInt( amount.value, 10 ) || 0 );
				return {
					id: row.id || 0,
					side: side.value,
					timing: timing.value,
					offset_min:
						'at_time' === timing.value
							? -n * 1440
							: n * parseInt( unit.value, 10 ),
					at_time: 'at_time' === timing.value ? at.value : '',
					enabled: on.checked,
					only_this: only.checked,
					staff_roles:
						'staff' === side.value
							? row.staff_roles || [ 'trainers' ]
							: [],
					name: row.name || '',
					subject: row.subject || '',
					body: row.body || '',
				};
			};
			list.appendChild( li );
		}

		function render() {
			const inherited = el( 'ul', {
				class: 'rooster-lms-reminders__list',
			} );
			state.inherited.forEach( function ( row ) {
				inherited.appendChild(
					el( 'li', { 'data-rl-inherited': row.id }, [
						switchLabel(
							el( 'input', {
								type: 'checkbox',
								class: 'rooster-lms-toggle__input',
								role: 'switch',
								checked: row.enabled,
								value: row.id,
							} ),
							row.name +
								( row.site_on ? '' : ' (' + t.offHere + ')' ),
							false,
							'rooster-lms-toggle rooster-lms-toggle--sm'
						),
					] )
				);
			} );
			if ( ! state.inherited.length ) {
				inherited.appendChild(
					el( 'li', { class: 'rooster-lms-muted', text: t.none } )
				);
			}
			const own = el( 'ul', { class: 'rooster-lms-reminders__list' } );
			state.own.forEach( function ( row ) {
				ownRow( row, own );
			} );
			const addButton = button(
				t.add,
				'outline',
				'rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm'
			);
			addButton.addEventListener( 'click', function () {
				ownRow(
					{
						side: 'learner',
						timing: 'before',
						offset_min: 180,
						enabled: true,
					},
					own
				);
			} );
			const saveButton = button(
				t.save,
				'primary',
				'rooster-lms-button rooster-lms-button--primary rooster-lms-button--sm',
				{ 'data-rl-reminders-save': '1' }
			);
			saveButton.addEventListener( 'click', function () {
				save( inherited, own );
			} );
			root.replaceChildren(
				el( 'h4', { text: t.inherited } ),
				inherited,
				el( 'h4', { text: t.own } ),
				own,
				el( 'p', {}, [ addButton, ' ', saveButton ] ),
				status,
				el( 'p', { class: 'description', text: t.note } )
			);
		}

		function save( inherited, own ) {
			const body = {
				inherited: Array.prototype.map.call(
					inherited.querySelectorAll( 'input[type="checkbox"]' ),
					function ( box ) {
						return {
							id: parseInt( box.value, 10 ),
							enabled: box.checked,
						};
					}
				),
				own: Array.prototype.map.call( own.children, function ( li ) {
					return li.value_of();
				} ),
			};
			window
				.fetch( config.root.replace( /\/$/, '' ) + config.path, {
					method: 'PUT',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce,
					},
					body: JSON.stringify( body ),
				} )
				.then( function ( response ) {
					return response.json().then( function ( json ) {
						if ( ! response.ok ) {
							throw json;
						}
						return json;
					} );
				} )
				.then( function ( json ) {
					state = json;
					render();
					status.textContent = t.saved;
				} )
				.catch( function ( error ) {
					status.textContent = ( error && error.message ) || t.error;
				} );
		}

		render();
	}

	function init() {
		document.querySelectorAll( '[data-rl-reminders]' ).forEach( mount );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
