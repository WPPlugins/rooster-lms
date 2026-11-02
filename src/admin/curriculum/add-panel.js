/**
 * "Add lesson" / "Add quiz" of the curriculum builder (A2-PLAN 8.2): search the lessons or quizzes the user may edit
 * that are not in the course yet; they go to the chosen section (placed on Save). New lessons of every kind come from
 * "New lesson in this course" (new-lesson.js, W2 lt: the Designer's type picker and creation path).
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, SearchControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { searchPosts } from './api';
import { kitClass } from '../kit/chrome-kit';

/**
 * One "Add" column.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.type     lesson|quiz.
 * @param {string}   props.restBase The post type's REST base.
 * @param {Array}    props.exclude  Post IDs already in the course.
 * @param {Function} props.onAdd    ( pending, type, title ) => void.
 * @return {Element} Column.
 */
export default function AddPanel( { type, restBase, exclude, onAdd } ) {
	const [ search, setSearch ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const isQuiz = 'quiz' === type;

	useEffect( () => {
		if ( search.trim().length < 2 ) {
			setResults( [] );
			return undefined;
		}
		let live = true;
		setBusy( true );
		const timer = window.setTimeout( () => {
			searchPosts( restBase, search.trim() )
				.then( ( found ) => live && setResults( found ) )
				.catch( () => live && setResults( [] ) )
				.finally( () => live && setBusy( false ) );
		}, 300 );
		return () => {
			live = false;
			window.clearTimeout( timer );
		};
	}, [ search, restBase ] );

	const shown = results.filter( ( p ) => exclude.indexOf( p.id ) < 0 );
	const heading = isQuiz
		? __( 'Add quiz', 'rooster-lms' )
		: __( 'Add lesson', 'rooster-lms' );

	return (
		<section
			className="rooster-lms-builder__add"
			aria-label={ heading }
			data-type={ type }
		>
			<h3 className="rooster-lms-builder__add-title">{ heading }</h3>
			<SearchControl
				__nextHasNoMarginBottom
				label={
					isQuiz
						? __( 'Search quizzes', 'rooster-lms' )
						: __( 'Search lessons', 'rooster-lms' )
				}
				value={ search }
				onChange={ setSearch }
			/>
			{ busy && <Spinner /> }
			{ shown.length > 0 && (
				<ul className="rooster-lms-builder__results">
					{ shown.map( ( p ) => (
						<li key={ p.id }>
							<span className="rooster-lms-builder__result-title">
								{ p.title }
							</span>
							{ 'publish' !== p.status && (
								<span
									className={ kitClass(
										'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning'
									) }
								>
									{ __( 'Draft', 'rooster-lms' ) }
								</span>
							) }
							<Button
								variant="secondary"
								size="small"
								onClick={ () => {
									onAdd(
										{
											postId: p.id,
											published: 'publish' === p.status,
										},
										type,
										p.title
									);
									setResults(
										results.filter( ( r ) => r.id !== p.id )
									);
								} }
								label={ sprintf(
									/* translators: %s: lesson or quiz title. */
									__( 'Add “%s”', 'rooster-lms' ),
									p.title
								) }
							>
								{ __( 'Add', 'rooster-lms' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ ! busy && search.trim().length >= 2 && 0 === shown.length && (
				<p className="rooster-lms-builder__none">
					{ __(
						'Nothing found that is not in the course yet.',
						'rooster-lms'
					) }
				</p>
			) }
		</section>
	);
}
