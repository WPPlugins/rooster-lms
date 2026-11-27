import { __, sprintf } from '@wordpress/i18n';
import {
	InspectorControls,
	MediaUpload,
	MediaUploadCheck,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { useEntityProp, store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';

/**
 * The site's masthead: the option rooster_lms_catalogue_masthead (a REST site setting), edited here as core's Site
 * Title block edits the site's title. The block's attributes only choose what shows and the heading level.
 */
const OPTION = 'rooster_lms_catalogue_masthead';

/** Most facts (CatalogueMasthead::MAX_FACTS). */
const MAX_FACTS = 8;

const EMPTY = { title: '', lead: '', facts: [], image: 0 };

export default function Edit( { attributes, setAttributes } ) {
	const { headingLevel, showLead, showFacts, showImage } = attributes;
	const [ stored, setStored ] = useEntityProp( 'root', 'site', OPTION );
	const masthead = { ...EMPTY, ...( stored || {} ) };
	const facts = Array.isArray( masthead.facts ) ? masthead.facts : [];
	const canEdit = useSelect(
		( select ) =>
			!! select( coreStore ).canUser( 'update', {
				kind: 'root',
				name: 'site',
			} ),
		[]
	);
	const media = useSelect(
		( select ) =>
			masthead.image
				? select( coreStore ).getMedia( masthead.image, {
						context: 'view',
				  } )
				: null,
		[ masthead.image ]
	);
	const update = ( change ) => setStored( { ...masthead, ...change } );
	const setFact = ( index, change ) =>
		update( {
			facts: facts.map( ( fact, i ) =>
				i === index ? { ...fact, ...change } : fact
			),
		} );
	const Heading = `h${ Math.max( 1, Math.min( 3, headingLevel || 1 ) ) }`;
	const blockProps = useBlockProps( {
		className: 'rooster-lms rooster-lms-catalogue-masthead',
	} );
	const title = masthead.title || __( 'Courses', 'rooster-lms' );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Masthead', 'rooster-lms' ) }>
					<p>
						{ __(
							'The words and the photograph are the site’s: every catalogue masthead shows them, the course archive’s too. A course category’s page shows that category instead.',
							'rooster-lms'
						) }
					</p>
					{ ! canEdit && (
						<p>
							{ __(
								'Only a site administrator can change them.',
								'rooster-lms'
							) }
						</p>
					) }
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Title', 'rooster-lms' ) }
						help={ __(
							'Empty: the course archive’s name.',
							'rooster-lms'
						) }
						value={ masthead.title }
						disabled={ ! canEdit }
						onChange={ ( value ) => update( { title: value } ) }
					/>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Lead', 'rooster-lms' ) }
						value={ masthead.lead }
						disabled={ ! canEdit }
						onChange={ ( value ) => update( { lead: value } ) }
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Facts', 'rooster-lms' ) }
					initialOpen={ false }
				>
					{ facts.map( ( fact, index ) => (
						<div
							key={ index }
							className="rooster-lms-catalogue-masthead__edit-fact"
						>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ sprintf(
									/* translators: %d: the fact's number. */
									__( 'Fact %d: name', 'rooster-lms' ),
									index + 1
								) }
								value={ fact.label || '' }
								disabled={ ! canEdit }
								onChange={ ( value ) =>
									setFact( index, { label: value } )
								}
							/>
							<TextareaControl
								__nextHasNoMarginBottom
								label={ sprintf(
									/* translators: %d: the fact's number. */
									__( 'Fact %d: text', 'rooster-lms' ),
									index + 1
								) }
								rows={ 2 }
								value={ fact.text || '' }
								disabled={ ! canEdit }
								onChange={ ( value ) =>
									setFact( index, { text: value } )
								}
							/>
							<Button
								variant="link"
								isDestructive
								disabled={ ! canEdit }
								onClick={ () =>
									update( {
										facts: facts.filter(
											( _, i ) => i !== index
										),
									} )
								}
							>
								{ __( 'Remove this fact', 'rooster-lms' ) }
							</Button>
						</div>
					) ) }
					{ facts.length < MAX_FACTS && (
						<Button
							variant="secondary"
							disabled={ ! canEdit }
							onClick={ () =>
								update( {
									facts: [
										...facts,
										{ label: '', text: '' },
									],
								} )
							}
						>
							{ __( 'Add a fact', 'rooster-lms' ) }
						</Button>
					) }
				</PanelBody>
				<PanelBody
					title={ __( 'Photograph', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<MediaUploadCheck>
						<MediaUpload
							allowedTypes={ [ 'image' ] }
							value={ masthead.image || 0 }
							onSelect={ ( item ) =>
								update( { image: item && item.id ? item.id : 0 } )
							}
							render={ ( { open } ) => (
								<Button
									variant="secondary"
									disabled={ ! canEdit }
									onClick={ open }
								>
									{ masthead.image
										? __(
												'Replace the photograph',
												'rooster-lms'
										  )
										: __(
												'Choose a photograph',
												'rooster-lms'
										  ) }
								</Button>
							) }
						/>
					</MediaUploadCheck>
					{ !! masthead.image && (
						<Button
							variant="link"
							isDestructive
							disabled={ ! canEdit }
							onClick={ () => update( { image: 0 } ) }
						>
							{ __( 'Remove the photograph', 'rooster-lms' ) }
						</Button>
					) }
				</PanelBody>
				<PanelBody title={ __( 'Display', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Title heading level', 'rooster-lms' ) }
						help={ __(
							'1: the page’s main heading, as on the course archive.',
							'rooster-lms'
						) }
						value={ String( headingLevel || 1 ) }
						options={ [ 1, 2, 3 ].map( ( n ) => ( {
							value: String( n ),
							label: `H${ n }`,
						} ) ) }
						onChange={ ( value ) =>
							setAttributes( { headingLevel: Number( value ) } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the lead', 'rooster-lms' ) }
						checked={ showLead }
						onChange={ ( value ) =>
							setAttributes( { showLead: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the facts', 'rooster-lms' ) }
						checked={ showFacts }
						onChange={ ( value ) =>
							setAttributes( { showFacts: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the photograph', 'rooster-lms' ) }
						checked={ showImage }
						onChange={ ( value ) =>
							setAttributes( { showImage: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<header { ...blockProps }>
				<Heading className="rooster-lms-catalogue-masthead__title">
					{ title }
				</Heading>
				{ showLead && !! masthead.lead && (
					<p className="rooster-lms-catalogue-masthead__lead">
						{ masthead.lead }
					</p>
				) }
				{ showImage && media && media.source_url && (
					<figure className="rooster-lms-catalogue-masthead__image">
						<img
							className="rooster-lms-catalogue-masthead__photo"
							src={ media.source_url }
							alt={ media.alt_text || '' }
						/>
					</figure>
				) }
				{ showFacts && facts.length > 0 && (
					<dl className="rooster-lms-catalogue-masthead__facts">
						{ facts.map( ( fact, index ) => (
							<div
								key={ index }
								className="rooster-lms-catalogue-masthead__fact"
							>
								<dt className="rooster-lms-catalogue-masthead__fact-label">
									{ fact.label }
								</dt>
								<dd className="rooster-lms-catalogue-masthead__fact-text">
									{ fact.text }
								</dd>
							</div>
						) ) }
					</dl>
				) }
			</header>
		</>
	);
}
