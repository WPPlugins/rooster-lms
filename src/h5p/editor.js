/**
 * The Rooster H5P editor in our page (QT S4a; H5P-PLAN §2.5; owner 2026-10-20: no iframe).
 *
 * A classic script enqueued in wp-admin (H5P\Editor::enqueue) next to `window.H5PIntegration.editor`. It loads the
 * vendored core and editor assets into the page on demand (in order, once), gives the editor library what its
 * iframe wrapper used to give it (H5PEditor.$, the integration settings, getAjaxUrl with our REST nonce and the
 * editor token, H5P.$body, semiFullscreen) and boots `H5PEditor.LibrarySelector` with the library preset inside the
 * container the caller gives: the library's own form, widgets and CKEditor render there. The caller (the Designer's
 * H5P form, src/admin/course-builder/lesson/h5p.js) owns the type chooser, Save and the chrome.
 *
 *   const handle = await window.roosterLmsH5P.open( element, { library, params, metadata, contentId } );
 *   const content = handle.getContent(); // { library, params, metadata, titleOk }
 *   handle.destroy();
 */
const state = {
	assets: null,
	booted: false,
};

/**
 * Loads a script once (skipped when the page holds it already).
 *
 * @param {string} src URL.
 * @return {Promise<void>} Done.
 */
function loadScript( src ) {
	return new Promise( ( resolve, reject ) => {
		const bare = src.split( '?' )[ 0 ];
		const present = Array.from( document.scripts ).some(
			( s ) => s.src && s.src.split( '?' )[ 0 ] === bare
		);
		if ( present ) {
			resolve();
			return;
		}
		const el = document.createElement( 'script' );
		el.src = src;
		el.async = false;
		el.onload = () => resolve();
		el.onerror = () =>
			reject( new Error( 'h5p editor: cannot load ' + src ) );
		document.head.appendChild( el );
	} );
}

/**
 * Loads a stylesheet once.
 *
 * @param {string} href URL.
 */
function loadStyle( href ) {
	const bare = href.split( '?' )[ 0 ];
	const present = Array.from(
		document.querySelectorAll( 'link[rel="stylesheet"]' )
	).some( ( l ) => l.href && l.href.split( '?' )[ 0 ] === bare );
	if ( present ) {
		return;
	}
	const el = document.createElement( 'link' );
	el.rel = 'stylesheet';
	el.href = href;
	document.head.appendChild( el );
}

/**
 * The vendored assets, loaded in order (the core before the editor, the language file last), once per page.
 *
 * @return {Promise<void>} Done.
 */
function loadAssets() {
	if ( ! state.assets ) {
		const editor =
			( window.H5PIntegration && window.H5PIntegration.editor ) || {};
		const assets = editor.assets || { css: [], js: [] };
		// Seeded before the scripts load: h5peditor.js copies window.parent.H5PEditor (our own window here) into
		// the namespace, and h5peditor-metadata.js captures H5PEditor.metadataSemantics as it loads.
		window.H5PEditor = Object.assign( window.H5PEditor || {}, {
			copyrightSemantics: editor.copyrightSemantics,
			metadataSemantics: editor.metadataSemantics,
		} );
		state.assets = ( async () => {
			( assets.css || [] ).forEach( loadStyle );
			for ( const src of assets.js || [] ) {
				await loadScript( src );
			}
		} )();
	}
	return state.assets;
}

/**
 * What the iframe wrapper's document used to set up, once: the editor's settings, our ajax URL (REST nonce and the
 * editor token in the query, so the editor's jQuery and XHR calls authenticate), the core's body, fullscreen.
 */
function boot() {
	if ( state.booted ) {
		return;
	}
	const H5P = window.H5P;
	const ns = window.H5PEditor;
	const settings = window.H5PIntegration.editor;
	ns.$ = H5P.jQuery;
	ns.basePath = settings.libraryUrl;
	ns.fileIcon = settings.fileIcon;
	ns.ajaxPath = settings.ajaxPath;
	ns.filesPath = settings.filesPath;
	ns.apiVersion = settings.apiVersion;
	ns.contentLanguage = settings.language;
	ns.copyrightSemantics = settings.copyrightSemantics;
	ns.metadataSemantics = settings.metadataSemantics;
	ns.assets = settings.assets;
	ns.baseUrl = '';
	ns.enableContentHub = false;
	ns.getAjaxUrl = ( action, parameters ) => {
		const base = settings.ajaxPath + action;
		let url =
			base +
			( base.includes( '?' ) ? '&' : '?' ) +
			'token=' +
			encodeURIComponent( settings.token );
		if ( parameters ) {
			Object.keys( parameters ).forEach( ( key ) => {
				url +=
					'&' +
					encodeURIComponent( key ) +
					'=' +
					encodeURIComponent( parameters[ key ] );
			} );
		}
		return url;
	};
	// The REST nonce as the X-WP-Nonce header (never in the address): the editor's jQuery calls and its file
	// uploader's raw XMLHttpRequest both pass here; only requests to our editor routes get the header.
	// Once per request: a second setRequestHeader() would join the values ("a, b"), which WordPress refuses, and the
	// player's jQuery prefilter (player.js) may have set it already.
	const xhrOpen = window.XMLHttpRequest.prototype.open;
	const xhrSend = window.XMLHttpRequest.prototype.send;
	const xhrHeader = window.XMLHttpRequest.prototype.setRequestHeader;
	window.XMLHttpRequest.prototype.open = function ( method, url, ...rest ) {
		this.rlH5pEditorRoute = String( url ).startsWith( settings.ajaxPath );
		this.rlH5pNonceSet = false;
		return xhrOpen.call( this, method, url, ...rest );
	};
	window.XMLHttpRequest.prototype.setRequestHeader = function (
		name,
		value
	) {
		if ( 'x-wp-nonce' === String( name ).toLowerCase() ) {
			if ( this.rlH5pNonceSet ) {
				return undefined;
			}
			this.rlH5pNonceSet = true;
		}
		return xhrHeader.call( this, name, value );
	};
	window.XMLHttpRequest.prototype.send = function ( body ) {
		if ( this.rlH5pEditorRoute ) {
			this.setRequestHeader( 'X-WP-Nonce', settings.nonce );
		}
		return xhrSend.call( this, body );
	};
	window.H5PIntegration.loadedJs = window.H5PIntegration.loadedJs || [];
	window.H5PIntegration.loadedCss = window.H5PIntegration.loadedCss || [];
	window.H5PIntegration.hubIsEnabled = false;
	H5P.$body = H5P.jQuery( document.body );
	H5P.$window = H5P.jQuery( window );
	// The editor's "semi fullscreen" (the HTML widget, the drag-and-drop editor): our page, no iframe to resize.
	ns.semiFullscreen = ( $element, after, done ) => {
		$element.addClass( 'h5peditor-semi-fullscreen' );
		document.body.classList.add( 'rl-h5p-semi-fullscreen' );
		const onKey = ( e ) => {
			if ( 'Escape' === e.key ) {
				exit();
			}
		};
		const exit = () => {
			$element.removeClass( 'h5peditor-semi-fullscreen' );
			document.body.classList.remove( 'rl-h5p-semi-fullscreen' );
			document.removeEventListener( 'keyup', onKey );
			done();
		};
		document.addEventListener( 'keyup', onKey );
		after();
		return exit;
	};
	state.booted = true;
}

/**
 * Opens the editor for a library inside an element.
 *
 * @param {HTMLElement} element             Container (emptied).
 * @param {Object}      options             Options.
 * @param {string}      options.library     "H5P.DragText 1.10".
 * @param {Object}      [options.params]    Parameters (an existing content's).
 * @param {Object}      [options.metadata]  Metadata (title, …).
 * @param {number}      [options.contentId] The content edited (0 = new; uploads go to the editor folder).
 * @param {Function}    [options.onReady]   Called when the form is up.
 * @return {Promise<Object>} { getContent, destroy }.
 */
async function open( element, options ) {
	if ( ! window.H5PIntegration || ! window.H5PIntegration.editor ) {
		throw new Error( 'h5p editor: no H5PIntegration.editor on this page' );
	}
	await loadAssets();
	boot();
	const ns = window.H5PEditor;
	const $ = ns.$;
	ns.contentId = options.contentId || 0;
	ns.defaultLanguage =
		options.metadata && options.metadata.defaultLanguage
			? options.metadata.defaultLanguage
			: undefined;
	element.innerHTML = '';
	// The host stays ours; the library's form REPLACES the inner element it is appended to (ns.Form.appendTo), as
	// it replaced the iframe's body.
	// data-rl-native: the editor's own selects stay native (our combo enhancer skips them).
	const $host = $(
		'<div class="rl-h5p-editor-host" data-rl-native="1"></div>'
	).appendTo( element );
	const $inner = $( '<div class="h5p-editor h5peditor"></div>' ).appendTo(
		$host
	);
	const $loading = $(
		'<div class="h5peditor-loading h5p-throbber">' +
			ns.t( 'core', 'loading' ) +
			'</div>'
	).appendTo( $inner );
	const libraries = await $.ajax( { url: ns.getAjaxUrl( 'libraries' ) } );
	$loading.remove();
	const defaults = JSON.stringify( {
		params: options.params || {},
		metadata: options.metadata || {},
	} );
	const selector = new ns.LibrarySelector(
		libraries,
		options.library || '',
		defaults
	);
	selector.appendTo( $inner );
	const ready = new Promise( ( resolve ) => {
		selector.on( 'editorloaded', () => {
			if ( options.onReady ) {
				options.onReady();
			}
			resolve();
		} );
	} );
	if ( options.library ) {
		selector.setLibrary( options.library );
		await ready;
	}
	return {
		selector,
		/**
		 * The content as the editor holds it now.
		 *
		 * @return {Object} { library, params, metadata, titleOk }.
		 */
		getContent() {
			let titleOk = true;
			if ( selector.form && selector.form.metadataForm ) {
				const field = selector.form.metadataForm.getExtraTitleField();
				titleOk = field ? !! field.validate() : true;
				if ( ! titleOk && field && field.$input ) {
					field.$input.focus();
				}
			}
			return {
				library: selector.getCurrentLibrary(),
				params: selector.form ? selector.getParams() : null,
				metadata: selector.form ? selector.getMetadata() : null,
				titleOk,
			};
		},
		destroy() {
			if ( selector.form && selector.form.remove ) {
				selector.form.remove();
			}
			$host.remove();
		},
	};
}

window.roosterLmsH5P = { open, loadAssets };
