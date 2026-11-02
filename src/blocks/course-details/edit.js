import { __ } from '@wordpress/i18n';
import sectionEdit, {
	courseControl,
	headingControls,
} from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[ courseControl(), ...headingControls() ],
	__( 'The course details show here on a course page.', 'rooster-lms' )
);
