/**
 * The questions designer's entry (design/QUESTIONS-DESIGNER.md): reads the inline boot (window.roosterLmsQuestions:
 * no request before the first paint), wires the tree table of the page (glue.js), mounts the page (page.js: the
 * editor beside the table in the editor card, the list in the questions card, one saver) and the List / Table switch.
 */
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { createApi } from './api';
import { wireTree } from './glue';
import { createModel } from './model';
import Page, { wireViews } from './page';
import './questions.scss';

domReady( () => {
	const boot = window.roosterLmsQuestions;
	const host = document.querySelector( '[data-rl-qd]' );
	if ( ! boot || 1 !== boot.api || ! host ) {
		return;
	}
	const model = createModel( boot );
	const api = createApi( boot.unit );
	const glue = wireTree( host, model, api );
	const mount = host.querySelector( '[data-rl-qd-editor]' );
	if ( mount ) {
		createRoot( mount ).render(
			<Page
				boot={ boot }
				model={ model }
				glue={ glue }
				fetch={ apiFetch }
				listHost={ host.querySelector( '[data-rl-qd-list]' ) }
			/>
		);
	}
	const show = wireViews( host, {
		view: boot.view,
		fetch: apiFetch,
		prefs: boot.prefs,
	} );
	if (
		glue &&
		boot.open &&
		model.get( boot.open ) &&
		'table' === boot.view
	) {
		glue.focusRow( boot.open );
	}
	// Owner 2026-10-20: a question just added from the Quizzes list, seen in the table: its Undo.
	if (
		glue &&
		boot.added &&
		model.get( boot.added ) &&
		'table' === boot.view
	) {
		glue.toast( __( 'Question added.', 'rooster-lms' ), {
			tone: 'success',
			undo: () => glue.remove( boot.added, true ),
		} );
	}
	window.roosterLms = window.roosterLms || {};
	window.roosterLms.questions = { model, api, glue, show };
} );
