/**
 * @wordpress/scripts' default webpack configuration plus the calendar's two additions (Track H;
 * design/CALENDAR-CONTRACT.md §8):
 *
 * 1. `npm run build:calendar` (`wp-scripts build --webpack-src-dir=src/calendar --output-path=build/calendar
 *    --experimental-modules`) builds ONE script module, build/calendar/calendar.js (+ calendar.css, calendar-rtl.css,
 *    calendar.asset.php and the lazy chunk of the interaction plugin), from src/calendar/index.js with wp-scripts'
 *    module configuration. wp-scripts' own module build reads entries from block.json files only, so this file gives
 *    it the entry when the source directory is src/calendar.
 * 2. Every module build (the blocks' view modules) treats `@rooster-lms/calendar` as an EXTERNAL script module
 *    (requestToExternalModule): `import( '@rooster-lms/calendar' )` in a view module stays a bare import that
 *    WordPress's import map resolves at run time, and the view's asset file lists it as a dynamic dependency
 *    (`array( 'id' => '@rooster-lms/calendar', 'import' => 'dynamic' )`), which WordPress turns into an import-map
 *    entry once Live\Calendar\CalendarAssets has registered the module.
 *
 * Classic script builds (build:admin) pass through unchanged. CommonJS, Node 20 or later; shipped in the zip so
 * `npm install && npm run build` works from the package (readme.txt "Developers").
 */

'use strict';

const path = require( 'path' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const defaults = require( '@wordpress/scripts/config/webpack.config' );

/** The calendar's script module ID (PHP Live\Calendar\CalendarAssets::MODULE, JS src/calendar/contract.js MODULE_ID). */
const CALENDAR_MODULE = '@rooster-lms/calendar';

/** The calendar's source folder, as `--webpack-src-dir` names it. */
const CALENDAR_SRC = 'src/calendar';

/**
 * The external-module rule of every module build: the calendar module stays a bare import; anything else follows
 * wp-scripts' defaults (@wordpress/*).
 *
 * @param {string} request Import request.
 * @return {string|undefined} The external module ID, or undefined for the default handling.
 */
function requestToExternalModule( request ) {
	return request === CALENDAR_MODULE ? request : undefined;
}

/**
 * A module configuration whose dependency-extraction plugin knows the calendar module.
 *
 * @param {Object} moduleConfig wp-scripts' module configuration.
 * @return {Object} The configuration.
 */
function withCalendarExternal( moduleConfig ) {
	return {
		...moduleConfig,
		plugins: moduleConfig.plugins.map( ( plugin ) =>
			plugin instanceof DependencyExtractionWebpackPlugin
				? new DependencyExtractionWebpackPlugin( {
						requestToExternalModule,
				  } )
				: plugin
		),
	};
}

/**
 * Whether this run builds the calendar module (`--webpack-src-dir=src/calendar`).
 *
 * @return {boolean} Calendar build.
 */
function isCalendarBuild() {
	const src = String( process.env.WP_SOURCE_PATH || '' )
		.split( path.sep )
		.join( '/' )
		.replace( /^\.\//, '' )
		.replace( /\/+$/, '' );
	return src === CALENDAR_SRC;
}

if ( Array.isArray( defaults ) ) {
	const [ scriptConfig, moduleConfig ] = defaults;
	if ( isCalendarBuild() ) {
		module.exports = {
			...withCalendarExternal( moduleConfig ),
			entry: {
				calendar: path.resolve( __dirname, CALENDAR_SRC, 'index.js' ),
			},
			output: {
				...moduleConfig.output,
				path: path.resolve( __dirname, 'build/calendar' ),
			},
		};
	} else {
		module.exports = [ scriptConfig, withCalendarExternal( moduleConfig ) ];
	}
} else {
	module.exports = defaults;
}
