/**
 * Editor control of the category grid's level targets: one row per level (a number and a page), added and removed
 * with buttons. A tile at a level with a target links to that page with ?rl_cat=<category ID>.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	BaseControl,
	Button,
	Flex,
	FlexBlock,
	FlexItem,
	Notice,
	TextControl,
} from '@wordpress/components';
import PostSelect from '../shared/post-select';
import {
	MAX_LEVEL,
	MAX_TARGETS,
	addTarget,
	duplicateLevels,
	normalizeTargets,
	removeTarget,
	updateTarget,
} from './level-targets-helpers';

/**
 * @param {Object}   props
 * @param {Array}    props.value    Rows { level, pageId }.
 * @param {Function} props.onChange Receives the new rows.
 */
export default function LevelTargets( { value, onChange } ) {
	const rows = normalizeTargets( value );
	const twice = duplicateLevels( rows );
	return (
		<BaseControl
			__nextHasNoMarginBottom
			id="rooster-lms-level-targets"
			label={ __( 'Level target pages', 'rooster-lms' ) }
			help={ __(
				'A category at a level with a target page links to that page, which receives the category (a Category grid there can show its subcategories with "Subcategories of the category in the address").',
				'rooster-lms'
			) }
		>
			{ rows.map( ( row, index ) => (
				<Flex
					key={ index }
					align="flex-end"
					className="rooster-lms-level-target"
					style={ { marginBottom: '8px' } }
				>
					<FlexItem>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							type="number"
							label={ __( 'Level', 'rooster-lms' ) }
							min={ 1 }
							max={ MAX_LEVEL }
							value={ row.level }
							onChange={ ( next ) =>
								onChange(
									updateTarget( rows, index, 'level', next )
								)
							}
						/>
					</FlexItem>
					<FlexBlock>
						<PostSelect
							postType="page"
							label={ __( 'Page', 'rooster-lms' ) }
							emptyLabel={ __( 'Choose a page', 'rooster-lms' ) }
							value={ row.pageId }
							onChange={ ( next ) =>
								onChange(
									updateTarget( rows, index, 'pageId', next )
								)
							}
						/>
					</FlexBlock>
					<FlexItem>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							isDestructive
							label={ sprintf(
								/* translators: %d: category level (1 = top level). */
								__(
									'Remove the target of level %d',
									'rooster-lms'
								),
								row.level
							) }
							onClick={ () =>
								onChange( removeTarget( rows, index ) )
							}
						>
							{ __( 'Remove', 'rooster-lms' ) }
						</Button>
					</FlexItem>
				</Flex>
			) ) }
			{ twice.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: comma-separated category levels. */
						__(
							'Levels with more than one page: %s. The first one is used.',
							'rooster-lms'
						),
						twice.join( ', ' )
					) }
				</Notice>
			) }
			{ rows.length < MAX_TARGETS && (
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ () => onChange( addTarget( rows ) ) }
				>
					{ __( 'Add a level target', 'rooster-lms' ) }
				</Button>
			) }
		</BaseControl>
	);
}
