/**
 * Small React hooks of the builder (SB-T): stable callbacks, the collapsed rows in sessionStorage and the open side
 * panel in localStorage (SB-D17: no user meta), polling every 30 s and on window focus (§2.9), the beforeunload
 * warning while steps wait (§2.10), the layout from the builder's own width (§2.1).
 */
import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';

/**
 * A callback whose identity never changes but always calls the latest function.
 *
 * @param {Function} fn Function.
 * @return {Function} Stable callback.
 */
export function useEvent( fn ) {
	const ref = useRef( fn );
	useLayoutEffect( () => {
		ref.current = fn;
	} );
	return useCallback( ( ...args ) => ref.current( ...args ), [] );
}

/**
 * Reads JSON from a Web Storage area ('' when the browser forbids storage).
 *
 * @param {string} area 'sessionStorage' | 'localStorage'.
 * @param {string} key  Key.
 * @return {*} Value or null.
 */
export function readStore( area, key ) {
	try {
		const raw = window[ area ].getItem( key );
		return null === raw ? null : JSON.parse( raw );
	} catch ( e ) {
		return null;
	}
}

/**
 * Writes JSON to a Web Storage area (ignored when the browser forbids storage or it is full).
 *
 * @param {string} area  Area.
 * @param {string} key   Key.
 * @param {*}      value Value (null removes).
 */
export function writeStore( area, key, value ) {
	try {
		if ( null === value ) {
			window[ area ].removeItem( key );
		} else {
			window[ area ].setItem( key, JSON.stringify( value ) );
		}
	} catch ( e ) {
		// Private mode or quota: the state lives for this page only.
	}
}

/**
 * The collapsed rows of one organisation, kept in sessionStorage (per browser tab). Without a stored value the
 * initial set comes from `initial()` (the tree opens collapsed below level 2 above 200 units, §2.6).
 *
 * @param {string}   key     Storage key.
 * @param {Function} initial () → Array of IDs.
 * @return {[Set<*>, Function]} The set and a setter( Set ).
 */
export function useCollapsed( key, initial ) {
	const [ set, setSet ] = useState( () => {
		const stored = readStore( 'sessionStorage', key );
		return new Set( Array.isArray( stored ) ? stored : initial() );
	} );
	const first = useRef( true );
	useEffect( () => {
		if ( first.current ) {
			first.current = false;
			return;
		}
		const stored = readStore( 'sessionStorage', key );
		setSet( new Set( Array.isArray( stored ) ? stored : initial() ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- only when the organisation changes.
	}, [ key ] );
	const update = useCallback(
		( next ) => {
			setSet( next );
			writeStore(
				'sessionStorage',
				key,
				Array.from( next ).slice( 0, 2000 )
			);
		},
		[ key ]
	);
	return [ set, update ];
}

/**
 * A value kept in localStorage (the open side panel).
 *
 * @param {string} key      Key.
 * @param {*}      fallback Default.
 * @return {[*, Function]} Value and setter.
 */
export function useLocal( key, fallback ) {
	const [ value, setValue ] = useState( () => {
		const stored = readStore( 'localStorage', key );
		return null === stored ? fallback : stored;
	} );
	const update = useCallback(
		( next ) => {
			setValue( next );
			writeStore( 'localStorage', key, next );
		},
		[ key ]
	);
	return [ value, update ];
}

/**
 * Polls while enabled: every `interval` ms while the page is visible, and when the window regains focus.
 *
 * @param {boolean}  enabled    Whether.
 * @param {Function} poll       () → Promise.
 * @param {number}   [interval] ms (30 000).
 */
export function usePolling( enabled, poll, interval = 30000 ) {
	const run = useEvent( poll );
	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		let busy = false;
		const tick = () => {
			if (
				busy ||
				( 'undefined' !== typeof document &&
					'hidden' === document.visibilityState )
			) {
				return;
			}
			busy = true;
			Promise.resolve()
				.then( run )
				.catch( () => {} )
				.then( () => {
					busy = false;
				} );
		};
		const timer = setInterval( tick, interval );
		window.addEventListener( 'focus', tick );
		return () => {
			clearInterval( timer );
			window.removeEventListener( 'focus', tick );
		};
	}, [ enabled, interval, run ] );
}

/**
 * Warns before leaving the page while steps wait (§2.10).
 *
 * @param {boolean} active Whether steps wait.
 */
export function useBeforeUnload( active ) {
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
			return '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ active ] );
}

/**
 * The layout from an element's width (§2.1): 'wide' ≥ 1280 px (three panes), 'medium' 768–1279 (two panes, Levels as
 * a tab), 'narrow' < 768 (one pane, Details as a bottom sheet).
 *
 * @param {number} width Width.
 * @return {'wide'|'medium'|'narrow'} Layout.
 */
export function layoutOf( width ) {
	if ( width >= 1280 ) {
		return 'wide';
	}
	return width >= 768 ? 'medium' : 'narrow';
}

/**
 * The layout of an element, kept up to date with a ResizeObserver.
 *
 * @param {Object} ref Ref of the element.
 * @return {'wide'|'medium'|'narrow'} Layout.
 */
export function useLayout( ref ) {
	const [ layout, setLayout ] = useState( () =>
		layoutOf(
			'undefined' !== typeof window ? window.innerWidth || 1280 : 1280
		)
	);
	useLayoutEffect( () => {
		const el = ref.current;
		if ( ! el ) {
			return undefined;
		}
		const measure = () =>
			setLayout(
				layoutOf(
					el.getBoundingClientRect().width ||
						window.innerWidth ||
						1280
				)
			);
		measure();
		if ( 'undefined' === typeof window.ResizeObserver ) {
			window.addEventListener( 'resize', measure );
			return () => window.removeEventListener( 'resize', measure );
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( el );
		return () => observer.disconnect();
	}, [ ref ] );
	return layout;
}

/**
 * Whether the primary pointer is coarse (touch): "⋯" always visible, 44 px targets.
 *
 * @return {boolean} Whether.
 */
export function useCoarsePointer() {
	const query = '(pointer: coarse)';
	const [ coarse, setCoarse ] = useState(
		() =>
			'undefined' !== typeof window &&
			!! window.matchMedia &&
			window.matchMedia( query ).matches
	);
	useEffect( () => {
		if ( ! window.matchMedia ) {
			return undefined;
		}
		const mq = window.matchMedia( query );
		const on = () => setCoarse( mq.matches );
		if ( mq.addEventListener ) {
			mq.addEventListener( 'change', on );
			return () => mq.removeEventListener( 'change', on );
		}
		return undefined;
	}, [] );
	return coarse;
}
