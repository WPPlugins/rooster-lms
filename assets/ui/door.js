/**
 * Rooster LMS: the Door check-in page (EQ-A, design/EVENT-QR-PLAN.md §3.2). Plain script, no build step.
 *
 * The camera reads tickets with the browser's BarcodeDetector where it exists, else with our own decoder
 * (assets/ui/qr-decode.js, window.RoosterLmsQr); a typed code and the search by name are the other ways in. Every scan
 * is sent to R165 (POST /rooster-lms/v1/live/door/{date}, { scans: [ { id, code } ], now }); without a connection it
 * waits in this phone's queue (localStorage, per date) with the phone's time of the scan (`at`) and the queue is sent
 * when the connection returns: the server de-duplicates (a repeat answers amber) and corrects the queued times by its
 * clock against the phone's `now` (EQ-FIX, EQ-R5). Every scan is answered on its own (EQ-R6): an answered scan leaves
 * the queue, only one answered `retry` (a server failure) stays, so one bad scan never blocks the others. The answer is
 * shown large in green, amber or red, with a tone and a vibration; the counter "n of m expected" follows every answer
 * and a poll of R166.
 */
( function () {
	'use strict';

	const cfg = window.roosterLmsDoor;
	if ( ! cfg || ! cfg.rest ) {
		return;
	}
	const S = cfg.strings || {};
	const KEY = 'rooster-lms-door-queue-' + cfg.occurrence;
	const $ = function ( id ) {
		return document.getElementById( id );
	};
	const result = $( 'rl-door-result' );
	const counter = $( 'rl-door-counter' );
	const queueLine = $( 'rl-door-queue' );
	const video = $( 'rl-door-video' );
	const cameraBtn = $( 'rl-door-camera' );
	const cameraState = $( 'rl-door-camera-state' );
	let stream = null;
	let detector = null;
	let canvas = null;
	let lastCode = '';
	let lastAt = 0;
	let busy = false;
	let flushing = false;
	let batchSize = 200;
	const CODE_MAX = 2000;

	/* ---- Queue (EQ-7) ---- */
	function readQueue() {
		try {
			const q = JSON.parse( window.localStorage.getItem( KEY ) || '[]' );
			return Array.isArray( q ) ? q : [];
		} catch ( e ) {
			return memoryQueue;
		}
	}
	var memoryQueue = [];
	function writeQueue( q ) {
		memoryQueue = q;
		try {
			window.localStorage.setItem( KEY, JSON.stringify( q ) );
		} catch ( e ) {}
		showQueue();
	}
	function showQueue() {
		const n = readQueue().length;
		queueLine.textContent =
			n > 0 ? ( S.waiting || '%d' ).replace( '%d', String( n ) ) : '';
	}

	/* ---- Feedback ---- */
	function tone( kind ) {
		try {
			const Ctx = window.AudioContext || window.webkitAudioContext;
			if ( ! Ctx ) {
				return;
			}
			tone.ctx = tone.ctx || new Ctx();
			const o = tone.ctx.createOscillator();
			const g = tone.ctx.createGain();
			o.frequency.value =
				'green' === kind ? 880 : 'amber' === kind ? 520 : 220;
			g.gain.value = 0.15;
			o.connect( g );
			g.connect( tone.ctx.destination );
			o.start();
			o.stop( tone.ctx.currentTime + ( 'red' === kind ? 0.45 : 0.18 ) );
		} catch ( e ) {}
		if ( navigator.vibrate ) {
			navigator.vibrate(
				'green' === kind
					? 80
					: 'amber' === kind
					? [ 80, 60, 80 ]
					: [ 250, 80, 250 ]
			);
		}
	}
	function show( kind, text ) {
		result.className =
			'rl-door__result' + ( kind ? ' rl-door__result--' + kind : '' );
		result.textContent = text;
	}
	function showCounter( c ) {
		if ( ! c || 'number' !== typeof c.in ) {
			return;
		}
		// S.counter is "<strong>%1$s</strong> of %2$s expected" (translated): text around one strong number.
		const parts = String( S.counter || '<strong>%1$s</strong> / %2$s' )
			.replace( '%2$s', c.expected.toLocaleString() )
			.split( '<strong>%1$s</strong>' );
		const strong = document.createElement( 'strong' );
		strong.textContent = c.in.toLocaleString();
		counter.textContent = '';
		counter.appendChild( document.createTextNode( parts[ 0 ] || '' ) );
		counter.appendChild( strong );
		counter.appendChild( document.createTextNode( parts[ 1 ] || '' ) );
	}

	/* ---- REST ---- */
	function request( method, body, query ) {
		const url =
			cfg.rest +
			( query
				? ( cfg.rest.indexOf( '?' ) >= 0 ? '&' : '?' ) + query
				: '' );
		return window
			.fetch( url, {
				method,
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce,
				},
				body: body ? JSON.stringify( body ) : undefined,
			} )
			.then( function ( r ) {
				return r.json().then( function ( data ) {
					return { status: r.status, data };
				} );
			} );
	}
	function newId() {
		return (
			Date.now().toString( 36 ) +
			Math.random().toString( 36 ).slice( 2, 8 )
		);
	}
	function nowSec() {
		return Math.floor( Date.now() / 1000 );
	}
	function enqueue( item, at ) {
		// A queued scan keeps the phone's time of the scan; the server corrects it by the clocks' difference.
		const q = readQueue();
		q.push( { id: item.id, code: item.code, at } );
		writeQueue( q );
		show( 'queued', S.queued );
		tone( 'amber' );
	}

	function scan( code ) {
		code = String( code || '' ).trim();
		if ( ! code ) {
			return;
		}
		if ( code.length > CODE_MAX ) {
			show( 'red', S.invalid || S.error );
			tone( 'red' );
			return;
		}
		// A live scan sends no time: the server's clock decides (EQ-R5).
		const at = nowSec();
		const item = { id: newId(), code };
		show( '', S.sending );
		request( 'POST', { scans: [ item ], now: nowSec() } )
			.then( function ( r ) {
				if ( 401 === r.status || 403 === r.status ) {
					show(
						'red',
						401 === r.status
							? S.login
							: ( r.data && r.data.message ) || S.error
					);
					tone( 'red' );
					return;
				}
				if ( 200 !== r.status || ! r.data || ! r.data.results ) {
					show( 'red', ( r.data && r.data.message ) || S.error );
					tone( 'red' );
					return;
				}
				const res = r.data.results[ 0 ];
				showCounter( r.data.counter );
				if ( res && res.retry ) {
					// Not saved (a server failure): the scan waits in the queue like an offline one.
					enqueue( item, at );
					return;
				}
				show( res.result, res.message );
				tone( res.result );
				flush();
			} )
			.catch( function () {
				// No connection: keep the scan on the phone.
				enqueue( item, at );
			} );
	}

	function flush() {
		const q = readQueue();
		if (
			flushing ||
			0 === q.length ||
			( 'onLine' in navigator && ! navigator.onLine )
		) {
			return;
		}
		flushing = true;
		const batch = q.slice( 0, batchSize );
		request( 'POST', { scans: batch, now: nowSec() } )
			.then( function ( r ) {
				flushing = false;
				if ( 400 === r.status ) {
					// A batch the server refused as a whole: send one scan at a time, and drop a single scan it refuses.
					if ( batch.length > 1 ) {
						batchSize = 1;
					} else {
						writeQueue(
							readQueue().filter( function ( it ) {
								return it.id !== batch[ 0 ].id;
							} )
						);
					}
					flush();
					return;
				}
				if ( 200 !== r.status || ! r.data || ! r.data.results ) {
					return;
				}
				// EQ-R6: every answered scan leaves the queue except the ones answered `retry`.
				const done = {};
				let removed = 0;
				r.data.results.forEach( function ( res ) {
					if ( ! res.retry ) {
						done[ res.id ] = true;
					}
				} );
				writeQueue(
					readQueue().filter( function ( it ) {
						if ( done[ it.id ] ) {
							removed++;
							return false;
						}
						return true;
					} )
				);
				batchSize = 200;
				showCounter( r.data.counter );
				if ( removed > 0 && readQueue().length > 0 ) {
					flush();
				}
			} )
			.catch( function () {
				flushing = false;
			} );
	}

	function poll() {
		request( 'GET', null, '' )
			.then( function ( r ) {
				if ( 200 === r.status && r.data ) {
					showCounter( r.data.counter );
				}
			} )
			.catch( function () {} );
	}

	/* ---- Camera ---- */
	function found( text ) {
		const now = Date.now();
		if ( busy || ( text === lastCode && now - lastAt < 4000 ) ) {
			return;
		}
		lastCode = text;
		lastAt = now;
		busy = true;
		scan( text );
		window.setTimeout( function () {
			busy = false;
		}, 1200 );
	}

	function tick() {
		if ( ! stream ) {
			return;
		}
		if ( video.readyState >= 2 ) {
			if ( detector ) {
				detector
					.detect( video )
					.then( function ( codes ) {
						if ( codes && codes.length ) {
							found( codes[ 0 ].rawValue );
						}
					} )
					.catch( function () {} )
					.then( next );
				return;
			}
			if ( window.RoosterLmsQr ) {
				canvas = canvas || document.createElement( 'canvas' );
				const scale = Math.min(
					1,
					640 / Math.max( video.videoWidth, video.videoHeight )
				);
				canvas.width = Math.round( video.videoWidth * scale );
				canvas.height = Math.round( video.videoHeight * scale );
				const ctx = canvas.getContext( '2d', {
					willReadFrequently: true,
				} );
				ctx.drawImage( video, 0, 0, canvas.width, canvas.height );
				const text = window.RoosterLmsQr.decode(
					ctx.getImageData( 0, 0, canvas.width, canvas.height )
				);
				if ( text ) {
					found( text );
				}
			}
		}
		next();
	}
	function next() {
		window.setTimeout( function () {
			window.requestAnimationFrame( tick );
		}, 150 );
	}

	function stopCamera() {
		if ( stream ) {
			stream.getTracks().forEach( function ( t ) {
				t.stop();
			} );
		}
		stream = null;
		video.hidden = true;
		cameraBtn.textContent = S.camera_off;
		cameraState.textContent = '';
	}

	function startCamera() {
		if (
			! navigator.mediaDevices ||
			! navigator.mediaDevices.getUserMedia
		) {
			cameraState.textContent = S.no_camera;
			return;
		}
		let ready = Promise.resolve();
		if ( 'BarcodeDetector' in window && ! detector ) {
			ready = Promise.resolve(
				window.BarcodeDetector.getSupportedFormats
					? window.BarcodeDetector.getSupportedFormats()
					: [ 'qr_code' ]
			)
				.then( function ( formats ) {
					if ( formats.indexOf( 'qr_code' ) >= 0 ) {
						detector = new window.BarcodeDetector( {
							formats: [ 'qr_code' ],
						} );
					}
				} )
				.catch( function () {} );
		}
		ready
			.then( function () {
				return navigator.mediaDevices.getUserMedia( {
					video: { facingMode: 'environment' },
					audio: false,
				} );
			} )
			.then( function ( s ) {
				stream = s;
				video.srcObject = s;
				video.hidden = false;
				video.setAttribute( 'playsinline', '' );
				return video.play();
			} )
			.then( function () {
				cameraBtn.textContent = S.camera_stop;
				cameraState.textContent = S.camera_on;
				tick();
			} )
			.catch( function () {
				stopCamera();
				cameraState.textContent = S.no_camera;
			} );
	}

	cameraBtn.addEventListener( 'click', function () {
		if ( stream ) {
			stopCamera();
		} else {
			startCamera();
		}
	} );

	/* ---- Manual entry and search ---- */
	$( 'rl-door-manual' ).addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		const input = $( 'rl-door-code' );
		scan( input.value );
		input.value = '';
	} );

	const searchInput = $( 'rl-door-search' );
	const people = $( 'rl-door-people' );
	let searchTimer = 0;
	function renderPeople( list ) {
		people.textContent = '';
		if ( ! list.length ) {
			const li = document.createElement( 'li' );
			li.textContent = S.none;
			people.appendChild( li );
			return;
		}
		list.forEach( function ( p ) {
			const li = document.createElement( 'li' );
			const name = document.createElement( 'span' );
			name.textContent =
				p.name +
				( p.in && p.time ? ' · ' + S.is_in + ' ' + p.time : '' );
			li.appendChild( name );
			if ( ! p.in ) {
				const b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'rl-door__btn';
				b.textContent = S.check_in;
				b.addEventListener( 'click', function () {
					scan( p.ref );
					window.setTimeout( search, 800 );
				} );
				li.appendChild( b );
			}
			people.appendChild( li );
		} );
	}
	function search() {
		const q = searchInput.value.trim();
		if ( q.length < 2 ) {
			people.textContent = '';
			return;
		}
		request( 'GET', null, 'search=' + encodeURIComponent( q ) )
			.then( function ( r ) {
				if ( 200 === r.status && r.data ) {
					renderPeople( r.data.people || [] );
					showCounter( r.data.counter );
				}
			} )
			.catch( function () {} );
	}
	searchInput.addEventListener( 'input', function () {
		window.clearTimeout( searchTimer );
		searchTimer = window.setTimeout( search, 300 );
	} );

	window.addEventListener( 'online', flush );
	window.setInterval( flush, 15000 );
	window.setInterval( poll, Math.max( 10, cfg.poll || 30 ) * 1000 );
	showQueue();
	flush();
	show( '', S.ready );
} )();
