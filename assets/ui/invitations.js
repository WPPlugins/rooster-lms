/**
 * "Invitations and RSVP" (S1n-2, S1-D28): the live lesson's trainer panel and the course's box. Plain script, no
 * build step.
 *
 * Each [data-rl-invitations] element holds {rest, nonce, course, unit, admin, locale, i18n} and, for a cohort's
 * invitations (HC-1 review FX-2), {cohort, cohortName, compose}. When it opens it reads R116 GET /invitations (the
 * invitations of the course or lesson, or those to join the cohort, with counts, funnel and audiences, the default
 * wording) and lists them by the subject their e-mail has. Per invitation: Edit (subject, text, answers, deadline,
 * what a yes does, places, programme files), Add people (a source; "Check" is a dry run that lists the skipped rows
 * and why; "Add" writes), Preview (what a send would do now), Send now (after a confirmation), Answers (the counts and
 * the invitee list: R117 format=table, the A2 data table), Export CSV, Stop. A cohort's panel creates invitations
 * without a course whose "yes" joins that cohort (compose: the editor opens at once). Every text from the server goes
 * in as text (textContent), never as markup, except the data table's HTML, which the server escapes.
 *
 * UI follow-up E (the Invitations tab of Live sessions): {compose} also opens the editor of a new invitation on a
 * course or lesson panel; {occurrence} is the live lesson date a new invitation is for (sent as occurrence_id);
 * {open} opens that invitation's report at once; {edit} its editor (a draft); {buttons: 'rooster'} prints Rooster
 * buttons on the converted screen instead of WordPress's.
 */
( function () {
	'use strict';

	function format( text ) {
		const args = Array.prototype.slice.call( arguments, 1 );
		let i = 0;
		return String( text )
			.replace( /%(\d)\$s/g, function ( m, n ) {
				return String( args[ n - 1 ] );
			} )
			.replace( /%s/g, function () {
				return String( args[ i++ ] );
			} );
	}

	let uploads = 0;

	/**
	 * The CSV field of the admin box as the one admin uploader (ADMIN-CARDS-CONTRACT §2.8, §3.6): the label, the
	 * native file input, the hint and the status line, with the data attributes admin.js checks the file with.
	 *
	 * @param {Object}           t    The panel's texts (csvFile, csvHint, csvType, csvSize, csvMax).
	 * @param {HTMLInputElement} file The file input.
	 * @return {HTMLElement} The uploader.
	 */
	function uploader( t, file ) {
		uploads += 1;
		const id = 'rooster-lms-inv-csv-' + uploads;
		file.id = id;
		file.className = 'rooster-lms-upload__input';
		file.setAttribute( 'aria-describedby', id + '-hint ' + id + '-status' );
		return el(
			'div',
			{
				class: 'rooster-lms-upload',
				'data-rl-upload': '',
				'data-rl-accept': file.getAttribute( 'accept' ) || false,
				'data-rl-max': t.csvMax || false,
				'data-rl-msg-type': t.csvType || false,
				'data-rl-msg-size': t.csvSize || false,
			},
			[
				el( 'label', {
					class: 'rooster-lms-upload__label',
					for: id,
					text: t.csvFile,
				} ),
				file,
				el( 'p', {
					class: 'rooster-lms-upload__hint',
					id: id + '-hint',
					text: t.csvHint || '',
				} ),
				el( 'p', {
					class: 'rooster-lms-upload__status',
					id: id + '-status',
					'aria-live': 'polite',
					hidden: true,
				} ),
			]
		);
	}

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			const value = attrs[ key ];
			if ( value === false || value === null || value === undefined ) {
				return;
			}
			if ( key === 'text' ) {
				node.textContent = value;
			} else if ( key === 'on' ) {
				Object.keys( value ).forEach( function ( type ) {
					node.addEventListener( type, value[ type ] );
				} );
			} else {
				node.setAttribute( key, value === true ? '' : String( value ) );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild(
					typeof child === 'string'
						? document.createTextNode( child )
						: child
				);
			}
		} );
		return node;
	}

	function request( cfg, method, path, body, isForm ) {
		const options = {
			method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' },
		};
		if ( body ) {
			if ( isForm ) {
				options.body = body;
			} else {
				options.headers[ 'Content-Type' ] = 'application/json';
				options.body = JSON.stringify( body );
			}
		}
		return window.fetch( cfg.rest + path, options ).then( function ( r ) {
			return r
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( data ) {
					if ( ! r.ok ) {
						throw new Error(
							( data && data.message ) || cfg.i18n.failed
						);
					}
					return data;
				} );
		} );
	}

	function setup( root ) {
		if ( root.getAttribute( 'data-rl-inv-ready' ) ) {
			return;
		}
		root.setAttribute( 'data-rl-inv-ready', '1' );
		let cfg;
		try {
			cfg = JSON.parse( root.getAttribute( 'data-rl-invitations' ) );
		} catch ( e ) {
			return;
		}
		const t = cfg.i18n;
		const list = root.querySelector( '[data-rl-inv-list]' );
		const editor = root.querySelector( '[data-rl-inv-editor]' );
		const report = root.querySelector( '[data-rl-inv-report]' );
		const msg = root.querySelector( '[data-rl-inv-msg]' );
		// Rooster buttons on the live lesson's panel and on the Invitations screen (buttons: 'rooster'); WordPress's
		// in the course box (a core screen).
		// Under the Rooster admin chrome the kit's buttons (window.roosterAdmin.ui: the kit's markup, not ours redrawn;
		// UI-PLAN Phase 4's tail; our secondary is the kit's outline).
		const rooster = ! cfg.admin || cfg.buttons === 'rooster';
		const kit = window.roosterAdmin && window.roosterAdmin.ui;
		let btn = rooster
			? 'rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm'
			: 'button';
		let primary = rooster
			? 'rooster-lms-button rooster-lms-button--primary rooster-lms-button--sm'
			: 'button button-primary';
		if ( rooster && kit ) {
			btn = kit.classes.button( 'outline', { size: 'sm' } );
			primary = kit.classes.button( 'primary', { size: 'sm' } );
		}
		let state = { invitations: [], defaults: {}, placeholders: [] };
		let loaded = false;
		// HC-1 review FX-2: a cohort's panel (its invitations without a course, whose "yes" joins it).
		const cohort = parseInt( cfg.cohort, 10 ) || 0;
		// UI follow-up E: the date a new invitation is for, and the invitation whose report or editor opens at once.
		const occurrence = parseInt( cfg.occurrence, 10 ) || 0;
		const openId = parseInt( cfg.open, 10 ) || 0;
		const editId = parseInt( cfg.edit, 10 ) || 0;
		let composed = false;
		let opened = false;

		function say( text ) {
			msg.textContent = text || '';
		}

		function fail( e ) {
			say( ( e && e.message ) || t.failed );
		}

		function load() {
			loaded = true;
			list.textContent = t.loading;
			return request(
				cfg,
				'GET',
				( cohort
					? 'invitations?course=0&target_cohort_id=' +
					  encodeURIComponent( cohort )
					: 'invitations?course=' +
					  encodeURIComponent( cfg.course ) +
					  '&unit=' +
					  encodeURIComponent( cfg.unit ) ) +
					// The opened invitation is listed even when older than the 50 newest of its target.
					( ( openId || editId ) && ! opened
						? '&include=' + ( editId || openId )
						: '' )
			)
				.then( function ( data ) {
					state = data;
					render();
					if ( cfg.compose && ! composed ) {
						// "Invite to join" (the cohorts table), the Invitations tab's picker: the editor of a new
						// invitation at once.
						composed = true;
						edit( null );
					}
					if ( ( openId || editId ) && ! opened ) {
						// The Invitations tab's view of one invitation: its report (or its editor) at once.
						opened = true;
						const shown = ( state.invitations || [] ).find(
							function ( i ) {
								return (
									parseInt( i.id, 10 ) ===
									( editId || openId )
								);
							}
						);
						if (
							shown &&
							editId &&
							shown.kind === 'rsvp' &&
							shown.state === 'draft'
						) {
							edit( shown );
						} else if ( shown ) {
							answers( shown );
						}
					}
				} )
				.catch( function ( e ) {
					list.textContent = '';
					loaded = false;
					fail( e );
				} );
		}

		function stateLabel( inv ) {
			const map = {
				draft: t.stateDraft,
				scheduled: t.stateScheduled,
				sending: t.stateSending,
				sent: t.stateSent,
				cancelled: t.stateCancelled,
			};
			return map[ inv.state ] || inv.state;
		}

		function counts( inv ) {
			const c = inv.counts || { answers: {} };
			const a = c.answers || {};
			return (
				c.total +
				' ' +
				t.invited +
				' · ' +
				t.yes +
				' ' +
				( a.yes || 0 ) +
				' · ' +
				t.no +
				' ' +
				( a.no || 0 ) +
				' · ' +
				t.maybe +
				' ' +
				( a.maybe || 0 ) +
				' · ' +
				t.noAnswer +
				' ' +
				( a.none || 0 ) +
				// R4 review (8 Nov 2026): an erased person's row that was never sent, counted on its own.
				( c.erased > 0 ? ' · ' + c.erased + ' ' + t.erased : '' )
			);
		}

		// HC-1 review H-B76: numbers and shares in the viewer's locale.
		function number( n ) {
			try {
				return new window.Intl.NumberFormat(
					cfg.locale || undefined
				).format( n || 0 );
			} catch ( e ) {
				return String( n || 0 );
			}
		}

		function share( rate ) {
			try {
				return new window.Intl.NumberFormat( cfg.locale || undefined, {
					style: 'percent',
					maximumFractionDigits: 0,
				} ).format( rate || 0 );
			} catch ( e ) {
				return Math.round( ( rate || 0 ) * 100 ) + '%';
			}
		}

		// HC (HC-D13): the funnel strip: invited → accepted → attended (enrolled, joined), with the rates; each step one
		// translatable sentence with its numbers (HC-1 review H-B76), the arrows for the eye only.
		function funnel( inv ) {
			const f = inv.funnel;
			if ( ! f ) {
				return null;
			}
			const rates = f.rates || {};
			const last =
				{
					joined: t.funnelJoined,
					enrolled: t.funnelEnrolled,
				}[ f.outcome_kind ] || t.funnelAttended;
			const arrow = function () {
				return el( 'span', { 'aria-hidden': 'true', text: '→ ' } );
			};
			return el(
				'ol',
				{
					class: 'rooster-lms-invitations__funnel',
					'aria-label': t.funnel,
					'data-rl-funnel': inv.id,
					style: 'display:flex;flex-wrap:wrap;gap:4px 12px;margin:4px 0 8px;padding:0;list-style:none',
				},
				[
					el( 'li', {
						text: format( t.funnelInvited, number( f.invited ) ),
					} ),
					el( 'li', {}, [
						arrow(),
						format(
							t.funnelAccepted,
							number( f.accepted ),
							share( rates.accept )
						),
					] ),
					el( 'li', {}, [
						arrow(),
						format(
							last,
							number( f.attended ),
							share( rates.attend_of_invited )
						),
					] ),
				]
			);
		}

		function render() {
			list.textContent = '';
			if ( ! state.invitations || ! state.invitations.length ) {
				list.appendChild( el( 'p', { text: t.none } ) );
				return;
			}
			state.invitations.forEach( function ( inv ) {
				// The subject its e-mail has, placeholders filled by the server (never "Invitation: {title}").
				const title =
					inv.kind === 'announcement'
						? t.announcement
						: inv.title || inv.subject || '';
				const actions = el( 'p', {
					class: 'rooster-lms-invitations__actions',
				} );
				const live = inv.kind === 'rsvp' && inv.state !== 'cancelled';
				if ( live ) {
					actions.appendChild(
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.edit,
							on: { click: () => edit( inv ) },
						} )
					);
					actions.appendChild( document.createTextNode( ' ' ) );
					actions.appendChild(
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.addPeople,
							on: { click: () => people( inv ) },
						} )
					);
					actions.appendChild( document.createTextNode( ' ' ) );
					actions.appendChild(
						el( 'button', {
							type: 'button',
							class: primary,
							text: t.preview + ' / ' + t.send,
							on: { click: () => preview( inv ) },
						} )
					);
					actions.appendChild( document.createTextNode( ' ' ) );
				}
				actions.appendChild(
					el( 'button', {
						type: 'button',
						class: btn,
						text: t.report,
						on: { click: () => answers( inv ) },
					} )
				);
				actions.appendChild( document.createTextNode( ' ' ) );
				actions.appendChild(
					el( 'a', {
						class: btn,
						// W2 gaps 4: a download link with its own nonce, never the REST nonce in an address.
						href: String( cfg.csv || '' ).replace(
							'__id__',
							encodeURIComponent( inv.id )
						),
						text: t.export,
					} )
				);
				if ( live ) {
					actions.appendChild( document.createTextNode( ' ' ) );
					actions.appendChild(
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.cancel,
							on: { click: () => stop( inv ) },
						} )
					);
				}
				list.appendChild(
					el(
						'div',
						{
							class: 'rooster-lms-invitations__item',
							'data-rl-inv': inv.id,
						},
						[
							el( 'p', {}, [
								el( 'strong', { text: title } ),
								' — ' + stateLabel( inv ),
							] ),
							el( 'p', {
								class: 'rooster-lms-invitations__counts',
								text: counts( inv ),
							} ),
							funnel( inv ),
							actions,
						]
					)
				);
			} );
		}

		function field( label, input ) {
			return el( 'p', {}, [
				el( 'label', {}, [ label, el( 'br' ), input ] ),
			] );
		}

		function edit( inv ) {
			report.hidden = true;
			editor.hidden = false;
			editor.textContent = '';
			// A new invitation starts from the site's defaults (Live sessions → Settings, R116 GET `new`).
			const fresh = ( state && state.new ) || {};
			const current = inv || {
				subject: '',
				body: '',
				rsvp: Array.isArray( fresh.rsvp )
					? fresh.rsvp
					: [ 'yes', 'no' ],
				rsvp_until: '',
				yes_action: cohort ? 'join_cohort' : fresh.yes_action || 'none',
				target_cohort_id: cohort,
				places: 0,
				attachment_ids: [],
			};
			const subject = el( 'input', {
				type: 'text',
				maxlength: 190,
				class: cfg.admin ? 'widefat' : '',
				placeholder: state.defaults.subject || '',
			} );
			subject.value = current.subject || '';
			const body = el( 'textarea', {
				rows: 6,
				maxlength: 5000,
				class: cfg.admin ? 'widefat' : '',
				placeholder: state.defaults.body || '',
			} );
			body.value = current.body || '';
			const answersBox = el( 'p', {}, [ t.answers + ': ' ] );
			const boxes = {};
			[ 'yes', 'no', 'maybe' ].forEach( function ( key ) {
				boxes[ key ] = el( 'input', { type: 'checkbox', value: key } );
				boxes[ key ].checked =
					( current.rsvp || [] ).indexOf( key ) > -1;
				// In wp-admin the admin library's check (its box and its gap), elsewhere a plain label.
				answersBox.appendChild(
					cfg.admin
						? el( 'label', { class: 'rooster-admin-check' }, [
								boxes[ key ],
								el( 'span', { text: t[ key ] } ),
						  ] )
						: el( 'label', {}, [ boxes[ key ], ' ' + t[ key ] + ' ' ] )
				);
			} );
			const until = el( 'input', {
				type: 'text',
				placeholder: 'YYYY-MM-DD HH:MM',
				maxlength: 19,
				// A cohort's invitation has no lesson: its answers close at a deadline.
				required: cohort > 0,
			} );
			until.value = ( current.rsvp_until || '' ).slice( 0, 16 );
			// HC-1 review H-B41: the invitation's own target stays a choice (an archived cohort, or one the editor's list
			// does not offer), so a save that leaves it untouched sends it unchanged.
			const own = parseInt( current.target_cohort_id, 10 ) || 0;
			const cohorts = ( state.cohorts || [] ).slice();
			if (
				own &&
				! cohorts.some( function ( c ) {
					return parseInt( c.id, 10 ) === own;
				} )
			) {
				cohorts.unshift( {
					id: own,
					name:
						current.target_cohort_name ||
						( own === cohort ? cfg.cohortName : '' ) ||
						'#' + own,
				} );
			}
			const action = el( 'select', {}, [
				el( 'option', { value: 'none', text: t.yesNone } ),
				el( 'option', { value: 'register', text: t.yesRegister } ),
				el( 'option', {
					value: 'enrol',
					text: t.yesEnrol,
					// An invitation without a course (a cohort's) has nothing to enrol in.
					disabled:
						cohort > 0 || ( ! state.free && ! state.may_grant ),
				} ),
				el( 'option', {
					value: 'join_cohort',
					text: t.yesJoin,
					disabled: ! cohorts.length,
				} ),
			] );
			action.value = current.yes_action || 'none';
			// HC (HC-D13): the cohort a "yes" joins, shown with that action; a cohort's panel names its cohort.
			const target = el(
				'select',
				{},
				cohorts.map( function ( c ) {
					return el( 'option', { value: c.id, text: c.name } );
				} )
			);
			if ( own ) {
				target.value = String( own );
			}
			const targetField = cohort
				? el( 'p', {
						class: 'description',
						text: format( t.joinsCohort, cfg.cohortName || '' ),
				  } )
				: field( t.targetCohort, target );
			function syncTarget() {
				targetField.hidden = action.value !== 'join_cohort';
			}
			action.addEventListener( 'change', syncTarget );
			syncTarget();
			const places = el( 'input', { type: 'number', min: 0, step: 1 } );
			places.value = String( current.places || 0 );
			const files = el( 'input', { type: 'text', inputmode: 'numeric' } );
			files.value = ( current.attachment_ids || [] ).join( ', ' );
			const save = el( 'button', {
				type: 'button',
				class: primary,
				text: t.save,
			} );
			save.addEventListener( 'click', function () {
				const data = {
					subject: subject.value,
					body: body.value,
					rsvp: Object.keys( boxes ).filter(
						( k ) => boxes[ k ].checked
					),
					rsvp_until: until.value.trim(),
					yes_action: action.value,
					// A cohort's invitation keeps its cohort whatever its "yes" does.
					target_cohort_id: cohort
						? cohort
						: ( action.value === 'join_cohort' &&
								parseInt( target.value, 10 ) ) ||
						  0,
					places: parseInt( places.value, 10 ) || 0,
					attachment_ids: files.value
						.split( /[\s,]+/ )
						.map( ( v ) => parseInt( v, 10 ) )
						.filter( ( v ) => v > 0 ),
				};
				save.disabled = true;
				if ( ! inv && occurrence > 0 ) {
					// The Invitations tab: the new invitation is for this live lesson date.
					data.occurrence_id = occurrence;
				}
				const call = inv
					? request( cfg, 'PATCH', 'invitations/' + inv.id, data )
					: request(
							cfg,
							'POST',
							'invitations',
							Object.assign(
								{ course: cfg.course, unit: cfg.unit },
								data
							)
					  );
				call.then( function () {
					say( t.saved );
					editor.hidden = true;
					return load();
				} )
					.catch( fail )
					.then( function () {
						save.disabled = false;
					} );
			} );
			editor.appendChild(
				el( 'div', {}, [
					field( t.subject, subject ),
					field( t.body, body ),
					el( 'p', {
						class: 'description',
						text:
							t.defaultText +
							' ' +
							t.placeholders +
							' ' +
							( state.placeholders || [] ).join( ' ' ),
					} ),
					answersBox,
					field( cohort ? t.untilCohort : t.until, until ),
					field( t.yesAction, action ),
					targetField,
					field( cohort ? t.placesCohort : t.places, places ),
					field( t.attachments, files ),
					el( 'p', {}, [
						save,
						' ',
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.close,
							on: { click: () => ( editor.hidden = true ) },
						} ),
					] ),
				] )
			);
		}

		function skippedText( out ) {
			const names = {
				invalid: t.skipInvalid,
				duplicate: t.skipDuplicate,
				already_invited: t.skipAlready,
				suppressed: t.skipSuppressed,
			};
			const parts = [];
			Object.keys( out.skipped || {} ).forEach( function ( key ) {
				if ( out.skipped[ key ] > 0 ) {
					parts.push(
						out.skipped[ key ] + ' ' + ( names[ key ] || key )
					);
				}
			} );
			return parts.join( ', ' );
		}

		function people( inv ) {
			report.hidden = true;
			editor.hidden = false;
			editor.textContent = '';
			const audiences = inv.audiences || {};
			const source = el( 'select' );
			Object.keys( audiences ).forEach( function ( key ) {
				if ( audiences[ key ].available ) {
					source.appendChild(
						el( 'option', {
							value: key,
							text: audiences[ key ].label,
						} )
					);
				}
			} );
			const option = el( 'select' );
			const optionField = field( t.list, option );
			const file = el( 'input', {
				type: 'file',
				accept: '.csv,text/csv',
			} );
			// The admin box: the one admin uploader's markup (ADMIN-CARDS-CONTRACT §3.6); admin.js gives it the drop
			// highlight, the type and size check and the status line. The live lesson's panel keeps its field.
			const fileField = cfg.admin
				? uploader( t, file )
				: field( t.csvFile, file );
			const consent = el( 'input', { type: 'checkbox' } );
			const consentField = el( 'p', {}, [
				cfg.admin
					? el( 'label', { class: 'rooster-admin-check' }, [
							consent,
							el( 'span', { text: t.csvConsent } ),
					  ] )
					: el( 'label', {}, [ consent, ' ' + t.csvConsent ] ),
			] );
			const result = el( 'div', { role: 'status' } );
			function sync() {
				const a = audiences[ source.value ] || {};
				option.textContent = '';
				( a.options || [] ).forEach( function ( o ) {
					option.appendChild(
						el( 'option', { value: o.id, text: o.name } )
					);
				} );
				optionField.hidden = ! ( a.options && a.options.length );
				fileField.hidden = source.value !== 'csv';
				consentField.hidden = source.value !== 'csv';
				result.textContent = '';
			}
			source.addEventListener( 'change', sync );
			sync();
			// The uploader's type and size check before anything is sent (ADMIN-CARDS-CONTRACT §3.6, §5.5): this panel
			// sends through fetch, so a refused file (admin.js's setCustomValidity) would otherwise still go out.
			function fileRefused() {
				if ( source.value !== 'csv' ) {
					return false;
				}
				const upload = window.roosterLmsUpload;
				const ok =
					upload && 'function' === typeof upload.check
						? upload.check( file )
						: ! file.validity || file.validity.valid;
				return ! ok;
			}
			function run( dry ) {
				if ( fileRefused() ) {
					result.textContent = file.validationMessage || t.failed;
					file.focus();
					return Promise.resolve();
				}
				const form = new window.FormData();
				form.append( 'source', source.value );
				form.append( 'dry_run', dry ? '1' : '0' );
				form.append( 'consent_confirmed', consent.checked ? '1' : '0' );
				if ( source.value === 'organisation' ) {
					form.append( 'org_id', option.value );
				} else if ( source.value === 'cohort' ) {
					form.append( 'cohort_id', option.value );
				} else if ( source.value === 'unit' ) {
					form.append( 'unit_id', option.value );
				} else if (
					source.value !== 'csv' &&
					source.value !== 'earlier' &&
					source.value !== 'interest'
				) {
					form.append( 'list_id', option.value );
				}
				if ( source.value === 'csv' && file.files && file.files[ 0 ] ) {
					form.append( 'file', file.files[ 0 ] );
				}
				result.textContent = t.loading;
				return request(
					cfg,
					'POST',
					'invitations/' + inv.id + '/invitees/import',
					form,
					true
				)
					.then( function ( out ) {
						result.textContent = '';
						const line = dry
							? format(
									t.checked,
									out.found,
									out.new !== undefined ? out.new : out.found
							  )
							: format( t.added, out.added );
						result.appendChild( el( 'p', { text: line } ) );
						const skipped = skippedText( out );
						if ( skipped ) {
							result.appendChild( el( 'p', { text: skipped } ) );
						}
						if ( out.rows && out.rows.length ) {
							const ul = el( 'ul' );
							out.rows.slice( 0, 20 ).forEach( function ( r ) {
								ul.appendChild(
									el( 'li', {
										text:
											format( t.line, r.line ) +
											': ' +
											( {
												invalid: t.skipInvalid,
												duplicate: t.skipDuplicate,
												already_invited: t.skipAlready,
												suppressed: t.skipSuppressed,
											}[ r.status ] || r.status ),
									} )
								);
							} );
							result.appendChild( ul );
						}
						if ( ! dry ) {
							load();
						}
					} )
					.catch( function ( e ) {
						result.textContent = ( e && e.message ) || t.failed;
					} );
			}
			editor.appendChild(
				el( 'div', {}, [
					field( t.source, source ),
					optionField,
					fileField,
					consentField,
					el( 'p', {}, [
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.check,
							on: { click: () => run( true ) },
						} ),
						' ',
						el( 'button', {
							type: 'button',
							class: primary,
							text: t.add,
							on: { click: () => run( false ) },
						} ),
						' ',
						el( 'button', {
							type: 'button',
							class: btn,
							text: t.close,
							on: { click: () => ( editor.hidden = true ) },
						} ),
					] ),
					result,
				] )
			);
		}

		function preview( inv ) {
			say( t.loading );
			request( cfg, 'POST', 'invitations/' + inv.id + '/preview', {} )
				.then( function ( p ) {
					say(
						p.to_send +
							' ' +
							t.toSend +
							' · ' +
							p.sent_current +
							' ' +
							t.sentCurrent +
							' · ' +
							p.no_consent +
							' ' +
							t.noConsent +
							' · ' +
							p.unsubscribed +
							' ' +
							t.unsubscribed +
							' · ' +
							p.weekly_cap +
							' ' +
							t.weeklyCap +
							( p.erased > 0
								? ' · ' + p.erased + ' ' + t.erased
								: '' )
					);
					if ( p.to_send <= 0 ) {
						return null;
					}
					// FB10: the site's dialog, with the number of people it reaches.
					return window
						.roosterLmsAsk( {
							question: format( t.confirm, p.to_send ),
							confirm: t.send,
							cancel: t.dismiss,
						} )
						.then( function ( yes ) {
							if ( ! yes ) {
								return null;
							}
							return request(
								cfg,
								'POST',
								'invitations/' + inv.id + '/send',
								{}
							).then( function () {
								say( t.sending );
								return load();
							} );
						} );
				} )
				.catch( fail );
		}

		function answers( inv ) {
			editor.hidden = true;
			report.hidden = false;
			report.textContent = t.loading;
			request(
				cfg,
				'GET',
				'invitations/' +
					inv.id +
					'/invitees?format=table' +
					( kit ? '&kit=1' : '' )
			)
				.then( function ( data ) {
					report.textContent = '';
					report.appendChild(
						el( 'p', {
							class: 'rooster-lms-invitations__counts',
							text: counts( inv ),
						} )
					);
					const strip = funnel( inv );
					if ( strip ) {
						report.appendChild( strip );
					}
					const holder = el( 'div' );
					// The data table's HTML is escaped by the server (InviteesTable::row(), DataTable).
					holder.innerHTML = data.html || '';
					report.appendChild( holder );
					if (
						window.roosterLmsTable &&
						window.roosterLmsTable.init
					) {
						window.roosterLmsTable.init( holder );
					}
					// Under the admin chrome the list is the admin library's table (kit=1), drawn after the page:
					// its scroll region, columns and the rest are the library's engine's to wire, as on a page that
					// printed it (CONTRACT §8.2 "A table drawn later"; Panel::enqueue() declares the engine).
					if (
						kit &&
						window.roosterAdminTable &&
						window.roosterAdminTable.enhance
					) {
						window.roosterAdminTable.enhance( holder );
					}
				} )
				.catch( function ( e ) {
					report.textContent = ( e && e.message ) || t.failed;
				} );
		}

		function stop( inv ) {
			window
				.roosterLmsAsk( {
					question: t.confirmCancel,
					confirm: t.cancel,
					cancel: t.dismiss,
					tone: 'destructive',
				} )
				.then( function ( yes ) {
					if ( yes ) {
						request( cfg, 'PATCH', 'invitations/' + inv.id, {
							state: 'cancelled',
						} )
							.then( load )
							.catch( fail );
					}
				} );
		}

		const create = root.querySelector( '[data-rl-inv-new]' );
		if ( create ) {
			// Not offered for an archived cohort (its invitations' reports stay).
			create.addEventListener( 'click', function () {
				edit( null );
			} );
		}
		// Off the admin chrome the panel is a fold that loads when it opens; on a chrome screen it is a block of its
		// card (a div, always shown) and loads at once.
		const fold = 'DETAILS' === root.nodeName;
		if ( fold ) {
			root.addEventListener( 'toggle', function () {
				if ( root.open && ! loaded ) {
					load();
				}
			} );
		}
		if ( ! fold || root.open ) {
			load();
		}
	}

	function init() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rl-invitations]' ),
			setup
		);
	}

	// Unit tests (jest) set the panels up themselves.
	if ( typeof module === 'object' && module.exports ) {
		module.exports = { setup, init, format };
		return;
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
