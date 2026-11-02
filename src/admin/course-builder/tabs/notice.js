/**
 * The Notice tab (lazy chunk course-builder-notice; W2 cb0, completed by cb3): the course's notice — a short
 * announcement shown above the course page's content — in the small rich-text field, saved as you type (R206
 * texts.notice, in the language shown), with Undo. While another language is shown, the field edits its translation
 * with the default text as a hint; the languages that still lack one are named. Budget: the whole chunk ≤ 6 KB
 * gzipped (the rich-text field's budget, BundleBudgetTest).
 */
import { __, sprintf } from '@wordpress/i18n';
import { RichTextField } from '../../kit/rich-text';
import { saveDetails } from './common';

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer ({data: {html, default_html?, missing}}).
 * @return {Element} Tab.
 */
export default function NoticeTab( { api, answer } ) {
	const d = answer.data || {};
	const html = d.html || '';
	const missing = d.missing || [];
	const hint = d.default_html
		? String( d.default_html )
				.replace( /<[^>]*>/g, ' ' )
				.replace( /\s+/g, ' ' )
				.trim()
		: '';
	return (
		<section className="rl-cb-section" aria-labelledby="rl-cb-notice-title">
			<h2 className="rl-cb-section__title" id="rl-cb-notice-title">
				{ __( 'Notice', 'rooster-lms' ) }
			</h2>
			<p className="rl-cb-section__desc">
				{ __(
					'A short announcement shown above the course page’s content: a change of dates, a new module, a reminder.',
					'rooster-lms'
				) }
			</p>
			<RichTextField
				label={ __( 'Notice text', 'rooster-lms' ) }
				name="notice"
				value={ html }
				lang={ api.lang }
				translatable
				hint={ hint }
				help={
					missing.length
						? sprintf(
								/* translators: %s: language codes ("EL, DE"). */
								__(
									'Empty: no notice is shown. Not translated yet: %s.',
									'rooster-lms'
								),
								missing.join( ', ' ).toUpperCase()
						  )
						: __( 'Empty: no notice is shown.', 'rooster-lms' )
				}
				onCommit={ ( next ) =>
					saveDetails( api, {
						label: __( 'Change the notice', 'rooster-lms' ),
						patch: { texts: { notice: next } },
						old: { texts: { notice: html } },
						coalesce: 'notice',
						// W2 review C-3: the notice's rev (RevGuard texts.notice): a stale write answers 409.
						group: 'texts.notice',
						revs: d.revs,
						tab: 'notice',
						set: ( v ) =>
							api.patchData( 'notice', ( x ) => ( {
								...x,
								html: v.texts.notice,
							} ) ),
					} )
				}
			/>
		</section>
	);
}
