/**
 * Rooster LMS block editor notice of a lesson or quiz that is in no course yet (UnitCoursesBox::enqueue_editor()):
 * a dismissible notice at the top of the editor whose button opens the meta box pane and scrolls to the Courses box.
 * Vanilla JavaScript over the editor's own packages (wp.data, core/notices) and editor-anchor.js; no build step.
 *
 * @param {Object} wp       The WordPress script globals.
 * @param {Object} settings Strings and element IDs (UnitCoursesBox::editor_settings()).
 */
( function ( wp, settings ) {
	'use strict';

	if ( ! wp || ! wp.data || ! wp.domReady || ! settings ) {
		return;
	}

	// Opens the meta box pane, the box when it is collapsed, scrolls to the Courses section and focuses its course
	// select (the shared routine of editor-anchor.js, CL review UX-1).
	function openBox() {
		if ( window.roosterLmsEditorAnchor ) {
			window.roosterLmsEditorAnchor.open(
				settings.box,
				settings.target,
				settings.focus
			);
		}
	}

	// Once the meta boxes were saved with a course chosen, the notice is no longer true.
	let wasSaving = false;
	wp.data.subscribe( function () {
		const editPost = wp.data.select( 'core/edit-post' );
		const saving = !! (
			editPost &&
			editPost.isSavingMetaBoxes &&
			editPost.isSavingMetaBoxes()
		);
		if ( wasSaving && ! saving ) {
			const field = document.getElementById( settings.focus );
			if ( field && '0' !== field.value ) {
				wp.data
					.dispatch( 'core/notices' )
					.removeNotice( 'rooster-lms-not-in-course' );
			}
		}
		wasSaving = saving;
	} );

	wp.domReady( function () {
		wp.data
			.dispatch( 'core/notices' )
			.createNotice( 'warning', settings.message, {
				id: 'rooster-lms-not-in-course',
				isDismissible: true,
				actions: [ { label: settings.action, onClick: openBox } ],
			} );
	} );
} )( window.wp, window.roosterLmsUnitCourses );
