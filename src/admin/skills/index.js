/**
 * AQ T3: the Skills page's entry (build/admin/skills.js): boots the behaviour of skills.js once the page is parsed.
 */
import { boot } from './skills';

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', () => boot( document ) );
} else {
	boot( document );
}
