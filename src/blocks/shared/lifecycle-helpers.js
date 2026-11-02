/**
 * HC-1.1 e (HC11-PLAN §6.4; HC11-D29): the portal's archive / restore / delete of units, cohorts and offerings
 * through REST (R119–R120, R77–R78, R124–R125). Pure helpers (the requests, the refusal's words) and the one generator
 * the store actions run (org-store's actions.lifecycle, assessments-store's restoreCohort / deleteCohort). DEL's
 * services decide; the server renders the new state after a reload.
 */

/**
 * The routes of each kind, below /orgs/{org}/.
 */
const ROUTES = {
	unit: 'units',
	cohort: 'cohorts',
	offering: 'offerings',
};

/**
 * The request of an operation on an object.
 *
 * @param {string} kind   unit | cohort | offering.
 * @param {string} op     archive | restore | delete | close | reopen.
 * @param {number} orgId  Organisation.
 * @param {number} id     Object.
 * @param {number} typeId A unit's restore: the type it comes back with (HC11-D8; 0 = its stored type).
 * @return {{method: string, path: string, body: Object}|null} The request, or null for an unknown one.
 */
export function lifecycleRequest( kind, op, orgId, id, typeId = 0 ) {
	const route = ROUTES[ kind ];
	const org = Number( orgId ) || 0;
	const object = Number( id ) || 0;
	if ( ! route || org <= 0 || object <= 0 ) {
		return null;
	}
	const path = `orgs/${ org }/${ route }/${ object }`;
	switch ( op ) {
		case 'archive':
			return { method: 'DELETE', path, body: {} };
		case 'delete':
			return { method: 'DELETE', path, body: { permanent: true } };
		case 'restore': {
			// An archived offering comes back closed (OfferingService::restore()); a unit or a cohort active; a unit
			// whose type was removed with the type the button names (HC11-D8).
			const body = { state: kind === 'offering' ? 'closed' : 'active' };
			const type = Number( typeId ) || 0;
			if ( kind === 'unit' && type > 0 ) {
				body.type_id = type;
			}
			return { method: 'PATCH', path, body };
		}
		case 'close':
			return kind === 'offering'
				? { method: 'PATCH', path, body: { state: 'closed' } }
				: null;
		case 'reopen':
			return kind === 'offering'
				? { method: 'PATCH', path, body: { state: 'open' } }
				: null;
		default:
			return null;
	}
}

/**
 * The message of a refused request: an in-use refusal (409 in_use: the server's sentence naming the uses) with
 * "keep it archived" after it; a known INVALID reason in the block's words; else the server's message, else the
 * generic error.
 *
 * @param {{ok: boolean, status: number, data: Object|null}|null} res      The answer.
 * @param {Object}                                                texts    {keepArchived, reasons: {reason: text}}.
 * @param {string}                                                fallback The generic error.
 * @return {string} Message.
 */
export function lifecycleError( res, texts, fallback ) {
	const data = ( res && res.data ) || {};
	const words = texts || {};
	const message = typeof data.message === 'string' ? data.message : '';
	if ( data.code === 'in_use' ) {
		const keep = words.keepArchived || '';
		return [ message || fallback, keep ].filter( Boolean ).join( ' ' );
	}
	const reason =
		data.data && data.data.reason ? String( data.data.reason ) : '';
	const reasons = words.reasons || {};
	if ( reason && reasons[ reason ] ) {
		return reasons[ reason ];
	}
	return message || fallback;
}

/**
 * Runs an operation: its confirmation (the button's data-confirm, when it has one), the request, then a reload on
 * success or the refusal's message in context.error. The button carries data-kind, data-op, data-id (overrides
 * replace them: assessments-store's cohort actions).
 *
 * @param {Object}      ctx       Block context ({orgId, busy, error, notice, messages, lifecycle}).
 * @param {HTMLElement} ref       The button.
 * @param {Object}      deps      {api, reload, confirm}: confirm takes the question and answers a boolean or a Promise of one
 *                                (the site's dialog, ask.js's askAbout()).
 * @param {Object}      overrides {kind, op} to use instead of the button's.
 * @yield {Promise} The request.
 * @return {boolean} Whether the change was made.
 */
export function* lifecycleRun( ctx, ref, deps, overrides = {} ) {
	if ( ! ref || ctx.busy ) {
		return false;
	}
	const data = ref.dataset || {};
	const request = lifecycleRequest(
		overrides.kind || data.kind,
		overrides.op || data.op,
		ctx.orgId,
		data.id,
		data.typeId
	);
	if ( ! request ) {
		return false;
	}
	const question = data.confirm || '';
	if ( question !== '' && ! ( yield deps.confirm( question ) ) ) {
		return false;
	}
	const messages = ctx.messages || {};
	ctx.busy = true;
	ctx.error = '';
	ctx.notice = '';
	let res;
	try {
		res = yield deps.api( request.method, request.path, request.body );
	} catch ( e ) {
		res = null;
	}
	ctx.busy = false;
	if ( res && res.ok ) {
		ctx.notice = messages.saved || '';
		deps.reload();
		return true;
	}
	ctx.error =
		res && res.data && res.data.code === 'rest_cookie_invalid_nonce'
			? messages.expired || messages.error || ''
			: lifecycleError( res, ctx.lifecycle, messages.error || '' );
	return false;
}
