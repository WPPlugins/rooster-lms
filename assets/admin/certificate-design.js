/**
 * The certificate template's "Page design" panel (Admin\Connections\CertificateDesignBox; the certificate designer, C2,
 * the owner, 7 Nov 2026: "make them decent"). The panel's fields are a form that builds the design v2
 * (docs/CERTIFICATE-DESIGNER-PLAN.md §5.1) and are saved with the template; this script adds what needs a script:
 *
 * - the live preview: the certificate as it prints (CertificateRenderer::preview_html(), through the panel's REST
 *   route, with the editor's current content), in an iframe scaled to the panel at the paper's proportions;
 * - the placement of the elements on it: dragged with a 5 mm snap and the sheet's centre lines, moved by the arrow
 *   keys (1 mm, Shift 5 mm) on a named control per element, and in step with the number fields (x and y in percent of
 *   the sheet, the centre of the element; the width in mm);
 * - the elements' list (add, remove, order, the image of a fixed one), the image rules as an image is chosen (the
 *   server's ImageRules::check() through the same route), and "Start from a design" (C4's starters).
 *
 * The placement maths are pure functions (module.exports for the unit tests, src/admin/certificate-design.test.js).
 */
( function () {
	'use strict';

	const MM_PER_INCH = 25.4;
	const CSS_DPI = 96;
	const SNAP_MM = 5;
	const CENTRE_ZONE_MM = SNAP_MM / 2;

	const maths = {
		/**
		 * A value kept between two bounds.
		 *
		 * @param {number} v   Value.
		 * @param {number} min Lower bound.
		 * @param {number} max Upper bound.
		 * @return {number} The bounded value.
		 */
		clamp( v, min, max ) {
			return Math.min( max, Math.max( min, v ) );
		},

		/**
		 * A percentage rounded to two decimals (a hundredth of a percent: under 0.03 mm on a sheet).
		 *
		 * @param {number} v Value.
		 * @return {number} Rounded.
		 */
		round( v ) {
			return Math.round( v * 100 ) / 100;
		},

		/**
		 * A percentage of a length as millimetres.
		 *
		 * @param {number} pct Percent.
		 * @param {number} len The length in mm.
		 * @return {number} Millimetres.
		 */
		toMm( pct, len ) {
			return ( pct / 100 ) * len;
		},

		/**
		 * Millimetres as a percentage of a length.
		 *
		 * @param {number} mm  Millimetres.
		 * @param {number} len The length in mm.
		 * @return {number} Percent.
		 */
		toPct( mm, len ) {
			return len > 0 ? ( mm / len ) * 100 : 0;
		},

		/**
		 * A dragged position snapped: to the sheet's centre line when it is within half a snap step of it, else to the
		 * 5 mm grid from the sheet's edge; kept on the sheet.
		 *
		 * @param {number} pct Percent of the sheet along the axis.
		 * @param {number} len The sheet's length along the axis, in mm.
		 * @return {{pct: number, centre: boolean}} The snapped percent and whether it is the centre line.
		 */
		snap( pct, len ) {
			const mm = maths.toMm( pct, len );
			if ( Math.abs( mm - len / 2 ) <= CENTRE_ZONE_MM ) {
				return { pct: 50, centre: true };
			}
			// The grid from the near edge; the far edge (297 mm is no multiple of 5) is a snap point too.
			const grid = maths.clamp(
				Math.round( mm / SNAP_MM ) * SNAP_MM,
				0,
				len
			);
			const snapped =
				Math.abs( len - mm ) < Math.abs( grid - mm ) ? len : grid;
			return {
				pct: maths.round( maths.toPct( snapped, len ) ),
				centre: false,
			};
		},

		/**
		 * A keyboard move: the position moved by some millimetres, not snapped, kept on the sheet.
		 *
		 * @param {number} pct Percent of the sheet along the axis.
		 * @param {number} len The sheet's length along the axis, in mm.
		 * @param {number} mm  The move in mm (negative: left or up).
		 * @return {number} The new percent.
		 */
		nudge( pct, len, mm ) {
			return maths.round(
				maths.clamp( pct + maths.toPct( mm, len ), 0, 100 )
			);
		},

		/**
		 * The move an arrow key asks for: 1 mm, with Shift 5 mm.
		 *
		 * @param {string}  key   KeyboardEvent.key.
		 * @param {boolean} shift Whether Shift is held.
		 * @return {{axis: string, mm: number}|null} The axis and the signed step, or null for another key.
		 */
		keyStep( key, shift ) {
			const step = shift ? SNAP_MM : 1;
			switch ( key ) {
				case 'ArrowLeft':
					return { axis: 'x', mm: -step };
				case 'ArrowRight':
					return { axis: 'x', mm: step };
				case 'ArrowUp':
					return { axis: 'y', mm: -step };
				case 'ArrowDown':
					return { axis: 'y', mm: step };
				default:
					return null;
			}
		},

		/**
		 * A pointer's place along one axis as a percent of the sheet, kept on the sheet.
		 *
		 * @param {number} client The pointer's coordinate.
		 * @param {number} start  The sheet's start on screen.
		 * @param {number} size   The sheet's size on screen.
		 * @return {number} Percent.
		 */
		fromPointer( client, start, size ) {
			return size > 0
				? maths.clamp( ( ( client - start ) / size ) * 100, 0, 100 )
				: 0;
		},

		/**
		 * A length in mm as CSS pixels (96 per inch, the iframe's own unit).
		 *
		 * @param {number} mm Millimetres.
		 * @return {number} Pixels.
		 */
		px( mm ) {
			return ( mm / MM_PER_INCH ) * CSS_DPI;
		},

		/**
		 * The scale that fits a sheet into a width.
		 *
		 * @param {number} width   The space's width in CSS pixels.
		 * @param {number} sheetMm The sheet's width in mm.
		 * @return {number} The scale (1 = actual size).
		 */
		scale( width, sheetMm ) {
			const full = maths.px( sheetMm );
			return full > 0 && width > 0 ? width / full : 1;
		},

		/**
		 * The resolution an image prints at when it is as wide as some millimetres.
		 *
		 * @param {number} pixels Its width in pixels.
		 * @param {number} mm     Its printed width in mm.
		 * @return {number} Dots per inch, rounded.
		 */
		dpi( pixels, mm ) {
			return mm > 0 ? Math.round( pixels / ( mm / MM_PER_INCH ) ) : 0;
		},

		/**
		 * A handle over an element: the element's box on the scaled stage, at least `min` pixels each way, centred on
		 * the element.
		 *
		 * @param {{left: number, top: number, width: number, height: number}} rect  The element's box in the sheet's CSS
		 *                                                                           pixels (inside the iframe).
		 * @param {number}                                                     scale The stage's scale.
		 * @param {number}                                                     min   The smallest handle, in pixels.
		 * @return {{left: number, top: number, width: number, height: number}} The handle's box on the stage.
		 */
		handle( rect, scale, min ) {
			const w = Math.max( min, rect.width * scale );
			const h = Math.max( min, rect.height * scale );
			const cx = ( rect.left + rect.width / 2 ) * scale;
			const cy = ( rect.top + rect.height / 2 ) * scale;
			return { left: cx - w / 2, top: cy - h / 2, width: w, height: h };
		},

		/**
		 * The centre of an element's box as percents of the sheet (an anchored element taken to the centre on its first
		 * move).
		 *
		 * @param {{left: number, top: number, width: number, height: number}} rect  The element's box in the sheet's
		 *                                                                           CSS pixels.
		 * @param {Array<number>}                                              sheet The sheet in mm [width, height].
		 * @return {{x: number, y: number}} Percents.
		 */
		centre( rect, sheet ) {
			return {
				x: maths.round(
					maths.clamp(
						( ( rect.left + rect.width / 2 ) /
							maths.px( sheet[ 0 ] ) ) *
							100,
						0,
						100
					)
				),
				y: maths.round(
					maths.clamp(
						( ( rect.top + rect.height / 2 ) /
							maths.px( sheet[ 1 ] ) ) *
							100,
						0,
						100
					)
				),
			};
		},

		/**
		 * The lowest free element id: e1, e2 …
		 *
		 * @param {Array<string>} ids The ids in use.
		 * @return {string} A free id.
		 */
		nextId( ids ) {
			let n = 1;
			while ( ids.indexOf( 'e' + n ) >= 0 ) {
				n++;
			}
			return 'e' + n;
		},

		/**
		 * Where a new image starts: its start place (top-centre anchored), moved across along the same line to the first
		 * of the other places whose box (as tall as it is wide, the worst case) overlaps none of the images already
		 * placed; the start place when every one does (the owner, 7 Nov 2026: never on the text in the middle).
		 *
		 * @param {{x: number, y: number, w: number, anchor: string}} start  The start place (% of the sheet, mm).
		 * @param {Array<number>}                                     sheet  The sheet's width and height in mm.
		 * @param {Array<Array<number>>}                              boxes  The placed images' [left, top, right, bottom] in mm.
		 * @param {Array<number>}                                     across The other places across, in % of the sheet.
		 * @return {{x: number, y: number, w: number, anchor: string}} The place.
		 */
		freeStart( start, sheet, boxes, across ) {
			const top = ( start.y / 100 ) * sheet[ 1 ];
			const fits = ( x ) => {
				const left = ( x / 100 ) * sheet[ 0 ] - start.w / 2;
				const right = left + start.w;
				return boxes.every(
					( b ) =>
						right <= b[ 0 ] ||
						b[ 2 ] <= left ||
						top + start.w <= b[ 1 ] ||
						b[ 3 ] <= top
				);
			};
			const x = [ start.x ].concat( across ).find( fits );
			return Object.assign( {}, start, {
				x: undefined === x ? start.x : x,
			} );
		},
	};

	if ( 'object' === typeof module && module.exports ) {
		module.exports = maths;
	}

	/**
	 * sprintf's %s, %d and %1$s for the panel's strings.
	 *
	 * @param {string} text   The string.
	 * @param {...*}   values The values.
	 * @return {string} The string with its values.
	 */
	function format( text, ...values ) {
		let i = 0;
		return String( text ).replace( /%(?:(\d+)\$)?[sd]/g, ( match, n ) => {
			const value = n ? values[ Number( n ) - 1 ] : values[ i++ ];
			return undefined === value ? '' : String( value );
		} );
	}

	/**
	 * The panel.
	 *
	 * @param {HTMLElement} root The panel's root.
	 */
	function panel( root ) {
		let cfg;
		try {
			cfg = JSON.parse(
				root.getAttribute( 'data-rl-cert-design' ) || '{}'
			);
		} catch ( e ) {
			return;
		}
		const t = cfg.l10n || {};
		const field = cfg.field || 'rooster_lms_tpl_design';
		const q = ( sel, scope ) => ( scope || root ).querySelector( sel );
		const qa = ( sel, scope ) =>
			Array.prototype.slice.call(
				( scope || root ).querySelectorAll( sel )
			);
		const named = ( suffix ) => q( '[name="' + field + suffix + '"]' );
		const stage = q( '[data-rl-cert-stage]' );
		const overlay = q( '[data-rl-cert-overlay]' );
		const list = q( '[data-rl-cert-elements]' );
		if ( ! stage || ! overlay || ! list ) {
			return;
		}
		// The preview's iframe, sandboxed without scripts (the template's text never runs here); same origin, so this
		// script reads where each element is drawn. Made here: the admin's allowed HTML has no iframe.
		let frame = q( '[data-rl-cert-frame]' );
		if ( ! frame ) {
			frame = document.createElement( 'iframe' );
			frame.className = 'rooster-lms-cert-design__frame';
			frame.setAttribute( 'data-rl-cert-frame', '' );
			frame.setAttribute( 'sandbox', 'allow-same-origin' );
			frame.title = t.frame || '';
			stage.insertBefore( frame, stage.firstChild );
		}
		const tpl = q( 'template[data-rl-cert-element-template]' );
		const add = q( '[data-rl-cert-add]' );
		const status = q( '[data-rl-cert-status]' );
		let scaleNow = 1;
		let timer = 0;
		let lastContent = null;
		let request = 0;

		const say = ( text ) => {
			if ( status ) {
				status.textContent = '';
				window.setTimeout( () => {
					status.textContent = text;
				}, 50 );
			}
		};

		// ---- The design as the fields hold it.
		const paper = () => {
			const p = named( '[paper]' );
			return p && 'letter' === p.value ? 'letter' : 'a4';
		};
		const orientation = () => {
			const o = q( '[name="' + field + '[orientation]"]:checked' );
			return o && 'portrait' === o.value ? 'portrait' : 'landscape';
		};
		// The sheets of ImageRules::config(): 'a4-landscape' → {mm, print, minimum, label}.
		const sheetInfo = () =>
			( ( cfg.rules || {} ).sheets || {} )[
				paper() + '-' + orientation()
			] || {};
		const sheet = () => sheetInfo().mm || [ 297, 210 ];
		const rows = () => qa( '[data-rl-cert-el]', list );
		const val = ( row, key ) => {
			const input = q( '[data-rl-cert-key="' + key + '"]', row );
			return input ? input.value : '';
		};
		const setVal = ( row, key, value ) => {
			const input = q( '[data-rl-cert-key="' + key + '"]', row );
			if ( input ) {
				input.value = String( value );
			}
		};
		const design = () => {
			const color = named( '[bg][color]' );
			const tone = q( '[name="' + field + '[veil][tone]"]:checked' );
			const art = q( '[name="' + field + '[bg][art]"]:checked' );
			return {
				v: 2,
				paper: paper(),
				orientation: orientation(),
				bg: {
					color: color && ! color.disabled ? color.value : '',
					image: Number(
						( named( '[bg][image]' ) || {} ).value || 0
					),
					fit: ( named( '[bg][fit]' ) || {} ).value || 'cover',
					art: art ? art.value : '',
				},
				veil: {
					tone: tone && 'dark' === tone.value ? 'dark' : 'white',
					strength: Number(
						( named( '[veil][strength]' ) || {} ).value || 0
					),
				},
				elements: rows().map( ( row ) => ( {
					id: val( row, 'id' ),
					source: val( row, 'source' ),
					image: Number( val( row, 'image' ) || 0 ),
					x: Number( val( row, 'x' ) ),
					y: Number( val( row, 'y' ) ),
					w: Number( val( row, 'w' ) ),
					anchor: val( row, 'anchor' ) || 'c',
					caption: {
						name: val( row, 'name' ),
						role: val( row, 'role' ),
					},
				} ) ),
			};
		};

		// ---- The editor's current content (the block editor's, or the classic editor's text).
		const content = () => {
			const editor =
				window.wp && wp.data && wp.data.select( 'core/editor' );
			if ( editor && editor.getEditedPostContent ) {
				return editor.getEditedPostContent();
			}
			const area = document.getElementById( 'content' );
			return area ? area.value : '';
		};

		// ---- The stage: the paper's proportions, the iframe scaled into the panel.
		const fit = () => {
			const s = sheet();
			stage.setAttribute(
				'data-rl-cert-sheet',
				paper() + '-' + orientation()
			);
			stage.style.setProperty(
				'--rl-cert-ratio',
				s[ 0 ] + ' / ' + s[ 1 ]
			);
			frame.style.width = maths.px( s[ 0 ] ) + 'px';
			frame.style.height = maths.px( s[ 1 ] ) + 'px';
			scaleNow = maths.scale( stage.clientWidth, s[ 0 ] );
			frame.style.transform = 'scale(' + scaleNow + ')';
			layout();
		};

		// ---- The handles: a named control over each element, where the iframe draws it.
		const inner = ( id ) => {
			const doc = frame.contentDocument;
			return doc
				? doc.querySelector( '[data-rl-cert-element="' + id + '"]' )
				: null;
		};
		const handleOf = ( id ) =>
			q( '[data-rl-cert-handle="' + id + '"]', overlay );
		const rowOf = ( id ) => q( '[data-rl-cert-el="' + id + '"]', list );
		// A position as read aloud and shown: "30.3 %" (in the user's number format).
		const pctText = ( v ) =>
			maths.round( Number( v ) || 0 ).toLocaleString() + ' %';
		const nameOf = ( row ) => {
			const legend = q( '[data-rl-cert-el-name]', row );
			return legend ? legend.textContent : '';
		};
		const layout = () => {
			rows().forEach( ( row ) => {
				const id = row.getAttribute( 'data-rl-cert-el' );
				let handle = handleOf( id );
				if ( ! handle ) {
					handle = document.createElement( 'button' );
					handle.type = 'button';
					handle.className = 'rooster-lms-cert-design__handle';
					handle.setAttribute( 'data-rl-cert-handle', id );
					if ( cfg.helpId ) {
						handle.setAttribute( 'aria-describedby', cfg.helpId );
					}
					overlay.appendChild( handle );
				}
				handle.setAttribute(
					'aria-label',
					format(
						t.handle || 'Move %1$s',
						nameOf( row ),
						pctText( val( row, 'x' ) ),
						pctText( val( row, 'y' ) )
					)
				);
				const el = inner( id );
				if ( ! el ) {
					handle.hidden = true;
					return;
				}
				const r = el.getBoundingClientRect();
				const box = maths.handle(
					{
						left: r.left,
						top: r.top,
						width: r.width,
						height: r.height,
					},
					scaleNow,
					24
				);
				handle.hidden = false;
				handle.style.left = box.left + 'px';
				handle.style.top = box.top + 'px';
				handle.style.width = box.width + 'px';
				handle.style.height = box.height + 'px';
			} );
			qa( '[data-rl-cert-handle]', overlay ).forEach( ( handle ) => {
				if ( ! rowOf( handle.getAttribute( 'data-rl-cert-handle' ) ) ) {
					handle.remove();
				}
			} );
		};

		// ---- Moving an element: the fields, the iframe's element and the handle, without a new preview.
		const anchored = ( row, el ) => {
			// An element placed by an edge or a corner (a version 1 logo) is taken to its centre on its first move.
			if ( 'c' === ( val( row, 'anchor' ) || 'c' ) || ! el ) {
				return;
			}
			const r = el.getBoundingClientRect();
			const c = maths.centre(
				{ left: r.left, top: r.top, width: r.width, height: r.height },
				sheet()
			);
			setVal( row, 'anchor', 'c' );
			setVal( row, 'x', c.x );
			setVal( row, 'y', c.y );
			el.className = el.className.replace(
				/\bis-anchor-[a-z]+\b/,
				'is-anchor-c'
			);
			// The anchor's place is in the element's own rule (CertificateDesign::place(): an edge, and a shift for a
			// centred side): the centre's, inline, until the next preview brings the rule of anchor "c".
			el.style.right = 'auto';
			el.style.bottom = 'auto';
			el.style.transform = 'translate(-50%, -50%)';
		};
		const place = ( row, x, y ) => {
			const id = row.getAttribute( 'data-rl-cert-el' );
			setVal( row, 'x', maths.round( x ) );
			setVal( row, 'y', maths.round( y ) );
			const el = inner( id );
			if ( el ) {
				el.style.left = maths.round( x ) + '%';
				el.style.top = maths.round( y ) + '%';
			}
			layout();
		};
		const guides = ( x, y ) => {
			const v = q( '[data-rl-cert-guide="x"]', overlay );
			const h = q( '[data-rl-cert-guide="y"]', overlay );
			if ( v ) {
				v.hidden = ! x;
			}
			if ( h ) {
				h.hidden = ! y;
			}
		};
		const moved = ( row ) =>
			say(
				format(
					t.moved || '%1$s: %2$s, %3$s',
					nameOf( row ),
					pctText( val( row, 'x' ) ),
					pctText( val( row, 'y' ) )
				)
			);

		overlay.addEventListener( 'pointerdown', ( event ) => {
			const handle = event.target.closest( '[data-rl-cert-handle]' );
			if ( ! handle || 0 !== event.button ) {
				return;
			}
			const row = rowOf( handle.getAttribute( 'data-rl-cert-handle' ) );
			if ( ! row ) {
				return;
			}
			event.preventDefault();
			handle.focus();
			handle.setPointerCapture( event.pointerId );
			anchored( row, inner( row.getAttribute( 'data-rl-cert-el' ) ) );
			const rect = stage.getBoundingClientRect();
			const s = sheet();
			const move = ( e ) => {
				const x = maths.snap(
					maths.fromPointer( e.clientX, rect.left, rect.width ),
					s[ 0 ]
				);
				const y = maths.snap(
					maths.fromPointer( e.clientY, rect.top, rect.height ),
					s[ 1 ]
				);
				guides( x.centre, y.centre );
				place( row, x.pct, y.pct );
			};
			const up = () => {
				handle.removeEventListener( 'pointermove', move );
				handle.removeEventListener( 'pointerup', up );
				handle.removeEventListener( 'pointercancel', up );
				guides( false, false );
				moved( row );
			};
			handle.addEventListener( 'pointermove', move );
			handle.addEventListener( 'pointerup', up );
			handle.addEventListener( 'pointercancel', up );
		} );
		overlay.addEventListener( 'keydown', ( event ) => {
			const handle = event.target.closest( '[data-rl-cert-handle]' );
			const step = maths.keyStep( event.key, event.shiftKey );
			if ( ! handle || ! step ) {
				return;
			}
			const row = rowOf( handle.getAttribute( 'data-rl-cert-handle' ) );
			if ( ! row ) {
				return;
			}
			event.preventDefault();
			anchored( row, inner( row.getAttribute( 'data-rl-cert-el' ) ) );
			const s = sheet();
			const x = Number( val( row, 'x' ) );
			const y = Number( val( row, 'y' ) );
			if ( 'x' === step.axis ) {
				place( row, maths.nudge( x, s[ 0 ], step.mm ), y );
			} else {
				place( row, x, maths.nudge( y, s[ 1 ], step.mm ) );
			}
			moved( row );
		} );

		// ---- The preview: the route's answer in the iframe, the image checks beside their fields.
		const checks = ( result ) => {
			const show = ( slot, check ) => {
				if ( ! slot ) {
					return;
				}
				slot.hidden = ! check;
				slot.className =
					'rooster-lms-cert-design__check' +
					( check ? ' is-' + check.level : '' );
				slot.textContent = '';
				if ( ! check ) {
					return;
				}
				const line = document.createElement( 'span' );
				line.className = 'rooster-lms-cert-design__check-level';
				line.textContent =
					( t.levels || {} )[ check.level ] || check.level;
				slot.appendChild( line );
				if ( check.dpi ) {
					slot.appendChild(
						document.createTextNode(
							' ' + format( t.dpi || '%d dpi', check.dpi )
						)
					);
				}
				( check.notes || [] ).forEach( ( note ) => {
					const p = document.createElement( 'span' );
					p.className = 'rooster-lms-cert-design__check-note';
					p.textContent = note;
					slot.appendChild( p );
				} );
			};
			show(
				q( '[data-rl-cert-check="bg"]' ),
				( result || {} ).background || null
			);
			rows().forEach( ( row ) => {
				show(
					q( '[data-rl-cert-check]', row ),
					( ( result || {} ).elements || {} )[
						row.getAttribute( 'data-rl-cert-el' )
					] || null
				);
			} );
			const refused = q( '[data-rl-cert-refused]' );
			if ( refused ) {
				refused.hidden = ! (
					result &&
					result.background &&
					'refused' === result.background.level
				);
			}
		};
		const refresh = () => {
			window.clearTimeout( timer );
			timer = window.setTimeout( () => {
				if ( ! window.wp || ! wp.apiFetch || ! cfg.path ) {
					return;
				}
				const mine = ++request;
				lastContent = content();
				root.setAttribute( 'aria-busy', 'true' );
				wp.apiFetch( {
					path: cfg.path,
					method: 'POST',
					data: {
						content: lastContent,
						design: design(),
						lang: cfg.lang || '',
					},
				} )
					.then( ( answer ) => {
						if ( mine !== request ) {
							return;
						}
						frame.srcdoc = String( answer.html || '' );
						checks( answer.checks || null );
					} )
					.catch( () => say( t.failed || '' ) )
					.finally( () => {
						if ( mine === request ) {
							root.removeAttribute( 'aria-busy' );
						}
					} );
			}, 400 );
		};
		frame.addEventListener( 'load', layout );

		// ---- The elements' list: names, add, remove, order, the fields shown for a fixed image.
		const renumber = () => {
			rows().forEach( ( row, i ) => {
				qa( '[name]', row ).forEach( ( input ) => {
					input.name = input.name.replace(
						/\[elements\]\[\d+\]/,
						'[elements][' + i + ']'
					);
				} );
				const source = q( '[data-rl-cert-key="source"]', row );
				const label =
					source && source.selectedIndex >= 0
						? source.options[ source.selectedIndex ].text
						: '';
				const legend = q( '[data-rl-cert-el-name]', row );
				if ( legend ) {
					legend.textContent = format(
						t.name || '%1$d: %2$s',
						i + 1,
						label
					);
				}
				const fixed = 'image' === val( row, 'source' );
				qa( '[data-rl-cert-for-image]', row ).forEach( ( part ) => {
					part.hidden = ! fixed;
				} );
				const up = q( '[data-rl-cert-up]', row );
				const down = q( '[data-rl-cert-down]', row );
				if ( up ) {
					up.disabled = 0 === i;
				}
				if ( down ) {
					down.disabled = i === rows().length - 1;
				}
			} );
			if ( add ) {
				const full = rows().length >= ( cfg.max || 8 );
				add.disabled = full;
				const reason = q( '[data-rl-cert-full]' );
				if ( reason ) {
					reason.hidden = ! full;
				}
			}
			layout();
		};
		const addRow = ( values ) => {
			if ( ! tpl || rows().length >= ( cfg.max || 8 ) ) {
				return null;
			}
			const id =
				values.id ||
				maths.nextId(
					rows().map( ( row ) =>
						row.getAttribute( 'data-rl-cert-el' )
					)
				);
			const html = tpl.innerHTML
				.replace( /__ID__/g, id )
				.replace( /__INDEX__/g, String( rows().length ) );
			const holder = document.createElement( 'ol' );
			holder.innerHTML = html;
			const row = holder.firstElementChild;
			list.appendChild( row );
			setVal( row, 'source', values.source || 'org_logo' );
			setVal( row, 'image', values.image || 0 );
			setVal( row, 'x', undefined === values.x ? 50 : values.x );
			setVal( row, 'y', undefined === values.y ? 50 : values.y );
			setVal( row, 'w', values.w || 40 );
			setVal( row, 'anchor', values.anchor || 'c' );
			setVal( row, 'name', ( values.caption || {} ).name || '' );
			setVal( row, 'role', ( values.caption || {} ).role || '' );
			return row;
		};
		if ( add ) {
			add.addEventListener( 'click', () => {
				// A new image starts off the text (cfg.start: the bottom centre), moved along that line clear of the
				// images already placed (as the preview draws them); a starter's own elements keep their places.
				const doc = frame.contentDocument;
				const page = doc
					? doc.querySelector(
							'.rooster-lms-certificate-page__sheet'
					  )
					: null;
				const boxes = [];
				if ( page ) {
					const pr = page.getBoundingClientRect();
					const k = sheet()[ 0 ] / ( pr.width || 1 );
					rows().forEach( ( r ) => {
						const el = inner( r.getAttribute( 'data-rl-cert-el' ) );
						if ( el ) {
							const b = el.getBoundingClientRect();
							boxes.push( [
								( b.left - pr.left ) * k,
								( b.top - pr.top ) * k,
								( b.right - pr.left ) * k,
								( b.bottom - pr.top ) * k,
							] );
						}
					} );
				}
				const row = addRow(
					cfg.start
						? maths.freeStart(
								cfg.start,
								sheet(),
								boxes,
								[ 75, 25, 88, 12 ]
						  )
						: {}
				);
				if ( row ) {
					renumber();
					refresh();
					const first = q( '[data-rl-cert-key="source"]', row );
					if ( first ) {
						first.focus();
					}
					say( format( t.added || '%s', nameOf( row ) ) );
				}
			} );
		}
		list.addEventListener( 'click', ( event ) => {
			const button = event.target.closest(
				'[data-rl-cert-up], [data-rl-cert-down], [data-rl-cert-remove]'
			);
			const row = button ? button.closest( '[data-rl-cert-el]' ) : null;
			if ( ! row ) {
				return;
			}
			if ( button.hasAttribute( 'data-rl-cert-remove' ) ) {
				const name = nameOf( row );
				const next =
					row.nextElementSibling || row.previousElementSibling;
				row.remove();
				renumber();
				refresh();
				( next
					? q( '[data-rl-cert-key="source"]', next )
					: add
				).focus();
				say( format( t.removed || '%s', name ) );
				return;
			}
			const up = button.hasAttribute( 'data-rl-cert-up' );
			const other = up
				? row.previousElementSibling
				: row.nextElementSibling;
			if ( ! other ) {
				return;
			}
			list.insertBefore( up ? row : other, up ? other : row );
			renumber();
			refresh();
			button.focus();
			say(
				format(
					up ? t.raised || '%s' : t.lowered || '%s',
					nameOf( row )
				)
			);
		} );

		// ---- The fields: a move follows at once; any other change asks for a new preview.
		root.addEventListener( 'input', ( event ) => {
			const input = event.target;
			const row = input.closest( '[data-rl-cert-el]' );
			const key = input.getAttribute( 'data-rl-cert-key' );
			if ( row && ( 'x' === key || 'y' === key ) ) {
				const x = Number( val( row, 'x' ) );
				const y = Number( val( row, 'y' ) );
				if ( ! isNaN( x ) && ! isNaN( y ) ) {
					const el = inner( row.getAttribute( 'data-rl-cert-el' ) );
					anchored( row, el );
					place(
						row,
						maths.clamp( Number( val( row, 'x' ) ), 0, 100 ),
						maths.clamp( Number( val( row, 'y' ) ), 0, 100 )
					);
				}
				return;
			}
			if ( row && 'w' === key ) {
				const el = inner( row.getAttribute( 'data-rl-cert-el' ) );
				const w = Number( input.value );
				if ( el && w > 0 ) {
					el.style.width = w + 'mm';
					layout();
				}
			}
			if ( input.matches( '[name="' + field + '[veil][strength]"]' ) ) {
				const out = q( '[data-rl-cert-veil-value]' );
				if ( out ) {
					out.textContent = format(
						t.percent || '%s %',
						input.value
					);
				}
			}
			refresh();
		} );
		root.addEventListener( 'change', ( event ) => {
			const input = event.target;
			if ( input.matches( '[data-rl-cert-key="source"]' ) ) {
				renumber();
			}
			if (
				input.matches(
					'[name="' +
						field +
						'[paper]"], [name="' +
						field +
						'[orientation]"]'
				)
			) {
				fit();
				const info = sheetInfo();
				const required = q( '[data-rl-cert-required]' );
				if ( required && info.print && info.minimum ) {
					required.textContent = format(
						t.required || '%1$s %2$s %3$s',
						info.label || '',
						info.print[ 0 ].toLocaleString() +
							' × ' +
							info.print[ 1 ].toLocaleString(),
						info.minimum[ 0 ].toLocaleString() +
							' × ' +
							info.minimum[ 1 ].toLocaleString()
					);
				}
			}
			if ( input.matches( '[data-rl-cert-none]' ) ) {
				const color = document.getElementById(
					input.getAttribute( 'data-rl-cert-none' )
				);
				if ( color ) {
					color.disabled = input.checked;
				}
			}
			refresh();
		} );

		// ---- The image fields: the media library's frame, the thumbnail, Remove.
		root.addEventListener( 'click', ( event ) => {
			const pick = event.target.closest( '[data-rl-cert-pick]' );
			const clear = event.target.closest( '[data-rl-cert-clear]' );
			const group = ( pick || clear || { closest: () => null } ).closest(
				'[data-rl-cert-image]'
			);
			if ( ! group ) {
				return;
			}
			const input = q( 'input[type="hidden"]', group );
			const img = q( 'img', group );
			const remove = q( '[data-rl-cert-clear]', group );
			if ( clear ) {
				input.value = '0';
				img.hidden = true;
				remove.hidden = true;
				refresh();
				return;
			}
			if ( ! window.wp || ! wp.media ) {
				return;
			}
			const media = wp.media( {
				title: t.choose || '',
				library: { type: 'image' },
				multiple: false,
			} );
			media.on( 'select', () => {
				const a = media.state().get( 'selection' ).first().toJSON();
				input.value = String( a.id );
				img.src =
					a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url;
				img.hidden = false;
				remove.hidden = false;
				refresh();
			} );
			media.open();
		} );

		// ---- Start from a design: its paper, background, veil and elements; then, asked first, its text.
		const starter = q( '[data-rl-cert-starter-apply]' );
		const ask = cfg.dialog ? document.getElementById( cfg.dialog ) : null;
		const applyDesign = ( d ) => {
			const set = ( suffix, value ) => {
				const input = named( suffix );
				if ( input ) {
					input.value = String( value );
				}
			};
			set( '[paper]', d.paper || 'a4' );
			qa( '[name="' + field + '[orientation]"]' ).forEach( ( r ) => {
				r.checked = r.value === ( d.orientation || 'landscape' );
			} );
			const bg = d.bg || {};
			const color = named( '[bg][color]' );
			const none = q( '[data-rl-cert-none]' );
			if ( color && none ) {
				none.checked = ! bg.color;
				color.disabled = ! bg.color;
				if ( bg.color ) {
					color.value = bg.color;
				}
			}
			set( '[bg][fit]', bg.fit || 'cover' );
			// The design's background replaces the template's own image (a starter has none: its artwork shows).
			const image = named( '[bg][image]' );
			const group = image
				? image.closest( '[data-rl-cert-image]' )
				: null;
			if ( image && group && ! Number( bg.image || 0 ) ) {
				image.value = '0';
				q( 'img', group ).hidden = true;
				q( '[data-rl-cert-clear]', group ).hidden = true;
			}
			qa( '[name="' + field + '[bg][art]"]' ).forEach( ( r ) => {
				r.checked = r.value === ( bg.art || '' );
			} );
			const veil = d.veil || {};
			qa( '[name="' + field + '[veil][tone]"]' ).forEach( ( r ) => {
				r.checked = r.value === ( veil.tone || 'white' );
			} );
			set( '[veil][strength]', veil.strength || 0 );
			rows().forEach( ( row ) => row.remove() );
			( d.elements || [] ).forEach( ( e ) => addRow( e ) );
			renumber();
			fit();
			refresh();
		};
		if ( starter ) {
			starter.addEventListener( 'click', () => {
				const choice = q( '[data-rl-cert-starter]:checked' );
				const s = ( cfg.starters || [] ).find(
					( item ) => choice && item.slug === choice.value
				);
				if ( ! s ) {
					return;
				}
				applyDesign( s.design || {} );
				say( format( t.applied || '%s', s.title ) );
				if ( ! ask || ! s.body || ! ask.showModal ) {
					return;
				}
				ask.returnValue = '';
				ask.addEventListener(
					'close',
					() => {
						if ( 'confirm' === ask.returnValue ) {
							replaceBody( s.body );
							refresh();
						}
						starter.focus();
					},
					{ once: true }
				);
				ask.showModal();
			} );
		}
		const replaceBody = ( body ) => {
			const editor =
				window.wp && wp.data && wp.data.dispatch( 'core/editor' );
			if ( editor && editor.resetEditorBlocks && wp.blocks ) {
				editor.resetEditorBlocks( wp.blocks.parse( body ) );
				return;
			}
			const area = document.getElementById( 'content' );
			if ( area ) {
				area.value = body;
			}
		};

		// ---- The editor's text: a new preview when it changes (the block editor's store; the classic text area).
		if ( window.wp && wp.data && wp.data.subscribe ) {
			wp.data.subscribe( () => {
				const editor = wp.data.select( 'core/editor' );
				if ( ! editor || ! editor.getEditedPostContent ) {
					return;
				}
				const now = editor.getEditedPostContent();
				if ( null !== lastContent && now !== lastContent ) {
					lastContent = now;
					refresh();
				}
			} );
		}
		const area = document.getElementById( 'content' );
		if ( area ) {
			area.addEventListener( 'input', refresh );
		}

		if ( 'ResizeObserver' in window ) {
			new window.ResizeObserver( fit ).observe( stage );
		} else {
			window.addEventListener( 'resize', fit );
		}
		renumber();
		fit();
		lastContent = content();
		refresh();
	}

	const boot = () => {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rl-cert-design]' ),
			panel
		);
	};
	if ( 'undefined' !== typeof document ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', boot );
		} else {
			boot();
		}
	}
} )();
