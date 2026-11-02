/**
 * The shell's dialogs (lazy chunk course-builder-dialogs): a stale write ("Keep mine / Take theirs", CB-D03), the
 * publish checks (each failure a link to its field), and the keyboard keys. Each resolves through onClose( result ).
 */
import { __ } from '@wordpress/i18n';
import { Button, Dialog } from '../kit/ui';

/**
 * Keep mine / Take theirs.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.props   {label, mine}: mine false = the change no longer applies (only Take theirs).
 * @param {Function} props.onClose ( 'mine' | 'theirs' | null ).
 * @return {Element} Dialog.
 */
function Conflict( { props, onClose } ) {
	const mine = false !== props.mine;
	return (
		<Dialog
			title={ __( 'Someone else changed this', 'rooster-lms' ) }
			role="alertdialog"
			onClose={ () => onClose( 'theirs' ) }
			initialFocus={ mine ? '.rl-cb-keep' : '.rl-cb-theirs' }
			footer={
				<>
					<Button
						variant={ mine ? 'outline' : 'primary' }
						className="rl-cb-theirs"
						onClick={ () => onClose( 'theirs' ) }
					>
						{ __( 'Take theirs', 'rooster-lms' ) }
					</Button>
					{ mine && (
						<Button
							variant="primary"
							className="rl-cb-keep"
							onClick={ () => onClose( 'mine' ) }
						>
							{ __( 'Keep mine', 'rooster-lms' ) }
						</Button>
					) }
				</>
			}
		>
			<p>
				{ mine
					? __(
							'While you were editing, another person saved a change here. Keep mine makes your change again on their version (where you both changed the same thing, yours wins); Take theirs shows their version and drops yours.',
							'rooster-lms'
					  )
					: __(
							'While you were editing, another person saved a change here, and yours no longer applies: what it changed is gone. Take theirs shows their version.',
							'rooster-lms'
					  ) }
			</p>
			{ props.label && <p className="rl-obp-muted">{ props.label }</p> }
		</Dialog>
	);
}

/**
 * The publish checks: what to fix, each a link to its field. W2 gaps 1: blocks first ("Fix these first"), then the
 * warnings in amber (they did not hold the course back); only warnings → "Worth a look".
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.props   {checks: PublishCheck[]}.
 * @param {Object}   props.api     CourseBuilderApi.
 * @param {Function} props.onClose ( null ).
 * @return {Element} Dialog.
 */
function Checks( { props, api, onClose } ) {
	const all = props.checks || [];
	const blocks = all.filter( ( c ) => 'warning' !== c.level );
	const warnings = all.filter( ( c ) => 'warning' === c.level );
	const list = ( items, warning ) => (
		<ul
			className={
				'rl-cb-checks' + ( warning ? ' rl-cb-checks--warning' : '' )
			}
		>
			{ items.map( ( c ) => (
				<li key={ c.key }>
					<button
						type="button"
						className="rl-ob-link"
						onClick={ () => {
							onClose( null );
							api.setTab( c.tab || 'settings', {
								section: c.section || '',
								field: c.field || '',
							} );
						} }
					>
						{ c.message }
					</button>
				</li>
			) ) }
		</ul>
	);
	return (
		<Dialog
			title={
				blocks.length
					? __( 'Before you publish', 'rooster-lms' )
					: __( 'Worth a look', 'rooster-lms' )
			}
			onClose={ () => onClose( null ) }
			footer={
				<Button variant="primary" onClick={ () => onClose( null ) }>
					{ __( 'OK', 'rooster-lms' ) }
				</Button>
			}
		>
			{ blocks.length > 0 && (
				<>
					<p>
						{ __(
							'Fix these first; each link takes you to the place.',
							'rooster-lms'
						) }
					</p>
					{ list( blocks, false ) }
				</>
			) }
			{ warnings.length > 0 && (
				<>
					<p>
						{ __(
							'These do not hold the course back, but are worth a look.',
							'rooster-lms'
						) }
					</p>
					{ list( warnings, true ) }
				</>
			) }
		</Dialog>
	);
}

/**
 * The keyboard keys.
 *
 * @param {Object}   props         Props.
 * @param {Function} props.onClose ( null ).
 * @return {Element} Dialog.
 */
function Keys( { onClose } ) {
	const rows = [
		[
			'← → Home End',
			__(
				'Move between the tabs (when a tab has the focus)',
				'rooster-lms'
			),
		],
		[
			'Alt+PageDown / Alt+PageUp',
			__( 'Next / previous tab, from anywhere', 'rooster-lms' ),
		],
		[
			'Ctrl+Z',
			__( 'Undo the last change (outside text fields)', 'rooster-lms' ),
		],
		[
			'Ctrl+S',
			__( 'Save now (everything saves as you type)', 'rooster-lms' ),
		],
		[
			'Alt+↑ / Alt+↓',
			__( 'Move the focused row of a list', 'rooster-lms' ),
		],
		[
			'Ctrl+B / Ctrl+I / Ctrl+K',
			__( 'Bold, italic, link in a text box', 'rooster-lms' ),
		],
		[
			'Esc',
			__(
				'Close a dialog; put a field back as it was saved',
				'rooster-lms'
			),
		],
		[ '?', __( 'This list', 'rooster-lms' ) ],
	];
	return (
		<Dialog
			title={ __( 'Keyboard', 'rooster-lms' ) }
			onClose={ () => onClose( null ) }
		>
			<dl className="rl-cb-keys">
				{ rows.map( ( [ k, what ] ) => (
					<div key={ k } className="rl-cb-keys__row">
						<dt>
							<kbd>{ k }</kbd>
						</dt>
						<dd>{ what }</dd>
					</div>
				) ) }
			</dl>
		</Dialog>
	);
}

const NAMES = { conflict: Conflict, checks: Checks, keys: Keys };

/**
 * The dialog named.
 *
 * @param {Object}   props         Props.
 * @param {string}   props.name    Name.
 * @param {Object}   props.props   Its props.
 * @param {Object}   props.api     CourseBuilderApi.
 * @param {Function} props.onClose ( result ).
 * @return {Element|null} Dialog.
 */
export default function Dialogs( { name, props, api, onClose } ) {
	const Component = NAMES[ name ];
	return Component ? (
		<Component props={ props || {} } api={ api } onClose={ onClose } />
	) : null;
}
