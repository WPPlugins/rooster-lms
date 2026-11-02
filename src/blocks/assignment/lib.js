/**
 * Pure helpers of the assignment view (view.js; tested by lib.test.js): the recorder's support and format, the file
 * checks the server repeats (types, sizes, count), the countdown.
 */

/**
 * Recording formats to try, best first, by kind.
 */
export const CANDIDATES = {
	audio: [
		'audio/mp4',
		'audio/ogg;codecs=opus',
		'audio/ogg',
		'audio/webm;codecs=opus',
		'audio/webm',
	],
	video: [ 'video/webm;codecs=vp9,opus', 'video/webm', 'video/mp4' ],
};

/**
 * Whether the browser can record a kind here, and in which format: {record: true, mime} or {record: false, mime: ''}
 * (no MediaRecorder, no getUserMedia, no secure context, or no format: the file input is the fallback).
 *
 * @param {Object} win  The window (or a stand-in).
 * @param {string} kind audio|video.
 * @return {{record: boolean, mime: string}} Support.
 */
export function recorderSupport( win, kind ) {
	const none = { record: false, mime: '' };
	if ( ! win || win.isSecureContext === false ) {
		return none;
	}
	const Recorder = win.MediaRecorder;
	const devices = win.navigator && win.navigator.mediaDevices;
	if (
		typeof Recorder !== 'function' ||
		! devices ||
		typeof devices.getUserMedia !== 'function'
	) {
		return none;
	}
	const list = CANDIDATES[ kind ] || [];
	if ( typeof Recorder.isTypeSupported !== 'function' ) {
		return { record: true, mime: '' };
	}
	for ( const mime of list ) {
		if ( Recorder.isTypeSupported( mime ) ) {
			return { record: true, mime };
		}
	}
	return none;
}

/**
 * The file extension of a recording's MIME type (what WordPress's allowed types know; audio/webm is `weba`, which
 * MapModule adds to WordPress's types).
 *
 * @param {string} mime MIME type (parameters allowed).
 * @param {string} kind audio|video (the default when the type is unknown).
 * @return {string} Extension.
 */
export function extensionFor( mime, kind ) {
	const base = String( mime || '' )
		.split( ';' )[ 0 ]
		.trim()
		.toLowerCase();
	const map = {
		'audio/webm': 'weba',
		'audio/mp4': 'm4a',
		'audio/ogg': 'ogg',
		'audio/mpeg': 'mp3',
		'video/webm': 'webm',
		'video/mp4': 'mp4',
	};
	if ( map[ base ] ) {
		return map[ base ];
	}
	return kind === 'video' ? 'webm' : 'weba';
}

/**
 * The kind of a file by its MIME type: 2 audio, 3 video, 1 other (AssignmentService::KIND_*).
 *
 * @param {string} mime MIME type.
 * @return {number} Kind.
 */
export function kindOf( mime ) {
	const m = String( mime || '' ).toLowerCase();
	if ( m.indexOf( 'audio/' ) === 0 ) {
		return 2;
	}
	if ( m.indexOf( 'video/' ) === 0 ) {
		return 3;
	}
	return 1;
}

/**
 * Why a file cannot be added ('' when it can): tooMany, badType, tooBig. The server checks the same.
 *
 * @param {Object} file  {name, size, type}.
 * @param {Object} cfg   {exts, maxFileMb, maxMediaMb, maxFiles, audio, video}.
 * @param {number} count Files already on the answer.
 * @return {string} Reason key.
 */
export function fileProblem( file, cfg, count ) {
	if ( count >= ( cfg.maxFiles || 1 ) ) {
		return 'tooMany';
	}
	const name = String( file.name || '' );
	const ext =
		name.indexOf( '.' ) === -1 ? '' : name.split( '.' ).pop().toLowerCase();
	if ( ( cfg.exts || [] ).indexOf( ext ) === -1 ) {
		return 'badType';
	}
	const kind = kindOf( file.type );
	if ( ( kind === 2 && ! cfg.audio ) || ( kind === 3 && ! cfg.video ) ) {
		return 'badType';
	}
	const limit = ( kind === 1 ? cfg.maxFileMb : cfg.maxMediaMb ) || 1;
	if ( ( file.size || 0 ) > limit * 1024 * 1024 ) {
		return 'tooBig';
	}
	return '';
}

/**
 * A countdown clock: H:MM:SS, or M:SS under an hour.
 *
 * @param {number} sec Seconds.
 * @return {string} Clock.
 */
export function clock( sec ) {
	const s = Math.max( 0, Math.floor( sec || 0 ) );
	const h = Math.floor( s / 3600 );
	const m = Math.floor( ( s % 3600 ) / 60 );
	const r = s % 60;
	const two = ( n ) => ( n < 10 ? '0' : '' ) + n;
	return h > 0 ? h + ':' + two( m ) + ':' + two( r ) : m + ':' + two( r );
}
