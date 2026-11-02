/**
 * Entry of build/admin/persons-builder.js (track PE-B; handle rooster-lms-persons-builder, PHP
 * Persons\BuilderPanel; design/PERSONS-CONTRACT.md §9): the structure builder's "Committees and profiles" tab and
 * menu item, added through SB's wp.hooks filters `rooster_lms.builder.panels` and `rooster_lms.builder.menu`. PHP
 * enqueues this script after the builder's (it depends on rooster-lms-org-builder) and only for persons editors
 * (BuilderPanel::boot()['canManagePersons']); the filters are added before the builder mounts (its mount waits for
 * DOM ready). No file of src/admin/org-builder/ is changed or imported.
 */
import { addFilter } from '@wordpress/hooks';
import { cleanBoot, registerPanel } from './register';
import { makePanel } from './panel';
import './panel.scss';

const boot = cleanBoot(
	'undefined' !== typeof window ? window.roosterLmsPersonsBuilder : null
);
if ( boot ) {
	registerPanel(
		boot,
		{ addFilter },
		makePanel( boot, window.roosterLmsPersonsBuilderLinks || {} )
	);
}
