/**
 * W2 review C-7 (CONTENT-LISTS-PLAN §3.3 "never silent"): before the Designer removes an item from its course or makes
 * it optional, it reads what that touches (R292: learners with progress in it, and for a required item the course's
 * learners who have not completed it, whom the recalculation may complete) and, when there is something, asks with
 * the counts, as the Lessons page does. Undo puts the placement or the flag back; the completions the recalculation
 * gave meanwhile stay, and the question says so.
 */
import { __, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { Button, Dialog } from '../../kit/ui';

/**
 * Reads what a change touches and asks when it touches learners.
 *
 * @param {Object}   api    CourseBuilderApi.
 * @param {Object}   item   Curriculum item {id, title}.
 * @param {string}   change 'remove' | 'optional'.
 * @param {Function} ask    ( impact ) → Promise<boolean>: the question.
 * @return {Promise<boolean>} Whether to go ahead (true when nothing is touched or the read failed).
 */
export function checkImpact( api, item, change, ask ) {
	return api
		.rest( ROUTES.R292( api.course.id, item.id ) + '?change=' + change )
		.then(
			( impact ) => ( impact && impact.asks ? ask( impact ) : true ),
			() => true
		);
}

/**
 * The question.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.item     Item {title}.
 * @param {string}   props.change   'remove' | 'optional'.
 * @param {Object}   props.impact   R292's answer ({message}).
 * @param {Function} props.onAnswer ( yes ).
 * @return {Element} Dialog.
 */
export function ImpactDialog( { item, change, impact, onAnswer } ) {
	const remove = 'remove' === change;
	const title = remove
		? sprintf(
				/* translators: %s: lesson or quiz title. */
				__( 'Remove “%s” from the course?', 'rooster-lms' ),
				item.title
		  )
		: sprintf(
				/* translators: %s: lesson or quiz title. */
				__( 'Make “%s” optional?', 'rooster-lms' ),
				item.title
		  );
	return (
		<Dialog
			title={ title }
			role="alertdialog"
			initialFocus=".rl-cb-impact__cancel"
			onClose={ () => onAnswer( false ) }
			footer={
				<>
					<Button
						variant="outline"
						className="rl-cb-impact__cancel"
						onClick={ () => onAnswer( false ) }
					>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						className="rl-cb-impact__go"
						onClick={ () => onAnswer( true ) }
					>
						{ remove
							? __( 'Remove', 'rooster-lms' )
							: __( 'Make it optional', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<p>{ impact.message }</p>
		</Dialog>
	);
}
