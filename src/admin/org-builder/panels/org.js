/**
 * SB-P: the organisation node's "Details" tab (`org`) and its "Template" tab (`template`), one module told apart by
 * the `tab` prop (slots.js). Details: name, the structure kind (levels ↔ unit types by choice: asks, not undoable),
 * the organisation's words for a unit and a cohort (org.words), the multi-unit and multi-organisation switches
 * (org.presets). Template: the structure template applied last and "Apply another template…" (gallery → mapping;
 * not undoable). In template mode (Pro) the root is the template: its label, kind and words.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Compound,
	CompoundPart,
	FieldGroup,
	Notice,
	Section,
	Toggle,
} from './ui';
import { applyTemplate, switchMode } from './flows';
import { languageName } from './details';
import {
	applyStep,
	errorText,
	kindLabel,
	modelOf,
	num,
	orgIdOf,
	patchOrg,
	realUnits,
	rest,
	sameId,
	unitsOf,
	useApi,
} from './common';
import { kitClass } from '../../kit/chrome-kit';

export { kindLabel };

/**
 * One word of the organisation ({singular, plural}; both empty = the plugin's word): one form, both forms of the word
 * saved together in one step (org.words), so a half-written word is never sent.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      BuilderApi.
 * @param {Object}   props.org      Organisation node.
 * @param {string}   props.which    unit | cohort | manager (SB-SL: what the organisation's own managers are called).
 * @param {string}   props.title    Legend.
 * @param {boolean}  props.editable May edit.
 * @param {string}   [props.help]   A line under the legend.
 * @param {Function} [props.step]   word|null → the step to send instead of org.words (SB-FIX CORRECT-6).
 * @return {Element} Form.
 */
function Word( { api, org, which, title, editable, help, step } ) {
	const words = org.words || {};
	const saved = words[ which ] || { singular: '', plural: '' };
	const [ singular, setSingular ] = useState( saved.singular || '' );
	const [ plural, setPlural ] = useState( saved.plural || '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		setSingular( saved.singular || '' );
		setPlural( saved.plural || '' );
	}, [ saved.singular, saved.plural ] );
	const changed =
		singular.trim() !== ( saved.singular || '' ) ||
		plural.trim() !== ( saved.plural || '' );
	const submit = ( event ) => {
		event.preventDefault();
		const one = singular.trim();
		const many = plural.trim();
		if ( ( one && ! many ) || ( many && ! one ) ) {
			setError(
				__(
					"Fill in both forms, or leave both empty for the plugin's word.",
					'rooster-lms'
				)
			);
			return;
		}
		const word = one ? { singular: one, plural: many } : null;
		setError( '' );
		setBusy( true );
		const labels = {
			unit: __( 'Change the word for a unit', 'rooster-lms' ),
			cohort: __( 'Change the word for a cohort', 'rooster-lms' ),
			manager: __(
				"Change the title of the organisation's managers",
				'rooster-lms'
			),
		};
		applyStep(
			api,
			step
				? step( word )
				: {
						label: labels[ which ] || labels.unit,
						ops: [ { op: 'org.words', [ which + '_word' ]: word } ],
						optimistic: patchOrg( {
							words: { ...words, [ which ]: word },
						} ),
				  }
		)
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const id = 'rl-obp-word-' + which;
	return (
		<form className="rl-obp-form" onSubmit={ submit }>
			<FieldGroup label={ title } help={ help }>
				{ /* One row, its two parts (the library's compound row, M1). */ }
				<Compound className="rl-obp-form__row">
					<CompoundPart
						label={ __( 'Singular', 'rooster-lms' ) }
						rowLabel={ title }
						htmlFor={ id + '-one' }
					>
						<input
							id={ id + '-one' }
							className={ kitClass( 'rooster-lms-input' ) }
							maxLength={ 60 }
							value={ singular }
							readOnly={ ! editable }
							onChange={ ( e ) => setSingular( e.target.value ) }
						/>
					</CompoundPart>
					<CompoundPart
						label={ __( 'Plural', 'rooster-lms' ) }
						rowLabel={ title }
						htmlFor={ id + '-many' }
					>
						<input
							id={ id + '-many' }
							className={ kitClass( 'rooster-lms-input' ) }
							maxLength={ 60 }
							value={ plural }
							readOnly={ ! editable }
							onChange={ ( e ) => setPlural( e.target.value ) }
						/>
					</CompoundPart>
				</Compound>
			</FieldGroup>
			{ editable && changed && (
				<p className="rl-obp-actions">
					<Button
						type="submit"
						variant="primary"
						size="sm"
						disabled={ busy }
					>
						{ __( 'Save', 'rooster-lms' ) }
					</Button>
				</p>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</form>
	);
}

/**
 * SB-FIX CORRECT-6: under an apparent root unit the builder's organisation is that unit (the payload's
 * org.words.manager is its type's title), so the managers' title is edited on its type (type.update with the old
 * titles as `expect`); in depth mode (levels have no titles) it is read only. Null without an apparent root unit.
 *
 * @param {Object} model Model.
 * @return {?{title: string, help: string, step: ?Function}} The field's title, help line and step.
 */
export function topManager( model ) {
	const ar = model && model.apparentRoot && model.apparentRoot.unit_id;
	if ( ! ar ) {
		return null;
	}
	const top = unitsOf( model ).find( ( u ) => sameId( u.id, ar ) ) || {};
	const type =
		'types' === model.structure
			? ( model.types || [] ).find( ( t ) => sameId( t.id, top.type_id ) )
			: null;
	const title = sprintf(
		/* translators: %s: the name of the unit at the top of the structure. */
		__( 'What the managers of %s are called', 'rooster-lms' ),
		top.name || ( model.org && model.org.name ) || ''
	);
	if ( ! type ) {
		return {
			title,
			help: __(
				'Levels have no titles of their own: the managers here take the neutral title.',
				'rooster-lms'
			),
			step: null,
		};
	}
	return {
		title,
		help: sprintf(
			/* translators: %s: a unit type's name. */
			__(
				'The title of its type, %s (also in the Levels pane).',
				'rooster-lms'
			),
			type.singular
		),
		step: ( word ) => {
			const next = {
				manager_singular: word ? word.singular : '',
				manager_plural: word ? word.plural : '',
			};
			return {
				label: sprintf(
					/* translators: %s: a unit type's name. */
					__( 'Change the manager title of %s', 'rooster-lms' ),
					type.singular
				),
				ops: [
					{
						op: 'type.update',
						id: type.id,
						...next,
						expect: {
							manager_singular: type.manager_singular || '',
							manager_plural: type.manager_plural || '',
						},
					},
				],
				optimistic: ( m ) => ( {
					...m,
					types: ( m.types || [] ).map( ( t ) =>
						sameId( t.id, type.id ) ? { ...t, ...next } : t
					),
					org: {
						...( m.org || {} ),
						words: {
							...( ( m.org && m.org.words ) || {} ),
							manager: word,
						},
					},
				} ),
			};
		},
	};
}

/**
 * SB-FIX UX-2: what lies above an apparent root unit, for the organisation panel — the true organisation's name (site
 * administrators in wp-admin get the path; '' elsewhere) and whether it is hidden (the portal: the organisation-wide
 * switches, the structure mode and template apply are not the builder's there; the server refuses them too). Null
 * without an apparent root unit.
 *
 * @param {Object} model Model.
 * @return {?{name: string, hidden: boolean}} Above.
 */
export function rootAbove( model ) {
	const ar = model && model.apparentRoot;
	if ( ! ar || ! ar.unit_id ) {
		return null;
	}
	const path = Array.isArray( ar.path ) ? ar.path : [];
	const first = path.find( ( step ) => 'org' === step.kind ) || path[ 0 ];
	return {
		name: first ? String( first.name || '' ) : '',
		hidden: ! path.length,
	};
}

/**
 * The words editor (unit word, cohort word).
 *
 * @param {Object}  props          Props.
 * @param {Object}  props.api      BuilderApi.
 * @param {Object}  props.org      Organisation node.
 * @param {boolean} props.editable May edit.
 * @return {Element} Editor.
 */
function Words( { api, org, editable } ) {
	const model = modelOf( api );
	const manager = topManager( model );
	return (
		<Section
			title={ __( 'Words', 'rooster-lms' ) }
			help={ __(
				"The organisation's own words, shown to its people instead of the plugin's. Empty: the plugin's words.",
				'rooster-lms'
			) }
		>
			<Word
				api={ api }
				org={ org }
				which="unit"
				editable={ editable }
				title={ __( 'The word for a unit', 'rooster-lms' ) }
			/>
			<Word
				api={ api }
				org={ org }
				which="cohort"
				editable={ editable }
				title={ __( 'The word for a cohort', 'rooster-lms' ) }
			/>
			{ manager ? (
				<Word
					api={ api }
					org={ org }
					which="manager"
					editable={ editable && !! manager.step }
					title={ manager.title }
					help={ manager.help }
					step={ manager.step }
				/>
			) : (
				<Word
					api={ api }
					org={ org }
					which="manager"
					editable={ editable }
					title={ __(
						"What the organisation's managers are called (e.g. Group director)",
						'rooster-lms'
					) }
				/>
			) }
		</Section>
	);
}

/**
 * The tab ("org" or "template").
 *
 * @param {Object} props     PanelProps.
 * @param {string} props.tab Tab id.
 * @return {Element} Tab.
 */
export default function OrgPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const tab = props.tab || 'org';
	const org = model.org || {};
	const orgCan = org.can || {};
	const templateMode = 'template' === model.mode;
	const [ error, setError ] = useState( '' );
	const [ templates, setTemplates ] = useState( null );
	const orgId = orgIdOf( api );
	// SB-FIX UX-2: under an apparent root unit these settings are the whole organisation's.
	const above = templateMode ? null : rootAbove( model );
	const orgWide = ! above || ! above.hidden;

	useEffect( () => {
		if ( 'template' !== tab || templateMode || ! orgId || ! org.template ) {
			return;
		}
		let live = true;
		rest( `orgs/${ orgId }/levels` )
			.then(
				( answer ) =>
					live && setTemplates( ( answer && answer.templates ) || [] )
			)
			.catch( () => live && setTemplates( [] ) );
		return () => {
			live = false;
		};
	}, [ tab, templateMode, orgId, org.template ] );

	const presets = org.presets || {};
	const setPreset = ( key, value ) => {
		setError( '' );
		applyStep( api, {
			label:
				'multi_unit' === key
					? __( 'Change "Several units per member"', 'rooster-lms' )
					: __(
							'Change "Several organisations per person"',
							'rooster-lms'
					  ),
			ops: [ { op: 'org.presets', [ key ]: value } ],
			optimistic: patchOrg( { presets: { ...presets, [ key ]: value } } ),
		} ).catch( ( e ) => setError( errorText( e ) ) );
	};

	if ( 'template' === tab ) {
		const tpl = ( api && api.boot && api.boot.template ) || null;
		if ( templateMode ) {
			return (
				<div className="rl-obp-panel rl-obp-panel--template">
					<Section title={ org.name || ( tpl && tpl.name ) }>
						<p>
							<Badge
								tone={
									'customised' ===
									( org.kind || ( tpl && tpl.kind ) )
										? 'warning'
										: 'secondary'
								}
							>
								{ kindLabel( org.kind || ( tpl && tpl.kind ) ) }
							</Badge>
						</p>
						<p className="rl-obp-help">
							{ __(
								'Organisations that apply this template get a copy of its unit types, sample units, words and default look.',
								'rooster-lms'
							) }
						</p>
					</Section>
				</div>
			);
		}
		const applied = org.template
			? (
					( templates || [] ).find(
						( t ) => t.key === org.template
					) || {}
			  ).label || org.template
			: '';
		return (
			<div className="rl-obp-panel rl-obp-panel--template">
				<Section
					title={ __( 'Structure template', 'rooster-lms' ) }
					help={ __(
						'A template gives the organisation its kinds of unit and a first set of units. Applying one copies it: later changes are yours.',
						'rooster-lms'
					) }
				>
					<p className="rl-obp-meta">
						<span className="rl-obp-meta__label">
							{ __( 'Applied', 'rooster-lms' ) }
						</span>{ ' ' }
						{ applied || __( 'None yet', 'rooster-lms' ) }
					</p>
					{ ! orgWide && (
						<Notice tone="info">
							{ __(
								'A template applies to the whole organisation above this structure: site administrators apply it.',
								'rooster-lms'
							) }
						</Notice>
					) }
					{ orgWide && orgCan.template && (
						<p className="rl-obp-actions">
							<Button
								variant="primary"
								size="sm"
								onClick={ () => applyTemplate( api ) }
							>
								{ org.template
									? __(
											'Apply another template…',
											'rooster-lms'
									  )
									: __(
											'Choose a template…',
											'rooster-lms'
									  ) }
							</Button>
						</p>
					) }
					{ orgWide && ! orgCan.template && (
						<Notice tone="info">
							{ __(
								"Only the organisation's managers can apply a template.",
								'rooster-lms'
							) }
						</Notice>
					) }
					{ realUnits( model ).length > 0 &&
						orgCan.template &&
						orgWide && (
							<p className="rl-obp-help">
								{ __(
									"With units already in place, you choose what each kind of unit becomes before anything changes. Applying a template can't be undone.",
									'rooster-lms'
								) }
							</p>
						) }
				</Section>
			</div>
		);
	}

	const translations =
		org.names && 'object' === typeof org.names
			? Object.keys( org.names ).filter( ( k ) => org.names[ k ] )
			: [];
	const types = 'types' === model.structure;
	return (
		<div className="rl-obp-panel rl-obp-panel--org">
			<div className="rl-obp-panel__lead">
				<div>
					<p className="rl-obp-panel__kind">
						{ templateMode
							? __( 'Template', 'rooster-lms' )
							: __( 'Organisation', 'rooster-lms' ) }
					</p>
					<p className="rl-obp-panel__name">
						{ ( above && above.name ) || org.name }
					</p>
				</div>
			</div>
			{ above && (
				<Notice tone="info">
					{ above.name
						? sprintf(
								/* translators: %s: the name of the organisation above the apparent root. */
								__(
									'These settings belong to the whole organisation «%s», above the apparent root.',
									'rooster-lms'
								),
								above.name
						  )
						: __(
								'The kinds of unit, the presets and the template belong to the whole organisation above this structure: site administrators change them.',
								'rooster-lms'
						  ) }
				</Notice>
			) }
			{ ! templateMode && (
				<dl className="rl-obp-facts">
					<div>
						<dt>{ __( 'ID', 'rooster-lms' ) }</dt>
						<dd>{ '#' + org.id }</dd>
					</div>
					<div>
						<dt>{ __( 'Units', 'rooster-lms' ) }</dt>
						<dd>{ num( realUnits( model ).length ) }</dd>
					</div>
					{ translations.map( ( code ) => (
						<div key={ code }>
							<dt lang={ code }>{ languageName( code ) }</dt>
							<dd lang={ code }>{ org.names[ code ] }</dd>
						</div>
					) ) }
				</dl>
			) }
			<Section
				title={ __( 'Kinds of unit', 'rooster-lms' ) }
				help={
					types
						? __(
								'Unit types: each type decides what it allows and which types it may contain.',
								'rooster-lms'
						  )
						: __(
								'Levels: every unit at one depth is of the same kind and holds the next level.',
								'rooster-lms'
						  )
				}
			>
				{ ! templateMode && orgCan.types && orgWide && (
					<p className="rl-obp-actions">
						<Button
							variant="outline"
							size="sm"
							onClick={ () =>
								switchMode( api, types ? 'levels' : 'types' )
							}
						>
							{ types
								? __( 'Go back to levels…', 'rooster-lms' )
								: __( 'Use unit types…', 'rooster-lms' ) }
						</Button>
					</p>
				) }
			</Section>
			<Words
				api={ api }
				org={ org }
				editable={ templateMode || !! orgCan.words }
			/>
			<Section title={ __( 'Presets', 'rooster-lms' ) }>
				<Toggle
					label={ __( 'Several units per member', 'rooster-lms' ) }
					help={ __(
						'A member can be placed at more than one unit.',
						'rooster-lms'
					) }
					checked={ !! presets.multi_unit }
					disabled={
						! ( templateMode || ( orgCan.presets && orgWide ) )
					}
					onChange={ ( v ) => setPreset( 'multi_unit', v ) }
				/>
				<Toggle
					label={ __(
						'Several organisations per person',
						'rooster-lms'
					) }
					help={
						! templateMode && false === org.multi_org_switch
							? __(
									'Switched on and off by site administrators',
									'rooster-lms'
							  )
							: __(
									'A person can also belong to other organisations. Only some people may switch this.',
									'rooster-lms'
							  )
					}
					checked={ !! presets.multi_org }
					disabled={
						! (
							templateMode ||
							( orgCan.presets &&
								orgWide &&
								false !== org.multi_org_switch )
						)
					}
					onChange={ ( v ) => setPreset( 'multi_org', v ) }
				/>
				<Notice tone="destructive">{ error }</Notice>
			</Section>
		</div>
	);
}
