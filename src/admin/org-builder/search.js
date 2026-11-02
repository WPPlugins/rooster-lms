/**
 * Search in the tree (SB-T; STRUCTURE-BUILDER-PLAN §2.6): "/" when the tree has focus, or the search box (never
 * Ctrl+F, which stays the browser's). Filters the tree to the matches and their ancestors, highlights the match, Enter
 * steps through the matches. Searches names in the editing language (and their translations), addresses and IDs;
 * case and accents do not matter (Greek: «αθηνα» finds «Αθήνα»).
 */
import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ancestorsOf, unitOf } from './model';
import { fold, foldChar } from './fold';

// SB-FIX I18N-9: the folding lives in fold.js (shared with the dialogs' filters and type-ahead); same API here.
export { fold };

/**
 * The matches of a query in tree order and the rows to keep (matches and their ancestors).
 *
 * @param {import('./contract').Model} model Model.
 * @param {string}                     query Query.
 * @return {{matches: Array<*>, keep: Set<*>|null}} keep null when the query is empty.
 */
export function searchTree( model, query ) {
	const q = fold( query ).trim();
	if ( ! q ) {
		return { matches: [], keep: null };
	}
	const matches = [];
	model.units.forEach( ( u ) => {
		if ( 0 === u.depth ) {
			return;
		}
		const haystack = [ u.name, u.address, String( u.id ) ].concat(
			u.names && 'object' === typeof u.names
				? Object.values( u.names )
				: []
		);
		if ( haystack.some( ( h ) => fold( h ).includes( q ) ) ) {
			matches.push( u.id );
		}
	} );
	const keep = new Set();
	matches.forEach( ( id ) => {
		keep.add( id );
		ancestorsOf( model, id ).forEach( ( a ) => keep.add( a.id ) );
	} );
	const root = model.units.find( ( u ) => 0 === u.depth );
	if ( root ) {
		keep.add( root.id );
	}
	return { matches, keep };
}

/**
 * A name cut into parts around the first match of a query (for <mark>).
 *
 * @param {string} text  Name.
 * @param {string} query Query.
 * @return {Array<{text: string, match: boolean}>} Parts.
 */
export function highlight( text, query ) {
	const source = String( text || '' );
	const q = fold( query ).trim();
	if ( ! q ) {
		return [ { text: source, match: false } ];
	}
	const chars = Array.from( source );
	let folded = '';
	const starts = [];
	chars.forEach( ( c, i ) => {
		const f = foldChar( c );
		for ( let k = 0; k < f.length; k++ ) {
			starts.push( i );
		}
		folded += f;
	} );
	const at = folded.indexOf( q );
	if ( at < 0 ) {
		return [ { text: source, match: false } ];
	}
	const from = starts[ at ];
	const to = starts[ at + q.length - 1 ] + 1;
	return [
		{ text: chars.slice( 0, from ).join( '' ), match: false },
		{ text: chars.slice( from, to ).join( '' ), match: true },
		{ text: chars.slice( to ).join( '' ), match: false },
	].filter( ( p ) => '' !== p.text );
}

/**
 * The next match index after `current` (wrapping), backwards with `back`.
 *
 * @param {number}  count   Matches.
 * @param {number}  current Index (-1 = none yet).
 * @param {boolean} back    Backwards.
 * @return {number} Index (-1 without matches).
 */
export function stepMatch( count, current, back = false ) {
	if ( ! count ) {
		return -1;
	}
	if ( current < 0 ) {
		return back ? count - 1 : 0;
	}
	return ( current + ( back ? count - 1 : 1 ) ) % count;
}

/**
 * The search box.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.query    Query.
 * @param {Function} props.onChange ( query ).
 * @param {number}   props.count    Matches.
 * @param {number}   props.index    Current match (-1).
 * @param {Function} props.onStep   ( back: boolean ) Enter / Shift+Enter.
 * @param {Function} props.onExit   () Escape: back to the tree.
 * @param {boolean}  [props.focus]  Take the focus when it changes to true.
 * @param {string}   [props.id]     Input ID.
 * @return {Element} Box.
 */
export function SearchBox( {
	query,
	onChange,
	count,
	index,
	onStep,
	onExit,
	focus = false,
	id = 'rl-ob-search',
} ) {
	const input = useRef( null );
	useEffect( () => {
		if ( focus && input.current ) {
			input.current.focus();
			input.current.select();
		}
	}, [ focus ] );
	let status = '';
	if ( query.trim() ) {
		status = count
			? sprintf(
					/* translators: 1: current match, 2: number of matches. */
					__( '%1$d of %2$d', 'rooster-lms' ),
					Math.max( 1, index + 1 ),
					count
			  )
			: __( 'No match', 'rooster-lms' );
	}
	return (
		<div className="rl-ob-search" role="search">
			<label className="screen-reader-text" htmlFor={ id }>
				{ __( 'Search units', 'rooster-lms' ) }
			</label>
			<svg
				className="rl-ob-search__icon"
				viewBox="0 0 20 20"
				aria-hidden="true"
				focusable="false"
			>
				<path d="M8.5 3a5.5 5.5 0 0 1 4.38 8.82l3.65 3.65-1.06 1.06-3.65-3.65A5.5 5.5 0 1 1 8.5 3Zm0 1.5a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z" />
			</svg>
			<input
				ref={ input }
				id={ id }
				type="search"
				className="rl-ob-search__input"
				value={ query }
				placeholder={ __( 'Search units (/)', 'rooster-lms' ) }
				autoComplete="off"
				aria-describedby={ id + '-status' }
				onChange={ ( e ) => onChange( e.target.value ) }
				onKeyDown={ ( e ) => {
					if ( 'Enter' === e.key ) {
						e.preventDefault();
						onStep( e.shiftKey );
					} else if ( 'Escape' === e.key ) {
						e.preventDefault();
						if ( query ) {
							onChange( '' );
						} else {
							onExit();
						}
					}
				} }
			/>
			<span
				id={ id + '-status' }
				className="rl-ob-search__status"
				aria-live="polite"
			>
				{ status }
			</span>
		</div>
	);
}

/**
 * The empty-search message ("No unit matches '…'").
 *
 * @param {string} query Query.
 * @return {string} Message.
 */
export function noMatchMessage( query ) {
	return sprintf(
		/* translators: %s: the search text. */
		__( 'No unit matches “%s”', 'rooster-lms' ),
		query
	);
}

/**
 * The sentence the live region says after a search.
 *
 * @param {number} count Matches.
 * @return {string} Sentence.
 */
export function matchesMessage( count ) {
	return sprintf(
		/* translators: %d: number of units. */
		_n( '%d unit matches.', '%d units match.', count, 'rooster-lms' ),
		count
	);
}

/**
 * The unit of a match index.
 *
 * @param {import('./contract').Model} model   Model.
 * @param {Array<*>}                   matches Matches.
 * @param {number}                     index   Index.
 * @return {Object|undefined} Unit.
 */
export function matchAt( model, matches, index ) {
	return index >= 0 ? unitOf( model, matches[ index ] ) : undefined;
}
