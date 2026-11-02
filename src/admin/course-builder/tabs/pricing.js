/**
 * The Pricing tab (lazy chunk course-builder-pricing): Rooster LMS Pro fills it (its plans and offers) by replacing
 * this tab through the `tabs` filter (contract.js FILTERS.tabs: same key, its own `load`) and its data through
 * `rooster_lms_course_builder_tab_data`. Without Pro: how learners reach a course, and where prices come from.
 */
import { __ } from '@wordpress/i18n';
import { Empty } from '../../kit/frame';

/**
 * The tab.
 *
 * @return {Element} Tab.
 */
export default function PricingTab() {
	return (
		<Empty
			title={ __( 'Prices come with Rooster LMS Pro', 'rooster-lms' ) }
			text={ __(
				'Without Pro, learners enrol as the course’s access settings allow: open, on request, by invitation or through an organisation. With Pro, set the price, the sale dates and the plans here.',
				'rooster-lms'
			) }
		/>
	);
}
