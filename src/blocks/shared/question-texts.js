/**
 * Translated words of the question editor (M4B-PLAN 5.1, 10): type names, what a conversion keeps and drops, the
 * to-dos, why a regrade is partly or not possible, why a block cannot be saved, and what a question version changed.
 * Pure (only @wordpress/i18n), shared by the "Change type…" modal, the block notices, the "Learners' answers" panel
 * and the Versions panel.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * A type's name.
 *
 * @param {string} type Type slug.
 * @return {string} Name.
 */
export function typeLabel( type ) {
	switch ( type ) {
		case 'single':
			return __( 'Single choice', 'rooster-lms' );
		case 'multiple':
			return __( 'Multiple choice', 'rooster-lms' );
		case 'truefalse':
			return __( 'True or false', 'rooster-lms' );
		case 'gaps':
			return __( 'Fill the gaps', 'rooster-lms' );
		case 'short':
			return __( 'Short answer', 'rooster-lms' );
		case 'order':
			return __( 'Ordering', 'rooster-lms' );
		case 'match':
			return __( 'Matching', 'rooster-lms' );
		case 'essay':
			return __( 'Essay (graded by hand)', 'rooster-lms' );
		case 'rating':
			return __( 'Rating scale (surveys)', 'rooster-lms' );
		case 'h5p':
			return __( 'Interactive (H5P)', 'rooster-lms' );
		case 'hotspot':
			return __( 'Hotspot', 'rooster-lms' );
		case 'label':
			return __( 'Label the image', 'rooster-lms' );
		case 'mark':
			return __( 'Mark the words', 'rooster-lms' );
		default:
			return String( type || '' );
	}
}

/**
 * Why a conversion is not offered.
 *
 * @param {string} reason conversions() reason code.
 * @return {string} Text.
 */
export function disabledText( reason ) {
	switch ( reason ) {
		case 'current':
			return __( 'The current type', 'rooster-lms' );
		case 'truefalse_two':
			return __(
				'True or false needs exactly two options',
				'rooster-lms'
			);
		case 'short_one_gap':
			return __(
				'Only a question with one gap becomes a short answer',
				'rooster-lms'
			);
		default:
			return __( 'Not available', 'rooster-lms' );
	}
}

/**
 * A part a conversion keeps.
 *
 * @param {string} part Part code.
 * @return {string} Text.
 */
export function keptText( part ) {
	switch ( part ) {
		case 'text':
			return __( 'the question text', 'rooster-lms' );
		case 'points':
			return __( 'the points', 'rooster-lms' );
		case 'explanation':
			return __( 'the explanation', 'rooster-lms' );
		case 'options':
			return __( 'the options', 'rooster-lms' );
		case 'items':
			return __( 'the items', 'rooster-lms' );
		case 'correct':
			return __( 'the correct answers', 'rooster-lms' );
		case 'answers':
			return __( 'the accepted answers', 'rooster-lms' );
		case 'number':
			return __( 'the numeric answer', 'rooster-lms' );
		case 'zones':
			return __( 'the areas on the image', 'rooster-lms' );
		default:
			return String( part );
	}
}

/**
 * A part a conversion drops, with its count.
 *
 * @param {{part: string, count: number}} entry Dropped part.
 * @return {string} Text.
 */
export function droppedText( { part, count } ) {
	const n = Number( count ) || 0;
	switch ( part ) {
		case 'options':
			return sprintf(
				/* translators: %s: number of options. */
				_n( '%s option', '%s options', n, 'rooster-lms' ),
				n
			);
		case 'items':
			/* translators: %s: number of ordering items. */
			return sprintf( _n( '%s item', '%s items', n, 'rooster-lms' ), n );
		case 'pairs':
			/* translators: %s: number of matching pairs. */
			return sprintf( _n( '%s pair', '%s pairs', n, 'rooster-lms' ), n );
		case 'targets':
			return sprintf(
				/* translators: %s: number of right-hand sides of matching pairs. */
				_n( '%s match', '%s matches', n, 'rooster-lms' ),
				n
			);
		case 'gaps':
			/* translators: %s: number of gaps. */
			return sprintf( _n( '%s gap', '%s gaps', n, 'rooster-lms' ), n );
		case 'answers':
			return sprintf(
				/* translators: %s: number of accepted answers. */
				_n(
					'%s accepted answer',
					'%s accepted answers',
					n,
					'rooster-lms'
				),
				n
			);
		case 'number':
			return __( 'the numeric answer', 'rooster-lms' );
		case 'correct':
			return sprintf(
				/* translators: %s: number of correct-answer marks. */
				_n(
					'%s correct-answer mark',
					'%s correct-answer marks',
					n,
					'rooster-lms'
				),
				n
			);
		case 'zones':
			return sprintf(
				/* translators: %s: number of areas drawn on a question's image. */
				_n( '%s area', '%s areas', n, 'rooster-lms' ),
				n
			);
		case 'labels':
			return sprintf(
				/* translators: %s: number of labels of a Label-the-image question. */
				_n( '%s label', '%s labels', n, 'rooster-lms' ),
				n
			);
		case 'passage':
			return __( 'the text with its marked words', 'rooster-lms' );
		default:
			return String( part );
	}
}

/**
 * A to-do of a question (questionTodo(), the pending ones of a conversion).
 *
 * @param {string}  code   To-do code.
 * @param {boolean} survey Whether the quiz is a survey.
 * @return {string} Text.
 */
export function todoText( code, survey = false ) {
	switch ( code ) {
		case 'mark_one_correct':
			return __( 'Mark the one correct answer.', 'rooster-lms' );
		case 'mark_true_false':
			return __( 'Mark the correct one.', 'rooster-lms' );
		case 'mark_correct':
			return __( 'Mark the correct answer(s).', 'rooster-lms' );
		case 'add_options':
			return __( 'Add at least two options.', 'rooster-lms' );
		case 'add_items':
			return __( 'Add at least two items.', 'rooster-lms' );
		case 'add_pairs':
			return __( 'Add the matching pairs.', 'rooster-lms' );
		case 'fill_matches':
			return __( 'Fill in each match.', 'rooster-lms' );
		case 'order_items':
			return __( 'Put the items in the correct order.', 'rooster-lms' );
		case 'move_marker':
			return __( 'Move [[1]] to where the gap goes.', 'rooster-lms' );
		case 'fix_markers':
			return __(
				'Number the gaps [[1]], [[2]] … once each, without leaving a number out.',
				'rooster-lms'
			);
		case 'add_answers':
			return survey
				? __(
						'Add accepted answers if you want them (optional in a survey).',
						'rooster-lms'
				  )
				: __( 'Add the accepted answers.', 'rooster-lms' );
		case 'reword':
			return __( 'Reword the question.', 'rooster-lms' );
		case 'add_image':
			return __( 'Choose the image.', 'rooster-lms' );
		case 'add_zones':
			return __( 'Draw the areas on the image.', 'rooster-lms' );
		case 'mark_zone':
			return __( 'Mark the right area(s).', 'rooster-lms' );
		case 'fill_labels':
			return __( 'Give each area its label.', 'rooster-lms' );
		case 'add_passage':
			return __( 'Write the text.', 'rooster-lms' );
		case 'mark_words':
			return __( 'Mark the right words.', 'rooster-lms' );
		case 'too_many_zones':
			return sprintf(
				/* translators: %d: the most areas a question's image may have. */
				__(
					'Keep at most %d areas: the ones after them are left out.',
					'rooster-lms'
				),
				30
			);
		default:
			return String( code );
	}
}

/**
 * Why earlier answers can be regraded only partly, or not at all (TypeConversion reasons).
 *
 * @param {string} reason Reason code.
 * @param {string} from   Type before.
 * @param {string} to     Type after.
 * @return {string} Text (no final full stop).
 */
export function reasonText( reason, from = '', to = '' ) {
	switch ( reason ) {
		case 'essay':
			return __( 'essays are graded by hand', 'rooster-lms' );
		case 'type_changed':
			return from && to
				? sprintf(
						/* translators: 1: type before (e.g. Ordering), 2: type after (e.g. Matching). */
						__(
							'the type changed from %1$s to %2$s',
							'rooster-lms'
						),
						typeLabel( from ),
						typeLabel( to )
				  )
				: __( 'the type changed', 'rooster-lms' );
		case 'options_differ':
			return __( 'the options are not the same two', 'rooster-lms' );
		case 'gap_count':
			return __(
				'a short answer maps only to a question with one gap',
				'rooster-lms'
			);
		case 'several_options':
			return __( 'the learner chose several options', 'rooster-lms' );
		case 'option_removed':
			return __(
				'the option the learner chose was removed',
				'rooster-lms'
			);
		case 'no_key':
			return __(
				'the new version has no correct answer to grade with',
				'rooster-lms'
			);
		default:
			return __( 'the question changed too much', 'rooster-lms' );
	}
}

/**
 * The regrade class of a conversion, for the "Change type…" modal.
 *
 * @param {string} regrade conversions() class: same|always|per_response|never.
 * @param {string} reason  Its reason code.
 * @param {string} from    Type before.
 * @param {string} to      Type after.
 * @return {string} Sentence.
 */
export function regradeClassText( regrade, reason, from, to ) {
	if ( regrade === 'same' || regrade === 'always' ) {
		return __( 'Earlier answers can be regraded.', 'rooster-lms' );
	}
	if ( regrade === 'per_response' ) {
		return sprintf(
			/* translators: %s: why some answers keep their grades, e.g. "the learner chose several options". */
			__(
				'Earlier answers can be regraded partly: answers keep their grades where %s.',
				'rooster-lms'
			),
			reasonText( reason, from, to )
		);
	}
	return sprintf(
		/* translators: %s: why, e.g. "the type changed from Ordering to Matching". */
		__(
			'Earlier answers cannot be regraded because %s: they keep their grades.',
			'rooster-lms'
		),
		reasonText( reason, from, to )
	);
}

/**
 * Why a block would be skipped on save (ParseProblem codes).
 *
 * @param {string} code Problem code.
 * @return {string} Text.
 */
export function problemText( code ) {
	switch ( code ) {
		case 'missing_uuid':
		case 'duplicate_uuid':
		case 'bad_uuid':
			return __(
				'The question or one of its options has a missing or repeated ID.',
				'rooster-lms'
			);
		case 'bad_type':
			return __(
				'The question has the wrong number of options for its type.',
				'rooster-lms'
			);
		case 'no_correct':
			return __( 'The question has no correct answer.', 'rooster-lms' );
		case 'gap_count':
			return __(
				'The gaps in the text do not match the gap answers.',
				'rooster-lms'
			);
		case 'no_image':
			return __(
				'The question needs an image to draw its areas on.',
				'rooster-lms'
			);
		case 'bad_zone':
			return __(
				'An area of the image has no shape, or a shape outside the image.',
				'rooster-lms'
			);
		case 'no_zones':
			return __(
				'The question has no areas on its image.',
				'rooster-lms'
			);
		case 'no_words':
			return __(
				'The passage has no words, or is too long.',
				'rooster-lms'
			);
		default:
			return __( 'The question cannot be used.', 'rooster-lms' );
	}
}

/**
 * What a question version changed (VersionChange slugs), for the Versions panel.
 *
 * @param {string} slug key|type|points|structure|forced.
 * @return {string} Text.
 */
export function changeText( slug ) {
	switch ( slug ) {
		case 'key':
			return __( 'answer key', 'rooster-lms' );
		case 'type':
			return __( 'type', 'rooster-lms' );
		case 'points':
			return __( 'points', 'rooster-lms' );
		case 'structure':
			return __( 'options added or removed', 'rooster-lms' );
		case 'forced':
			return __( 'saved as a new version', 'rooster-lms' );
		default:
			return String( slug );
	}
}
