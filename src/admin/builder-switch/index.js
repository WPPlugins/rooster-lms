/**
 * The block editor's "Rooster LMS Designer" panel (W2 cb2; owner 2026-10-18: both editors, the meta boxes stay;
 * build/admin/builder-switch.js, enqueued by CourseBuilder\EditorSwitch on course and lesson editors): an "Edit with
 * Designer" button. A course opens the Designer on itself (and its Curriculum, Sequencing and Settings tabs); a lesson opens
 * it at the lesson in each course that has it, or on its own when it is in none. Settings come from
 * window.roosterLmsBuilderSwitch.
 */
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import './style.scss';

/**
 * The panel's content.
 *
 * @param {Object} props   Props.
 * @param {Object} props.s Settings.
 * @return {Element} Content.
 */
export function DesignerPanel( { s } ) {
	const links = s.links || [];
	if ( ! links.length ) {
		return (
			<p className="rl-bs-muted">
				{ __(
					'Save it first to edit it with Designer.',
					'rooster-lms'
				) }
			</p>
		);
	}
	return (
		<>
			<ul className="rl-bs-courses">
				{ links.map( ( l, i ) => (
					<li key={ l.url }>
						{ l.title && (
							<span className="rl-bs-course">{ l.title }</span>
						) }
						<a
							className={
								'components-button rl-bs-open ' +
								( 0 === i ? 'is-primary' : 'is-secondary' )
							}
							href={ l.url }
						>
							{ __( 'Edit with Designer', 'rooster-lms' ) }
						</a>
					</li>
				) ) }
			</ul>
			{ s.tabs && (
				<ul className="rl-bs-links">
					<li>
						<a href={ s.tabs.curriculum }>
							{ __( 'Curriculum', 'rooster-lms' ) }
						</a>
					</li>
					<li>
						<a href={ s.tabs.sequencing }>
							{ __( 'Sequencing', 'rooster-lms' ) }
						</a>
					</li>
					<li>
						<a href={ s.tabs.settings }>
							{ __( 'Settings', 'rooster-lms' ) }
						</a>
					</li>
				</ul>
			) }
			<p className="rl-bs-muted">
				{ __(
					'Both editors edit the same course: the Designer has every setting on tabs, saved as you go.',
					'rooster-lms'
				) }
			</p>
		</>
	);
}

const settings = window.roosterLmsBuilderSwitch;

if ( settings ) {
	registerPlugin( 'rooster-lms-builder-switch', {
		render: () => (
			<PluginDocumentSettingPanel
				name="rooster-lms-builder-switch"
				title={ __( 'Rooster LMS Designer', 'rooster-lms' ) }
				className="rl-bs"
			>
				<DesignerPanel s={ settings } />
			</PluginDocumentSettingPanel>
		),
	} );
}
