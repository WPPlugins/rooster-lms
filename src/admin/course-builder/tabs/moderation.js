/**
 * The Reviews and Q&A tabs' shared parts (lazy chunk course-builder-moderation; W2 cb3, COURSE-BUILDER-PLAN §5.1,
 * MA §4.7–4.8): the course's mode field (R206 PATCH qa_mode / reviews_mode, with Undo), the filter chips, dates in
 * the site's zone, the moderation keys of a focused card, the "showing the newest N" note, and the pure state
 * helpers the tabs and their tests share.
 */
import { __, sprintf } from '@wordpress/i18n';
import { SelectField } from '../../kit/select-field';
import { cx } from '../../kit/ui';
import { cleanHtml } from '../../kit/rich-text';
import { saveDetails } from './common';

/**
 * A date of the server (UTC 'Y-m-d H:i:s') in the site's zone, short.
 *
 * @param {string} utc  UTC date.
 * @param {Object} time Boot time ({zone}).
 * @return {string} Text.
 */
export function when( utc, time ) {
	if ( ! utc ) {
		return '';
	}
	const date = new Date( String( utc ).replace( ' ', 'T' ) + 'Z' );
	if ( Number.isNaN( date.getTime() ) ) {
		return String( utc );
	}
	const opts = { dateStyle: 'medium', timeStyle: 'short' };
	try {
		return new Intl.DateTimeFormat( undefined, {
			...opts,
			timeZone: ( time && time.zone ) || undefined,
		} ).format( date );
	} catch ( e ) {
		return new Intl.DateTimeFormat( undefined, opts ).format( date );
	}
}

/**
 * Counts with one row moved from a state to another.
 *
 * @param {Object} counts slug → n.
 * @param {string} from   Old state.
 * @param {string} to     New state.
 * @return {Object} Counts.
 */
export function moveCount( counts, from, to ) {
	if ( from === to ) {
		return counts;
	}
	const out = { ...counts };
	out[ from ] = Math.max( 0, ( out[ from ] || 0 ) - 1 );
	out[ to ] = ( out[ to ] || 0 ) + 1;
	return out;
}

/**
 * A list with one item changed (by id).
 *
 * @param {Array}  list    Items.
 * @param {number} id      Id.
 * @param {Object} changes Changes.
 * @return {Array} Items.
 */
export function changeItem( list, id, changes ) {
	return ( list || [] ).map( ( item ) =>
		item.id === id ? { ...item, ...changes } : item
	);
}

/**
 * The course's mode field (saved on change through R206; read-only in another language than the default).
 *
 * @param {Object} props         Props.
 * @param {Object} props.api     CourseBuilderApi.
 * @param {string} props.tab     Tab key (reviews | qa).
 * @param {string} props.field   R206 field (reviews_mode | qa_mode).
 * @param {number} props.value   Mode.
 * @param {Array}  props.options [{value, label}].
 * @param {string} props.label   Label.
 * @param {string} props.help    Help.
 * @return {Element} Field.
 */
export function ModeField( { api, tab, field, value, options, label, help } ) {
	return (
		<SelectField
			label={ label }
			name={ field }
			help={ help }
			lang={ api.lang }
			options={ options }
			value={ value }
			number
			onCommit={ ( next ) =>
				saveDetails( api, {
					label: sprintf(
						/* translators: %s: the field ("Reviews"). */
						__( 'Change: %s', 'rooster-lms' ),
						label
					),
					patch: { [ field ]: next },
					old: { [ field ]: value },
					set: ( v ) =>
						api.patchData( tab, ( d ) => ( {
							...d,
							mode: v[ field ],
						} ) ),
				} )
			}
		/>
	);
}

/**
 * Filter chips (a toolbar of toggle buttons; one pressed).
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    [{key, label, count?}].
 * @param {string}   props.current  Current key.
 * @param {Function} props.onSelect ( key ).
 * @param {string}   props.label    Accessible name.
 * @return {Element} Chips.
 */
export function Chips( { items, current, onSelect, label } ) {
	return (
		<div className="rl-cb-chips" role="toolbar" aria-label={ label }>
			{ items.map( ( c ) => (
				<button
					key={ c.key }
					type="button"
					className={ cx(
						'rl-cb-chip',
						c.key === current && 'is-active'
					) }
					aria-pressed={ c.key === current }
					onClick={ () => onSelect( c.key ) }
				>
					{ c.label }
					{ undefined !== c.count && (
						<span className="rl-cb-chip__count">{ c.count }</span>
					) }
				</button>
			) ) }
		</div>
	);
}

/**
 * Server HTML (kses-cleaned) cleaned once more by the kit's allow-list, as a block.
 *
 * @param {Object} props             Props.
 * @param {string} props.html        HTML.
 * @param {string} [props.className] Classes.
 * @return {Element} Block.
 */
export function Html( { html, className } ) {
	return (
		<div
			className={ cx( 'rl-cb-html', className ) }
			// The server's kses-cleaned HTML, cleaned once more by the kit's allow-list.
			dangerouslySetInnerHTML={ { __html: cleanHtml( html ) } }
		/>
	);
}

/**
 * "Showing the newest N of M: the rest are in the moderation screen."
 *
 * @param {Object} props       Props.
 * @param {number} props.shown Rows loaded.
 * @param {number} props.total Rows of the course.
 * @param {string} props.url   The moderation screen.
 * @return {Element|null} Note.
 */
export function MoreNote( { shown, total, url } ) {
	if ( total <= shown ) {
		return null;
	}
	return (
		<p className="rl-cb-more">
			{ sprintf(
				/* translators: 1: rows shown, 2: rows in all. */
				__( 'Showing the newest %1$d of %2$d.', 'rooster-lms' ),
				shown,
				total
			) }{ ' ' }
			{ url && (
				<a href={ url }>
					{ __( 'Open the moderation screen', 'rooster-lms' ) }
				</a>
			) }
		</p>
	);
}

/**
 * The keydown of a focused card: ↑ / ↓ (and k / j) move between the cards of the list; the letters run actions.
 *
 * @param {KeyboardEvent} e       Event.
 * @param {Object}        actions letter → () (lower case; 'Delete' for the Delete key).
 */
export function cardKeys( e, actions ) {
	if ( e.target !== e.currentTarget || e.ctrlKey || e.metaKey || e.altKey ) {
		return;
	}
	const key = 1 === e.key.length ? e.key.toLowerCase() : e.key;
	if ( [ 'ArrowDown', 'ArrowUp', 'j', 'k' ].includes( key ) ) {
		e.preventDefault();
		const list = Array.from(
			e.currentTarget
				.closest( '.rl-cb-cards' )
				.querySelectorAll( '.rl-cb-card' )
		);
		const at = list.indexOf( e.currentTarget );
		const next =
			list[ at + ( 'ArrowDown' === key || 'j' === key ? 1 : -1 ) ];
		if ( next ) {
			next.focus();
		}
		return;
	}
	if ( 'function' === typeof actions[ key ] ) {
		e.preventDefault();
		actions[ key ]();
	}
}
