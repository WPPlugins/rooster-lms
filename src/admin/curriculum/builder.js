/**
 * The full-screen curriculum builder (A2-PLAN 8.2): sections (rename inline, add, remove empty, move) with their
 * lessons and quizzes (type, title, Required / Preview / Draft badges); drag and drop of items between and within
 * sections and of sections; the keyboard path (Move up / down / to a section, with the names in the labels and a
 * spoken "Moved X to position 3 of Section 2"); "New lesson in this course" (W2 lt: the Designer's type picker, then a
 * title; created on Save through R66, the Designer's UnitFactory); "Add lesson" and "Add quiz" (existing ones) side by
 * side; Save (R66 for the added ones, then R65 PUT against the revision) and Cancel with an unsaved-changes guard.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import {
	addPending,
	addSection,
	fromResponse,
	groups,
	moveItem,
	moveItemBy,
	moveSection,
	moveSectionTo,
	positionOf,
	postIds,
	removeItem,
	removeSection,
	renameSection,
	toPayload,
} from './model';
import {
	errorMessage,
	fetchCurriculum,
	placeUnit,
	saveCurriculum,
} from './api';
import AddPanel from './add-panel';
import NewLesson from './new-lesson';
import { kitClass } from '../kit/chrome-kit';

const NONE = () => __( 'Without a section', 'rooster-lms' );

/**
 * Where a drop lands in a list: before the item under the pointer, or after it past its middle.
 *
 * @param {Object} event Drag event.
 * @param {number} index Index of the item under the pointer.
 * @return {number} Insert index.
 */
function dropIndex( event, index ) {
	const box = event.currentTarget.getBoundingClientRect();
	return event.clientY > box.top + box.height / 2 ? index + 1 : index;
}

/**
 * One item row.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.item     Item.
 * @param {number}   props.index    Index in its section.
 * @param {Object}   props.group    Its group.
 * @param {Array}    props.all      Every group (for "Move to").
 * @param {Function} props.onMove   ( key, sectionKey, index ) => void.
 * @param {Function} props.onMoveBy ( key, delta ) => void.
 * @param {Function} props.onRemove ( key ) => void.
 * @return {Element} Row.
 */
function ItemRow( { item, index, group, all, onMove, onMoveBy, onRemove } ) {
	const isQuiz = 'quiz' === item.type;
	return (
		<li
			className="rooster-lms-builder__item"
			data-item={ item.key }
			draggable
			onDragStart={ ( event ) => {
				event.dataTransfer.setData( 'text/plain', 'item:' + item.key );
				event.dataTransfer.effectAllowed = 'move';
			} }
			onDragOver={ ( event ) => event.preventDefault() }
			onDrop={ ( event ) => {
				const data = event.dataTransfer.getData( 'text/plain' );
				if ( data.startsWith( 'item:' ) ) {
					event.preventDefault();
					event.stopPropagation();
					onMove(
						data.slice( 5 ),
						group.key,
						dropIndex( event, index )
					);
				}
			} }
		>
			<span className="rooster-lms-builder__grip" aria-hidden="true">
				⋮⋮
			</span>
			<span
				className={ kitClass(
					'rooster-lms-badge rooster-lms-badge--sm ' +
						( isQuiz
							? 'rooster-lms-badge--info'
							: 'rooster-lms-badge--secondary' )
				) }
			>
				{ isQuiz
					? __( 'Quiz', 'rooster-lms' )
					: __( 'Lesson', 'rooster-lms' ) }
			</span>
			<span className="rooster-lms-builder__item-title">
				{ item.editUrl ? (
					<a href={ item.editUrl } target="_blank" rel="noreferrer">
						{ item.title }
					</a>
				) : (
					item.title
				) }
			</span>
			{ item.required && (
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--primary'
					) }
				>
					{ __( 'Required', 'rooster-lms' ) }
				</span>
			) }
			{ item.preview && (
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--success'
					) }
				>
					{ __( 'Preview', 'rooster-lms' ) }
				</span>
			) }
			{ ! item.published && (
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning'
					) }
				>
					{ __( 'Draft', 'rooster-lms' ) }
				</span>
			) }
			{ item.pending && (
				<span
					className={ kitClass(
						'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--mono'
					) }
				>
					{ __( 'Added: saved with the curriculum', 'rooster-lms' ) }
				</span>
			) }
			<DropdownMenu
				icon="move"
				label={ sprintf(
					/* translators: %s: lesson or quiz title. */
					__( 'Move “%s”', 'rooster-lms' ),
					item.title
				) }
				className="rooster-lms-builder__move"
			>
				{ ( { onClose } ) => (
					<>
						<MenuGroup>
							<MenuItem
								onClick={ () => {
									onMoveBy( item.key, -1 );
									onClose();
								} }
							>
								{ __( 'Move up', 'rooster-lms' ) }
							</MenuItem>
							<MenuItem
								onClick={ () => {
									onMoveBy( item.key, 1 );
									onClose();
								} }
							>
								{ __( 'Move down', 'rooster-lms' ) }
							</MenuItem>
						</MenuGroup>
						<MenuGroup
							label={ __( 'Move to section', 'rooster-lms' ) }
						>
							{ all
								.filter( ( g ) => g.key !== group.key )
								.map( ( g ) => (
									<MenuItem
										key={ g.key || 'none' }
										onClick={ () => {
											onMove(
												item.key,
												g.key,
												Number.MAX_SAFE_INTEGER
											);
											onClose();
										} }
									>
										{ g.title }
									</MenuItem>
								) ) }
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								isDestructive
								onClick={ () => {
									onRemove( item.key );
									onClose();
								} }
							>
								{ __(
									'Remove from the course',
									'rooster-lms'
								) }
							</MenuItem>
						</MenuGroup>
					</>
				) }
			</DropdownMenu>
		</li>
	);
}

/**
 * One section (or the "without a section" group) with its items.
 *
 * @param {Object} props         Props.
 * @param {Object} props.group   Group.
 * @param {number} props.index   Index among the sections (-1 for "without a section").
 * @param {number} props.total   Number of sections.
 * @param {Array}  props.all     Every group.
 * @param {Object} props.actions Callbacks.
 * @return {Element} Section.
 */
function SectionGroup( { group, index, total, all, actions } ) {
	const [ editing, setEditing ] = useState( false );
	const [ title, setTitle ] = useState( group.title );
	const empty = 0 === group.items.length;
	return (
		<section
			className={
				'rooster-lms-builder__section' +
				( group.isNone ? ' rooster-lms-builder__section--none' : '' )
			}
			data-section={ group.key || 'none' }
			aria-label={ group.title }
			onDragOver={ ( event ) => event.preventDefault() }
			onDrop={ ( event ) => {
				const data = event.dataTransfer.getData( 'text/plain' );
				event.preventDefault();
				if ( data.startsWith( 'item:' ) ) {
					actions.moveItem(
						data.slice( 5 ),
						group.key,
						Number.MAX_SAFE_INTEGER
					);
				} else if ( data.startsWith( 'section:' ) && ! group.isNone ) {
					actions.moveSectionTo( data.slice( 8 ), index );
				}
			} }
		>
			<header
				className="rooster-lms-builder__section-head"
				draggable={ ! group.isNone && ! editing }
				onDragStart={ ( event ) => {
					event.dataTransfer.setData(
						'text/plain',
						'section:' + group.key
					);
					event.dataTransfer.effectAllowed = 'move';
				} }
			>
				{ editing ? (
					<form
						className="rooster-lms-builder__rename"
						onSubmit={ ( event ) => {
							event.preventDefault();
							actions.renameSection(
								group.key,
								title.trim() || group.title
							);
							setEditing( false );
						} }
					>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Section title', 'rooster-lms' ) }
							value={ title }
							onChange={ setTitle }
							maxLength={ 255 }
						/>
						<Button variant="secondary" size="small" type="submit">
							{ __( 'Rename', 'rooster-lms' ) }
						</Button>
					</form>
				) : (
					<h3 className="rooster-lms-builder__section-title">
						{ group.title }
						<span className="rooster-lms-builder__count">
							{ sprintf(
								/* translators: %d: number of lessons and quizzes. */
								__( '(%d)', 'rooster-lms' ),
								group.items.length
							) }
						</span>
					</h3>
				) }
				{ ! group.isNone && ! editing && (
					<span className="rooster-lms-builder__section-tools">
						<Button
							size="small"
							variant="tertiary"
							onClick={ () => {
								setTitle( group.title );
								setEditing( true );
							} }
							label={ sprintf(
								/* translators: %s: section title. */
								__( 'Rename section “%s”', 'rooster-lms' ),
								group.title
							) }
						>
							{ __( 'Rename', 'rooster-lms' ) }
						</Button>
						<Button
							size="small"
							variant="tertiary"
							disabled={ index <= 0 }
							onClick={ () =>
								actions.moveSection( group.key, -1 )
							}
							label={ sprintf(
								/* translators: %s: section title. */
								__( 'Move section “%s” up', 'rooster-lms' ),
								group.title
							) }
						>
							↑
						</Button>
						<Button
							size="small"
							variant="tertiary"
							disabled={ index >= total - 1 }
							onClick={ () =>
								actions.moveSection( group.key, 1 )
							}
							label={ sprintf(
								/* translators: %s: section title. */
								__( 'Move section “%s” down', 'rooster-lms' ),
								group.title
							) }
						>
							↓
						</Button>
						{ empty && (
							<Button
								size="small"
								variant="tertiary"
								isDestructive
								onClick={ () =>
									actions.removeSection( group.key )
								}
								label={ sprintf(
									/* translators: %s: section title. */
									__(
										'Remove the empty section “%s”',
										'rooster-lms'
									),
									group.title
								) }
							>
								{ __( 'Remove', 'rooster-lms' ) }
							</Button>
						) }
					</span>
				) }
			</header>
			{ empty ? (
				<p className="rooster-lms-builder__drop">
					{ __( 'Drop lessons and quizzes here.', 'rooster-lms' ) }
				</p>
			) : (
				<ol className="rooster-lms-builder__items">
					{ group.items.map( ( item, i ) => (
						<ItemRow
							key={ item.key }
							item={ item }
							index={ i }
							group={ group }
							all={ all }
							onMove={ actions.moveItem }
							onMoveBy={ actions.moveItemBy }
							onRemove={ actions.removeItem }
						/>
					) ) }
				</ol>
			) }
		</section>
	);
}

/**
 * The builder modal.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.courseId Canonical course ID.
 * @param {Object}   props.body     The R65 body it opens with.
 * @param {Object}   props.settings Editor settings (REST bases, create rights).
 * @param {string}   props.focus    '' | lesson | quiz: the Add column to start in.
 * @param {Function} props.onClose  ( savedBody|null ) => void.
 * @return {Element} Modal.
 */
export default function BuilderModal( {
	courseId,
	body,
	settings,
	focus,
	onClose,
} ) {
	const [ state, setState ] = useState( () => fromResponse( body ) );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ newSection, setNewSection ] = useState( '' );
	const [ target, setTarget ] = useState( '' );
	const addRef = useRef( null );

	useEffect( () => {
		if ( ! state.dirty ) {
			return undefined;
		}
		const guard = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', guard );
		return () => window.removeEventListener( 'beforeunload', guard );
	}, [ state.dirty ] );

	useEffect( () => {
		if ( focus && addRef.current ) {
			const field = addRef.current.querySelector(
				'[data-type="' + focus + '"] input'
			);
			if ( field ) {
				field.focus();
			}
		}
	}, [ focus ] );

	const announce = useCallback( ( next, key ) => {
		const item = next.items.find( ( i ) => i.key === key );
		const where = positionOf( next, key, NONE() );
		if ( item && where ) {
			speak(
				sprintf(
					/* translators: 1: lesson or quiz title, 2: position, 3: number of places, 4: section title. */
					__(
						'Moved %1$s to position %2$d of %3$d in %4$s.',
						'rooster-lms'
					),
					item.title,
					where.position,
					where.count,
					where.section
				)
			);
		}
	}, [] );

	const actions = {
		moveItem: ( key, sectionKey, index ) => {
			const next = moveItem( state, key, sectionKey, index );
			setState( next );
			announce( next, key );
		},
		moveItemBy: ( key, delta ) => {
			const next = moveItemBy( state, key, delta );
			setState( next );
			announce( next, key );
		},
		removeItem: ( key ) => setState( removeItem( state, key ) ),
		moveSection: ( key, delta ) =>
			setState( moveSection( state, key, delta ) ),
		moveSectionTo: ( key, index ) =>
			setState( moveSectionTo( state, key, index ) ),
		renameSection: ( key, title ) =>
			setState( renameSection( state, key, title ) ),
		removeSection: ( key ) => setState( removeSection( state, key ) ),
	};

	const cancel = () => {
		if (
			state.dirty &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				__( 'Discard your changes to the curriculum?', 'rooster-lms' )
			)
		) {
			return;
		}
		onClose( null );
	};

	const save = () => {
		setBusy( true );
		setError( '' );
		const pending = state.items.filter( ( i ) => i.pending );
		let current = state;
		const placeAll = () =>
			pending.reduce(
				( chain, item ) =>
					chain.then( () =>
						placeUnit( courseId, item.pending ).then( ( res ) => {
							const added = ( res.added || [] )[ 0 ] || {};
							current = {
								...current,
								rev: res.rev,
								items: current.items.map( ( i ) =>
									i.key === item.key
										? {
												...i,
												id: added.item_id,
												unitId: added.unit_id,
												pending: null,
										  }
										: i
								),
							};
						} )
					),
				Promise.resolve()
			);
		const check =
			0 === pending.length
				? Promise.resolve()
				: fetchCurriculum( courseId ).then( ( fresh ) => {
						if ( fresh.rev !== state.rev ) {
							const stale = new Error( 'stale' );
							stale.code = 'rooster_lms_stale_curriculum';
							throw stale;
						}
				  } );
		check
			.then( placeAll )
			.then( () => saveCurriculum( courseId, toPayload( current ) ) )
			.then( ( saved ) => {
				setBusy( false );
				onClose( saved );
			} )
			.catch( ( e ) => {
				setState( current );
				setBusy( false );
				setError( errorMessage( e ) );
			} );
	};

	const all = groups( state, NONE() );
	const sectionCount = state.sections.length;
	const exclude = postIds( state );
	const onAdd = ( pending, type, title ) =>
		setState( addPending( state, pending, type, title, target ) );

	return (
		<Modal
			title={ __( 'Curriculum builder', 'rooster-lms' ) }
			className="rooster-lms rooster-lms-builder"
			isFullScreen
			onRequestClose={ cancel }
			shouldCloseOnClickOutside={ false }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="rooster-lms-builder__layout">
				<div className="rooster-lms-builder__outline">
					{ all.map( ( group, i ) => (
						<SectionGroup
							key={ group.key || 'none' }
							group={ group }
							index={ i - 1 }
							total={ sectionCount }
							all={ all }
							actions={ actions }
						/>
					) ) }
					<form
						className="rooster-lms-builder__new-section"
						onSubmit={ ( event ) => {
							event.preventDefault();
							if ( '' !== newSection.trim() ) {
								setState(
									addSection( state, newSection.trim() )
								);
								setNewSection( '' );
							}
						} }
					>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'New section', 'rooster-lms' ) }
							value={ newSection }
							onChange={ setNewSection }
							maxLength={ 255 }
						/>
						<Button
							variant="secondary"
							type="submit"
							disabled={ '' === newSection.trim() }
						>
							{ __( 'Add section', 'rooster-lms' ) }
						</Button>
					</form>
				</div>
				<div className="rooster-lms-builder__adds" ref={ addRef }>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Add to', 'rooster-lms' ) }
						value={ target }
						options={ all.map( ( g ) => ( {
							value: g.key,
							label: g.title,
						} ) ) }
						onChange={ setTarget }
					/>
					{ ( settings.canCreateLessons ||
						settings.canCreateQuizzes ) && (
						<NewLesson
							courseId={ courseId }
							facts={ settings.picker }
							onAdd={ ( kind, title ) =>
								onAdd(
									{ create: { kind, title } },
									'quiz' === kind ? 'quiz' : 'lesson',
									title
								)
							}
						/>
					) }
					<div className="rooster-lms-builder__add-row">
						<AddPanel
							type="lesson"
							restBase={ settings.lessonRestBase }
							exclude={ exclude }
							onAdd={ onAdd }
						/>
						<AddPanel
							type="quiz"
							restBase={ settings.quizRestBase }
							exclude={ exclude }
							onAdd={ onAdd }
						/>
					</div>
				</div>
			</div>
			<div className="rooster-lms-builder__footer">
				<Button variant="tertiary" onClick={ cancel } disabled={ busy }>
					{ __( 'Cancel', 'rooster-lms' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ save }
					isBusy={ busy }
					disabled={ busy || ! state.dirty }
				>
					{ __( 'Save', 'rooster-lms' ) }
				</Button>
			</div>
		</Modal>
	);
}
