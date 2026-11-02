/**
 * QT S17 (QT-PLAN §5 N8–N9): the zone editor, shared by the question block (src/blocks/question/edit.js) and the
 * Questions designer (src/admin/questions/sections.js). The question's image with its areas drawn over it: pick
 * Rectangle, Circle or Polygon and drag on the image (a polygon: click each corner, then Finish or click the first
 * corner); Move drags an area. Below it, each area in a row — its name, shape, coordinates in percent (the keyboard
 * way to place it), and a Hotspot's "Right area" or a Label question's label — with Add an area and Delete. Every
 * change goes to onChange( zones ) with the whole list (block attribute `zones`). Geometry: zone-geometry.js.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	MAX_POINTS,
	MAX_ZONES,
	cleanZone,
	defaultZone,
	insidePoint,
	svgOf,
} from './zone-geometry';
import { newUuid } from './question-helpers';
import './zone-editor.scss';

/**
 * The image of an attachment: {url, width, height} once fetched (null while loading or without one).
 *
 * @param {number} id Attachment ID.
 * @return {{url: string, width: number, height: number}|null} Image.
 */
function useImage( id ) {
	const [ image, setImage ] = useState( null );
	useEffect( () => {
		let live = true;
		setImage( null );
		if ( ! ( Number( id ) > 0 ) ) {
			return undefined;
		}
		apiFetch( {
			path: `/wp/v2/media/${ Number(
				id
			) }?context=view&_fields=source_url,media_details`,
		} )
			.then( ( media ) => {
				if ( live && media && media.source_url ) {
					const d = media.media_details || {};
					setImage( {
						url: media.source_url,
						width: Number( d.width ) || 0,
						height: Number( d.height ) || 0,
					} );
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ id ] );
	return image;
}

/**
 * Percent of a 0..1 coordinate, one decimal.
 *
 * @param {number} v Coordinate.
 * @return {number} Percent.
 */
function pct( v ) {
	return Math.round( Number( v ) * 1000 ) / 10;
}

/**
 * The fields of a zone's coordinates in percent: rect x, y, w, h; circle x, y, r (of the width); polygon a text of
 * "x y" points.
 *
 * @param {Object} zone Zone.
 * @return {Object} Field values.
 */
function fieldsOf( zone ) {
	const c = zone.coords || [];
	if ( zone.shape === 'polygon' ) {
		const points = [];
		for ( let i = 0; i + 1 < c.length; i += 2 ) {
			points.push( `${ pct( c[ i ] ) } ${ pct( c[ i + 1 ] ) }` );
		}
		return { points: points.join( '; ' ) };
	}
	if ( zone.shape === 'circle' ) {
		return { x: pct( c[ 0 ] ), y: pct( c[ 1 ] ), r: pct( c[ 2 ] ) };
	}
	return {
		x: pct( c[ 0 ] ),
		y: pct( c[ 1 ] ),
		w: pct( c[ 2 ] ),
		h: pct( c[ 3 ] ),
	};
}

/**
 * Coordinates from the percent fields, or null when they make no zone.
 *
 * @param {string} shape  Shape.
 * @param {Object} fields Field values.
 * @param {number} aspect Image width / height.
 * @return {Object|null} {shape, coords}.
 */
function coordsOf( shape, fields, aspect ) {
	const n = ( v ) => Number( String( v ).replace( ',', '.' ) ) / 100;
	if ( shape === 'polygon' ) {
		const coords = [];
		for ( const pair of String( fields.points || '' ).split( ';' ) ) {
			const bits = pair.trim().split( /\s+/ );
			if ( bits.length === 2 ) {
				coords.push( n( bits[ 0 ] ), n( bits[ 1 ] ) );
			}
		}
		return cleanZone( 'polygon', coords );
	}
	if ( shape === 'circle' ) {
		const r = n( fields.r );
		return cleanZone( 'circle', [
			n( fields.x ),
			n( fields.y ),
			r,
			r * aspect,
		] );
	}
	return cleanZone( 'rect', [
		n( fields.x ),
		n( fields.y ),
		n( fields.w ),
		n( fields.h ),
	] );
}

/**
 * The point of a pointer event over the stage, 0..1.
 *
 * @param {Element} el    The stage overlay.
 * @param {Event}   event Pointer event.
 * @return {{x: number, y: number, w: number, h: number}} Point and the stage's size in pixels.
 */
function pointer( el, event ) {
	const box = el.getBoundingClientRect();
	const x = box.width ? ( event.clientX - box.left ) / box.width : 0;
	const y = box.height ? ( event.clientY - box.top ) / box.height : 0;
	return {
		x: Math.max( 0, Math.min( 1, x ) ),
		y: Math.max( 0, Math.min( 1, y ) ),
		w: box.width,
		h: box.height,
	};
}

/**
 * A zone moved by dx, dy (kept inside the image).
 *
 * @param {Object} zone Zone.
 * @param {number} dx   Move in x.
 * @param {number} dy   Move in y.
 * @return {Object} Zone.
 */
function moved( zone, dx, dy ) {
	const c = zone.coords || [];
	let next;
	if ( zone.shape === 'polygon' ) {
		const xs = c.filter( ( _v, i ) => i % 2 === 0 );
		const ys = c.filter( ( _v, i ) => i % 2 === 1 );
		const mx = Math.max(
			-Math.min( ...xs ),
			Math.min( dx, 1 - Math.max( ...xs ) )
		);
		const my = Math.max(
			-Math.min( ...ys ),
			Math.min( dy, 1 - Math.max( ...ys ) )
		);
		next = c.map( ( v, i ) => v + ( i % 2 === 0 ? mx : my ) );
	} else if ( zone.shape === 'circle' ) {
		next = [ c[ 0 ] + dx, c[ 1 ] + dy, c[ 2 ], c[ 3 ] ];
	} else {
		next = [
			Math.max( 0, Math.min( 1 - c[ 2 ], c[ 0 ] + dx ) ),
			Math.max( 0, Math.min( 1 - c[ 3 ], c[ 1 ] + dy ) ),
			c[ 2 ],
			c[ 3 ],
		];
	}
	const clean = cleanZone( zone.shape, next );
	return clean ? { ...zone, coords: clean.coords } : zone;
}

/**
 * One area's row of fields (committed on blur or Enter).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.zone     Zone.
 * @param {number}   props.n        Its number (1-based).
 * @param {string}   props.kind     hotspot | label.
 * @param {boolean}  props.selected Whether it is selected on the image.
 * @param {number}   props.aspect   Image width / height.
 * @param {Function} props.onChange Receives the zone.
 * @param {Function} props.onDelete Deletes it.
 * @param {Function} props.onSelect Selects it.
 * @return {Element} Row.
 */
function ZoneRow( {
	zone,
	n,
	kind,
	selected,
	aspect,
	onChange,
	onDelete,
	onSelect,
} ) {
	const id = useId();
	const [ fields, setFields ] = useState( fieldsOf( zone ) );
	const [ name, setName ] = useState( zone.label || '' );
	const [ label, setLabel ] = useState( zone.matchLabel || '' );
	const coordsKey = JSON.stringify( zone.coords || [] ) + zone.shape;
	useEffect( () => {
		setFields( fieldsOf( zone ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ coordsKey ] );
	useEffect( () => setName( zone.label || '' ), [ zone.label ] );
	useEffect( () => setLabel( zone.matchLabel || '' ), [ zone.matchLabel ] );
	const commit = () => {
		const clean = coordsOf( zone.shape, fields, aspect );
		if ( clean ) {
			onChange( { ...zone, coords: clean.coords } );
		} else {
			setFields( fieldsOf( zone ) );
		}
	};
	const enter = ( event ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			event.target.blur();
		}
	};
	const number = ( key, text ) => (
		<label
			htmlFor={ `${ id }-${ key }` }
			className="rooster-lms-zone-editor__coord"
		>
			<span>{ text }</span>
			<input
				id={ `${ id }-${ key }` }
				type="number"
				min="0"
				max="100"
				step="0.1"
				value={ fields[ key ] }
				onChange={ ( e ) =>
					setFields( { ...fields, [ key ]: e.target.value } )
				}
				onBlur={ commit }
				onKeyDown={ enter }
			/>
		</label>
	);
	return (
		<li
			className={
				'rooster-lms-zone-editor__row' +
				( selected ? ' is-selected' : '' )
			}
			onFocus={ onSelect }
		>
			<span
				className="rooster-lms-zone-editor__number"
				aria-hidden="true"
			>
				{ n }
			</span>
			<label
				htmlFor={ `${ id }-name` }
				className="rooster-lms-zone-editor__name"
			>
				<span>
					{ sprintf(
						/* translators: %d: number of an area on the question's image. */
						__( 'Name of area %d', 'rooster-lms' ),
						n
					) }
				</span>
				<input
					id={ `${ id }-name` }
					type="text"
					value={ name }
					placeholder={ sprintf(
						/* translators: %d: number of an area on the question's image. */
						__( 'Area %d', 'rooster-lms' ),
						n
					) }
					onChange={ ( e ) => setName( e.target.value ) }
					onBlur={ () =>
						name !== ( zone.label || '' ) &&
						onChange( { ...zone, label: name } )
					}
					onKeyDown={ enter }
				/>
			</label>
			{ kind === 'label' && (
				<label
					htmlFor={ `${ id }-label` }
					className="rooster-lms-zone-editor__name"
				>
					<span>{ __( 'Its label', 'rooster-lms' ) }</span>
					<input
						id={ `${ id }-label` }
						type="text"
						value={ label }
						onChange={ ( e ) => setLabel( e.target.value ) }
						onBlur={ () =>
							label !== ( zone.matchLabel || '' ) &&
							onChange( { ...zone, matchLabel: label } )
						}
						onKeyDown={ enter }
					/>
				</label>
			) }
			{ kind === 'hotspot' && (
				<label
					htmlFor={ `${ id }-correct` }
					className="rooster-lms-zone-editor__check"
				>
					<input
						id={ `${ id }-correct` }
						type="checkbox"
						checked={ !! zone.correct }
						onChange={ ( e ) =>
							onChange( { ...zone, correct: e.target.checked } )
						}
					/>
					<span>{ __( 'Right area', 'rooster-lms' ) }</span>
				</label>
			) }
			<label
				htmlFor={ `${ id }-shape` }
				className="rooster-lms-zone-editor__coord"
			>
				<span>{ __( 'Shape', 'rooster-lms' ) }</span>
				<select
					id={ `${ id }-shape` }
					value={ zone.shape }
					onChange={ ( e ) => {
						const centre = insidePoint( zone );
						const next = defaultZone(
							e.target.value,
							centre.x,
							centre.y,
							aspect
						);
						if ( next ) {
							onChange( { ...zone, ...next } );
						}
					} }
				>
					<option value="rect">
						{ __( 'Rectangle', 'rooster-lms' ) }
					</option>
					<option value="circle">
						{ __( 'Circle', 'rooster-lms' ) }
					</option>
					<option value="polygon">
						{ __( 'Polygon', 'rooster-lms' ) }
					</option>
				</select>
			</label>
			{ zone.shape === 'polygon' && (
				<label
					htmlFor={ `${ id }-points` }
					className="rooster-lms-zone-editor__coord is-wide"
				>
					<span>
						{ __( 'Corners (x y in %; …)', 'rooster-lms' ) }
					</span>
					<input
						id={ `${ id }-points` }
						type="text"
						value={ fields.points || '' }
						onChange={ ( e ) =>
							setFields( { points: e.target.value } )
						}
						onBlur={ commit }
						onKeyDown={ enter }
					/>
				</label>
			) }
			{ zone.shape !== 'polygon' && (
				<>
					{ number(
						'x',
						zone.shape === 'circle'
							? __( 'Centre x %', 'rooster-lms' )
							: __( 'Left %', 'rooster-lms' )
					) }
					{ number(
						'y',
						zone.shape === 'circle'
							? __( 'Centre y %', 'rooster-lms' )
							: __( 'Top %', 'rooster-lms' )
					) }
					{ zone.shape === 'circle' ? (
						number( 'r', __( 'Radius %', 'rooster-lms' ) )
					) : (
						<>
							{ number( 'w', __( 'Width %', 'rooster-lms' ) ) }
							{ number( 'h', __( 'Height %', 'rooster-lms' ) ) }
						</>
					) }
				</>
			) }
			<button
				type="button"
				className="rooster-lms-zone-editor__delete"
				onClick={ onDelete }
			>
				{ __( 'Delete', 'rooster-lms' ) }
			</button>
		</li>
	);
}

/**
 * The zone editor.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.kind       hotspot | label.
 * @param {number}   props.imageId    The question's image (attachment ID).
 * @param {Array}    props.zones      Zones (block attribute).
 * @param {Function} props.onChange   Receives the new list.
 * @param {string}   [props.noImage]  What to say without an image (where to choose it).
 * @param {boolean}  [props.readOnly] Shown only.
 * @return {Element} Editor.
 */
export function ZoneEditor( {
	kind,
	imageId,
	zones,
	onChange,
	noImage = '',
	readOnly = false,
} ) {
	const list = Array.isArray( zones ) ? zones : [];
	const image = useImage( imageId );
	const overlay = useRef( null );
	const [ tool, setTool ] = useState( 'rect' );
	const [ draft, setDraft ] = useState( null );
	const [ corners, setCorners ] = useState( [] );
	const [ selected, setSelected ] = useState( -1 );
	const aspect =
		image && image.width && image.height ? image.width / image.height : 1;

	const full = list.length >= MAX_ZONES;
	const add = ( geometry ) => {
		if ( ! geometry || list.length >= MAX_ZONES ) {
			// The parser keeps the first MAX_ZONES areas: no more are drawn.
			return;
		}
		const zone = {
			uuid: newUuid(),
			label: '',
			...geometry,
			...( kind === 'label'
				? { matchUuid: newUuid(), matchLabel: '' }
				: { correct: false } ),
		};
		onChange( [ ...list, zone ] );
		setSelected( list.length );
	};
	const replace = ( index, zone ) =>
		onChange( list.map( ( z, i ) => ( i === index ? zone : z ) ) );
	const finishPolygon = ( points ) => {
		const clean = cleanZone(
			'polygon',
			points.flatMap( ( p ) => [ p.x, p.y ] )
		);
		if ( clean ) {
			add( clean );
		}
		setCorners( [] );
	};

	const down = ( event ) => {
		if ( readOnly || ! overlay.current ) {
			return;
		}
		const p = pointer( overlay.current, event );
		if ( tool === 'polygon' ) {
			const first = corners[ 0 ];
			if (
				corners.length >= 3 &&
				first &&
				Math.hypot( ( p.x - first.x ) * p.w, ( p.y - first.y ) * p.h ) <
					10
			) {
				finishPolygon( corners );
			} else if ( corners.length + 1 >= MAX_POINTS ) {
				// A polygon has at most MAX_POINTS corners: the last one closes it.
				finishPolygon( [ ...corners, p ] );
			} else {
				setCorners( [ ...corners, p ] );
			}
			return;
		}
		const index = Number(
			event.target && event.target.dataset
				? event.target.dataset.index
				: NaN
		);
		if ( tool === 'move' ) {
			if ( Number.isInteger( index ) && list[ index ] ) {
				setSelected( index );
				setDraft( { move: index, from: p, zone: list[ index ] } );
				overlay.current.setPointerCapture( event.pointerId );
			}
			return;
		}
		setDraft( { from: p, to: p } );
		overlay.current.setPointerCapture( event.pointerId );
	};
	const move = ( event ) => {
		if ( ! draft || ! overlay.current ) {
			return;
		}
		const p = pointer( overlay.current, event );
		if ( draft.move !== undefined ) {
			// The area follows the pointer; the change is written once, when it is let go.
			setDraft( {
				...draft,
				current: moved(
					draft.zone,
					p.x - draft.from.x,
					p.y - draft.from.y
				),
			} );
			return;
		}
		setDraft( { ...draft, to: p } );
	};
	const up = () => {
		if ( ! draft ) {
			return;
		}
		const { from, to } = draft;
		setDraft( null );
		if ( draft.move !== undefined ) {
			if ( draft.current ) {
				replace( draft.move, draft.current );
			}
			return;
		}
		const wide = Math.abs( to.x - from.x ) * to.w;
		const high = Math.abs( to.y - from.y ) * to.h;
		if ( wide < 6 && high < 6 ) {
			add( defaultZone( tool, from.x, from.y, aspect ) );
			return;
		}
		if ( tool === 'circle' ) {
			const r = Math.hypot( wide, high );
			const clean = cleanZone( 'circle', [
				from.x,
				from.y,
				r / to.w,
				r / to.h,
			] );
			if ( clean ) {
				add( clean );
			}
			return;
		}
		const clean = cleanZone( 'rect', [
			Math.min( from.x, to.x ),
			Math.min( from.y, to.y ),
			Math.abs( to.x - from.x ),
			Math.abs( to.y - from.y ),
		] );
		if ( clean ) {
			add( clean );
		}
	};

	const shown =
		draft && draft.current
			? list.map( ( z, i ) => ( i === draft.move ? draft.current : z ) )
			: list;
	let preview = null;
	if ( draft && draft.move === undefined ) {
		const { from, to } = draft;
		const geometry =
			tool === 'circle'
				? cleanZone( 'circle', [
						from.x,
						from.y,
						Math.hypot(
							( to.x - from.x ) * to.w,
							( to.y - from.y ) * to.h
						) / ( to.w || 1 ),
						Math.hypot(
							( to.x - from.x ) * to.w,
							( to.y - from.y ) * to.h
						) / ( to.h || 1 ),
				  ] )
				: cleanZone( 'rect', [
						Math.min( from.x, to.x ),
						Math.min( from.y, to.y ),
						Math.abs( to.x - from.x ),
						Math.abs( to.y - from.y ),
				  ] );
		const svg = geometry ? svgOf( geometry ) : null;
		if ( svg ) {
			const [ Tag, attrs ] = svg;
			preview = <Tag { ...attrs } className="is-draft" />;
		}
	}
	const tools = [
		[ 'rect', __( 'Rectangle', 'rooster-lms' ) ],
		[ 'circle', __( 'Circle', 'rooster-lms' ) ],
		[ 'polygon', __( 'Polygon', 'rooster-lms' ) ],
		[ 'move', __( 'Move', 'rooster-lms' ) ],
	];

	if ( ! ( Number( imageId ) > 0 ) ) {
		return (
			<div className="rooster-lms-zone-editor">
				<p className="rooster-lms-zone-editor__help">
					{ noImage ||
						__(
							'Choose the question’s image first: the areas are drawn on it.',
							'rooster-lms'
						) }
				</p>
			</div>
		);
	}
	return (
		<div className="rooster-lms-zone-editor" data-kind={ kind }>
			{ ! readOnly && (
				<div
					className="rooster-lms-zone-editor__tools"
					role="toolbar"
					aria-label={ __( 'Draw the areas', 'rooster-lms' ) }
				>
					{ tools.map( ( [ key, text ] ) => (
						<button
							key={ key }
							type="button"
							aria-pressed={ tool === key }
							onClick={ () => {
								setTool( key );
								setCorners( [] );
							} }
						>
							{ text }
						</button>
					) ) }
					{ tool === 'polygon' && corners.length >= 3 && (
						<button
							type="button"
							onClick={ () => finishPolygon( corners ) }
						>
							{ __( 'Finish the polygon', 'rooster-lms' ) }
						</button>
					) }
					<button
						type="button"
						disabled={ full }
						onClick={ () =>
							add( defaultZone( 'rect', 0.5, 0.5, aspect ) )
						}
					>
						{ __( 'Add an area', 'rooster-lms' ) }
					</button>
				</div>
			) }
			{ full && (
				<p
					className="rooster-lms-zone-editor__help is-warning"
					role="status"
				>
					{ sprintf(
						/* translators: %d: the most areas a question's image may have. */
						__( 'A question has at most %d areas.', 'rooster-lms' ),
						MAX_ZONES
					) }
				</p>
			) }
			<p className="rooster-lms-zone-editor__help">
				{ kind === 'hotspot'
					? __(
							'Draw each area learners may click and tick the right one(s). Name the areas: the names are the list keyboard users choose from.',
							'rooster-lms'
					  )
					: __(
							'Draw each area and give it its label: learners choose the label of each numbered area.',
							'rooster-lms'
					  ) }
			</p>
			<div className="rooster-lms-zone-editor__stage">
				{ image ? (
					<img src={ image.url } alt="" draggable="false" />
				) : (
					<div className="rooster-lms-zone-editor__loading">
						{ __( 'Loading the image…', 'rooster-lms' ) }
					</div>
				) }
				<svg
					ref={ overlay }
					viewBox="0 0 1000 1000"
					preserveAspectRatio="none"
					data-tool={ tool }
					onPointerDown={ down }
					onPointerMove={ move }
					onPointerUp={ up }
					onPointerCancel={ () => setDraft( null ) }
					aria-hidden="true"
				>
					{ shown.map( ( zone, i ) => {
						const svg = svgOf( zone );
						if ( ! svg ) {
							return null;
						}
						const [ Tag, attrs ] = svg;
						return (
							<Tag
								key={ zone.uuid || i }
								{ ...attrs }
								data-index={ i }
								data-correct={
									kind === 'hotspot' && zone.correct
										? '1'
										: '0'
								}
								className={
									i === selected ? 'is-selected' : undefined
								}
							/>
						);
					} ) }
					{ preview }
					{ corners.length > 0 && (
						<polyline
							className="is-draft"
							points={ corners
								.map(
									( p ) => `${ p.x * 1000 },${ p.y * 1000 }`
								)
								.join( ' ' ) }
						/>
					) }
				</svg>
				{ shown.map( ( zone, i ) => {
					const p = insidePoint( zone );
					return (
						<span
							key={ zone.uuid || i }
							className="rooster-lms-zone-editor__badge"
							style={ {
								left: `${ p.x * 100 }%`,
								top: `${ p.y * 100 }%`,
							} }
							aria-hidden="true"
						>
							{ i + 1 }
						</span>
					);
				} ) }
			</div>
			{ list.length > 0 && (
				<ol className="rooster-lms-zone-editor__list">
					{ list.map( ( zone, i ) => (
						<ZoneRow
							key={ zone.uuid || i }
							zone={ zone }
							n={ i + 1 }
							kind={ kind }
							aspect={ aspect }
							selected={ i === selected }
							onSelect={ () => setSelected( i ) }
							onChange={ ( next ) => replace( i, next ) }
							onDelete={ () => {
								onChange( list.filter( ( _z, j ) => j !== i ) );
								setSelected( -1 );
							} }
						/>
					) ) }
				</ol>
			) }
		</div>
	);
}
