/**
 * The assignment (Learn\AssignmentView): start or retake (R257 POST), the open try's draft (R258 PATCH), files uploaded
 * one by one to the protected folder (R258 POST …/files, then saved on the draft), audio and video answers recorded
 * with MediaRecorder (a file input with `capture` where the browser cannot record), the countdown that hands the
 * answer in at zero, and the hand-in (R258 PATCH submit). The page renders again after a start or a hand-in.
 */
import { ask } from '../shared/ask';
import { call, readConfig, say } from '../shared/learn-api';
import {
	clock,
	extensionFor,
	fileProblem,
	kindOf,
	recorderSupport,
} from './lib';

/**
 * One assignment block.
 *
 * @param {Element} root The block's root.
 */
function assignment( root ) {
	const cfg = readConfig( root, 'data-rl-assignment' );
	const t = cfg.i18n || {};
	const form = root.querySelector( '[data-rl-asg-form]' );
	const msg = root.querySelector( '[data-rl-asg-msg]' );
	let busy = false;

	const start = root.querySelector( '[data-rl-asg="start"]' );
	if ( start ) {
		start.addEventListener( 'click', async () => {
			if ( busy ) {
				return;
			}
			busy = true;
			start.disabled = true;
			try {
				await call( cfg, 'assignments/' + cfg.item + '/tries', {
					method: 'POST',
					json: {},
				} );
				window.location.reload();
			} catch ( e ) {
				say( msg, e.message || t.failed || '' );
				start.disabled = false;
				busy = false;
			}
		} );
	}
	if ( ! form || ! cfg.submission ) {
		return;
	}
	const bodyField = form.querySelector( 'textarea[name="body"]' );
	const list = root.querySelector( '[data-rl-asg-files]' );
	const files = Array.isArray( cfg.files ) ? cfg.files.slice() : [];

	async function save( submit ) {
		return call( cfg, 'submissions/' + cfg.submission, {
			method: 'PATCH',
			json: {
				body: bodyField ? bodyField.value : '',
				files,
				submit: !! submit,
			},
		} );
	}

	async function handIn( confirmed ) {
		if ( busy ) {
			return;
		}
		const empty =
			( ! bodyField || bodyField.value.trim() === '' ) &&
			files.length === 0;
		if ( empty ) {
			say( msg, t.empty || '' );
			return;
		}
		// FB10: the site's dialog; the answer cannot be changed afterwards.
		if (
			! confirmed &&
			! ( await ask( {
				question: t.confirm || '',
				confirm: t.handIn || '',
				cancel: t.keepEdit || '',
			} ) )
		) {
			return;
		}
		busy = true;
		try {
			await save( true );
			window.location.reload();
		} catch ( e ) {
			say( msg, e.message || t.failed || '' );
			busy = false;
		}
	}

	function addItem( file ) {
		if ( ! list ) {
			return;
		}
		const li = document.createElement( 'li' );
		li.setAttribute( 'data-rl-asg-file', String( file.id ) );
		const a = document.createElement( 'a' );
		// The server's download link (its own nonce): never the REST nonce in a URL (W2 review A-5).
		a.href = file.url || '#';
		a.textContent = file.name || String( file.id );
		const remove = document.createElement( 'button' );
		remove.type = 'button';
		remove.className =
			'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm';
		remove.setAttribute( 'data-rl-asg-remove', String( file.id ) );
		remove.textContent = t.remove || '';
		li.appendChild( a );
		li.appendChild( document.createTextNode( ' ' ) );
		li.appendChild( remove );
		list.appendChild( li );
	}

	async function upload( blob, name ) {
		const problem = fileProblem(
			{ name, size: blob.size, type: blob.type },
			cfg,
			files.length
		);
		if ( problem ) {
			say( msg, t[ problem ] || t.failed || '' );
			return;
		}
		say( msg, t.uploading || '' );
		const data = new window.FormData();
		data.append( 'file', blob, name );
		try {
			const res = await call(
				cfg,
				'submissions/' + cfg.submission + '/files',
				{ method: 'POST', form: data }
			);
			files.push( { id: res.id, kind: res.kind || kindOf( blob.type ) } );
			await save( false );
			addItem( { id: res.id, name, url: res.url } );
			say( msg, t.uploaded || '' );
		} catch ( e ) {
			say( msg, e.message || t.failed || '' );
		}
	}

	root.addEventListener( 'change', ( e ) => {
		const input = e.target.closest( '[data-rl-asg-upload]' );
		if ( ! input || ! input.files || ! input.files.length ) {
			return;
		}
		const file = input.files[ 0 ];
		input.value = '';
		upload( file, file.name );
	} );

	root.addEventListener( 'click', async ( e ) => {
		const button = e.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		if ( button.hasAttribute( 'data-rl-asg-remove' ) ) {
			const id = Number( button.getAttribute( 'data-rl-asg-remove' ) );
			const at = files.findIndex( ( f ) => Number( f.id ) === id );
			if ( at === -1 ) {
				return;
			}
			const removed = files.splice( at, 1 );
			try {
				await save( false );
				const li = button.closest( 'li' );
				if ( li ) {
					li.remove();
				}
				say( msg, t.removed || '' );
			} catch ( err ) {
				files.splice( at, 0, ...removed );
				say( msg, err.message || t.failed || '' );
			}
		} else if ( button.getAttribute( 'data-rl-asg' ) === 'save' ) {
			try {
				await save( false );
				say( msg, t.saved || '' );
			} catch ( err ) {
				say( msg, err.message || t.failed || '' );
			}
		}
	} );

	form.addEventListener( 'submit', ( e ) => {
		e.preventDefault();
		handIn( false );
	} );

	// Recorders.
	root.querySelectorAll( '[data-rl-asg-recorder]' ).forEach( ( box ) => {
		const kind = box.getAttribute( 'data-rl-asg-recorder' );
		const support = recorderSupport( window, kind );
		const startRec = box.querySelector( '[data-rl-asg-rec="start"]' );
		const fallback = box.querySelector( '[data-rl-asg-fallback]' );
		const useFallback = () => {
			if ( startRec ) {
				startRec.hidden = true;
			}
			if ( fallback ) {
				fallback.hidden = false;
			}
		};
		if ( ! support.record ) {
			useFallback();
			return;
		}
		const stopRec = box.querySelector( '[data-rl-asg-rec="stop"]' );
		const time = box.querySelector( '[data-rl-asg-rectime]' );
		const preview = box.querySelector( '[data-rl-asg-preview]' );
		let recorder = null;
		let stream = null;
		let chunks = [];
		let timer = null;
		let seconds = 0;
		startRec.addEventListener( 'click', async () => {
			try {
				stream = await window.navigator.mediaDevices.getUserMedia(
					kind === 'video'
						? { audio: true, video: true }
						: { audio: true }
				);
			} catch ( err ) {
				say( msg, t.noDevice || '' );
				useFallback();
				return;
			}
			chunks = [];
			recorder = new window.MediaRecorder(
				stream,
				support.mime ? { mimeType: support.mime } : undefined
			);
			recorder.addEventListener( 'dataavailable', ( ev ) => {
				if ( ev.data && ev.data.size > 0 ) {
					chunks.push( ev.data );
				}
			} );
			recorder.addEventListener( 'stop', () => {
				window.clearInterval( timer );
				stream.getTracks().forEach( ( track ) => track.stop() );
				if ( preview ) {
					preview.srcObject = null;
					preview.hidden = true;
				}
				const type =
					recorder.mimeType || support.mime || kind + '/webm';
				const blob = new window.Blob( chunks, {
					type: type.split( ';' )[ 0 ],
				} );
				const name =
					( t.recordName || 'recording' ).replace( /\s+/g, '-' ) +
					'-' +
					Date.now() +
					'.' +
					extensionFor( type, kind );
				upload( blob, name );
			} );
			if ( preview ) {
				preview.srcObject = stream;
				preview.hidden = false;
				preview.play().catch( () => {} );
			}
			recorder.start( 1000 );
			seconds = 0;
			say( time, t.recording || '' );
			timer = window.setInterval( () => {
				seconds++;
				say( time, ( t.recording || '' ) + ' ' + clock( seconds ) );
			}, 1000 );
			startRec.hidden = true;
			stopRec.hidden = false;
			stopRec.focus();
		} );
		stopRec.addEventListener( 'click', () => {
			if ( recorder && recorder.state !== 'inactive' ) {
				recorder.stop();
			}
			stopRec.hidden = true;
			startRec.hidden = false;
			say( time, '' );
		} );
	} );

	// The countdown: at zero the answer is handed in (the server allows its grace).
	const clockEl = root.querySelector( '[data-rl-asg-clock]' );
	if ( clockEl && cfg.remaining >= 0 ) {
		const end = Date.now() + cfg.remaining * 1000;
		const tick = window.setInterval( () => {
			const left = Math.max(
				0,
				Math.round( ( end - Date.now() ) / 1000 )
			);
			clockEl.textContent = clock( left );
			if ( left <= 0 ) {
				window.clearInterval( tick );
				say( msg, t.timeUp || '' );
				const empty =
					( ! bodyField || bodyField.value.trim() === '' ) &&
					files.length === 0;
				if ( ! empty ) {
					handIn( true );
				}
			}
		}, 1000 );
	}
}

function init() {
	document.querySelectorAll( '[data-rl-assignment]' ).forEach( assignment );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
