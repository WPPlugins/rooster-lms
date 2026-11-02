/**
 * SB-P: picks a member of the organisation (the existing members list, GET /orgs/{org}/members?search=, the same
 * rows the Members tab shows its managers) or takes an e-mail address as typed. ARIA combobox with a listbox
 * (aria-activedescendant), arrows, Enter, Escape.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { isEmail, rest, withQuery } from './common';
import { byName } from '../collate';
import { kitClass } from '../../kit/chrome-kit';
import { FieldBox } from './ui';

export { isEmail };

/**
 * The picker.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.orgId    Organisation.
 * @param {string}   props.label    Label.
 * @param {Object}   props.value    {user_id?, email?, display?} or null.
 * @param {Function} props.onChange ( value|null ).
 * @param {boolean}  [props.email]  Accept an e-mail address that is not a member yet.
 * @return {Element} Picker.
 */
export default function MemberPicker( {
	orgId,
	label,
	value,
	onChange,
	email,
} ) {
	const id = useId();
	const [ query, setQuery ] = useState(
		value ? value.display || value.email || '' : ''
	);
	const [ items, setItems ] = useState( [] );
	const [ open, setOpen ] = useState( false );
	const [ active, setActive ] = useState( -1 );
	const [ loading, setLoading ] = useState( false );
	const timer = useRef( 0 );
	const seq = useRef( 0 );

	useEffect( () => {
		if ( ! value ) {
			setQuery( '' );
		}
	}, [ value ] );

	useEffect( () => () => clearTimeout( timer.current ), [] );

	const search = ( q ) => {
		clearTimeout( timer.current );
		if ( q.trim().length < 2 || ! orgId ) {
			setItems( [] );
			setOpen( false );
			return;
		}
		timer.current = setTimeout( () => {
			const mine = ++seq.current;
			setLoading( true );
			rest(
				withQuery( `orgs/${ orgId }/members`, {
					search: q.trim(),
					per_page: 8,
				} )
			)
				.then( ( answer ) => {
					if ( mine !== seq.current ) {
						return;
					}
					// SB-FX: the people found, alphabetical in the viewer's language.
					const list = byName(
						( answer && answer.items ) || [],
						( item ) => item.display_name
					);
					setItems( list );
					setOpen( true );
					setActive( list.length ? 0 : -1 );
				} )
				.catch( () => mine === seq.current && setItems( [] ) )
				.finally( () => mine === seq.current && setLoading( false ) );
		}, 250 );
	};

	const pick = ( item ) => {
		setQuery( item.display_name );
		setOpen( false );
		onChange( {
			user_id: Number( item.user_id ),
			display: item.display_name,
			roles: item.roles || [],
		} );
	};

	const onKeyDown = ( event ) => {
		if ( 'ArrowDown' === event.key ) {
			event.preventDefault();
			if ( ! open && items.length ) {
				setOpen( true );
			}
			setActive( ( i ) => Math.min( items.length - 1, i + 1 ) );
		} else if ( 'ArrowUp' === event.key ) {
			event.preventDefault();
			setActive( ( i ) => Math.max( 0, i - 1 ) );
		} else if ( 'Enter' === event.key ) {
			if ( open && items[ active ] ) {
				event.preventDefault();
				pick( items[ active ] );
			}
		} else if ( 'Escape' === event.key && open ) {
			event.preventDefault();
			event.stopPropagation();
			setOpen( false );
		}
	};

	const listId = id + '-list';
	const statusText = loading
		? __( 'Searching…', 'rooster-lms' )
		: sprintf(
				/* translators: %d: number of people found. */
				_n(
					'%d person found',
					'%d people found',
					items.length,
					'rooster-lms'
				),
				items.length
		  );
	return (
		<div className="rl-obp-picker">
			<FieldBox bare label={ label } htmlFor={ id }>
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input' ) }
					type="text"
					role="combobox"
					autoComplete="off"
					aria-autocomplete="list"
					aria-expanded={ open }
					aria-controls={ listId }
					aria-activedescendant={
						open && active >= 0 ? `${ id }-o${ active }` : undefined
					}
					placeholder={
						email
							? __( 'Name or e-mail', 'rooster-lms' )
							: __( 'Search by name', 'rooster-lms' )
					}
					value={ query }
					onChange={ ( e ) => {
						const q = e.target.value;
						setQuery( q );
						search( q );
						onChange(
							email && isEmail( q )
								? { email: q.trim(), display: q.trim() }
								: null
						);
					} }
					onKeyDown={ onKeyDown }
					onBlur={ () => setTimeout( () => setOpen( false ), 150 ) }
				/>
			</FieldBox>
			<ul
				id={ listId }
				role="listbox"
				className="rl-obp-picker__list"
				hidden={ ! open || ! items.length }
				aria-label={ label }
			>
				{ items.map( ( item, i ) => (
					// The input owns the keyboard (aria-activedescendant); the option takes a click.
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events
					<li
						key={ item.user_id }
						id={ `${ id }-o${ i }` }
						role="option"
						aria-selected={ i === active }
						className={
							'rl-obp-picker__option' +
							( i === active ? ' is-active' : '' )
						}
						onMouseDown={ ( e ) => e.preventDefault() }
						onClick={ () => pick( item ) }
					>
						<span className="rl-obp-picker__name">
							{ item.display_name }
						</span>
						{ item.email && (
							<span className="rl-obp-picker__meta">
								{ item.email }
							</span>
						) }
					</li>
				) ) }
			</ul>
			<span
				className="screen-reader-text"
				role="status"
				aria-live="polite"
			>
				{ open || loading ? statusText : '' }
			</span>
		</div>
	);
}
