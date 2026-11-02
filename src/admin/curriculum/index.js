/**
 * Entry of the course editor's curriculum builder (A2-PLAN 8; build:admin → build/admin/curriculum.js), enqueued by
 * CurriculumEditor on the rooster_course block editor only. Its settings come from window.roosterLmsCurriculum.
 */
import { registerPlugin } from '@wordpress/plugins';
import CurriculumPlugin from './plugin';
import './editor.scss';

const settings = window.roosterLmsCurriculum;

if ( settings ) {
	registerPlugin( 'rooster-lms-curriculum', {
		render: () => <CurriculumPlugin settings={ settings } />,
	} );
}
