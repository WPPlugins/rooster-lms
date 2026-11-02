/**
 * Editor control: an ordered list of picked IDs (a CSV attribute of the persons blocks) — the picked items with Move
 * up / Move down / Remove buttons (keyboard operable, announced with wp.a11y.speak) and a type-ahead to add one. The
 * options come sorted alphabetically from their source (persons-sources.js).
 */
import { __, sprintf } from '@wordpress/i18n';
import { BaseControl, Button, ComboboxControl } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { useInstanceId } from '@wordpress/compose';
import { useMemo } from '@wordpress/element';
import {
	addId,
	filterOptions,
	moveId,
	parseIds,
	pickedOptions,
	removeId,
} from './persons-helpers';

/**
 * @param {Object}   props
 * @param {string}   props.label         Control label.
 * @param {string}   [props.help]        Help text.
 * @param {string}   props.value         CSV of IDs.
 * @param {Function} props.onChange      Receives the new CSV.
 * @param {Array}    props.options       Known options {id, label, hint?}, sorted.
 * @param {Function} [props.onSearch]    Receives the typed text (server search).
 * @param {boolean}  [props.ordered]     Whether the order matters (Move buttons).
 * @param {string}   [props.placeholder] Placeholder of the type-ahead.
 */
export default function IdListControl( {
	label,
	help,
	value,
	onChange,
	options,
	onSearch,
	ordered = true,
	placeholder,
} ) {
	const id = useInstanceId( IdListControl, 'rooster-lms-id-list' );
	const ids = parseIds( value );
	const picked = pickedOptions( ids, options );
	const choices = useMemo(
		() =>
			options
				.filter( ( o ) => ! ids.includes( Number( o.id ) ) )
				.map( ( o ) => ( {
					value: String( o.id ),
					label: o.hint ? `${ o.label } — ${ o.hint }` : o.label,
				} ) ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the CSV stands for the IDs.
		[ options, value ]
	);
	const move = ( index, delta ) => {
		onChange( moveId( value, index, delta ) );
		speak(
			sprintf(
				/* translators: 1: an item's name, 2: its new position, 3: the number of items. */
				__( '%1$s moved to position %2$d of %3$d.', 'rooster-lms' ),
				picked[ index ].label,
				index + delta + 1,
				picked.length
			)
		);
	};
	return (
		<BaseControl
			__nextHasNoMarginBottom
			id={ id }
			label={ label }
			help={ help }
		>
			{ picked.length > 0 && (
				<ul className="rooster-lms-id-list" aria-label={ label }>
					{ picked.map( ( item, index ) => (
						<li
							key={ item.id }
							className="rooster-lms-id-list__item"
						>
							<span className="rooster-lms-id-list__label">
								{ item.label }
							</span>
							{ ordered && (
								<>
									<Button
										size="small"
										icon="arrow-up-alt2"
										label={ sprintf(
											/* translators: %s: an item's name. */
											__( 'Move %s up', 'rooster-lms' ),
											item.label
										) }
										disabled={ index === 0 }
										accessibleWhenDisabled
										onClick={ () => move( index, -1 ) }
									/>
									<Button
										size="small"
										icon="arrow-down-alt2"
										label={ sprintf(
											/* translators: %s: an item's name. */
											__( 'Move %s down', 'rooster-lms' ),
											item.label
										) }
										disabled={ index === picked.length - 1 }
										accessibleWhenDisabled
										onClick={ () => move( index, 1 ) }
									/>
								</>
							) }
							<Button
								size="small"
								icon="no-alt"
								label={ sprintf(
									/* translators: %s: an item's name. */
									__( 'Remove %s', 'rooster-lms' ),
									item.label
								) }
								onClick={ () => {
									onChange( removeId( value, item.id ) );
									speak(
										sprintf(
											/* translators: %s: an item's name. */
											__( '%s removed.', 'rooster-lms' ),
											item.label
										)
									);
								} }
							/>
						</li>
					) ) }
				</ul>
			) }
			<ComboboxControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Add', 'rooster-lms' ) }
				hideLabelFromVision
				value={ null }
				options={ choices }
				placeholder={
					placeholder || __( 'Type to search', 'rooster-lms' )
				}
				onFilterValueChange={ ( text ) => onSearch && onSearch( text ) }
				onChange={ ( next ) => {
					if ( next ) {
						onChange( addId( value, parseInt( next, 10 ) ) );
					}
				} }
			/>
		</BaseControl>
	);
}

/**
 * The options matching a search, for sources read whole (client-side search).
 *
 * @param {Array}  options Options.
 * @param {string} search  Text.
 * @return {Array} Options.
 */
export function searched( options, search ) {
	return filterOptions( options, search );
}
