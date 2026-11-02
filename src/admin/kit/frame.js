/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5, §5.8): the frame of a builder — the sticky top bar, the tabs (ARIA tabs,
 * roving focus, automatic activation, RTL-aware arrows, Home / End), the side menu of a tab (a nav list with
 * aria-current, ↑ / ↓ between its items), the language chip, the skeleton shown while a part loads, and the empty
 * state. Markup on the Rooster One classes (assets/ui/components.css: rooster-lms-tabs, -empty) plus the kit's own
 * `rl-kit-*` layout (kit/_kit.scss); on a chrome screen the tabs and the empty state are the admin chrome kit's own
 * (kit/chrome-kit.js). Our own code; never Metronic.
 */
import { useId, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { cx } from './ui';
import { chromeUi } from './chrome-kit';

export { Empty } from './ui';

/**
 * The frame: top bar, then the body.
 *
 * @param {Object}  props             Props.
 * @param {Element} props.topbar      Top bar.
 * @param {*}       props.children    Body.
 * @param {string}  [props.className] Extra classes.
 * @return {Element} Frame.
 */
export function Frame( { topbar, children, className } ) {
	return (
		<div className={ cx( 'rl-kit-frame', className ) }>
			{ topbar }
			<div className="rl-kit-frame__body">{ children }</div>
		</div>
	);
}

/**
 * The sticky top bar: the tabs at the start, the tools (status, language, undo, publish) at the end.
 *
 * @param {Object}  props       Props.
 * @param {Element} props.tabs  Tabs.
 * @param {*}       props.tools Tools.
 * @return {Element} Bar.
 */
export function TopBar( { tabs, tools } ) {
	return (
		<div className="rl-kit-topbar">
			<div className="rl-kit-topbar__tabs">{ tabs }</div>
			<div className="rl-kit-topbar__tools">{ tools }</div>
		</div>
	);
}

/**
 * The next index for an arrow / Home / End key in a list (null for other keys).
 *
 * @param {string}  key        Key.
 * @param {number}  at         Current index.
 * @param {number}  count      Items.
 * @param {boolean} horizontal ← / → (else ↑ / ↓).
 * @param {boolean} rtl        Right to left (← / → swap).
 * @return {number|null} Index.
 */
export function rovingIndex( key, at, count, horizontal, rtl ) {
	const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
	const backward = rtl ? 'ArrowRight' : 'ArrowLeft';
	const next = horizontal ? forward : 'ArrowDown';
	const prev = horizontal ? backward : 'ArrowUp';
	if ( key === next ) {
		return ( at + 1 ) % count;
	}
	if ( key === prev ) {
		return ( at - 1 + count ) % count;
	}
	if ( 'Home' === key ) {
		return 0;
	}
	if ( 'End' === key ) {
		return count - 1;
	}
	return null;
}

/**
 * Whether an element is laid out right to left.
 *
 * @param {Element} el Element.
 * @return {boolean} RTL.
 */
function isRtl( el ) {
	return !! el && 'rtl' === window.getComputedStyle( el ).direction;
}

/**
 * ARIA tabs (automatic activation: the arrow keys switch tabs at once; the tab chunks load fast).
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    [{key, label, badge?}].
 * @param {string}   props.current  Current key.
 * @param {Function} props.onSelect ( key ).
 * @param {string}   props.idBase   Prefix of the tab and panel ids (`<idBase>-tab-<key>`, `<idBase>-panel-<key>`).
 * @param {string}   props.label    Accessible name of the tab list.
 * @return {Element} Tabs.
 */
export function Tabs( { items, current, onSelect, idBase, label } ) {
	const list = useRef( null );
	// On a chrome screen the kit's tab strip (Ui::tabs(): its list, its tabs, the current one, the count), on ARIA
	// tabs. The tabs are buttons (they switch a panel in place; library 0.54.1 draws a button tab as a link tab): a
	// link took core's `a:focus` box on a click, until the focus moved on (the owner, 26 Oct 2026).
	const kit = !! chromeUi();
	const onKeyDown = ( e ) => {
		const at = items.findIndex( ( t ) => t.key === current );
		const next = rovingIndex(
			e.key,
			at,
			items.length,
			true,
			isRtl( list.current )
		);
		if ( null === next ) {
			return;
		}
		e.preventDefault();
		onSelect( items[ next ].key );
		const el =
			list.current &&
			list.current.querySelector(
				'#' + idBase + '-tab-' + items[ next ].key
			);
		if ( el ) {
			el.focus();
		}
	};
	return (
		<div
			className={
				kit ? 'rooster-admin-tabs' : 'rooster-lms-tabs rl-kit-tabs'
			}
		>
			{ /* eslint-disable-next-line jsx-a11y/interactive-supports-focus -- the tabs inside take the focus. */ }
			<div
				ref={ list }
				className={
					kit
						? 'rooster-admin-tabs__list'
						: 'rooster-lms-tabs__list rl-kit-tabs__list'
				}
				role="tablist"
				aria-label={ label }
				onKeyDown={ onKeyDown }
			>
				{ items.map( ( t ) => {
					const on = t.key === current;
					const shared = {
						role: 'tab',
						id: idBase + '-tab-' + t.key,
						'aria-controls': idBase + '-panel-' + t.key,
						'aria-selected': on,
						tabIndex: on ? 0 : -1,
					};
					if ( kit ) {
						return (
							<button
								key={ t.key }
								type="button"
								{ ...shared }
								data-tab={ t.key }
								className={ cx(
									'rooster-admin-tabs__link',
									on && 'is-current'
								) }
								onClick={ () => onSelect( t.key ) }
							>
								<span>{ t.label }</span>
								{ t.badge ? (
									<span className="rooster-admin-tabs__count">
										{ t.badge }
									</span>
								) : null }
							</button>
						);
					}
					return (
						<button
							key={ t.key }
							type="button"
							{ ...shared }
							className={ cx(
								'rooster-lms-tabs__item',
								'rl-kit-tabs__item',
								on && 'is-active'
							) }
							onClick={ () => onSelect( t.key ) }
						>
							{ t.label }
							{ t.badge ? (
								<span className="rooster-lms-tabs__count">
									{ t.badge }
								</span>
							) : null }
						</button>
					);
				} ) }
			</div>
		</div>
	);
}

/**
 * The side menu of a tab (Settings: Main, Access, …): a nav with buttons; aria-current marks the open section.
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    [{key, label, badge?}].
 * @param {string}   props.current  Current key.
 * @param {Function} props.onSelect ( key ).
 * @param {string}   props.label    Accessible name.
 * @return {Element} Menu.
 */
export function SideMenu( { items, current, onSelect, label } ) {
	const ref = useRef( null );
	const onKeyDown = ( e ) => {
		const buttons = Array.from( ref.current.querySelectorAll( 'button' ) );
		const at = buttons.indexOf( ref.current.ownerDocument.activeElement );
		const next = rovingIndex(
			e.key,
			Math.max( 0, at ),
			buttons.length,
			false,
			false
		);
		if ( null !== next ) {
			e.preventDefault();
			buttons[ next ].focus();
		}
	};
	return (
		<nav className="rl-kit-sidemenu" aria-label={ label } ref={ ref }>
			{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- arrow keys between the buttons. */ }
			<ul className="rl-kit-sidemenu__list" onKeyDown={ onKeyDown }>
				{ items.map( ( s ) => (
					<li key={ s.key }>
						<button
							type="button"
							className={ cx(
								'rl-kit-sidemenu__item',
								s.key === current && 'is-active'
							) }
							aria-current={
								s.key === current ? 'page' : undefined
							}
							onClick={ () => onSelect( s.key ) }
						>
							<span className="rl-kit-sidemenu__label">
								{ s.label }
							</span>
							{ s.badge ? (
								<span className="rl-kit-sidemenu__badge">
									{ s.badge }
								</span>
							) : null }
						</button>
					</li>
				) ) }
			</ul>
		</nav>
	);
}

/**
 * The language chip: which language the builder shows (§5.6). Another language than the default makes the
 * translatable fields edit that language's translation; the others become read-only. W2 tr: after it, "+ EN" for each
 * language without a version of the course or lesson (`lang.create`, server-made admin-post links): one click creates
 * the version and opens it.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.lang     {current, default, translates, languages: [{code, name}], create?: [{code, label, url}]}.
 * @param {Function} props.onChange ( code ).
 * @return {Element|null} Chip (none on a one-language site).
 */
export function LanguageChip( { lang, onChange } ) {
	const id = useId();
	const create = lang && Array.isArray( lang.create ) ? lang.create : [];
	const select = !! (
		lang &&
		lang.translates &&
		Array.isArray( lang.languages ) &&
		lang.languages.length > 1
	);
	if ( ! select && ! create.length ) {
		return null;
	}
	const other = select && lang.current !== lang.default;
	return (
		<span className={ cx( 'rl-kit-lang', other && 'is-other' ) }>
			{ select && (
				<>
					<label className="screen-reader-text" htmlFor={ id }>
						{ __( 'Language shown', 'rooster-lms' ) }
					</label>
					<select
						id={ id }
						className="rl-kit-lang__select"
						// 28 px like the bar's buttons: neither combobox takes it (ours, the library's; UI wave 2).
						data-rl-native=""
						data-ra-native=""
						data-rl-skin="none"
						value={ lang.current }
						onChange={ ( e ) => onChange( e.target.value ) }
					>
						{ lang.languages.map( ( l ) => (
							<option key={ l.code } value={ l.code }>
								{ l.code === lang.default
									? sprintf(
											/* translators: %s: language name ("English"). */
											__( '%s (default)', 'rooster-lms' ),
											l.name
									  )
									: l.name }
							</option>
						) ) }
					</select>
				</>
			) }
			{ create.map( ( c ) => (
				<a
					key={ c.code }
					className="rl-kit-lang__create"
					href={ c.url }
					title={ c.label }
					aria-label={ c.label }
					data-lang={ c.code }
				>
					{ '+ ' + String( c.code ).split( '-' )[ 0 ].toUpperCase() }
				</a>
			) ) }
		</span>
	);
}

/**
 * Placeholder lines while a part loads (decorative; the region says "Loading…" to screen readers).
 *
 * @param {Object} props         Props.
 * @param {number} [props.lines] Lines.
 * @return {Element} Skeleton.
 */
export function Skeleton( { lines = 5 } ) {
	return (
		<div className="rl-kit-skeleton" role="status" aria-live="polite">
			<span className="screen-reader-text">
				{ __( 'Loading…', 'rooster-lms' ) }
			</span>
			{ Array.from( { length: lines }, ( _, i ) => (
				<span
					key={ i }
					className="rl-kit-skeleton__line"
					aria-hidden="true"
				/>
			) ) }
		</div>
	);
}
