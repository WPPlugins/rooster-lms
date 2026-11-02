/**
 * SB-SL (STRUCTURE-BUILDER-PLAN §1c): manager titles per level — the client side of the PHP resolver
 * Orgs\ManagerTitles. The manager of a unit is named by its type's title ("Hotel manager"), the organisation's own
 * managers by the organisation's title ("Group director"); without one, the neutral "Manager" / "Managers". The
 * payload carries the titles in the editing language (types[].manager_singular / manager_plural,
 * org.words.manager, org.manager_neutral), so nothing here translates sector words.
 */
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * The neutral title (the payload's, else the plugin's own words).
 *
 * @param {Object} model Model.
 * @return {{singular: string, plural: string}} Title.
 */
export function neutralTitle( model ) {
	const given = model && model.org && model.org.manager_neutral;
	if ( given && given.singular ) {
		return {
			singular: given.singular,
			plural: given.plural || given.singular,
		};
	}
	return {
		singular: _x(
			'Manager',
			'the title of the manager of a unit or an organisation',
			'rooster-lms'
		),
		plural: _x(
			'Managers',
			'the title of the managers of a unit or an organisation',
			'rooster-lms'
		),
	};
}

/**
 * What the managers of a unit (or, for the root / null, of the organisation itself) are called.
 *
 * @param {Object}      model  Model.
 * @param {Object|null} [unit] Unit node (null or the root: the organisation).
 * @return {{singular: string, plural: string, named: boolean}} Title; `named` false for the neutral one.
 */
export function managerTitle( model, unit ) {
	const isRoot = ! unit || 0 === Number( unit.depth ) || ! unit.parent_id;
	let given = null;
	if ( isRoot ) {
		const words = ( model && model.org && model.org.words ) || {};
		given = words.manager || null;
	} else if ( model && 'types' === model.structure ) {
		const type = ( model.types || [] ).find(
			( t ) => String( t.id ) === String( unit.type_id )
		);
		if ( type && type.manager_singular ) {
			given = {
				singular: type.manager_singular,
				plural: type.manager_plural || type.manager_singular,
			};
		}
	}
	if ( given && given.singular ) {
		return {
			singular: given.singular,
			plural: given.plural || given.singular,
			named: true,
		};
	}
	return { ...neutralTitle( model ), named: false };
}

/**
 * The role labels where the roles are held: the manager role named by the title (SB-FIX UX-10: the neutral title
 * too, so one word names a manager everywhere), the others by their own words.
 *
 * @param {Object} title managerTitle().
 * @return {Object<string, string>} Slug → label.
 */
export function roleLabelsFor( title ) {
	return {
		manager: ( title && title.singular ) || neutralTitle( null ).singular,
		reporter: __( 'Reporter', 'rooster-lms' ),
		instructor: __( 'Instructor', 'rooster-lms' ),
		learner: __( 'Learner', 'rooster-lms' ),
	};
}

/**
 * "Hotel managers and roles" (a unit's People section and menu item); without a title, the neutral one's.
 *
 * @param {Object} title managerTitle().
 * @return {string} Text.
 */
export function managersAndRoles( title ) {
	// SB-FIX UX-10: the neutral title goes through the same sentence (one Greek word for "manager" everywhere).
	return sprintf(
		/* translators: %s: what the managers of a unit are called, plural, e.g. "Hotel managers". */
		__( '%s and roles', 'rooster-lms' ),
		( title && title.plural ) || neutralTitle( null ).plural
	);
}
