/**
 * Entry of the lesson type picker for plain scripts (W2 lt; build:admin → build/admin/lesson-picker.js, handle
 * rooster-lms-lesson-picker, registered by CourseBuilder\Lessons\PickerScript): `window.roosterLms.lessonPicker.open(
 * options )` (host.js openPicker()). The Courses page enqueues it; the block editor's curriculum builder imports the
 * host itself.
 */
import { openPicker } from './host';
import './lesson-picker.scss';

const root = window;
root.roosterLms = root.roosterLms || {};
root.roosterLms.lessonPicker = { open: openPicker };
