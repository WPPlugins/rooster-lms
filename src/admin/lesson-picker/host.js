/**
 * The one lesson type picker outside the Designer (W2 lt; owner 2026-10-18: "remember also the lessons type"): the
 * Designer's own TypePicker (src/admin/course-builder/picker.js, unchanged) on a small api, so the Courses page and the
 * block editor's curriculum builder offer exactly the Designer's choice — the same cards, labels, icons and order
 * (contract.js lessonKinds / pickerCards), the add-on kinds with their PRO / ADD-ON badge only while the add-on is
 * not active, the live providers asked from R282 when it opens. The picked kind is created by the caller through
 * Rooster LMS's one creation path (CourseBuilder\Lessons\UnitFactory: R273, R302, R66).
 *
 * - LessonTypePicker: the component (the block editor renders it in its own tree).
 * - openPicker(): mounts it in a container of its own (plain scripts: the Courses page) and unmounts it on pick or
 *   close.
 */
import apiFetch from '@wordpress/api-fetch';
import { createRoot, useState } from '@wordpress/element';
import TypePicker from '../course-builder/picker';

/**
 * The api TypePicker reads: the course (R282's path), the picker facts (Kinds::picker()) and a REST call.
 *
 * @param {number}   courseId Canonical course ID (0 = none: no R282 call).
 * @param {Object}   facts    Picker facts (Kinds::picker(): providers, pro, lti, can_lesson, can_quiz, addon_kinds).
 * @param {Function} rest     ( path ) => Promise (default wp.apiFetch).
 * @return {Object} Api.
 */
export function pickerApi( courseId, facts, rest ) {
	return {
		course: courseId > 0 ? { id: courseId } : null,
		picker: facts || {},
		rest: rest || ( ( path, opts = {} ) => apiFetch( { ...opts, path } ) ),
	};
}

/**
 * The picker.
 *
 * @param {Object}      props          Props.
 * @param {number}      props.courseId Canonical course ID.
 * @param {Object}      props.facts    Picker facts.
 * @param {Array}       props.sections Sections to choose from ([] = no choice: the caller knows the place).
 * @param {Object|null} props.section  Section preselected ({id}).
 * @param {Function}    props.rest     REST call (tests).
 * @param {Function}    props.onPick   ( kind, section, provider ).
 * @param {Function}    props.onClose  ().
 * @return {Element} Dialog.
 */
export function LessonTypePicker( {
	courseId,
	facts,
	sections = [],
	section = null,
	rest,
	onPick,
	onClose,
} ) {
	const [ api ] = useState( () => pickerApi( courseId, facts, rest ) );
	return (
		<TypePicker
			api={ api }
			section={ section }
			sections={ sections }
			onPick={ onPick }
			onClose={ onClose }
		/>
	);
}

/**
 * Opens the picker in a container of its own (class rl-lesson-picker); it goes away on pick or close.
 *
 * @param {Object}   options          Options.
 * @param {number}   options.courseId Canonical course ID.
 * @param {Object}   options.facts    Picker facts.
 * @param {Array}    options.sections Sections ([] = none shown).
 * @param {Object}   options.section  Section preselected.
 * @param {Function} options.rest     REST call (tests).
 * @param {Function} options.onPick   ( kind, section, provider ).
 * @param {Function} options.onClose  () when closed without a pick.
 * @param {Document} options.doc      Document (default document).
 * @return {{close: Function}} Handle.
 */
export function openPicker( options ) {
	const doc = options.doc || document;
	const container = doc.createElement( 'div' );
	container.className = 'rl-lesson-picker';
	doc.body.appendChild( container );
	const root = createRoot( container );
	let done = false;
	const close = () => {
		if ( done ) {
			return;
		}
		done = true;
		// After the event that closed it (React does not unmount a root from inside its own handler).
		setTimeout( () => {
			root.unmount();
			container.remove();
		}, 0 );
	};
	root.render(
		<LessonTypePicker
			courseId={ Number( options.courseId ) || 0 }
			facts={ options.facts || {} }
			sections={ options.sections || [] }
			section={ options.section || null }
			rest={ options.rest }
			onPick={ ( kind, section, provider ) => {
				close();
				if ( options.onPick ) {
					options.onPick( kind, section, provider );
				}
			} }
			onClose={ () => {
				close();
				if ( options.onClose ) {
					options.onClose();
				}
			} }
		/>
	);
	return { close };
}
