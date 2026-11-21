#!/usr/bin/env node
/**
 * The generated admin stylesheet bundle (design/ADMIN-CARDS-CONTRACT.md §7.2; plan §6.8 B, §6.9), and the minified
 * twins of assets/ui (below, TWIN_DIRS).
 *
 * Usage:
 *   node bin/build-assets.js           writes assets/dist/admin.bundle.min.css and assets/dist/admin-bundle.json, and
 *                                      every assets/ui twin (X.min.js, X.min.css) with assets/ui/min.json
 *   node bin/build-assets.js --check   rebuilds in memory; exit 1 when the files on disk differ (or are missing)
 *   (npm run build:assets; `npm run build` runs it after the blocks and the admin scripts)
 *
 * The bundle is the eight stylesheets every Rooster LMS admin screen loads, in this order (UI\Assets::BUNDLE_SOURCES
 * lists the same files in the same order; a manifest with other paths is refused at runtime), each minified with
 * cssnano (preset default, every comment removed, svgo off) after its relative url()s were rewritten for the dist
 * folder (`url(images/home-hero.webp)` in assets/admin/chrome.css becomes `url(../admin/images/home-hero.webp)`).
 * The manifest: { file, hash (sha256 of the bundle, 16 hex), sources: [ { bytes, path, sha256 } ], version: 1 },
 * keys sorted, LF, no timestamps: the same sources give the same bytes. The bundle is generated, git-ignored and
 * shipped (deploy.py runs `npm run build` before bin/build-zip.py); the readable sources ship next to it.
 *
 * The twins (the owner, 30 Oct 2026, after PageSpeed's "Minify JavaScript" on ui/dock.js): every script and stylesheet
 * of assets/ui, assets/ui/kit and assets/ui/prospectus (a design's sheets, UI\Design) gets a minified file beside it
 * (dock.js → dock.min.js, terser; button.css →
 * button.min.css, cssnano as above), which UI\Assets::min() loads unless SCRIPT_DEBUG asks for the sources. Unlike the
 * bundle the twins are committed, so a deployment of one commit carries them; assets/ui/min.json ({ files: { source:
 * { sha256, twin, twin_sha256 } }, version: 1 }, keys sorted) lets UI\MinTwinsTest fail on a source changed without
 * a build. A script with an import or export is minified as a module.
 *
 * CommonJS, Node 20 or later; postcss, cssnano, postcss-value-parser and terser are declared devDependencies
 * (package.json). Shipped in the plugin zip (.distignore re-includes this one file), so `npm run build` works there
 * too. No network.
 */

'use strict';

const crypto = require( 'crypto' );
const fs = require( 'fs' );
const path = require( 'path' );
const postcss = require( 'postcss' );
const cssnano = require( 'cssnano' );
const valueParser = require( 'postcss-value-parser' );
const terser = require( 'terser' );

/** The plugin folder. */
const ROOT = path.resolve( __dirname, '..' );

/** The output folder, relative to the plugin folder (POSIX separators). */
const DIST = 'assets/dist';

/** The bundle's file name. */
const FILE = 'admin.bundle.min.css';

/** The manifest's file name (UI\Assets::MANIFEST). */
const MANIFEST = 'admin-bundle.json';

/** The sources, in bundle order (UI\Assets::BUNDLE_SOURCES). */
const SOURCES = [
	'assets/ui/tokens.css',
	'assets/ui/kit/base.css',
	'assets/ui/kit/button.css',
	'assets/ui/kit/badge.css',
	'assets/ui/kit/card.css',
	'assets/ui/kit/tabs.css',
	'assets/ui/kit/form.css',
	'assets/ui/kit/fieldrow.css',
	'assets/ui/kit/notice.css',
	'assets/ui/kit/dialog.css',
	'assets/ui/kit/toggle.css',
	'assets/ui/kit/progress.css',
	'assets/ui/kit/tip.css',
	'assets/ui/admin-ui.css',
	'assets/ui/combo-shell.css',
	'assets/ui/combo.css',
	'assets/ui/table.css',
	'assets/ui/row-actions.css',
	'assets/admin/admin.css', // the chrome's stylesheet ships with the Rooster admin chrome library; our pieces on it (on-chrome.css) load beside the bundle
];

/**
 * The chrome bundle (UI-PLAN Phase 4): on a screen under the Rooster admin chrome the kit's parts and the combobox's
 * sheet are the chrome library's, so this bundle leaves them out (UI\Assets::chrome_bundle_sources() lists the same
 * files in the same order). Its file and manifest beside the full ones.
 */
const CHROME_FILE = 'admin-chrome.bundle.min.css';
const CHROME_MANIFEST = 'admin-chrome-bundle.json';
const CHROME_SOURCES = SOURCES.filter(
	( rel ) =>
		! rel.startsWith( 'assets/ui/kit/' ) &&
		! [ 'assets/ui/combo-shell.css', 'assets/ui/combo.css' ].includes( rel )
);

/** The folders whose scripts and stylesheets get a minified twin beside them (not their subfolders). */
const TWIN_DIRS = [ 'assets/ui', 'assets/ui/kit', 'assets/ui/prospectus' ];

/** The twins' manifest (UI\MinTwinsTest). */
const TWINS_MANIFEST = 'assets/ui/min.json';

/** terser's options: no comments; the defaults otherwise (a classic script keeps its top-level names). */
const TERSER = { format: { comments: false } };

/** cssnano's options: the default preset without comments; svgo off (the inline SVGs stay as written). */
const NANO = {
	preset: [
		'default',
		{ discardComments: { removeAll: true }, svgo: false },
	],
};

/**
 * The sha256 of a buffer or string, hex.
 *
 * @param {Buffer|string} data Data.
 * @return {string} Hex digest.
 */
function sha256( data ) {
	return crypto.createHash( 'sha256' ).update( data ).digest( 'hex' );
}

/**
 * Whether a url() value is relative to its stylesheet (not a data URI, an absolute URL, a root path or a fragment).
 *
 * @param {string} url URL as written.
 * @return {boolean} Relative.
 */
function isRelative( url ) {
	return '' !== url && ! /^(?:[a-z][a-z0-9+.-]*:|\/|#)/i.test( url );
}

/**
 * Rewrites the relative url()s of a parsed stylesheet so they resolve from the dist folder. Fails on @import (the
 * bundle would have to inline it).
 *
 * @param {import('postcss').Root} root    Parsed stylesheet.
 * @param {string}                 fromDir The stylesheet's folder, relative to the plugin folder (POSIX).
 */
function rebaseUrls( root, fromDir ) {
	root.walkAtRules( 'import', ( rule ) => {
		throw rule.error(
			'build-assets: @import is not supported in a bundled source.'
		);
	} );
	root.walkDecls( ( decl ) => {
		if ( ! /url\(/i.test( decl.value ) ) {
			return;
		}
		const parsed = valueParser( decl.value );
		let changed = false;
		parsed.walk( ( node ) => {
			if (
				'function' !== node.type ||
				'url' !== node.value.toLowerCase()
			) {
				return undefined;
			}
			const arg = node.nodes.find(
				( n ) => 'word' === n.type || 'string' === n.type
			);
			if ( ! arg ) {
				return false;
			}
			const raw = arg.value.trim();
			if ( ! isRelative( raw ) ) {
				return false;
			}
			const cut = raw.search( /[?#]/ );
			const file = -1 === cut ? raw : raw.slice( 0, cut );
			const tail = -1 === cut ? '' : raw.slice( cut );
			const target = path.posix.normalize(
				path.posix.join( fromDir, file )
			);
			arg.value = path.posix.relative( DIST, target ) + tail;
			changed = true;
			return false;
		} );
		if ( changed ) {
			decl.value = parsed.toString();
		}
	} );
}

/**
 * An object with its keys sorted, recursively (arrays keep their order).
 *
 * @param {*} value Value.
 * @return {*} Sorted copy.
 */
function sortKeys( value ) {
	if ( Array.isArray( value ) ) {
		return value.map( sortKeys );
	}
	if ( value && 'object' === typeof value ) {
		const out = {};
		for ( const key of Object.keys( value ).sort() ) {
			out[ key ] = sortKeys( value[ key ] );
		}
		return out;
	}
	return value;
}

/**
 * Builds the bundle and its manifest in memory.
 *
 * @return {Promise<{css: string, manifest: string}>} The two files' contents.
 */
async function build( list = SOURCES, file = FILE ) {
	const parts = [];
	const sources = [];
	for ( const rel of list ) {
		const abs = path.join( ROOT, rel );
		const bytes = fs.readFileSync( abs );
		sources.push( {
			path: rel,
			bytes: bytes.length,
			sha256: sha256( bytes ),
		} );
		const root = postcss.parse( bytes.toString( 'utf8' ), { from: abs } );
		rebaseUrls( root, path.posix.dirname( rel ) );
		const result = await postcss( [ cssnano( NANO ) ] ).process( root, {
			from: abs,
			to: path.join( ROOT, DIST, file ),
			map: false,
		} );
		parts.push( result.css.trim() );
	}
	const css = parts.join( '\n' ) + '\n';
	const manifest = sortKeys( {
		version: 1,
		file,
		hash: sha256( css ).slice( 0, 16 ),
		sources,
	} );
	return { css, manifest: JSON.stringify( manifest, null, '\t' ) + '\n' };
}

/**
 * Builds the minified twins of TWIN_DIRS and their manifest in memory.
 *
 * @return {Promise<Object<string, string>>} Absolute path => contents.
 */
async function twins() {
	const files = {};
	const entries = {};
	for ( const dir of TWIN_DIRS ) {
		for ( const name of fs.readdirSync( path.join( ROOT, dir ) ).sort() ) {
			const parts = /^([\w-]+)\.(js|css)$/.exec( name );
			if ( ! parts ) {
				continue;
			}
			const rel = dir + '/' + name;
			const twin = dir + '/' + parts[ 1 ] + '.min.' + parts[ 2 ];
			const source = fs.readFileSync( path.join( ROOT, rel ), 'utf8' );
			let out;
			if ( 'js' === parts[ 2 ] ) {
				const result = await terser.minify( source, {
					...TERSER,
					module: /^\s*(?:import|export)\b/m.test( source ),
				} );
				out = result.code + '\n';
			} else {
				const result = await postcss( [ cssnano( NANO ) ] ).process(
					source,
					{
						from: path.join( ROOT, rel ),
						to: path.join( ROOT, twin ),
						map: false,
					}
				);
				out = result.css.trim() + '\n';
			}
			files[ path.join( ROOT, twin ) ] = out;
			entries[ rel ] = {
				sha256: sha256( source ),
				twin,
				twin_sha256: sha256( out ),
			};
		}
	}
	files[ path.join( ROOT, TWINS_MANIFEST ) ] =
		JSON.stringify( sortKeys( { version: 1, files: entries } ), null, '\t' ) +
		'\n';
	return files;
}

/**
 * The file's current contents ('' when missing).
 *
 * @param {string} file Absolute path.
 * @return {string} Contents.
 */
function current( file ) {
	try {
		return fs.readFileSync( file, 'utf8' );
	} catch ( e ) {
		return '';
	}
}

/**
 * Runs the build (or the check) and sets the exit code.
 */
async function main() {
	const check = process.argv.includes( '--check' );
	const out = await build();
	const chrome = await build( CHROME_SOURCES, CHROME_FILE );
	const files = {
		[ path.join( ROOT, DIST, FILE ) ]: out.css,
		[ path.join( ROOT, DIST, MANIFEST ) ]: out.manifest,
		[ path.join( ROOT, DIST, CHROME_FILE ) ]: chrome.css,
		[ path.join( ROOT, DIST, CHROME_MANIFEST ) ]: chrome.manifest,
		...( await twins() ),
	};
	if ( check ) {
		const stale = Object.keys( files ).filter(
			( file ) => current( file ) !== files[ file ]
		);
		if ( stale.length ) {
			process.stderr.write(
				'build-assets: out of date (run npm run build:assets): ' +
					stale
						.map( ( f ) =>
							path
								.relative( ROOT, f )
								.split( path.sep )
								.join( '/' )
						)
						.join( ', ' ) +
					'\n'
			);
			process.exitCode = 1;
			return;
		}
		process.stdout.write( 'build-assets: up to date\n' );
		return;
	}
	fs.mkdirSync( path.join( ROOT, DIST ), { recursive: true } );
	for ( const file of Object.keys( files ) ) {
		if ( current( file ) !== files[ file ] ) {
			fs.writeFileSync( file, files[ file ] );
		}
	}
	const json = JSON.parse( out.manifest );
	process.stdout.write(
		`build-assets: ${ DIST }/${ FILE } ${ Buffer.byteLength(
			out.css
		) } bytes, hash ${ json.hash }\n`
	);
	process.stdout.write(
		`build-assets: ${ DIST }/${ CHROME_FILE } ${ Buffer.byteLength(
			chrome.css
		) } bytes, hash ${ JSON.parse( chrome.manifest ).hash }\n`
	);
	process.stdout.write(
		`build-assets: ${
			Object.keys(
				JSON.parse( files[ path.join( ROOT, TWINS_MANIFEST ) ] ).files
			).length
		} minified twins in ${ TWIN_DIRS.join( ', ' ) } (${ TWINS_MANIFEST })\n`
	);
}

main().catch( ( error ) => {
	process.stderr.write(
		String( error && error.stack ? error.stack : error ) + '\n'
	);
	process.exitCode = 1;
} );
