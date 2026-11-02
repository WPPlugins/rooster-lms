/**
 * MA track Q (MS-ALIGN-PLAN §4.11): the question's image and the images of its options or match sides (MQ-4), its
 * hint (MQ-5, translated with the block like its other texts) and, in a question bank, its question category (MQ-2,
 * R250). Images are media-library attachment IDs.
 */
import { __, sprintf } from '@wordpress/i18n';
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	SelectControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * One image picker: the chosen attachment's ID and a button to choose, replace or remove it.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.label    What the image belongs to.
 * @param {number}   props.value    Attachment ID (0 = none).
 * @param {Function} props.onChange Receives the new ID (0 = removed).
 * @return {Element} The picker.
 */
function ImagePicker( { label, value, onChange } ) {
	const id = Number( value ) || 0;
	return (
		<div className="rooster-lms-question__image-picker">
			<span>{ label }</span>{ ' ' }
			<MediaUploadCheck>
				<MediaUpload
					allowedTypes={ [ 'image' ] }
					value={ id || undefined }
					onSelect={ ( media ) =>
						onChange( media && media.id ? Number( media.id ) : 0 )
					}
					render={ ( { open } ) => (
						<Button
							variant="secondary"
							size="small"
							onClick={ open }
						>
							{ id
								? sprintf(
										/* translators: %d: attachment ID of the chosen image. */
										__(
											'Replace image #%d',
											'rooster-lms'
										),
										id
								  )
								: __( 'Choose image', 'rooster-lms' ) }
						</Button>
					) }
				/>
			</MediaUploadCheck>
			{ id > 0 && (
				<Button
					variant="link"
					isDestructive
					size="small"
					onClick={ () => onChange( 0 ) }
				>
					{ __( 'Remove', 'rooster-lms' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * QT S8 (N3): the question's sound or video (an attachment id).
 *
 * @param {Object}   props          Props.
 * @param {number}   props.value    Attachment ID (0 = none).
 * @param {Function} props.onChange Receives the new ID.
 * @return {Element} The picker.
 */
function FilePicker( { value, onChange } ) {
	const id = Number( value ) || 0;
	return (
		<div className="rooster-lms-question__image-picker">
			<span>{ __( 'Sound or video', 'rooster-lms' ) }</span>{ ' ' }
			<MediaUploadCheck>
				<MediaUpload
					allowedTypes={ [ 'audio', 'video' ] }
					value={ id || undefined }
					onSelect={ ( media ) =>
						onChange( media && media.id ? Number( media.id ) : 0 )
					}
					render={ ( { open } ) => (
						<Button
							variant="secondary"
							size="small"
							onClick={ open }
						>
							{ id
								? sprintf(
										/* translators: %d: attachment ID of the chosen file. */
										__( 'Replace file #%d', 'rooster-lms' ),
										id
								  )
								: __(
										'Choose a sound or a video',
										'rooster-lms'
								  ) }
						</Button>
					) }
				/>
			</MediaUploadCheck>
			{ id > 0 && (
				<Button
					variant="link"
					isDestructive
					size="small"
					onClick={ () => onChange( 0 ) }
				>
					{ __( 'Remove', 'rooster-lms' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * The panel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {boolean}  props.bank          Whether the quiz is a question bank.
 * @return {Element} The panel.
 */
export default function MediaPanel( { attributes, setAttributes, bank } ) {
	const { qtype, image, hint, options, pairs, category } = attributes;
	const [ categories, setCategories ] = useState( [] );
	useEffect( () => {
		if ( ! bank ) {
			return;
		}
		apiFetch( { path: '/rooster-lms/v1/question-categories' } )
			.then( ( res ) =>
				setCategories(
					Array.isArray( res && res.items ) ? res.items : []
				)
			)
			.catch( () => setCategories( [] ) );
	}, [ bank ] );
	const usesOptions = [ 'single', 'multiple', 'truefalse', 'order' ].includes(
		qtype
	);
	const setOption = ( i, id ) =>
		setAttributes( {
			options: ( options || [] ).map( ( o, j ) =>
				j === i ? { ...o, image: id || undefined } : o
			),
		} );
	const setPair = ( i, field, id ) =>
		setAttributes( {
			pairs: ( pairs || [] ).map( ( p, j ) =>
				j === i ? { ...p, [ field ]: id || undefined } : p
			),
		} );
	return (
		<PanelBody
			title={ __( 'Images and hint', 'rooster-lms' ) }
			initialOpen={ false }
		>
			<ImagePicker
				label={ __( 'Question image', 'rooster-lms' ) }
				value={ image }
				onChange={ ( id ) => setAttributes( { image: id } ) }
			/>
			<FilePicker
				value={ attributes.media }
				onChange={ ( id ) => setAttributes( { media: id } ) }
			/>
			{ usesOptions &&
				( options || [] ).map( ( o, i ) => (
					<ImagePicker
						key={ o.uuid || i }
						label={ sprintf(
							/* translators: %d: number of the answer option. */
							__( 'Option %d', 'rooster-lms' ),
							i + 1
						) }
						value={ o.image }
						onChange={ ( id ) => setOption( i, id ) }
					/>
				) ) }
			{ qtype === 'match' &&
				( pairs || [] ).map( ( p, i ) => (
					<div key={ p.uuid || i }>
						<ImagePicker
							label={ sprintf(
								/* translators: %d: number of the pair. */
								__( 'Pair %d, left', 'rooster-lms' ),
								i + 1
							) }
							value={ p.image }
							onChange={ ( id ) => setPair( i, 'image', id ) }
						/>
						<ImagePicker
							label={ sprintf(
								/* translators: %d: number of the pair. */
								__( 'Pair %d, right', 'rooster-lms' ),
								i + 1
							) }
							value={ p.matchImage }
							onChange={ ( id ) =>
								setPair( i, 'matchImage', id )
							}
						/>
					</div>
				) ) }
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Hint', 'rooster-lms' ) }
				help={ __(
					'Learners can open it while they answer.',
					'rooster-lms'
				) }
				value={ hint || '' }
				onChange={ ( value ) => setAttributes( { hint: value } ) }
			/>
			{ bank && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Question category', 'rooster-lms' ) }
					help={ __(
						'Quizzes can draw questions of one category from this bank.',
						'rooster-lms'
					) }
					value={ String( Number( category ) || 0 ) }
					options={ [
						{ label: __( 'None', 'rooster-lms' ), value: '0' },
						...categories.map( ( c ) => ( {
							label: c.name,
							value: String( c.id ),
						} ) ),
					] }
					onChange={ ( value ) =>
						setAttributes( { category: Number( value ) || 0 } )
					}
				/>
			) }
		</PanelBody>
	);
}
