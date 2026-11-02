/**
 * The pure helper the portal store keeps from the structure block (src/blocks/shared/org-store.js): the words of a
 * refused write. Since SB (STRUCTURE-BUILDER-PLAN SB-D13) the block is read-only on the portal and its editing lives
 * in the structure builder (src/admin/org-builder); the store's other requests (offerings, members, …) still word
 * their refusals with it. No Interactivity API here, so jest runs it as it is.
 */

/**
 * The words of a refused write (an answer's data.data.reason) when the caller knows them, else ''.
 *
 * @param {{data: Object|null}}    res     The answer (api()).
 * @param {Object<string, string>} reasons Reason => message (context.labels.reasons).
 * @return {string} Message.
 */
export function reasonMessage( res, reasons ) {
	const extra = res && res.data && res.data.data ? res.data.data : null;
	const reason =
		extra && typeof extra.reason === 'string' ? extra.reason : '';
	const message =
		reason && reasons && typeof reasons[ reason ] === 'string'
			? reasons[ reason ]
			: '';
	// HC-1.1 c2: a refused mapping names its units (count and IDs; reasons._units). HC11-D6: from data.unit_ids, the
	// list the REST answer carries (the violations' maps never reach the portal: Rest\Errors::domain()).
	if ( message && 'string' === typeof reasons._units ) {
		const units = Array.from(
			new Set(
				( Array.isArray( extra.unit_ids ) ? extra.unit_ids : [] )
					.map( ( id ) => Number( id ) || 0 )
					.filter( ( id ) => id > 0 )
			)
		).sort( ( a, b ) => a - b );
		if ( units.length ) {
			return (
				message +
				' ' +
				reasons._units
					.replace( '%1$s', String( units.length ) )
					.replace( '%2$s', units.join( ', ' ) )
			);
		}
	}
	// HC-1.1 c2: a unit type's refusal (type_in_use, type_flags, type_rule, type_children) says how many it concerns.
	const count = Number( extra && extra.count ) || 0;
	if (
		message &&
		count > 0 &&
		/^type_/.test( reason ) &&
		'string' === typeof reasons._count
	) {
		return message + ' ' + reasons._count.replace( '%s', String( count ) );
	}
	return message;
}
