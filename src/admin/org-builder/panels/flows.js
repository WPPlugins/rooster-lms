/**
 * SB-P: the multi-dialog flows the panels and the checklist start — apply a structure template (gallery → mapping or
 * ask first → R122 PUT; not undoable, SB-D03/SB-D09), switch levels ↔ unit types by choice (R122 PUT mode; asks
 * first), and "Add several…" (the paste dialog's lines → unit.create ops: one batch, one Undo step).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	applyStep,
	errorText,
	limitOf,
	modelOf,
	nameOf,
	orgIdOf,
	realUnits,
	rest,
	say,
	unitById,
	withQuery,
} from './common';

/**
 * Reloads the whole payload (R134) into the app after a write outside R135 (R122 PUT).
 *
 * @param {Object} api BuilderApi.
 * @return {Promise<Object|null>} Payload.
 */
export function reloadPayload( api ) {
	const orgId = orgIdOf( api );
	if ( ! orgId ) {
		return Promise.resolve( null );
	}
	return rest( `orgs/${ orgId }/structure/builder` ).then( ( payload ) => {
		if ( payload && 'function' === typeof api.reload ) {
			api.reload( payload );
		}
		return payload;
	} );
}

/**
 * The template apply flow: gallery (when no template is given) → with units the mapping dialog, else the ask-first
 * dialog → R122 PUT {template, map?, base_rev} → the new payload. Resolves true when applied.
 *
 * @param {Object} api        BuilderApi.
 * @param {Object} [template] A template of the gallery ({key, label, …}); absent: open the gallery first.
 * @return {Promise<boolean>} Applied.
 */
export async function applyTemplate( api, template ) {
	if ( ! api || 'function' !== typeof api.openDialog ) {
		return false;
	}
	let chosen = template;
	if ( ! chosen ) {
		const picked = await api.openDialog( 'templateGallery', {} );
		chosen = picked && picked.template;
	}
	if ( ! chosen || ! chosen.key ) {
		return false;
	}
	const model = modelOf( api );
	const body = { template: chosen.key, base_rev: model.rev || '' };
	if ( realUnits( model ).length ) {
		const mapped = await api.openDialog( 'mapping', { template: chosen } );
		if ( ! mapped || ! mapped.map ) {
			return false;
		}
		body.map = mapped.map;
	} else {
		const ok = await api.openDialog( 'confirmImpact', {
			op: { op: 'template.apply', template: chosen.key },
			title: sprintf(
				/* translators: %s: a structure template's name. */
				__( 'Apply the template “%s”?', 'rooster-lms' ),
				chosen.label || chosen.key
			),
		} );
		if ( ! ok ) {
			return false;
		}
		if ( 'types' === model.structure ) {
			body.map = {};
		}
	}
	try {
		await rest( `orgs/${ orgIdOf( api ) }/levels`, {
			method: 'PUT',
			data: body,
		} );
	} catch ( e ) {
		say( api, errorText( e ), 'assertive' );
		if ( 'function' === typeof api.toast ) {
			api.toast( errorText( e ) );
		}
		return false;
	}
	await reloadPayload( api ).catch( () => null );
	const done = sprintf(
		/* translators: %s: a structure template's name. */
		__( 'Template “%s” applied', 'rooster-lms' ),
		chosen.label || chosen.key
	);
	say( api, done );
	if ( 'function' === typeof api.toast ) {
		api.toast( done );
	}
	return true;
}

/**
 * Switches levels ↔ unit types by choice (R122 PUT {mode}; asks first, not undoable). Resolves true when switched.
 *
 * @param {Object} api  BuilderApi.
 * @param {string} mode types | levels.
 * @return {Promise<boolean>} Switched.
 */
export async function switchMode( api, mode ) {
	if ( ! api || 'function' !== typeof api.openDialog ) {
		return false;
	}
	const ok = await api.openDialog( 'confirmImpact', {
		op: { op: 'mode.' + mode },
		title:
			'types' === mode
				? __( 'Use unit types?', 'rooster-lms' )
				: __( 'Go back to levels?', 'rooster-lms' ),
		text:
			'types' === mode
				? __(
						'Each level becomes a unit type, and one kind of unit may then hold several kinds. Nothing about the units or their people changes.',
						'rooster-lms'
				  )
				: __(
						'Possible only while the types form one chain (each type holds exactly one kind). Nothing about the units or their people changes.',
						'rooster-lms'
				  ),
		confirm:
			'types' === mode
				? __( 'Use unit types', 'rooster-lms' )
				: __( 'Go back to levels', 'rooster-lms' ),
		undoable: false,
	} );
	if ( ! ok ) {
		return false;
	}
	const model = modelOf( api );
	try {
		await rest( `orgs/${ orgIdOf( api ) }/levels`, {
			method: 'PUT',
			data: { mode, base_rev: model.rev || '' },
		} );
	} catch ( e ) {
		const text = errorText( e );
		say( api, text, 'assertive' );
		if ( 'function' === typeof api.toast ) {
			api.toast( text );
		}
		return false;
	}
	await reloadPayload( api ).catch( () => null );
	return true;
}

/**
 * The unit.create ops of pasted lines ({name, depth (0 = directly under the parent), type_id}): tmps p0…, each line's
 * parent the nearest earlier line one level up (or the parent unit).
 *
 * @param {number|string} parentId The unit they go under.
 * @param {Array<Object>} lines    Lines.
 * @return {Array<Object>} Ops.
 */
export function linesToOps( parentId, lines ) {
	const stack = [];
	return ( lines || [] ).map( ( line, i ) => {
		const depth = Math.max( 0, Number( line.depth ) || 0 );
		stack.length = depth;
		const parent =
			depth > 0 && stack[ depth - 1 ] ? stack[ depth - 1 ] : parentId;
		const tmp = 'p' + i;
		stack[ depth ] = tmp;
		const op = { op: 'unit.create', tmp, parent, name: line.name };
		if ( Number( line.type_id ) > 0 ) {
			op.type_id = Number( line.type_id );
		}
		return op;
	} );
}

/**
 * "Add several…": the paste dialog, then one step with every line (one Undo step).
 *
 * @param {Object}        api      BuilderApi.
 * @param {number|string} parentId The unit they go under.
 * @return {Promise<boolean>} Added.
 */
export async function pasteUnits( api, parentId ) {
	if ( ! api || 'function' !== typeof api.openDialog ) {
		return false;
	}
	if ( api.actions && 'function' === typeof api.actions.addSeveral ) {
		// The app's own path (SB-T: depth and type checks, the default child types, expand, one Undo step).
		api.actions.addSeveral( parentId );
		return true;
	}
	const result = await api.openDialog( 'paste', { parent: parentId } );
	const lines = result && Array.isArray( result.lines ) ? result.lines : [];
	if ( ! lines.length ) {
		return false;
	}
	const model = modelOf( api );
	const ops = linesToOps(
		parentId,
		lines.slice( 0, limitOf( model, 'max_paste' ) )
	);
	const parent = unitById( model, parentId );
	const where = nameOf( model, parent );
	try {
		await applyStep( api, {
			label: sprintf(
				/* translators: %d: number of units. */
				_n( 'Add %d unit', 'Add %d units', ops.length, 'rooster-lms' ),
				ops.length
			),
			ops,
			announce: sprintf(
				/* translators: 1: number of units; 2: where they were added. */
				_n(
					'%1$d unit added under %2$s',
					'%1$d units added under %2$s',
					ops.length,
					'rooster-lms'
				),
				ops.length,
				where
			),
		} );
		return true;
	} catch ( e ) {
		say( api, errorText( e ), 'assertive' );
		return false;
	}
}

/**
 * The structure templates the viewer may pick (R122 GET ?templates=full; SB-Q13: the server decides the list).
 *
 * @param {number} orgId Organisation.
 * @return {Promise<Array<Object>>} Templates.
 */
export function loadTemplates( orgId ) {
	return rest(
		withQuery( `orgs/${ orgId }/levels`, { templates: 'full' } )
	).then( ( answer ) =>
		answer && Array.isArray( answer.templates ) ? answer.templates : []
	);
}
