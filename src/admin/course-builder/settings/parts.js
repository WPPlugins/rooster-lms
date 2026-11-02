/**
 * W2 cb2: shared parts of the Settings sections — the loading / error state of a section's read, the write of a
 * field group kept in the Settings tab's own data (R206 course details: levels, badges, texts, points …), the point
 * list editor and small helpers.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Skeleton } from '../../kit/frame';
import { Button, Notice } from '../../kit/ui';
import { FieldRow } from '../../kit/fields';
import { SortableList, moveItem } from '../../kit/reorder-list';
import { coursePath, saveGroup, withRevs } from './store';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The state of a section's read: a skeleton, the error with Try again, or the children.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.state    useSection() state.
 * @param {Function} props.children ( data ) → content.
 * @return {Element} Content.
 */
export function Loaded( { state, children } ) {
	if ( state.error && ! state.data ) {
		return (
			<Notice tone="warning">
				{ state.error }{ ' ' }
				<button
					type="button"
					className="rl-ob-link"
					onClick={ () => state.reload() }
				>
					{ __( 'Try again', 'rooster-lms' ) }
				</button>
			</Notice>
		);
	}
	if ( ! state.data ) {
		return <Skeleton />;
	}
	return children( state.data );
}

/**
 * A sub-heading inside a section.
 *
 * @param {Object} props        Props.
 * @param {string} props.title  Title.
 * @param {string} [props.help] Help line.
 * @param {string} [props.id]   Anchor id.
 * @return {Element} Heading.
 */
export function Part( { title, help, id } ) {
	return (
		<div className="rl-cb-part" id={ id }>
			<h3 className="rl-cb-part__title">{ title }</h3>
			{ help && <p className="rl-cb-part__help">{ help }</p> }
		</div>
	);
}

/**
 * Saves a group of the course details (R206) kept in the Settings tab's data, with its rev and Undo.
 *
 * @param {Object}   api             CourseBuilderApi.
 * @param {Object}   opts            Options.
 * @param {string}   opts.label      Step name.
 * @param {string}   opts.group      Field group (Settings\Revs).
 * @param {Object}   opts.patch      New values (R206 fields).
 * @param {Object}   opts.old        Old values.
 * @param {Function} opts.set        ( values ) → puts values into the tab's data.
 * @param {string}   [opts.coalesce] Coalesce key.
 * @param {string}   [opts.tab]      Tab whose data holds the group (settings).
 * @return {Promise} The save.
 */
export function saveDetail(
	api,
	{ label, group, patch, old, set, coalesce, tab = 'settings' }
) {
	const answer = api.data( tab );
	const revs = ( answer && answer.data && answer.data.revs ) || {};
	return saveGroup( api, {
		label,
		path: coursePath( api, '/details' ),
		data: patch,
		old,
		group,
		revs,
		coalesce,
		set,
		onRevs: ( next ) => api.patchData( tab, ( d ) => withRevs( d, next ) ),
		reload: () => api.load( tab, true ),
	} );
}

/**
 * A point list ("What you'll learn", "Requirements" …): one line per point, reordered by drag or Alt+↑/↓, added and
 * removed in place; the whole list is saved at once. In another language only the texts change (the translation of
 * each point; the list's shape is the default language's).
 *
 * @param {Object}   props               Props.
 * @param {string}   props.label         Label.
 * @param {string}   props.name          Field key (data-field).
 * @param {Array}    props.value         Points (strings).
 * @param {Object}   props.lang          LangInfo.
 * @param {Function} props.onCommit      ( list ) → Promise.
 * @param {string}   [props.help]        Help.
 * @param {string}   [props.placeholder] Placeholder of a new line.
 * @return {Element} Editor.
 */
export function PointsEditor( {
	label,
	name,
	value,
	lang,
	onCommit,
	help,
	placeholder,
} ) {
	const shaped = !! lang && lang.current !== lang.default;
	const [ rows, setRows ] = useState( () => toRows( value ) );
	useEffect( () => setRows( toRows( value ) ), [ value ] );
	const commit = ( next ) => {
		const list = next.map( ( r ) => r.text.trim() ).filter( Boolean );
		if ( list.join( '\n' ) === ( value || [] ).join( '\n' ) ) {
			return;
		}
		Promise.resolve( onCommit( list ) ).catch( () =>
			setRows( toRows( value ) )
		);
	};
	return (
		<FieldRow
			label={ label }
			name={ name }
			help={ help }
			lang={ lang }
			translatable
			wide
		>
			{ ( { id } ) => (
				<div className="rl-cb-points" id={ id }>
					<SortableList
						items={ rows }
						label={ label }
						readOnly={ shaped }
						nameOf={ ( r ) => r.text }
						onMove={ ( from, to ) => {
							const next = moveItem( rows, from, to );
							setRows( next );
							commit( next );
						} }
						renderItem={ ( row, index ) => (
							<span className="rl-cb-points__row">
								<input
									className={ kitClass(
										'rooster-lms-input'
									) }
									value={ row.text }
									maxLength={ 500 }
									placeholder={ placeholder }
									aria-label={ sprintf(
										/* translators: 1: list name, 2: position. */
										__( '%1$s, point %2$d', 'rooster-lms' ),
										label,
										index + 1
									) }
									onChange={ ( e ) => {
										const next = rows.slice();
										next[ index ] = {
											...row,
											text: e.target.value,
										};
										setRows( next );
									} }
									onBlur={ () => commit( rows ) }
									onKeyDown={ ( e ) => {
										if ( 'Enter' === e.key && ! shaped ) {
											e.preventDefault();
											const next = rows.slice();
											next.splice( index + 1, 0, {
												key: 'n' + Date.now(),
												text: '',
											} );
											setRows( next );
										}
									} }
								/>
								{ ! shaped && (
									<Button
										size="sm"
										variant="ghost"
										aria-label={ __(
											'Remove this point',
											'rooster-lms'
										) }
										onClick={ () => {
											const next = rows.filter(
												( r ) => r.key !== row.key
											);
											setRows( next );
											commit( next );
										} }
									>
										×
									</Button>
								) }
							</span>
						) }
					/>
					{ ! shaped && (
						<Button
							size="sm"
							variant="outline"
							onClick={ () =>
								setRows( [
									...rows,
									{ key: 'n' + Date.now(), text: '' },
								] )
							}
						>
							{ __( 'Add a point', 'rooster-lms' ) }
						</Button>
					) }
				</div>
			) }
		</FieldRow>
	);
}

/**
 * Rows with keys from a list of strings.
 *
 * @param {Array} list Strings.
 * @return {Array} Rows.
 */
function toRows( list ) {
	return ( Array.isArray( list ) ? list : [] ).map( ( text, i ) => ( {
		key: 'p' + i + ':' + text,
		text,
	} ) );
}

/**
 * Options [{value, label}] from a map.
 *
 * @param {Object} map value → label.
 * @return {Array} Options.
 */
export function optionsOf( map ) {
	return Object.keys( map ).map( ( value ) => ( {
		value,
		label: map[ value ],
	} ) );
}
