/**
 * Free's organisation adapter (SB-T; STRUCTURE-BUILDER-PLAN SB-D02, §4.1–§4.3; design/SB-CONTRACT.md §9.2): the
 * builder edits an organisation through R134 (boot payload, polling with if_rev), R135 (every step, through the
 * serial queue) and R136 (impact before an ask-first step). Pro registers its template adapter beside it through the
 * `rooster_lms.builder.adapters` filter.
 *
 * Besides the contract's {id, capabilities, load, apply, undo, poll, impact} it offers (optional, the app checks):
 * merge( model, answer, step ), fetch( {archived} ), subscribe( listener ), retryNow(), pending(), setRev( rev ),
 * rev(), orgId().
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { CONFLICT } from './contract';
import { fromPayload, mergeAnswer } from './model';
import { createQueue } from './queue';
import { entryOf, undoStepOf } from './undo';

export const NAMESPACE = '/rooster-lms/v1';

/** Free's capabilities: everything. */
export const ORG_CAPABILITIES = Object.freeze( {
	people: true,
	seats: true,
	courses: true,
	looks: true,
	archive: true,
	invite: true,
	template: true,
	types: true,
	paste: true,
} );

/**
 * A new organisation adapter (one per mount).
 *
 * @param {Object}   [deps]        Dependencies (tests).
 * @param {Function} [deps.fetch]  apiFetch.
 * @param {Object}   [deps.timers] Queue timers.
 * @param {Array}    [deps.delays] Retry delays.
 * @return {import('./contract').Adapter} Adapter.
 */
export function createOrgAdapter( deps = {} ) {
	const fetch = deps.fetch || apiFetch;
	let orgId = 0;
	let rev = '';
	let lang = '';
	let textLang = '';
	let view = 'active';
	// SB-FIX I18N-2: on the portal (the front end) the server's messages and undo labels follow the page language.
	let portal = false;
	const listeners = new Set();
	let lastState = { waiting: 0, inFlight: false, offline: false, retryIn: 0 };

	const path = ( suffix, args = {} ) => {
		const query = lang ? { ...args, lang } : { ...args };
		if ( portal ) {
			// Any _locale but 'user' keeps apiFetch's userLocaleMiddleware from adding _locale=user (the profile's
			// language): Controller::run() then switches the messages to `lang`, the page's (SB-FIX I18N-2).
			query._locale = 'site';
		}
		return addQueryArgs(
			`${ NAMESPACE }/orgs/${ orgId }/structure/${ suffix }`,
			query
		);
	};

	const queue = createQueue( {
		send: ( body ) =>
			fetch( {
				path: path( 'ops' ),
				method: 'POST',
				data: textLang ? { text_lang: textLang, ...body } : body,
			} ).then( ( answer ) => {
				if ( answer && 'string' === typeof answer.rev && answer.rev ) {
					rev = answer.rev;
				}
				return answer;
			} ),
		baseRev: () => rev,
		onChange: ( state ) => {
			lastState = state;
			listeners.forEach( ( fn ) => fn( state ) );
		},
		timers: deps.timers,
		delays: deps.delays,
	} );

	const remember = ( model ) => {
		rev = model.rev;
		lang = model.editingLang || '';
		textLang =
			model.editingLang &&
			model.defaultLang &&
			model.editingLang !== model.defaultLang
				? model.editingLang
				: '';
		return model;
	};

	const adapter = {
		id: 'org',
		capabilities: { ...ORG_CAPABILITIES },

		/**
		 * The first model, from the inline boot payload (no GET), else R134.
		 *
		 * @param {import('./contract').Boot} boot Boot.
		 * @return {Promise<import('./contract').Model>} Model.
		 */
		async load( boot ) {
			const payload = boot && boot.payload;
			orgId =
				Number(
					( boot && boot.orgId ) ||
						( payload && payload.org && payload.org.id )
				) || 0;
			view = 'active';
			portal = !! boot && 'portal' === boot.surface;
			if ( payload && payload.org ) {
				return remember( fromPayload( payload ) );
			}
			return remember(
				fromPayload( await fetch( { path: path( 'builder' ) } ) )
			);
		},

		/**
		 * One step through the queue (R135).
		 *
		 * @param {import('./contract').Step}  step  Step.
		 * @param {import('./contract').Model} model The confirmed model.
		 * @return {Promise<import('./contract').ApplyResult>} Result.
		 */
		apply( step, model ) {
			return queue.push( step ).then(
				( { answer, step: sent } ) => {
					const { entry, reason } = entryOf( sent, answer );
					return {
						answer,
						model: model
							? mergeAnswer( model, answer, sent )
							: null,
						undo: entry,
						reason,
						step: sent,
					};
				},
				( error ) => {
					if (
						error &&
						error.code === CONFLICT.STRUCTURE &&
						error.data &&
						error.data.tree &&
						error.data.tree.rev
					) {
						rev = error.data.tree.rev;
					}
					throw error;
				}
			);
		},

		/**
		 * An undo entry (an undo batch through the same queue).
		 *
		 * @param {import('./contract').UndoEntry} entry Entry.
		 * @param {import('./contract').Model}     model The confirmed model.
		 * @return {Promise<import('./contract').ApplyResult>} Result.
		 */
		undo( entry, model ) {
			return adapter.apply( undoStepOf( entry ), model );
		},

		/**
		 * R134 ?if_rev: null when unchanged.
		 *
		 * @param {string} currentRev Rev the client holds.
		 * @return {Promise<import('./contract').Model|null>} Model.
		 */
		async poll( currentRev ) {
			const args = { if_rev: currentRev || '' };
			if ( 'archived' === view ) {
				args.archived = 1;
			}
			const answer = await fetch( { path: path( 'builder', args ) } );
			if ( ! answer || answer.unchanged ) {
				return null;
			}
			const model = fromPayload( answer, { view } );
			rev = model.rev;
			return model;
		},

		/**
		 * R136.
		 *
		 * @param {import('./contract').Op} op Op.
		 * @return {Promise<import('./contract').Impact>} Impact.
		 */
		impact( op ) {
			return fetch( {
				path: path( 'impact' ),
				method: 'POST',
				data: { op },
			} );
		},

		merge: mergeAnswer,

		/**
		 * A fresh model of a view (Active / Archived) or of another organisation.
		 *
		 * @param {Object}  [args]          Args.
		 * @param {boolean} [args.archived] The archived view.
		 * @param {number}  [args.orgId]    Another organisation (site-wide users' switcher).
		 * @return {Promise<import('./contract').Model>} Model.
		 */
		async fetch( args = {} ) {
			if ( args.orgId && args.orgId !== orgId ) {
				queue.clear();
				orgId = Number( args.orgId );
			}
			view = args.archived ? 'archived' : 'active';
			const answer = await fetch( {
				path: path( 'builder', args.archived ? { archived: 1 } : {} ),
			} );
			return remember( fromPayload( answer, { view } ) );
		},

		subscribe( listener ) {
			listeners.add( listener );
			listener( lastState );
			return () => listeners.delete( listener );
		},
		retryNow: () => queue.retryNow(),
		pending: () => queue.size(),
		setRev( value ) {
			if ( 'string' === typeof value && value ) {
				rev = value;
			}
		},
		rev: () => rev,
		orgId: () => orgId,
	};
	return adapter;
}
