/**
 * SB-P: the People tab — a unit's managers and roles (role.assign / role.revoke), its people count, View members and
 * Invite people (SB-Q4); on the organisation node the organisation-wide managers (org.manager with the old roles as
 * `expect`). Each change is one step with its server-computed undo (SB-D05).
 */
import { useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { FLAGS } from '../contract';
import {
	Badge,
	Button,
	Empty,
	FieldBox,
	FieldGroup,
	Notice,
	Section,
	Toggle,
} from './ui';
import MemberPicker from './member-picker';
import { managerTitle, managersAndRoles, roleLabelsFor } from '../titles';
import {
	allows,
	applyStep,
	can,
	errorText,
	kindOf,
	linkOf,
	modelOf,
	nameOf,
	num,
	orgIdOf,
	rootOf,
	unitById,
	useApi,
} from './common';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The words of the role slugs (SB-SL: the manager role named by the title where it is held).
 *
 * @param {Object} [title] managerTitle() (absent: the general words).
 * @return {Object<string, string>} Slug → label.
 */
export function roleLabels( title ) {
	return roleLabelsFor( title );
}

/**
 * One manager row with its roles and, when allowed, a remove button.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.row      ManagerRow.
 * @param {Function} [props.remove] Removes the roles (absent: read only).
 * @param {boolean}  [props.busy]   A step is running.
 * @param {Object}   [props.title]  managerTitle() where the roles are held.
 * @return {Element} Row.
 */
function ManagerItem( { row, remove, busy, title } ) {
	const labels = roleLabels( title );
	return (
		<li className="rl-obp-people__row">
			<span className="rl-obp-avatar" aria-hidden="true">
				{ String( row.display || '?' )
					.split( /\s+/ )
					.map( ( w ) => w.charAt( 0 ) )
					.join( '' )
					.slice( 0, 2 )
					.toUpperCase() }
			</span>
			<span className="rl-obp-people__who">
				<span className="rl-obp-people__name">{ row.display }</span>
				<span className="rl-obp-people__roles">
					{ ( row.roles || [ 'manager' ] ).map( ( r ) => (
						<Badge
							key={ r }
							tone={ 'manager' === r ? 'primary' : 'secondary' }
						>
							{ labels[ r ] || r }
						</Badge>
					) ) }
					{ row.ends_on && (
						<span className="rl-obp-muted">
							{ sprintf(
								/* translators: %s: a date. */
								__( 'until %s', 'rooster-lms' ),
								row.ends_on
							) }
						</span>
					) }
				</span>
			</span>
			{ remove && (
				<Button
					variant="ghost"
					size="sm"
					disabled={ busy }
					onClick={ remove }
					aria-label={ sprintf(
						/* translators: %s: a person's name. */
						__( 'Remove the roles of %s here', 'rooster-lms' ),
						row.display
					) }
				>
					{ __( 'Remove', 'rooster-lms' ) }
				</Button>
			) }
		</li>
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function PeoplePanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const [ who, setWho ] = useState( null );
	const [ roles, setRoles ] = useState( [ 'manager' ] );
	const [ until, setUntil ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const isOrg = node && 'org' === node.kind;
	const unit = isOrg
		? rootOf( model )
		: ( node && unitById( model, node.id ) ) || ( node && node.data );
	if ( ! unit && ! isOrg ) {
		return null;
	}
	const orgId = orgIdOf( api );
	const org = model.org || {};
	const canUnit = ( unit && unit.can ) || {};
	const editable = isOrg
		? !! ( org.can && org.can.managers )
		: !! canUnit.roles;
	const managers = isOrg ? org.managers || [] : unit.managers || [];
	const name = isOrg ? org.name : nameOf( model, unit );
	// SB-SL (§1c): the managers here are named by the unit's type's title, or the organisation's.
	const title = managerTitle( model, isOrg ? null : unit );
	const labels = roleLabels( title );

	const run = ( step, done ) => {
		setError( '' );
		setBusy( true );
		return applyStep( api, step )
			.then( ( result ) => {
				if ( done ) {
					done( result );
				}
				return result;
			} )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const removeRow = ( row ) => {
		if ( isOrg ) {
			const old =
				row.roles && row.roles.length ? row.roles : [ 'manager' ];
			const next = old.filter( ( r ) => 'manager' !== r );
			run( {
				label: title.named
					? sprintf(
							/* translators: 1: a person's name; 2: what the organisation's managers are called, e.g. "Group director". */
							__( 'Remove %1$s as %2$s', 'rooster-lms' ),
							row.display,
							title.singular
					  )
					: sprintf(
							/* translators: %s: a person's name. */
							__(
								'Remove %s as organisation manager',
								'rooster-lms'
							),
							row.display
					  ),
				ops: [
					{
						op: 'org.manager',
						user: row.user_id,
						roles: next.length ? next : [ 'learner' ],
						expect: { roles: old },
					},
				],
				announce: title.named
					? sprintf(
							/* translators: 1: a person's name; 2: what the organisation's managers are called, e.g. "Group director". */
							__( '%1$s is no longer %2$s', 'rooster-lms' ),
							row.display,
							title.singular
					  )
					: sprintf(
							/* translators: %s: a person's name. */
							__(
								'%s is no longer an organisation manager',
								'rooster-lms'
							),
							row.display
					  ),
			} );
			return;
		}
		run( {
			label: sprintf(
				/* translators: 1: a person's name; 2: a unit's name. */
				__( 'Remove %1$s from %2$s', 'rooster-lms' ),
				row.display,
				name
			),
			ops: [ { op: 'role.revoke', assignment: row.assignment_id } ],
			announce: sprintf(
				/* translators: 1: a person's name; 2: a unit's name. */
				__( '%1$s no longer has a role at %2$s', 'rooster-lms' ),
				row.display,
				name
			),
		} );
	};

	const add = ( event ) => {
		event.preventDefault();
		if ( ! who ) {
			setError( __( 'Choose a person first.', 'rooster-lms' ) );
			return;
		}
		if ( ! isOrg && ! roles.length ) {
			setError( __( 'Choose at least one role.', 'rooster-lms' ) );
			return;
		}
		const display = who.display || who.email;
		const reset = () => {
			setWho( null );
			setUntil( '' );
		};
		if ( isOrg ) {
			const old = who.roles || [];
			const next = Array.from( new Set( [ ...old, 'manager' ] ) );
			run(
				{
					label: title.named
						? sprintf(
								/* translators: 1: a person's name; 2: what the organisation's managers are called, e.g. "Group director". */
								__( 'Make %1$s %2$s', 'rooster-lms' ),
								display,
								title.singular
						  )
						: sprintf(
								/* translators: %s: a person's name. */
								__(
									'Make %s an organisation manager',
									'rooster-lms'
								),
								display
						  ),
					ops: [
						{
							op: 'org.manager',
							user: who.user_id,
							roles: next,
							expect: { roles: old },
						},
					],
					announce: title.named
						? sprintf(
								/* translators: 1: a person's name; 2: what the organisation's managers are called, e.g. "Group director". */
								__( '%1$s is now %2$s', 'rooster-lms' ),
								display,
								title.singular
						  )
						: sprintf(
								/* translators: %s: a person's name. */
								__(
									'%s is now an organisation manager',
									'rooster-lms'
								),
								display
						  ),
				},
				reset
			);
			return;
		}
		const op = { op: 'role.assign', unit: unit.id, roles };
		if ( who.user_id ) {
			op.user = who.user_id;
		} else {
			op.email = who.email;
		}
		if ( until ) {
			op.ends_on = until;
		}
		run(
			{
				label: sprintf(
					/* translators: 1: a person's name; 2: a unit's name. */
					__( 'Give %1$s a role at %2$s', 'rooster-lms' ),
					display,
					name
				),
				ops: [ op ],
				announce: sprintf(
					/* translators: 1: a person's name; 2: the roles; 3: a unit's name. */
					__( '%1$s is now %2$s at %3$s', 'rooster-lms' ),
					display,
					roles.map( ( r ) => labels[ r ] || r ).join( ', ' ),
					name
				),
			},
			reset
		);
	};

	const membersLink = isOrg
		? linkOf( api, 'members', {} )
		: linkOf( api, 'members', { rl_unit: unit.id } );
	const mayManage = isOrg || allows( model, unit, FLAGS.MANAGERS );
	const mayInvite =
		! isOrg &&
		can( api, 'invite' ) &&
		canUnit.roles &&
		allows( model, unit, FLAGS.MEMBERS ) &&
		'function' === typeof ( api && api.openDialog );

	return (
		<div className="rl-obp-panel rl-obp-panel--people">
			{ unit && ! unit.context && (
				<div className="rl-obp-stat-row">
					<div className="rl-obp-stat">
						<span className="rl-obp-stat__value">
							{ num( unit.members ) }
						</span>
						<span className="rl-obp-stat__label">
							{ isOrg
								? __(
										'people at the organisation itself',
										'rooster-lms'
								  )
								: __( 'people here', 'rooster-lms' ) }
						</span>
					</div>
					<div className="rl-obp-stat">
						<span className="rl-obp-stat__value">
							{ num( unit.members_subtree ) }
						</span>
						<span className="rl-obp-stat__label">
							{ __( 'with the units below', 'rooster-lms' ) }
						</span>
					</div>
				</div>
			) }
			{ ( membersLink || mayInvite ) && (
				<p className="rl-obp-actions">
					{ membersLink && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm'
							) }
							href={ membersLink }
						>
							{ __( 'View members', 'rooster-lms' ) }
						</a>
					) }
					{ mayInvite && (
						<Button
							variant="primary"
							size="sm"
							onClick={ () =>
								api.openDialog( 'invite', { unit: unit.id } )
							}
						>
							{ __( 'Invite people…', 'rooster-lms' ) }
						</Button>
					) }
				</p>
			) }
			<Section
				title={
					isOrg
						? ( title.named && title.plural ) ||
						  __( 'Organisation managers', 'rooster-lms' )
						: managersAndRoles( title )
				}
				help={
					isOrg
						? __(
								'They manage the whole organisation: every unit, its people and its structure.',
								'rooster-lms'
						  )
						: sprintf(
								/* translators: %s: a unit's name. */
								__(
									'They manage %s and everything below it.',
									'rooster-lms'
								),
								name
						  )
				}
			>
				{ ! mayManage && (
					<Notice tone="info">
						{ sprintf(
							/* translators: %s: a unit type's or level's name. */
							__(
								'A unit of this kind (%s) has no managers of its own. Allow managers in its rules first.',
								'rooster-lms'
							),
							kindOf( model, unit )
						) }
					</Notice>
				) }
				{ managers.length ? (
					<ul className="rl-obp-people">
						{ managers.map( ( row ) => (
							<ManagerItem
								key={
									( row.assignment_id || 'u' ) +
									'-' +
									row.user_id
								}
								row={ row }
								busy={ busy }
								title={ title }
								remove={
									editable && ( isOrg || row.assignment_id )
										? () => removeRow( row )
										: null
								}
							/>
						) ) }
					</ul>
				) : (
					mayManage && (
						<Empty
							title={
								title.named
									? sprintf(
											/* translators: %s: what the managers here are called, plural, e.g. "Hotel managers". */
											__( 'No %s yet', 'rooster-lms' ),
											title.plural
									  )
									: __( 'No managers yet', 'rooster-lms' )
							}
							text={
								isOrg
									? ''
									: __(
											// SB-FIX UX-11: those above belong to several units, under several titles.
											'Those above it still manage it.',
											'rooster-lms'
									  )
							}
						/>
					)
				) }
				{ editable && mayManage && ! ( unit && unit.context ) && (
					<form className="rl-obp-form" onSubmit={ add }>
						<MemberPicker
							orgId={ orgId }
							label={
								isOrg
									? ( title.named &&
											sprintf(
												/* translators: %s: what the organisation's managers are called, e.g. "Group director". */
												__(
													'Add a person as %s',
													'rooster-lms'
												),
												title.singular
											) ) ||
									  __(
											'Add an organisation manager',
											'rooster-lms'
									  )
									: __( 'Add a person', 'rooster-lms' )
							}
							value={ who }
							email={ ! isOrg }
							onChange={ setWho }
						/>
						{ ! isOrg && (
							<FieldGroup
								label={ __( 'Roles here', 'rooster-lms' ) }
							>
								<div className="rl-obp-checks rl-obp-checks--row">
									{ [
										'manager',
										'reporter',
										'instructor',
									].map( ( r ) => (
										<Toggle
											key={ r }
											check
											label={ labels[ r ] }
											checked={ roles.includes( r ) }
											onChange={ ( on ) =>
												setRoles(
													on
														? [ ...roles, r ]
														: roles.filter(
																( x ) => x !== r
														  )
												)
											}
										/>
									) ) }
								</div>
							</FieldGroup>
						) }
						{ ! isOrg && (
							<FieldBox
								label={ __(
									'Until (optional)',
									'rooster-lms'
								) }
								htmlFor={ 'rl-obp-until-' + unit.id }
							>
								<input
									id={ 'rl-obp-until-' + unit.id }
									className={ kitClass(
										'rooster-lms-input'
									) }
									type="date"
									value={ until }
									onChange={ ( e ) =>
										setUntil( e.target.value )
									}
								/>
							</FieldBox>
						) }
						<p className="rl-obp-actions">
							<Button
								type="submit"
								variant="primary"
								size="sm"
								disabled={ busy || ! who }
							>
								{ isOrg
									? ( title.named &&
											sprintf(
												/* translators: %s: what the organisation's managers are called, e.g. "Group director". */
												_x(
													'Add %s',
													'a button',
													'rooster-lms'
												),
												title.singular
											) ) ||
									  __( 'Add manager', 'rooster-lms' )
									: __( 'Add', 'rooster-lms' ) }
							</Button>
						</p>
					</form>
				) }
				<Notice tone="destructive">{ error }</Notice>
			</Section>
		</div>
	);
}
