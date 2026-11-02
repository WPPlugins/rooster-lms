/**
 * SB-0 CONTRACT of the Structure Builder's front end (STRUCTURE-BUILDER-PLAN §2, §4, §6, SB-D02, SB-D04, SB-D18;
 * design/SB-CONTRACT.md §9). FROZEN after SB-0: nobody edits this file; a missing helper goes private into the
 * track's own file and into its report.
 *
 * What lives here:
 * - BUILDER_API (= PHP Orgs\Builder\Payload::API) and the constants both sides share (op names and fields, flags,
 *   capabilities, permission flags, limits, REST reasons, undo reasons, conflict codes);
 * - the JSDoc types of the model, the ops, the R135 answer, the undo entry, the adapter interface, the menu item and
 *   the panel shapes, the context every slot receives (BuilderContext);
 * - the three wp.hooks filters (adapters, menu, panels) and the events (actions), with helpers that apply and clean
 *   them;
 * - newOpKey() and exposeGlobal() (window.roosterLms.builder for add-ons and themes).
 *
 * Ownership of the other files: SB-T index.js, app.js, model.js, ops.js, queue.js, undo.js, tree.js, row.js, drag.js,
 * keyboard.js, menu.js, search.js, toast.js, saved.js, focus-map.js, hooks.js, org-adapter.js, tree.scss; SB-P
 * slots' targets panels/*, dialogs/*, levels-pane.js, checklist.js, topbar.js, panels.scss. slots.js is SB-0's
 * (frozen) and wires SB-P's modules into SB-T's app.
 */
import { newOpKey } from '../kit/ids';
import { createContext } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';

/**
 * The public builder API version. A breaking change of the payload, the ops, the adapter interface, the filters or
 * the events is a new version (themes check it).
 *
 * @type {number}
 */
export const BUILDER_API = 1;

/**
 * The wp.hooks namespace free's own callbacks use (add-ons use their own).
 *
 * @type {string}
 */
export const HOOK_NAMESPACE = 'rooster-lms/org-builder';

/**
 * The JS filters (SB-D02, SB-D18).
 *
 * - adapters: `applyFilters( FILTERS.adapters, adapters: Object<string, Adapter>, boot: Boot )` → the adapters by
 *   mode; free sets `org` (org-adapter.js), Pro adds `template`.
 * - menu: `applyFilters( FILTERS.menu, items: MenuItem[], node: Node, ctx: BuilderApi )` → the node's menu items.
 * - panels: `applyFilters( FILTERS.panels, panels: Panel[], node: Node, ctx: BuilderApi )` → the Details tabs.
 */
export const FILTERS = Object.freeze( {
	adapters: 'rooster_lms.builder.adapters',
	menu: 'rooster_lms.builder.menu',
	panels: 'rooster_lms.builder.panels',
} );

/**
 * The events (wp.hooks actions) the app fires, for add-ons and themes. Arguments in brackets.
 *
 * - ready ( model: Model, api: BuilderApi ): the app mounted and holds its first model.
 * - changed ( model: Model, step: Step|null ): the model changed (a step applied optimistically, an answer merged, a
 *   poll or a conflict replaced it; step null when not the user's).
 * - saved ( answer: OpsAnswer, step: Step ): R135 accepted a step.
 * - failed ( error: StepError, step: Step ): a step was refused (it is reverted).
 * - conflict ( error: StepError ): 409 rooster_lms_structure_conflict, or a poll found others' changes.
 * - selected ( ids: Array<NodeId> ): the selection changed.
 * - undone ( entry: UndoEntry ): an undo step was applied.
 */
export const EVENTS = Object.freeze( {
	ready: 'rooster_lms.builder.ready',
	changed: 'rooster_lms.builder.changed',
	saved: 'rooster_lms.builder.saved',
	failed: 'rooster_lms.builder.failed',
	conflict: 'rooster_lms.builder.conflict',
	selected: 'rooster_lms.builder.selected',
	undone: 'rooster_lms.builder.undone',
} );

/**
 * The R135 ops: name → [required fields, optional fields] (= PHP Orgs\Builder\Ops::OPS). Every op may carry
 * `expect`. A reference (`parent`, a unit `id`, `unit` of role.assign, type.add's `parents`) is an ID (number > 0) or
 * the `tmp` (string) of an EARLIER op of the same batch.
 *
 * @type {Object<string, Array<Array<string>>>}
 */
export const OPS = Object.freeze( {
	'unit.create': [
		[ 'tmp', 'parent', 'name' ],
		[ 'names', 'address', 'type_id', 'position' ],
	],
	'unit.uncreate': [ [ 'id' ], [] ],
	'unit.rename': [ [ 'id' ], [ 'name', 'address', 'names' ] ],
	'unit.move': [ [ 'id', 'parent', 'position' ], [ 'type_id' ] ],
	'unit.reorder': [ [ 'parent', 'ids' ], [] ],
	'unit.pool': [ [ 'id', 'seat_limit' ], [] ],
	'unit.type': [ [ 'id', 'type_id' ], [] ],
	'unit.archive': [ [ 'id', 'cascade' ], [] ],
	'unit.unarchive': [ [ 'of_op_key' ], [] ],
	'unit.restore': [ [ 'id' ], [ 'type_id', 'position' ] ],
	'unit.delete': [ [ 'id' ], [] ],
	'unit.look': [ [ 'id', 'ui_template' ], [] ],
	'role.assign': [
		[ 'unit', 'roles' ],
		[ 'user', 'email', 'starts_on', 'ends_on' ],
	],
	'role.revoke': [ [ 'assignment' ], [] ],
	'org.manager': [ [ 'user', 'roles' ], [] ],
	'type.add': [
		[ 'tmp', 'singular', 'plural' ],
		[
			'key',
			'icon',
			'flags',
			'top',
			'children',
			'parents',
			'manager_singular',
			'manager_plural',
		],
	],
	'type.update': [
		[ 'id' ],
		[
			'key',
			'singular',
			'plural',
			'icon',
			'flags',
			'top',
			'children',
			'manager_singular',
			'manager_plural',
		],
	],
	'type.remove': [ [ 'id' ], [] ],
	'type.order': [ [ 'ids' ], [] ],
	'levels.set': [ [ 'levels' ], [] ],
	'mode.types': [ [], [] ],
	'mode.levels': [ [], [] ],
	'org.words': [ [], [ 'unit_word', 'cohort_word', 'manager_word' ] ],
	'org.presets': [ [], [ 'multi_unit', 'multi_org' ] ],
	'org.look': [ [ 'ui_template' ], [] ],
} );

/**
 * Ops only in an undo batch (`undo: true`).
 *
 * @type {Array<string>}
 */
export const UNDO_ONLY = Object.freeze( [
	'unit.uncreate',
	'unit.unarchive',
	'mode.levels',
] );

/**
 * Ops never in an undo batch (user steps that ask first and cannot be undone). `type.remove` may be in one: it is
 * the inverse of `type.add` (the server accepts it there only for a type this organisation's builder added).
 *
 * @type {Array<string>}
 */
export const NOT_IN_UNDO = Object.freeze( [ 'unit.delete' ] );

/**
 * The ops R136 answers for.
 *
 * @type {Array<string>}
 */
export const IMPACT_KINDS = Object.freeze( [
	'unit.archive',
	'unit.move',
	'unit.type',
	'type.update',
	'type.remove',
	'unit.delete',
	'template.apply',
] );

/**
 * What a type or level allows (Orgs\Level::ALLOWS_*): a bit mask in `flags`.
 *
 * @type {{MEMBERS: number, CATALOGUE: number, MANAGERS: number, WALLET: number, ALL: number}}
 */
export const FLAGS = Object.freeze( {
	MEMBERS: 1,
	CATALOGUE: 2,
	MANAGERS: 4,
	WALLET: 8,
	ALL: 15,
} );

/**
 * Organisation role bits (Orgs\MemberRole), as `roles` of managers and role ops carry them by slug.
 *
 * @type {{learner: number, manager: number, instructor: number, reporter: number}}
 */
export const ROLES = Object.freeze( {
	learner: 1,
	manager: 2,
	instructor: 4,
	reporter: 8,
} );

/**
 * The capabilities an adapter may declare (SB-D02). Panels and menu items needing one the adapter lacks are hidden.
 * Free's org adapter: all true. Pro's template adapter: { people: false, seats: false, courses: false, looks: true,
 * archive: false, invite: false, template: true, types: true, paste: true }.
 *
 * @type {Array<string>}
 */
export const CAPABILITIES = Object.freeze( [
	'people',
	'seats',
	'courses',
	'looks',
	'archive',
	'invite',
	'template',
	'types',
	'paste',
] );

/**
 * The per-unit permission flags of R134 (`unit.can`) and the organisation's (`org.can`) (= PHP Payload::UNIT_CAN /
 * ORG_CAN).
 *
 * @type {Array<string>}
 */
export const UNIT_CAN = Object.freeze( [
	'add',
	'rename',
	'move_out',
	'type',
	'pool',
	'archive',
	'restore',
	'delete',
	'roles',
	'look',
] );

/** @type {Array<string>} */
export const ORG_CAN = Object.freeze( [
	'types',
	'words',
	'presets',
	'template',
	'look',
	'managers',
] );

/**
 * The client-side limits when the payload carries none (the payload's `limits` win).
 *
 * @type {{max_types: number, max_paste: number, max_ops: number, max_cascade: number, max_depth: number, max_undo: number}}
 */
export const LIMITS = Object.freeze( {
	max_types: 40,
	max_paste: 100,
	max_ops: 100,
	max_cascade: 100,
	max_depth: 6,
	max_undo: 50,
} );

/**
 * The REST refusal reasons (data.reason of a 400), each with a message in the app (§2.10).
 *
 * @type {Array<string>}
 */
export const REASONS = Object.freeze( [
	'name',
	'seats',
	'depth',
	'level',
	'root',
	'parent',
	'cycle',
	'set_mismatch',
	'has_children',
	'type',
	'type_children',
	'type_flags',
	'type_in_use',
	'type_rule',
	'pool',
	'unit_seats',
	'map',
	'chain',
	'word',
	'in_use',
	'conflict',
	'cascade_too_big',
	'not_a_member',
	// The envelope's (Ops::envelope()).
	'op_key',
	'base_rev',
	'ops',
	'op',
	'fields',
	'mode',
	'undo',
	'tmp',
	'ref',
	'not_built',
] );

/**
 * Why an answer's `undo` is null.
 *
 * @type {Array<string>}
 */
export const UNDO_REASONS = Object.freeze( [
	'not_undoable',
	'levels_shape',
	'not_built',
] );

/**
 * The 409 codes of R135 (besides the DomainError ones such as in_use).
 *
 * @type {{STRUCTURE: string, OP_KEY_REUSED: string}}
 */
export const CONFLICT = Object.freeze( {
	STRUCTURE: 'rooster_lms_structure_conflict',
	OP_KEY_REUSED: 'rooster_lms_op_key_reused',
} );

/**
 * The menu's sections, in their order (§2.4).
 *
 * @type {Array<string>}
 */
export const MENU_SECTIONS = Object.freeze( [
	'add',
	'edit',
	'move',
	'allows',
	'people',
	'seats',
	'courses',
	'look',
	'addons',
	'danger',
] );

/**
 * Free's Details tabs (panel ids) per node kind (§2.1); add-on tabs come through FILTERS.panels.
 *
 * @type {{unit: Array<string>, org: Array<string>, type: Array<string>, section: Array<string>}}
 */
export const PANEL_TABS = Object.freeze( {
	unit: [ 'details', 'allows', 'people', 'seats', 'courses', 'look' ],
	org: [ 'org', 'template', 'people', 'seats', 'look' ],
	type: [ 'type' ],
	section: [ 'details', 'allows', 'look' ],
} );

/**
 * The saved indicator's states (§2.8).
 *
 * @type {Array<string>}
 */
export const SAVED_STATES = Object.freeze( [
	'idle',
	'saving',
	'saved',
	'offline',
	'error',
] );

/**
 * The lazily loaded dialogs (slots.js DIALOGS keys).
 *
 * @type {Array<string>}
 */
export const DIALOG_NAMES = Object.freeze( [
	'confirmImpact',
	'moveTo',
	'paste',
	'invite',
	'templateGallery',
	'mapping',
] );

/* ---------------------------------------------------------------------------------------------------------------
 * Types (JSDoc). NodeId: a unit's ID (number) in organisation mode, or a string (a tmp of a step in flight, a
 * template section's local id in template mode).
 * ------------------------------------------------------------------------------------------------------------- */

/**
 * @typedef {number|string} NodeId
 */

/**
 * A manager row (R134 org.managers / unit.managers).
 *
 * @typedef {Object} ManagerRow
 * @property {number}        user_id         The user.
 * @property {string}        display         Display name (never an e-mail).
 * @property {number}        [assignment_id] A unit assignment's ID (absent for organisation-wide managers).
 * @property {Array<string>} [roles]         Role slugs.
 * @property {string|null}   [ends_on]       Y-m-d.
 */

/**
 * An add-on badge (R134 units[].addons / org.addons; filter rooster_lms_builder_payload).
 *
 * @typedef {Object} AddonBadge
 * @property {string} key     Key.
 * @property {string} label   Label (translated).
 * @property {number} [count] Number.
 * @property {string} [url]   An address of this site.
 */

/**
 * A unit (R134 units[], R135 changed.units[]). `context: true` rows are a unit manager's ancestors shown as path only
 * (no counts, managers, add-ons; every can flag false).
 *
 * @typedef {Object} UnitNode
 * @property {NodeId}                 id              ID.
 * @property {NodeId}                 parent_id       0 for the root.
 * @property {number}                 depth           0 = the root (the organisation itself).
 * @property {number}                 position        From 1 among its siblings.
 * @property {number}                 state           1 active, 2 archived.
 * @property {string}                 name            In the editing language ('' for the root: the organisation's).
 * @property {Object<string,string>}  [names]         Translations by language, with WPML/Polylang only.
 * @property {string}                 address         Address.
 * @property {number}                 type_id         0 = the level of its depth (levels mode).
 * @property {number|null}            seat_limit      Its own seat pool, or null.
 * @property {number}                 [seats_used]    With a pool.
 * @property {string}                 [ui_template]   Its own look ('' or absent = inherited).
 * @property {number}                 members         Members of the unit itself.
 * @property {number}                 members_subtree Members of the unit and everything below it.
 * @property {Array<ManagerRow>}      managers        Managers.
 * @property {Array<AddonBadge>}      [addons]        Add-on badges or lines.
 * @property {Object<string,boolean>} can             UNIT_CAN flags.
 * @property {boolean}                [context]       An ancestor shown as path only.
 */

/**
 * A unit type (type mode; R134 types[]).
 *
 * @typedef {Object} TypeNode
 * @property {NodeId}        id                 A tmp string while a type.add is in flight.
 * @property {string}        key                Key (SB-SL: the slug of the default-language singular; it follows the
 *                                              name until edited by hand).
 * @property {string}        singular           Singular label.
 * @property {string}        plural             Plural label.
 * @property {string}        icon               A Dashicons slug (OrgTemplatesPage::ICONS).
 * @property {number}        flags              FLAGS bits.
 * @property {boolean}       top                Allowed directly under the organisation.
 * @property {Array<NodeId>} children           Child type IDs.
 * @property {string}        [manager_singular] SB-SL: what the manager of a unit of this type is called ('' = neutral).
 * @property {string}        [manager_plural]   SB-SL: the plural ('' = the neutral title).
 */

/**
 * A level (levels mode; R134 levels[]).
 *
 * @typedef {Object} LevelNode
 * @property {number} depth    0 = the organisation.
 * @property {string} singular Singular label.
 * @property {string} plural   Plural label.
 * @property {number} flags    FLAGS bits.
 */

/**
 * A look (R134 looks[]).
 *
 * @typedef {Object} LookOption
 * @property {string}        key         Key.
 * @property {string}        label       Label (translated).
 * @property {string}        description Description.
 * @property {Array<string>} swatches    3 colours.
 */

/**
 * The organisation node (R134 org).
 *
 * @typedef {Object} OrgNode
 * @property {number}                                                          id                ID.
 * @property {string}                                                          name              Name.
 * @property {Object<string,string>|null}                                      names             Translations by language.
 * @property {'levels'|'types'}                                                mode              Mode.
 * @property {string}                                                          template          The structure template applied last ('' = none).
 * @property {{unit: Object|null, cohort: Object|null, manager?: Object|null}} words             {singular, plural} or null (the
 *                                                                                               plugin's words; SB-SL: manager = the title of the
 *                                                                                               organisation's own managers, null = neutral).
 * @property {{singular: string, plural: string}}                              [manager_neutral] SB-SL: the neutral manager title.
 * @property {{multi_unit: boolean, multi_org: boolean}}                       presets           Multi-unit and multi-organisation switches.
 * @property {string}                                                          ui_template       '' = the site's look.
 * @property {number|null}                                                     seat_limit        Seat pool, or null.
 * @property {number}                                                          seats_used        Seats in use.
 * @property {Array<ManagerRow>}                                               managers          Organisation-wide managers.
 * @property {Array<AddonBadge>}                                               [addons]          Add-on badges or lines.
 * @property {Object<string,boolean>}                                          can               ORG_CAN flags.
 */

/**
 * R134's answer (the boot payload), also printed inline (Boot.payload).
 *
 * @typedef {Object} Payload
 * @property {number}            api          BUILDER_API.
 * @property {string}            rev          16 hex.
 * @property {OrgNode}           org          The organisation.
 * @property {Array<LevelNode>}  [levels]     Levels mode.
 * @property {Array<TypeNode>}   [types]      Types mode.
 * @property {number}            types_next   The next type ID.
 * @property {number}            max_depth    Deepest unit depth.
 * @property {Object}            limits       {max_types, max_paste, max_ops, max_cascade}.
 * @property {Array<UnitNode>}   units        Preorder (root first, each unit followed by its subtree).
 * @property {Array<LookOption>} looks        The looks.
 * @property {Object}            [prefs]      The viewer's `builder` prefs (SB-D17).
 * @property {string}            editing_lang The editing language.
 * @property {string}            default_lang The default language.
 */

/**
 * The model the app edits (built by model.js from a Payload, or by Pro's adapter from a template body).
 *
 * @typedef {Object} Model
 * @property {'org'|'template'}  mode        Mode.
 * @property {string}            rev         The org's rev, or String( revision ) in template mode.
 * @property {OrgNode}           org         In template mode: the template root ({id: key, name: label, …}).
 * @property {'levels'|'types'}  structure   org.mode.
 * @property {Array<LevelNode>}  levels      Levels (levels mode).
 * @property {Array<TypeNode>}   types       Types (type mode).
 * @property {Array<UnitNode>}   units       In template mode: the sections (string ids, no counts).
 * @property {Array<LookOption>} looks       The looks.
 * @property {Object}            limits      Limits.
 * @property {number}            maxDepth    Deepest unit depth.
 * @property {string}            editingLang The editing language.
 * @property {string}            defaultLang The default language.
 */

/**
 * One op of R135 (OPS). `op` plus its fields plus optional `expect`.
 *
 * @typedef {Object} Op
 * @property {string} op       Op name.
 * @property {Object} [expect] The old values (SB-D07).
 */

/**
 * One user step = one request = one undo step (SB-D03, SB-D04).
 *
 * @typedef {Object}                 Step
 * @property {string}                label        Shown in the Undo button and the toast ("Move Kitchen").
 * @property {Array<Op>}             ops          Ops.
 * @property {string}                [opKey]      Set by the queue (newOpKey()); a retry keeps it.
 * @property {string}                [coalesce]   Steps with the same key coalesce while waiting (renames of one node,
 *                                                reorders under one parent).
 * @property {function(Model):Model} [optimistic] Applies the step to the model at once.
 * @property {string}                [announce]   The live region's sentence once saved.
 * @property {boolean}               [undo]       An undo batch.
 */

/**
 * R135's 200 answer.
 *
 * @typedef {Object}                    OpsAnswer
 * @property {string}                                                                                                              rev             Revision (16 hex).
 * @property {Object<string, number>}                                                                                              ids             tmp → new ID.
 * @property {{units: Array<UnitNode>, removed: Array<number>, types?: Array<TypeNode>, levels?: Array<LevelNode>, org?: OrgNode}} changed         Changed rows.
 * @property {{ops: Array<Op>, label: string}|null}                                                                                undo            The inverse.
 * @property {string}                                                                                                              [undo_reason]   UNDO_REASONS.
 * @property {Object}                                                                                                              [impact]        A move's {members_subtree, managers_gained, managers_lost, pool_from, pool_to, addons}.
 * @property {number}                                                                                                              [members_moved] Members moved.
 * @property {{members: number, placements: number, assignments: number, reasons: Array<string>}}                                  [skipped]       An unarchive's.
 * @property {Object}                                                                                                              [tree]          The whole tree when base_rev was behind ({rev, units, types|levels, org}).
 * @property {boolean}                                                                                                             [replayed]      A retry of an op_key already applied.
 */

/**
 * A refused step, as the queue reports it.
 *
 * @typedef {Object}  StepError
 * @property {number} status  HTTP status (0 = network).
 * @property {string} code    REST code (rooster_lms_invalid, CONFLICT.*, in_use, …).
 * @property {string} message Translated.
 * @property {Object} data    {reason?, op?, expect?, tree?, uses?, …}.
 */

/**
 * An entry of the undo stack (SB-D05, SB-D15).
 *
 * @typedef {Object}        UndoEntry
 * @property {string}        label      Label (translated).
 * @property {Array<Op>}     ops        The inverse the server answered (organisation mode), or
 * @property {Object}        [snapshot] the previous template body (template mode).
 * @property {Array<NodeId>} touches    The nodes it changes (dropped when others change them).
 * @property {boolean}       [whole]    SB-FIX CORRECT-2: a snapshot of the whole body (template mode) — valid only for
 *                                      the state it was taken from, so it is dropped when others change anything.
 */

/**
 * R136's answer.
 *
 * @typedef {Object} Impact
 * @property {number}                                             members          Members of the unit itself.
 * @property {number}                                             members_subtree  Members of the subtree.
 * @property {number}                                             extras           Extra placements.
 * @property {number}                                             managers         Managers.
 * @property {number}                                             cohorts_open     Open cohorts.
 * @property {number}                                             offerings_open   Open offerings.
 * @property {number}                                             pools            Seat pools.
 * @property {{unit_id: number, label: string}|null}              moves_members_to Where members go.
 * @property {Array<number>}                                      units_affected   Unit IDs (≤ 100).
 * @property {Array<{key: string, label: string, count: number}>} addons           Add-on badges or lines.
 * @property {Object}                                             [refused]        {reason, …}.
 */

/**
 * The result of an adapter's apply() / undo().
 *
 * @typedef {Object} ApplyResult
 * @property {Model}            model    The model after the answer (merged).
 * @property {OpsAnswer|Object} answer   The raw answer (organisation mode: OpsAnswer; template mode: Pro's PUT answer).
 * @property {UndoEntry|null}   undo     The entry to push (null: not undoable; `reason` says why).
 * @property {string}           [reason] Why.
 */

/**
 * An adapter (SB-D02): the component edits a Model through it. Registered through FILTERS.adapters under its mode.
 *
 * @typedef {Object} Adapter
 * @property {string}                                           id           'org' | 'template' | an add-on's.
 * @property {Object<string, boolean>}                          capabilities CAPABILITIES → bool.
 * @property {function(Boot): Promise<Model>}                   load         The first model (from the boot, no GET when it carries the payload).
 * @property {function(Step, Model): Promise<ApplyResult>}      apply        Sends one step (organisation mode: R135 through the serial queue).
 * @property {function(UndoEntry, Model): Promise<ApplyResult>} undo         Applies an undo entry.
 * @property {function(string): Promise<Model|null>}            poll         null when `rev` is still current (R134 ?if_rev).
 * @property {function(Op): Promise<Impact>}                    [impact]     R136 (absent: dialogs ask without numbers).
 * @property {function(Model, Step): ?Model}                    [optimistic] SB-FIX BR-8: the adapter's own projection of
 *                                                                           a step on the shown model, before the
 *                                                                           server answers (template mode: a type's slug
 *                                                                           that follows its name); null = the app's.
 */

/**
 * A menu item (FILTERS.menu; §2.4). `can` answers true, false (hidden) or a string (shown disabled with that reason).
 *
 * @typedef {Object} MenuItem
 * @property {string}                                       id            ID.
 * @property {string}                                       label         Label (translated).
 * @property {string}                                       section       MENU_SECTIONS.
 * @property {function(Node, BuilderApi): (boolean|string)} [can]         true, false (hidden) or a reason (disabled).
 * @property {function(Node, BuilderApi): void}             [run]         Absent with `children`.
 * @property {Array<MenuItem>}                              [children]    A submenu.
 * @property {string}                                       [shortcut]    Shown at the right ("F2").
 * @property {string}                                       [capability]  CAPABILITIES; hidden when the adapter lacks it.
 * @property {boolean}                                      [checked]     A menuitemcheckbox.
 * @property {string}                                       [description] The disabled reason (set by menuItems()).
 * @property {boolean}                                      [disabled]    Set by menuItems().
 */

/**
 * A Details tab (FILTERS.panels). Component receives PanelProps.
 *
 * @typedef {Object} Panel
 * @property {string}                              id           ID.
 * @property {string}                              label        Label (translated).
 * @property {Function}                            Component    ( props: PanelProps ) → element.
 * @property {number}                              [order]      Free's tabs 10, 20, …; add-ons from 100.
 * @property {string}                              [capability] CAPABILITIES.
 * @property {function(Node, BuilderApi): boolean} [when]       Shown for this node.
 */

/**
 * What a menu or a panel is about.
 *
 * @typedef {Object} Node
 * @property {'unit'|'org'|'type'|'level'|'section'} kind Node kind.
 * @property {NodeId}                                id   ID.
 * @property {UnitNode|OrgNode|TypeNode|LevelNode}   data The row.
 */

/**
 * The props of every slot component (slots.js) and every panel.
 *
 * @typedef {Object} PanelProps
 * @property {Node}       node  The selected node (absent for the top bar, the checklist and the Levels pane).
 * @property {BuilderApi} api   The same value as useContext( BuilderContext ).
 * @property {string}     [tab] The panel's id (one module may serve two tabs: OrgPanel serves "org" and "template").
 */

/**
 * The boot object (window.roosterLmsBuilder; PHP Admin\Builder::boot()).
 *
 * @typedef {Object} Boot
 * @property {number}            api        BUILDER_API.
 * @property {'org'|'template'}  mode       Mode.
 * @property {number}            [orgId]    Organisation mode.
 * @property {Payload}           [payload]  Organisation mode: R134's answer (no GET at start).
 * @property {'admin'|'portal'}  [surface]  Where it is mounted.
 * @property {string}            [restRoot] Unused when apiFetch has its root middleware.
 * @property {Object}            [template] Template mode (Pro): {key, name, kind, customised, revision, body}.
 * @property {Array<LookOption>} [looks]    Template mode.
 * @property {Object}            [links]    URLs the panels link to ({members, offerings, cohorts, …}; absent ones are hidden).
 */

/**
 * What the app gives every slot and panel (BuilderContext's value; SB-T provides it, SB-P consumes it).
 *
 * @typedef {Object} BuilderApi
 * @property {Boot}                                   boot         The boot object.
 * @property {Model}                                  model        The model.
 * @property {Adapter}                                adapter      The adapter.
 * @property {function(string): boolean}              has          Whether the adapter has a capability.
 * @property {Array<NodeId>}                          selection    Selected node IDs.
 * @property {function(Array<NodeId>): void}          select       Sets the selection.
 * @property {Node|null}                              current      The selected node (the first of the selection).
 * @property {function(Step): Promise<ApplyResult>}   apply        One user step through the queue (optimistic first).
 * @property {function(Op): Promise<Impact>}          impact       R136 (or a resolved empty impact without it).
 * @property {function(): Promise<void>}              undo         The last entry.
 * @property {Array<UndoEntry>}                       undoStack    Undostack.
 * @property {string}                                 saved        SAVED_STATES.
 * @property {number}                                 waiting      Steps in the queue.
 * @property {function(string, Object=): Promise<*>}  openDialog   DIALOG_NAMES; resolves with the dialog's result (null = cancelled).
 * @property {function(string, string=): void}        announce     wp.a11y.speak( message, 'polite'|'assertive' ).
 * @property {function(string, Object=): void}        toast        {undo: boolean} adds the Undo button; {action:
 *                                                                 {label, href}} a link (SB-FIX UX-13).
 * @property {function(string): void}                 openPanel    Opens a Details tab of the current node.
 * @property {function(NodeId): void}                 focusNode    Focusnode.
 * @property {function(Payload|Model): void}          reload       Replaces the model (organisation switch, conflict).
 * @property {function(function(Model): Model): void} [patchModel] SB-FIX UX-14: changes the confirmed model locally
 *                                                                 (no step, no request; undo kept).
 */

/* ---------------------------------------------------------------------------------------------------------------
 * Context and helpers.
 * ------------------------------------------------------------------------------------------------------------- */

/**
 * The builder's React context: value = BuilderApi (SB-T's app provides it).
 */
export const BuilderContext = createContext( null );

// W2 cb0: newOpKey() lives in the shared kit (src/admin/kit/ids.js); re-exported here, unchanged.
export { newOpKey };

/**
 * The problems of an adapter ([] = valid).
 *
 * @param {*} adapter Candidate.
 * @return {Array<string>} Problems.
 */
export function adapterProblems( adapter ) {
	if ( ! adapter || 'object' !== typeof adapter ) {
		return [ 'not an object' ];
	}
	const problems = [];
	if ( 'string' !== typeof adapter.id || '' === adapter.id ) {
		problems.push( 'id' );
	}
	[ 'load', 'apply', 'undo', 'poll' ].forEach( ( name ) => {
		if ( 'function' !== typeof adapter[ name ] ) {
			problems.push( name );
		}
	} );
	if ( ! adapter.capabilities || 'object' !== typeof adapter.capabilities ) {
		problems.push( 'capabilities' );
	}
	if (
		undefined !== adapter.impact &&
		'function' !== typeof adapter.impact
	) {
		problems.push( 'impact' );
	}
	return problems;
}

/**
 * The adapters by mode: FILTERS.adapters over the base set, invalid ones dropped.
 *
 * @param {Object<string, Adapter>} base Free's adapters ({org}).
 * @param {Boot}                    boot The boot object.
 * @return {Object<string, Adapter>} Adapters.
 */
export function getAdapters( base, boot ) {
	const all = applyFilters( FILTERS.adapters, { ...base }, boot );
	const out = {};
	Object.keys( all && 'object' === typeof all ? all : {} ).forEach(
		( mode ) => {
			if ( 0 === adapterProblems( all[ mode ] ).length ) {
				out[ mode ] = all[ mode ];
			}
		}
	);
	return out;
}

/**
 * Whether an adapter has a capability (an absent capability counts as false).
 *
 * @param {Adapter} adapter    Adapter.
 * @param {string}  capability CAPABILITIES.
 * @return {boolean} Whether.
 */
export function hasCapability( adapter, capability ) {
	return !! (
		adapter &&
		adapter.capabilities &&
		adapter.capabilities[ capability ]
	);
}

/**
 * A node's menu: FILTERS.menu over free's items, cleaned — items without id/label dropped, items whose capability
 * the adapter lacks or whose `can` answers false hidden, a string `can` turned into {disabled, description}, sorted
 * by MENU_SECTIONS (stable within a section), submenus cleaned the same way (an empty submenu hides its parent).
 *
 * @param {Array<MenuItem>} base Free's items.
 * @param {Node}            node The node.
 * @param {BuilderApi}      api  The context.
 * @return {Array<MenuItem>} Items.
 */
export function menuItems( base, node, api ) {
	const items = applyFilters( FILTERS.menu, [ ...base ], node, api );
	return cleanItems( Array.isArray( items ) ? items : base, node, api );
}

/**
 * Cleans a list of menu items (menuItems()).
 *
 * @param {Array<MenuItem>} items Items.
 * @param {Node}            node  Node.
 * @param {BuilderApi}      api   Context.
 * @return {Array<MenuItem>} Items.
 */
function cleanItems( items, node, api ) {
	const order = ( item ) => {
		const i = MENU_SECTIONS.indexOf( item.section );
		return -1 === i ? MENU_SECTIONS.length : i;
	};
	const out = [];
	items.forEach( ( item, index ) => {
		if (
			! item ||
			'string' !== typeof item.id ||
			'string' !== typeof item.label ||
			'' === item.label
		) {
			return;
		}
		if (
			item.capability &&
			! hasCapability( api && api.adapter, item.capability )
		) {
			return;
		}
		const can =
			'function' === typeof item.can ? item.can( node, api ) : true;
		if ( false === can ) {
			return;
		}
		const clean = { ...item, index };
		if ( 'string' === typeof can ) {
			clean.disabled = true;
			clean.description = can;
		}
		if ( Array.isArray( item.children ) ) {
			clean.children = cleanItems( item.children, node, api );
			if ( 0 === clean.children.length ) {
				return;
			}
		} else if ( 'function' !== typeof item.run ) {
			return;
		}
		out.push( clean );
	} );
	out.sort( ( a, b ) => order( a ) - order( b ) || a.index - b.index );
	return out.map( ( { index, ...item } ) => item ); // eslint-disable-line no-unused-vars
}

/**
 * A node's Details tabs: FILTERS.panels over free's, cleaned — panels without id/label/Component dropped, those whose
 * capability the adapter lacks or whose `when` answers false hidden, sorted by `order` (default 50), one per id.
 *
 * @param {Array<Panel>} base Free's panels.
 * @param {Node}         node The node.
 * @param {BuilderApi}   api  The context.
 * @return {Array<Panel>} Panels.
 */
export function panels( base, node, api ) {
	const list = applyFilters( FILTERS.panels, [ ...base ], node, api );
	const seen = new Set();
	return ( Array.isArray( list ) ? list : base )
		.filter( ( panel ) => {
			if (
				! panel ||
				'string' !== typeof panel.id ||
				'string' !== typeof panel.label ||
				'function' !== typeof panel.Component ||
				seen.has( panel.id )
			) {
				return false;
			}
			if (
				panel.capability &&
				! hasCapability( api && api.adapter, panel.capability )
			) {
				return false;
			}
			if (
				'function' === typeof panel.when &&
				! panel.when( node, api )
			) {
				return false;
			}
			seen.add( panel.id );
			return true;
		} )
		.map( ( panel, index ) => ( { panel, index } ) )
		.sort(
			( a, b ) =>
				( a.panel.order ?? 50 ) - ( b.panel.order ?? 50 ) ||
				a.index - b.index
		)
		.map( ( { panel } ) => panel );
}

/**
 * The problems of an op against OPS ([] = valid shape): its name, the required fields, no unknown field.
 *
 * @param {Op} op Op.
 * @return {Array<string>} Problems.
 */
export function opProblems( op ) {
	if ( ! op || 'object' !== typeof op || ! OPS[ op.op ] ) {
		return [ 'op' ];
	}
	const [ required, optional ] = OPS[ op.op ];
	const fields = Object.keys( op ).filter(
		( key ) => 'op' !== key && 'expect' !== key
	);
	const problems = [];
	required.forEach( ( key ) => {
		if ( ! fields.includes( key ) ) {
			problems.push( 'missing ' + key );
		}
	} );
	fields.forEach( ( key ) => {
		if ( ! required.includes( key ) && ! optional.includes( key ) ) {
			problems.push( 'unknown ' + key );
		}
	} );
	return problems;
}

/**
 * Exposes the public API for add-ons and themes: window.roosterLms.builder = {api, FILTERS, EVENTS, OPS, FLAGS,
 * CAPABILITIES, MENU_SECTIONS, newOpKey}. index.js calls it before mounting.
 *
 * @param {Object} [target] The global object (tests pass their own).
 * @return {Object} The exposed object.
 */
export function exposeGlobal( target ) {
	const root = target || window;
	root.roosterLms = root.roosterLms || {};
	root.roosterLms.builder = Object.freeze( {
		api: BUILDER_API,
		FILTERS,
		EVENTS,
		OPS,
		FLAGS,
		CAPABILITIES,
		MENU_SECTIONS,
		PANEL_TABS,
		newOpKey,
	} );
	return root.roosterLms.builder;
}
