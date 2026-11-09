/**
 * SB-P: the template gallery (§2.2 step 1; SB-Q13: the list is the server's — portal managers get every library
 * template, customised where the site customised it, free's built-ins and the custom ones marked "offered"; site
 * staff everything). Loaded when opened: R122 GET ?templates=full (each template's types chain and sample units).
 * A card shows the label, the kind, the description, the chain of types and a sample tree drawn from the sections.
 * Resolves {template} or null. Lazy chunk org-builder-template-gallery.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Button, Dialog, Empty, FieldBox, Notice } from '../panels/ui';
import { Icon } from '../panels/icons';
import { loadTemplates } from '../panels/flows';
import {
	errorText,
	kindLabel,
	modelOf,
	orgIdOf,
	textOf,
} from '../panels/common';
import { byName } from '../collate';
import { fold } from '../fold';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The chain of types of a template ("Hotel › Department"): its `path`, else its types' singulars, else its levels'.
 *
 * @param {Object} template Template.
 * @param {string} lang     Language.
 * @return {string} Chain.
 */
export function chainOf( template, lang ) {
	if ( template.path ) {
		return template.path;
	}
	if ( Array.isArray( template.types ) && template.types.length ) {
		return template.types
			.map( ( t ) => textOf( t.singular, lang ) || t.key )
			.join( ' › ' );
	}
	return ( template.levels || [] )
		.filter( ( l ) => Number( l.depth ) > 0 )
		.map( ( l ) => textOf( l.singular, lang ) )
		.join( ' › ' );
}

/**
 * The sample tree of a template's sections, cut at `max` nodes: [{name, type, depth}] plus how many were left out.
 *
 * @param {Object} template Template.
 * @param {string} lang     Language.
 * @param {number} max      Most nodes.
 * @return {{nodes: Array<Object>, more: number}} Sample.
 */
export function sampleOf( template, lang, max = 8 ) {
	const nodes = [];
	let total = 0;
	const types = {};
	( template.types || [] ).forEach( ( t ) => {
		types[ t.key ] = t;
	} );
	const walk = ( list, depth ) => {
		( Array.isArray( list ) ? list : [] ).forEach( ( s ) => {
			total++;
			if ( nodes.length < max && depth < 3 ) {
				const type = types[ s.type ];
				nodes.push( {
					name: textOf( s.name, lang ),
					icon: type ? type.icon : '',
					depth,
				} );
			}
			walk( s.children, depth + 1 );
		} );
	};
	walk( template.sections, 0 );
	return { nodes, more: Math.max( 0, total - nodes.length ) };
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Function} props.onClose ( {template} | null ).
 * @return {Element} Dialog.
 */
export default function TemplateGalleryDialog( { api, onClose } ) {
	const model = modelOf( api );
	const lang =
		model.editingLang ||
		( document.documentElement && document.documentElement.lang ) ||
		'en';
	const [ list, setList ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const current = ( model.org && model.org.template ) || '';
	const portal = !! ( api && api.boot && 'portal' === api.boot.surface );

	useEffect( () => {
		let live = true;
		loadTemplates( orgIdOf( api ) )
			.then( ( items ) => live && setList( items ) )
			.catch( ( e ) => {
				if ( live ) {
					setList( [] );
					setError( errorText( e ) );
				}
			} );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, on open.
	}, [] );

	const q = fold( query ).trim(); // SB-FIX I18N-9.
	// SB-FX: the gallery alphabetical in the viewer's language (plan §1c), whatever order the list came in. W2-OT: the
	// built-ins first, in the server's order (Templates::ordered(): the organisation only, then organisation and locations).
	const all = list || [];
	const shown = [
		...all.filter( ( t ) => 'builtin' === t.kind ),
		...byName(
			all.filter( ( t ) => 'builtin' !== t.kind ),
			( t ) => t.label,
			lang
		),
	].filter(
		( t ) =>
			! q ||
			fold(
				[
					t.label,
					textOf( t.description, lang ),
					chainOf( t, lang ),
				].join( ' ' )
			).includes( q )
	);

	return (
		<Dialog
			title={ __( 'Choose a structure template', 'rooster-lms' ) }
			onClose={ onClose }
			size="wide"
			className="rl-obp-gallery"
			footer={
				<Button variant="outline" onClick={ () => onClose( null ) }>
					{ __( 'Cancel', 'rooster-lms' ) }
				</Button>
			}
		>
			<p className="rl-obp-help">
				{ __(
					'A template gives your organisation its kinds of unit and a first set of units. You can change everything afterwards.',
					'rooster-lms'
				) }
			</p>
			<FieldBox
				label={ __( 'Search templates', 'rooster-lms' ) }
				htmlFor="rl-obp-gallery-search"
			>
				<input
					id="rl-obp-gallery-search"
					className={ kitClass( 'rooster-lms-input' ) }
					type="search"
					value={ query }
					onChange={ ( e ) => setQuery( e.target.value ) }
				/>
			</FieldBox>
			<Notice tone="destructive">{ error }</Notice>
			{ null === list && (
				<p className="rl-obp-meta" role="status">
					{ __( 'Loading the templates…', 'rooster-lms' ) }
				</p>
			) }
			{ null !== list && ! shown.length && (
				<Empty
					title={
						q
							? sprintf(
									/* translators: %s: the search text. */
									__(
										'No template matches “%s”',
										'rooster-lms'
									),
									query
							  )
							: __(
									'No templates are offered here yet',
									'rooster-lms'
							  )
					}
				/>
			) }
			{ shown.length > 0 && (
				<p className="screen-reader-text" role="status">
					{ sprintf(
						/* translators: %d: number of templates. */
						_n(
							'%d template',
							'%d templates',
							shown.length,
							'rooster-lms'
						),
						shown.length
					) }
				</p>
			) }
			<ul className="rl-obp-cards">
				{ shown.map( ( t ) => {
					const sample = sampleOf( t, lang );
					const description = textOf( t.description, lang );
					const chain = chainOf( t, lang );
					const id = 'rl-obp-tpl-' + t.key;
					return (
						<li key={ t.key } className="rl-obp-card rl-obp-tpl">
							<div className="rl-obp-tpl__head">
								<h3 className="rl-obp-tpl__title" id={ id }>
									{ t.label || t.key }
								</h3>
								{ /* SB-FIX UX-12: the kind is the site staff's word; portal managers see "In use" only. */ }
								{ ! portal && (
									<Badge tone="secondary">
										{ kindLabel( t.kind ) }
									</Badge>
								) }
								{ t.key === current && (
									<Badge tone="success">
										{ __( 'In use', 'rooster-lms' ) }
									</Badge>
								) }
							</div>
							{ description && (
								<p className="rl-obp-tpl__desc">
									{ description }
								</p>
							) }
							{ chain && (
								<p className="rl-obp-tpl__chain">
									<span className="screen-reader-text">
										{ __(
											'Kinds of unit:',
											'rooster-lms'
										) }{ ' ' }
									</span>
									{ chain }
								</p>
							) }
							{ sample.nodes.length > 0 && (
								<ul
									className="rl-obp-tpl__tree"
									aria-label={ __(
										'Sample units',
										'rooster-lms'
									) }
								>
									{ sample.nodes.map( ( n, i ) => (
										<li
											key={ i }
											style={ {
												paddingInlineStart:
													n.depth * 14 + 'px',
											} }
										>
											<Icon slug={ n.icon } size={ 14 } />
											<span>{ n.name }</span>
										</li>
									) ) }
									{ sample.more > 0 && (
										<li className="rl-obp-muted">
											{ sprintf(
												/* translators: %d: number of further sample units. */
												_n(
													'+ %d more unit',
													'+ %d more units',
													sample.more,
													'rooster-lms'
												),
												sample.more
											) }
										</li>
									) }
								</ul>
							) }
							<p className="rl-obp-tpl__actions">
								<Button
									variant={
										t.key === current
											? 'outline'
											: 'primary'
									}
									size="sm"
									aria-describedby={ id }
									onClick={ () => onClose( { template: t } ) }
								>
									{ /* SB-FIX UX-17: the template in use is applied again (its units mapped anew). */ }
									{ t.key === current
										? __( 'Apply again…', 'rooster-lms' )
										: __(
												'Use this template',
												'rooster-lms'
										  ) }
								</Button>
							</p>
						</li>
					);
				} ) }
			</ul>
		</Dialog>
	);
}
