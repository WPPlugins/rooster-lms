/**
 * "New lesson in this course" of the curriculum builder (W2 lt; owner 2026-10-18: lessons made here must not differ
 * from the Designer's): the Designer's type picker (src/admin/lesson-picker, the same cards, add-on badges and live
 * providers), then the new lesson's title; the lesson is created on Save through R66 `create {kind, title}`, which is
 * the Designer's UnitFactory (a draft in the default language, the unit of its kind).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { LessonTypePicker } from '../lesson-picker/host';
import { lessonKinds } from '../course-builder/contract';

/**
 * A kind's label (the Designer's lessonKinds()).
 *
 * @param {string} kind  Kind.
 * @param {Object} facts Picker facts.
 * @return {string} Label.
 */
export function kindLabel( kind, facts ) {
	const found = lessonKinds( { picker: facts || {} } ).find(
		( k ) => k.key === kind
	);
	return found ? found.label : kind;
}

/**
 * The button, the picker and the title form.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.courseId Canonical course ID.
 * @param {Object}   props.facts    Picker facts (CurriculumEditor::settings() picker).
 * @param {Function} props.onAdd    ( kind, title ) => void.
 * @return {Element} Section.
 */
export default function NewLesson( { courseId, facts, onAdd } ) {
	const [ picking, setPicking ] = useState( false );
	const [ kind, setKind ] = useState( '' );
	const [ title, setTitle ] = useState( '' );
	const ref = useRef( null );

	useEffect( () => {
		if ( kind && ref.current ) {
			const field = ref.current.querySelector( 'input' );
			if ( field ) {
				field.focus();
			}
		}
	}, [ kind ] );

	const reset = () => {
		setKind( '' );
		setTitle( '' );
	};

	return (
		<section
			className="rooster-lms-builder__new"
			aria-label={ __( 'New lesson in this course', 'rooster-lms' ) }
			ref={ ref }
		>
			{ ! kind && (
				<Button
					variant="secondary"
					onClick={ () => setPicking( true ) }
				>
					{ __( 'New lesson in this course…', 'rooster-lms' ) }
				</Button>
			) }
			{ kind && (
				<form
					className="rooster-lms-builder__create"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( '' === title.trim() ) {
							return;
						}
						onAdd( kind, title.trim() );
						reset();
					} }
				>
					<TextControl
						__nextHasNoMarginBottom
						label={ sprintf(
							/* translators: %s: lesson type ("Video"). */
							__(
								'Title of the new lesson (%s, a draft created on Save)',
								'rooster-lms'
							),
							kindLabel( kind, facts )
						) }
						value={ title }
						onChange={ setTitle }
						maxLength={ 200 }
					/>
					<Button
						variant="secondary"
						type="submit"
						disabled={ '' === title.trim() }
					>
						{ __( 'Create', 'rooster-lms' ) }
					</Button>
					<Button variant="tertiary" onClick={ reset }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
				</form>
			) }
			{ picking && (
				<div className="rl-lesson-picker">
					<LessonTypePicker
						courseId={ courseId }
						facts={ facts || {} }
						onPick={ ( picked ) => {
							setPicking( false );
							setKind( picked );
						} }
						onClose={ () => setPicking( false ) }
					/>
				</div>
			) }
		</section>
	);
}
