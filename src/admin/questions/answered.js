/**
 * Owner 2026-10-20 ("we created our plugin because MasterStudy's results broke when questions were renamed or changed
 * type"): what the designer says about a question learners already answered. Past attempts keep the version they
 * answered (QuizSync, tests/phpunit/QD/DesignerEditsTest.php): a line says so while the question is open, and once a
 * change made a new version (a type, the right answers, the points, the options) it says that this change started a
 * new version, with the Regrade screen one click away, the question preselected (a regrade is never silent: an
 * explicit preview and apply). After a TYPE change it adds that a regrade keeps each earlier answer right or wrong
 * (the Regrade screen's default grading choice "Keep each answer right or wrong", regf b86cf5fc).
 * A delete of an answered question asks first and says it archives the question (never erases its history).
 */
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Dialog, Notice } from '../kit/ui';

/**
 * The line about an answered question.
 *
 * @param {Object} props          Props.
 * @param {Object} props.question The question (payload: answered, regrade, version).
 * @return {Element|null} Line.
 */
export function AnsweredNote( { question } ) {
	const no = ( question && question.version && question.version.no ) || 0;
	const type = question ? question.type || question.qtype : '';
	const first = useRef( no );
	const firstType = useRef( type );
	if ( ! question || ! question.answered ) {
		return null;
	}
	if ( no > first.current ) {
		return (
			<Notice tone="warning" className="rl-qd-answered is-versioned">
				{ __(
					'This change started a new version: the past attempts were re-aligned to it (their scores, results and points follow).',
					'rooster-lms'
				) }
				{ type !== firstType.current ? (
					<>
						{ ' ' }
						{ __(
							'Answers that do not fit the new type keep their grades.',
							'rooster-lms'
						) }
					</>
				) : null }
				{ question.regrade ? (
					<>
						{ ' ' }
						<a href={ question.regrade }>
							{ __( 'See the re-alignment…', 'rooster-lms' ) }
						</a>
					</>
				) : null }
			</Notice>
		);
	}
	return (
		<p className="rl-qd-answered rl-cb-muted">
			{ __(
				'Learners answered this question. A change of the type, the right answers, the points or the options starts a new version and re-aligns their past attempts to it; wording changes do not.',
				'rooster-lms'
			) }
		</p>
	);
}

/**
 * Asks before an answered question is deleted.
 *
 * @param {Object}   props           Props.
 * @param {number}   props.number    The question's number.
 * @param {Function} props.onConfirm () deletes.
 * @param {Function} props.onClose   () cancels.
 * @return {Element} Dialog.
 */
export function DeleteAnswered( { number, onConfirm, onClose } ) {
	return (
		<Dialog
			title={ sprintf(
				/* translators: %d: question number. */
				__( 'Delete question %d?', 'rooster-lms' ),
				number
			) }
			role="alertdialog"
			onClose={ onClose }
			initialFocus=".rl-qd-delete-cancel"
			footer={
				<>
					<Button
						variant="outline"
						className="rl-qd-delete-cancel"
						onClick={ onClose }
					>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="destructive"
						className="rl-qd-delete-confirm"
						onClick={ onConfirm }
					>
						{ __( 'Delete', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<p>
				{ __(
					'Learners answered this question. It is archived, not erased: past attempts keep it with their answers, scores and results; new attempts will not show it. Undo is offered right after.',
					'rooster-lms'
				) }
			</p>
		</Dialog>
	);
}
