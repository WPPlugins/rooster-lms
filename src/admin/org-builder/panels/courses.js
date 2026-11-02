/**
 * SB-P: the Courses tab of a unit (offerings and course intakes at the unit and below it; SB-Q5). Its body
 * (courses-body.js) loads on first use as the chunk org-builder-courses (plan §6).
 */
import lazyPanel from './lazy';

export default lazyPanel( () =>
	import( /* webpackChunkName: "org-builder-courses" */ './courses-body' )
);
