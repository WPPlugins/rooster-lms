/**
 * Owner 2026-10-20: the curriculum outline as a dockable panel of the Designer ("make it a permanent column to the
 * left or to the right of the screen, or have it floating, as we do with the sidebars"). Modes: `left` / `right`
 * (a column beside every tab), `floating` (over the page: dragged by its head or with the grip's arrow keys, resized
 * from its corner, folded to its head) and `tab` (inside the Curriculum tab, as before). The choice, a floating
 * panel's place and size and its fold are the user's (ui_prefs `designer_outline`, Prefs::OUTLINE; saved half a
 * second after the last change). Without a saved choice: docked on the left on screens 1280 px and wider, the tab
 * below. The panel itself is the kit's (kit/dock-panel.js, shared with the Structure Builder's details pane).
 */
import { __ } from '@wordpress/i18n';
import {
	clampPlace,
	DockModes as KitModes,
	DockPanel,
	prefValue as kitPrefValue,
	useDockPanel,
} from '../kit/dock-panel';

/** The modes. */
export const MODES = [ 'left', 'right', 'floating', 'tab' ];

/** The width from which the outline starts docked on the left. */
export const WIDE = 1280;

export { clampPlace };

/** The Curriculum tab's own mode. */
const TAB = {
	tab: [
		() => __( 'Only in the Curriculum tab', 'rooster-lms' ),
		'M3 8h18v12H3zM3 8l2-4h6l2 4',
	],
};

/**
 * The mode a user starts with: the saved one, else left on wide screens, else the tab.
 *
 * @param {Object|null} saved The saved preference.
 * @param {number}      width Window width.
 * @return {string} Mode.
 */
export function startMode( saved, width ) {
	if ( saved && MODES.includes( saved.mode ) ) {
		return saved.mode;
	}
	return width >= WIDE ? 'left' : 'tab';
}

/**
 * The stored form of the state (the server's clean_outline() keys).
 *
 * @param {Object} s {mode, x, y, w, h, folded}.
 * @return {Object} Value.
 */
export function prefValue( s ) {
	return kitPrefValue( s, MODES, 'tab' );
}

/**
 * The outline's place for this user, saved as it changes.
 *
 * @param {Object}   boot  The Designer's boot (boot.outline: the saved preference; boot.portal: never docked).
 * @param {Function} fetch apiFetch.
 * @return {Object} useDockPanel().
 */
export function useOutlineDock( boot, fetch ) {
	const portal = !! ( boot && boot.portal );
	return useDockPanel( {
		saved: ( boot && boot.outline ) || null,
		prefKey: 'designer_outline',
		modes: MODES,
		start: ( saved, width ) =>
			portal ? 'tab' : startMode( saved, width ),
		fetch,
		disabled: portal,
	} );
}

/**
 * The mode buttons (the panel's head, and the Curriculum tab's head in tab mode).
 *
 * @param {Object}   props         Props.
 * @param {string}   props.mode    Current mode.
 * @param {Function} props.setMode ( mode ).
 * @return {Element} Group.
 */
export function DockModes( { mode, setMode } ) {
	return (
		<KitModes
			mode={ mode }
			setMode={ setMode }
			modes={ MODES }
			label={ __( 'Where the curriculum shows', 'rooster-lms' ) }
			labels={ TAB }
			className="rl-cb-dockmodes"
		/>
	);
}

/**
 * The outline's panel.
 *
 * @param {Object} props          Props.
 * @param {Object} props.dock     useOutlineDock().
 * @param {*}      props.children The outline.
 * @return {Element} Panel.
 */
export function OutlineDock( { dock, children } ) {
	return (
		<DockPanel
			dock={ dock }
			prefix="rl-cb"
			title={ __( 'Curriculum', 'rooster-lms' ) }
			label={ __( 'Curriculum', 'rooster-lms' ) }
			foldLabel={ __( 'Fold or unfold the curriculum', 'rooster-lms' ) }
			moveLabel={ __(
				'Move the curriculum with the arrow keys',
				'rooster-lms'
			) }
			modesLabel={ __( 'Where the curriculum shows', 'rooster-lms' ) }
			labels={ TAB }
		>
			{ children }
		</DockPanel>
	);
}
