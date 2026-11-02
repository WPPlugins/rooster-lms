/**
 * Rooster LMS: a small QR code reader of our own (EQ-A, design/EVENT-QR-PLAN.md §3.2), the door page's fallback where
 * the browser has no BarcodeDetector. It reads the codes Rooster LMS draws (Live\Lesson\QrCode: byte mode, error
 * correction level M, versions 1 to 20) from a camera frame: block-wise binarisation, the three finder patterns, the
 * bottom-right alignment pattern, a perspective transform, the format information, unmasking, the zigzag codewords,
 * Reed-Solomon correction (GF(256), x^8 + x^4 + x^3 + x^2 + 1) and the byte segment as UTF-8.
 *
 * GPL-2.0-or-later, like the plugin. No third-party code, no network.
 *
 * window.RoosterLmsQr.decode( imageData ) → string | null   (imageData: { data: RGBA bytes, width, height })
 * window.RoosterLmsQr.decodeBits( bits, width, height ) → string | null   (bits: 1 = dark)
 * @param root
 */
( function ( root ) {
	'use strict';

	/* ---- GF(256) ---- */
	const EXP = new Array( 512 );
	const LOG = new Array( 256 );
	( function () {
		let x = 1;
		for ( let i = 0; i < 255; i++ ) {
			EXP[ i ] = x;
			LOG[ x ] = i;
			x <<= 1;
			if ( x & 0x100 ) {
				x ^= 0x11d;
			}
		}
		for ( let j = 255; j < 512; j++ ) {
			EXP[ j ] = EXP[ j - 255 ];
		}
	} )();

	function mul( a, b ) {
		return 0 === a || 0 === b ? 0 : EXP[ LOG[ a ] + LOG[ b ] ];
	}

	function div( a, b ) {
		return 0 === a ? 0 : EXP[ ( LOG[ a ] + 255 - LOG[ b ] ) % 255 ];
	}

	function pow( e ) {
		return EXP[ ( ( e % 255 ) + 255 ) % 255 ];
	}

	function syndromes( msg, nsym ) {
		const out = [];
		let any = false;
		for ( let j = 0; j < nsym; j++ ) {
			let s = 0;
			for ( let i = 0; i < msg.length; i++ ) {
				s = mul( s, EXP[ j ] ) ^ msg[ i ];
			}
			out.push( s );
			any = any || 0 !== s;
		}
		return any ? out : null;
	}

	/**
	 * Corrects a block (data then EC codewords, highest degree first); null when it cannot.
	 *
	 * @param {number[]} msg  Codewords.
	 * @param {number}   nsym EC codewords.
	 * @return {number[]|null} Corrected codewords.
	 */
	function rsCorrect( msg, nsym ) {
		const synd = syndromes( msg, nsym );
		if ( null === synd ) {
			return msg.slice();
		}
		// Berlekamp-Massey: the error locator C(x), lowest degree first.
		let C = [ 1 ];
		let B = [ 1 ];
		let L = 0;
		let m = 1;
		let b = 1;
		let i;
		for ( let k = 0; k < nsym; k++ ) {
			let d = synd[ k ];
			for ( i = 1; i <= L; i++ ) {
				d ^= mul( C[ i ] || 0, synd[ k - i ] );
			}
			if ( 0 === d ) {
				m++;
				continue;
			}
			const coef = div( d, b );
			const next = C.slice();
			for ( i = 0; i < B.length; i++ ) {
				while ( next.length <= i + m ) {
					next.push( 0 );
				}
				next[ i + m ] ^= mul( coef, B[ i ] );
			}
			if ( 2 * L <= k ) {
				B = C;
				L = k + 1 - L;
				b = d;
				m = 1;
			} else {
				m++;
			}
			C = next;
		}
		const n = msg.length;
		const positions = [];
		for ( i = 0; i < n; i++ ) {
			const xinv = pow( -( n - 1 - i ) );
			let v = 0;
			for ( let t = C.length - 1; t >= 0; t-- ) {
				v = mul( v, xinv ) ^ C[ t ];
			}
			if ( 0 === v ) {
				positions.push( i );
			}
		}
		if ( 0 === L || positions.length !== L ) {
			return null;
		}
		// Forney (first consecutive root alpha^0): e = X * Omega(X^-1) / C'(X^-1).
		const omega = [];
		for ( i = 0; i < nsym; i++ ) {
			omega.push( 0 );
		}
		for ( i = 0; i < nsym; i++ ) {
			for ( let c = 0; c < C.length && i + c < nsym; c++ ) {
				omega[ i + c ] ^= mul( synd[ i ], C[ c ] );
			}
		}
		const out = msg.slice();
		for ( let e = 0; e < positions.length; e++ ) {
			const p = n - 1 - positions[ e ];
			const Xinv = pow( -p );
			let num = 0;
			for ( let o = omega.length - 1; o >= 0; o-- ) {
				num = mul( num, Xinv ) ^ omega[ o ];
			}
			let den = 0;
			for ( let q = 1; q < C.length; q += 2 ) {
				den ^= mul( C[ q ], pow( -p * ( q - 1 ) ) );
			}
			if ( 0 === den ) {
				return null;
			}
			out[ positions[ e ] ] ^= mul( pow( p ), div( num, den ) );
		}
		return null === syndromes( out, nsym ) ? out : null;
	}

	/* ---- Symbol structure (level M, as Live\Lesson\QrCode) ---- */
	const BLOCKS = {
		1: [ 10, 1, 16, 0, 0 ],
		2: [ 16, 1, 28, 0, 0 ],
		3: [ 26, 1, 44, 0, 0 ],
		4: [ 18, 2, 32, 0, 0 ],
		5: [ 24, 2, 43, 0, 0 ],
		6: [ 16, 4, 27, 0, 0 ],
		7: [ 18, 4, 31, 0, 0 ],
		8: [ 22, 2, 38, 2, 39 ],
		9: [ 22, 3, 36, 2, 37 ],
		10: [ 26, 4, 43, 1, 44 ],
		11: [ 30, 1, 50, 4, 51 ],
		12: [ 22, 6, 36, 2, 37 ],
		13: [ 22, 8, 37, 1, 38 ],
		14: [ 24, 4, 40, 5, 41 ],
		15: [ 24, 5, 41, 5, 42 ],
		16: [ 28, 7, 45, 3, 46 ],
		17: [ 28, 10, 46, 1, 47 ],
		18: [ 26, 9, 43, 4, 44 ],
		19: [ 26, 3, 44, 11, 45 ],
		20: [ 26, 3, 41, 13, 42 ],
	};
	const ALIGN = {
		1: [],
		2: [ 6, 18 ],
		3: [ 6, 22 ],
		4: [ 6, 26 ],
		5: [ 6, 30 ],
		6: [ 6, 34 ],
		7: [ 6, 22, 38 ],
		8: [ 6, 24, 42 ],
		9: [ 6, 26, 46 ],
		10: [ 6, 28, 50 ],
		11: [ 6, 30, 54 ],
		12: [ 6, 32, 58 ],
		13: [ 6, 34, 62 ],
		14: [ 6, 26, 46, 66 ],
		15: [ 6, 26, 48, 70 ],
		16: [ 6, 26, 50, 74 ],
		17: [ 6, 30, 54, 78 ],
		18: [ 6, 30, 56, 82 ],
		19: [ 6, 30, 58, 86 ],
		20: [ 6, 34, 62, 90 ],
	};

	/**
	 * The function modules of a version: func[ y ][ x ] true.
	 *
	 * @param {number} version Version.
	 * @return {boolean[][]} Map.
	 */
	function functionMap( version ) {
		const size = 17 + 4 * version;
		const f = [];
		let x;
		let y;
		for ( y = 0; y < size; y++ ) {
			f.push( [] );
			for ( x = 0; x < size; x++ ) {
				f[ y ].push( false );
			}
		}
		function mark( mx, my ) {
			if ( mx >= 0 && mx < size && my >= 0 && my < size ) {
				f[ my ][ mx ] = true;
			}
		}
		for ( var i = 0; i < size; i++ ) {
			mark( 6, i );
			mark( i, 6 );
		}
		[
			[ 3, 3 ],
			[ size - 4, 3 ],
			[ 3, size - 4 ],
		].forEach( function ( c ) {
			for ( let dy = -4; dy <= 4; dy++ ) {
				for ( let dx = -4; dx <= 4; dx++ ) {
					mark( c[ 0 ] + dx, c[ 1 ] + dy );
				}
			}
		} );
		const al = ALIGN[ version ];
		const last = al.length - 1;
		for ( let a = 0; a < al.length; a++ ) {
			for ( let bb = 0; bb < al.length; bb++ ) {
				if (
					( 0 === a && 0 === bb ) ||
					( 0 === a && last === bb ) ||
					( last === a && 0 === bb )
				) {
					continue;
				}
				for ( let ddy = -2; ddy <= 2; ddy++ ) {
					for ( let ddx = -2; ddx <= 2; ddx++ ) {
						mark( al[ a ] + ddx, al[ bb ] + ddy );
					}
				}
			}
		}
		for ( i = 0; i <= 8; i++ ) {
			mark( 8, i );
			mark( i, 8 );
		}
		for ( i = 0; i < 8; i++ ) {
			mark( size - 1 - i, 8 );
			mark( 8, size - 1 - i );
		}
		if ( version >= 7 ) {
			for ( i = 0; i < 18; i++ ) {
				mark( size - 11 + ( i % 3 ), Math.floor( i / 3 ) );
				mark( Math.floor( i / 3 ), size - 11 + ( i % 3 ) );
			}
		}
		return f;
	}

	function maskBit( mask, x, y ) {
		switch ( mask ) {
			case 0:
				return 0 === ( x + y ) % 2;
			case 1:
				return 0 === y % 2;
			case 2:
				return 0 === x % 3;
			case 3:
				return 0 === ( x + y ) % 3;
			case 4:
				return 0 === ( Math.floor( x / 3 ) + Math.floor( y / 2 ) ) % 2;
			case 5:
				return 0 === ( ( x * y ) % 2 ) + ( ( x * y ) % 3 );
			case 6:
				return 0 === ( ( ( x * y ) % 2 ) + ( ( x * y ) % 3 ) ) % 2;
			default:
				return 0 === ( ( ( x + y ) % 2 ) + ( ( x * y ) % 3 ) ) % 2;
		}
	}

	function formatCode( data ) {
		let rem = data;
		for ( let i = 0; i < 10; i++ ) {
			rem = ( rem << 1 ) ^ ( ( rem >> 9 ) * 0x537 );
		}
		return ( ( data << 10 ) | ( rem & 0x3ff ) ) ^ 0x5412;
	}

	function popcount( v ) {
		let c = 0;
		while ( v ) {
			c += v & 1;
			v >>>= 1;
		}
		return c;
	}

	/**
	 * Level and mask from the format information (both copies; at most 3 bit errors).
	 *
	 * @param {Function} get  get( x, y ) → boolean.
	 * @param {number}   size Modules per side.
	 * @return {Object|null} { level, mask }.
	 */
	function readFormat( get, size ) {
		let a = 0;
		let b = 0;
		let i;
		for ( i = 0; i <= 5; i++ ) {
			a |= ( get( 8, i ) ? 1 : 0 ) << i;
		}
		a |= ( get( 8, 7 ) ? 1 : 0 ) << 6;
		a |= ( get( 8, 8 ) ? 1 : 0 ) << 7;
		a |= ( get( 7, 8 ) ? 1 : 0 ) << 8;
		for ( i = 9; i < 15; i++ ) {
			a |= ( get( 14 - i, 8 ) ? 1 : 0 ) << i;
		}
		for ( i = 0; i < 8; i++ ) {
			b |= ( get( size - 1 - i, 8 ) ? 1 : 0 ) << i;
		}
		for ( i = 8; i < 15; i++ ) {
			b |= ( get( 8, size - 15 + i ) ? 1 : 0 ) << i;
		}
		let best = null;
		let bestD = 4;
		for ( let data = 0; data < 32; data++ ) {
			const code = formatCode( data );
			const d = Math.min( popcount( code ^ a ), popcount( code ^ b ) );
			if ( d < bestD ) {
				bestD = d;
				best = { level: data >> 3, mask: data & 7 };
			}
		}
		return best;
	}

	/**
	 * The text of a module grid; null when it is not a readable level-M code.
	 *
	 * @param {Function} get  get( x, y ) → boolean (dark).
	 * @param {number}   size Modules per side.
	 * @return {string|null} Text.
	 */
	function decodeGrid( get, size ) {
		const version = ( size - 17 ) / 4;
		if ( version !== Math.floor( version ) || ! BLOCKS[ version ] ) {
			return null;
		}
		const format = readFormat( get, size );
		if ( null === format || 0 !== format.level ) {
			return null;
		}
		const func = functionMap( version );
		const bits = [];
		for ( let right = size - 1; right >= 1; right -= 2 ) {
			if ( 6 === right ) {
				right = 5;
			}
			for ( let vert = 0; vert < size; vert++ ) {
				for ( let j = 0; j < 2; j++ ) {
					const x = right - j;
					const up = 0 === ( ( right + 1 ) & 2 );
					const y = up ? size - 1 - vert : vert;
					if ( ! func[ y ][ x ] ) {
						bits.push(
							get( x, y ) !== maskBit( format.mask, x, y ) ? 1 : 0
						);
					}
				}
			}
		}
		const words = [];
		for ( let w = 0; w + 8 <= bits.length; w += 8 ) {
			let byte = 0;
			for ( let k = 0; k < 8; k++ ) {
				byte = ( byte << 1 ) | bits[ w + k ];
			}
			words.push( byte );
		}
		const spec = BLOCKS[ version ];
		const ec = spec[ 0 ];
		const sizes = [];
		let s;
		for ( s = 0; s < spec[ 1 ]; s++ ) {
			sizes.push( spec[ 2 ] );
		}
		for ( s = 0; s < spec[ 3 ]; s++ ) {
			sizes.push( spec[ 4 ] );
		}
		const blocks = sizes.map( function () {
			return [];
		} );
		let at = 0;
		const maxData = Math.max.apply( null, sizes );
		let i;
		for ( i = 0; i < maxData; i++ ) {
			for ( s = 0; s < sizes.length; s++ ) {
				if ( i < sizes[ s ] ) {
					blocks[ s ].push( words[ at++ ] );
				}
			}
		}
		for ( i = 0; i < ec; i++ ) {
			for ( s = 0; s < sizes.length; s++ ) {
				blocks[ s ].push( words[ at++ ] );
			}
		}
		let data = [];
		for ( s = 0; s < blocks.length; s++ ) {
			const fixed = rsCorrect( blocks[ s ], ec );
			if ( null === fixed ) {
				return null;
			}
			data = data.concat( fixed.slice( 0, sizes[ s ] ) );
		}
		return readSegments( data, version );
	}

	/**
	 * The byte segments of the data codewords as UTF-8 text.
	 *
	 * @param {number[]} data    Data codewords.
	 * @param {number}   version Version.
	 * @return {string|null} Text.
	 */
	function readSegments( data, version ) {
		let pos = 0;
		function read( n ) {
			let v = 0;
			for ( let i = 0; i < n; i++ ) {
				const byte = data[ ( pos + i ) >> 3 ];
				if ( undefined === byte ) {
					return -1;
				}
				v =
					( v << 1 ) |
					( ( byte >> ( 7 - ( ( pos + i ) & 7 ) ) ) & 1 );
			}
			pos += n;
			return v;
		}
		const bytes = [];
		while ( pos + 4 <= data.length * 8 ) {
			const mode = read( 4 );
			if ( 0 === mode ) {
				break;
			}
			if ( 4 !== mode ) {
				return bytes.length ? utf8( bytes ) : null;
			}
			const count = read( version < 10 ? 8 : 16 );
			for ( let c = 0; c < count; c++ ) {
				const b = read( 8 );
				if ( b < 0 ) {
					return null;
				}
				bytes.push( b );
			}
		}
		return utf8( bytes );
	}

	function utf8( bytes ) {
		try {
			return decodeURIComponent(
				bytes
					.map( function ( b ) {
						return '%' + ( b < 16 ? '0' : '' ) + b.toString( 16 );
					} )
					.join( '' )
			);
		} catch ( e ) {
			return String.fromCharCode.apply( null, bytes );
		}
	}

	/* ---- Image → bits ---- */

	/**
	 * Dark (1) / light (0) per pixel: each 8×8 block against the mean of the 5×5 blocks around it.
	 *
	 * @param {Uint8ClampedArray} rgba   Pixels.
	 * @param {number}            width  Width.
	 * @param {number}            height Height.
	 * @return {Uint8Array} Bits.
	 */
	function binarize( rgba, width, height ) {
		const lum = new Uint8Array( width * height );
		let i;
		for ( i = 0; i < width * height; i++ ) {
			lum[ i ] =
				( rgba[ 4 * i ] * 77 +
					rgba[ 4 * i + 1 ] * 150 +
					rgba[ 4 * i + 2 ] * 29 ) >>
				8;
		}
		const B = 8;
		const bw = Math.ceil( width / B );
		const bh = Math.ceil( height / B );
		const avg = new Float32Array( bw * bh );
		let bx;
		let by;
		let x;
		let y;
		for ( by = 0; by < bh; by++ ) {
			for ( bx = 0; bx < bw; bx++ ) {
				let sum = 0;
				let n = 0;
				let min = 255;
				let max = 0;
				for (
					y = by * B;
					y < Math.min( height, ( by + 1 ) * B );
					y++
				) {
					for (
						x = bx * B;
						x < Math.min( width, ( bx + 1 ) * B );
						x++
					) {
						const l = lum[ y * width + x ];
						sum += l;
						n++;
						min = Math.min( min, l );
						max = Math.max( max, l );
					}
				}
				let a = sum / n;
				if ( max - min <= 24 ) {
					a = min / 2;
					if ( by > 0 && bx > 0 ) {
						const around =
							( avg[ ( by - 1 ) * bw + bx ] +
								2 * avg[ by * bw + bx - 1 ] +
								avg[ ( by - 1 ) * bw + bx - 1 ] ) /
							4;
						if ( min < around ) {
							a = around;
						}
					}
				}
				avg[ by * bw + bx ] = a;
			}
		}
		const bits = new Uint8Array( width * height );
		for ( by = 0; by < bh; by++ ) {
			for ( bx = 0; bx < bw; bx++ ) {
				const cx = Math.min( Math.max( bx, 2 ), Math.max( 2, bw - 3 ) );
				const cy = Math.min( Math.max( by, 2 ), Math.max( 2, bh - 3 ) );
				let total = 0;
				let cells = 0;
				for ( let dy = -2; dy <= 2; dy++ ) {
					for ( let dx = -2; dx <= 2; dx++ ) {
						const yy = cy + dy;
						const xx = cx + dx;
						if ( yy >= 0 && yy < bh && xx >= 0 && xx < bw ) {
							total += avg[ yy * bw + xx ];
							cells++;
						}
					}
				}
				const threshold = total / cells;
				for (
					y = by * B;
					y < Math.min( height, ( by + 1 ) * B );
					y++
				) {
					for (
						x = bx * B;
						x < Math.min( width, ( bx + 1 ) * B );
						x++
					) {
						bits[ y * width + x ] =
							lum[ y * width + x ] <= threshold ? 1 : 0;
					}
				}
			}
		}
		return bits;
	}

	/* ---- Finder patterns ---- */

	function ratioOk( c ) {
		const total = c[ 0 ] + c[ 1 ] + c[ 2 ] + c[ 3 ] + c[ 4 ];
		if ( total < 7 ) {
			return false;
		}
		const m = total / 7;
		const v = m / 1.5;
		return (
			Math.abs( m - c[ 0 ] ) < v &&
			Math.abs( m - c[ 1 ] ) < v &&
			Math.abs( 3 * m - c[ 2 ] ) < 3 * v &&
			Math.abs( m - c[ 3 ] ) < v &&
			Math.abs( m - c[ 4 ] ) < v
		);
	}

	/**
	 * The centre of a 1:1:3:1:1 run through ( x, y ) along a direction, or NaN.
	 *
	 * @param {Uint8Array} bits  Bits.
	 * @param {number}     w     Width.
	 * @param {number}     h     Height.
	 * @param {number}     x     Column.
	 * @param {number}     y     Row.
	 * @param {number}     dx    Step x.
	 * @param {number}     dy    Step y.
	 * @param {number}     limit Longest run.
	 * @return {Array} [ offset of the centre from (x, y) along the direction, total length ].
	 */
	function crossCheck( bits, w, h, x, y, dx, dy, limit ) {
		function at( k ) {
			const xx = x + k * dx;
			const yy = y + k * dy;
			if ( xx < 0 || yy < 0 || xx >= w || yy >= h ) {
				return -1;
			}
			return bits[ yy * w + xx ];
		}
		if ( 1 !== at( 0 ) ) {
			return [ NaN, 0 ];
		}
		const c = [ 0, 0, 0, 0, 0 ];
		let k = 0;
		while ( 1 === at( k ) && c[ 2 ] <= limit ) {
			c[ 2 ]++;
			k--;
		}
		while ( 0 === at( k ) && c[ 1 ] <= limit ) {
			c[ 1 ]++;
			k--;
		}
		while ( 1 === at( k ) && c[ 0 ] <= limit ) {
			c[ 0 ]++;
			k--;
		}
		const start = k + 1;
		k = 1;
		while ( 1 === at( k ) && c[ 2 ] <= limit * 3 ) {
			c[ 2 ]++;
			k++;
		}
		while ( 0 === at( k ) && c[ 3 ] <= limit ) {
			c[ 3 ]++;
			k++;
		}
		while ( 1 === at( k ) && c[ 4 ] <= limit ) {
			c[ 4 ]++;
			k++;
		}
		if ( ! ratioOk( c ) ) {
			return [ NaN, 0 ];
		}
		const centre = start + c[ 0 ] + c[ 1 ] + c[ 2 ] / 2 - 0.5;
		return [ centre, c[ 0 ] + c[ 1 ] + c[ 2 ] + c[ 3 ] + c[ 4 ] ];
	}

	function findFinders( bits, w, h ) {
		const found = [];
		const step = Math.max( 1, Math.floor( h / 300 ) );
		for ( let y = 0; y < h; y += step ) {
			let c = [ 0, 0, 0, 0, 0 ];
			let state = 0;
			for ( let x = 0; x < w; x++ ) {
				if ( 1 === bits[ y * w + x ] ) {
					if ( 1 === state % 2 ) {
						state++;
					}
					c[ state ]++;
				} else if ( 0 === state % 2 ) {
					if ( 0 === state && 0 === c[ 0 ] ) {
						continue;
					}
					if ( 4 === state ) {
						if ( ratioOk( c ) ) {
							consider( found, bits, w, h, c, x, y );
						}
						c = [ c[ 2 ], c[ 3 ], c[ 4 ], 1, 0 ];
						state = 3;
					} else {
						state++;
						c[ state ]++;
					}
				} else {
					c[ state ]++;
				}
			}
			if ( 4 === state && ratioOk( c ) ) {
				consider( found, bits, w, h, c, w, y );
			}
		}
		return found;
	}

	function consider( found, bits, w, h, c, endX, y ) {
		const total = c[ 0 ] + c[ 1 ] + c[ 2 ] + c[ 3 ] + c[ 4 ];
		const cx = Math.round( endX - c[ 4 ] - c[ 3 ] - c[ 2 ] / 2 );
		const v = crossCheck( bits, w, h, cx, y, 0, 1, total );
		if ( isNaN( v[ 0 ] ) ) {
			return;
		}
		const cy = Math.round( y + v[ 0 ] );
		const hz = crossCheck( bits, w, h, cx, cy, 1, 0, total );
		if ( isNaN( hz[ 0 ] ) ) {
			return;
		}
		const fx = cx + hz[ 0 ];
		const fy = cy;
		const size = ( hz[ 1 ] + v[ 1 ] ) / 14;
		for ( let i = 0; i < found.length; i++ ) {
			const f = found[ i ];
			if (
				Math.abs( f.x - fx ) <= size * 2 &&
				Math.abs( f.y - fy ) <= size * 2 &&
				Math.abs( f.size - size ) <= Math.max( 1, f.size )
			) {
				f.x = ( f.x * f.count + fx ) / ( f.count + 1 );
				f.y = ( f.y * f.count + fy ) / ( f.count + 1 );
				f.size = ( f.size * f.count + size ) / ( f.count + 1 );
				f.count++;
				return;
			}
		}
		found.push( { x: fx, y: fy, size, count: 1 } );
	}

	function dist( a, b ) {
		return Math.sqrt(
			( a.x - b.x ) * ( a.x - b.x ) + ( a.y - b.y ) * ( a.y - b.y )
		);
	}

	/**
	 * The three finders: [ top-left, top-right, bottom-left ], or null.
	 *
	 * @param {Object[]} found Candidates.
	 * @return {Object[]|null} Finders.
	 */
	function pickThree( found ) {
		let list = found.slice().sort( function ( a, b ) {
			return b.count - a.count;
		} );
		if ( list.length < 3 ) {
			return null;
		}
		// Real finders are crossed by many scan lines: keep those seen at least a third as often as the most seen.
		const floor = Math.max( 2, list[ 0 ].count / 3 );
		const strong = list.filter( function ( f ) {
			return f.count >= floor;
		} );
		list = ( strong.length >= 3 ? strong : list ).slice( 0, 12 );
		let best = null;
		let bestScore = Infinity;
		for ( let i = 0; i < list.length; i++ ) {
			for ( let j = i + 1; j < list.length; j++ ) {
				for ( let k = j + 1; k < list.length; k++ ) {
					const p = [ list[ i ], list[ j ], list[ k ] ];
					const sizes = p.map( function ( f ) {
						return f.size;
					} );
					const smax = Math.max.apply( null, sizes );
					const smin = Math.min.apply( null, sizes );
					if ( smax > smin * 1.6 ) {
						continue;
					}
					const d = [
						dist( p[ 1 ], p[ 2 ] ),
						dist( p[ 0 ], p[ 2 ] ),
						dist( p[ 0 ], p[ 1 ] ),
					];
					var corner = d.indexOf( Math.max.apply( null, d ) );
					const legs = d.filter( function ( _, idx ) {
						return idx !== corner;
					} );
					const hyp = d[ corner ];
					const score =
						Math.abs( legs[ 0 ] - legs[ 1 ] ) /
							Math.max( legs[ 0 ], legs[ 1 ] ) +
						Math.abs(
							hyp * hyp -
								legs[ 0 ] * legs[ 0 ] -
								legs[ 1 ] * legs[ 1 ]
						) /
							( hyp * hyp ) +
						( smax - smin ) / smax;
					if ( legs[ 0 ] < smax * 7 || score > 0.6 ) {
						continue;
					}
					if ( score < bestScore ) {
						bestScore = score;
						const tl = p[ corner ];
						const others = p.filter( function ( _, idx ) {
							return idx !== corner;
						} );
						const a = others[ 0 ];
						const b = others[ 1 ];
						const cross =
							( a.x - tl.x ) * ( b.y - tl.y ) -
							( a.y - tl.y ) * ( b.x - tl.x );
						best = cross > 0 ? [ tl, a, b ] : [ tl, b, a ];
					}
				}
			}
		}
		return best;
	}

	/* ---- Geometry ---- */

	/**
	 * The homography of four correspondences (module space → image), as [ h0 … h7 ].
	 *
	 * @param {number[][]} src Module points.
	 * @param {number[][]} dst Image points.
	 * @return {number[]|null} Coefficients.
	 */
	function homography( src, dst ) {
		const A = [];
		for ( let i = 0; i < 4; i++ ) {
			const x = src[ i ][ 0 ];
			const y = src[ i ][ 1 ];
			const X = dst[ i ][ 0 ];
			const Y = dst[ i ][ 1 ];
			A.push( [ x, y, 1, 0, 0, 0, -x * X, -y * X, X ] );
			A.push( [ 0, 0, 0, x, y, 1, -x * Y, -y * Y, Y ] );
		}
		for ( let col = 0; col < 8; col++ ) {
			let pivot = col;
			for ( var r = col + 1; r < 8; r++ ) {
				if (
					Math.abs( A[ r ][ col ] ) > Math.abs( A[ pivot ][ col ] )
				) {
					pivot = r;
				}
			}
			if ( Math.abs( A[ pivot ][ col ] ) < 1e-12 ) {
				return null;
			}
			const tmp = A[ col ];
			A[ col ] = A[ pivot ];
			A[ pivot ] = tmp;
			for ( r = 0; r < 8; r++ ) {
				if ( r !== col ) {
					const f = A[ r ][ col ] / A[ col ][ col ];
					for ( let c = col; c < 9; c++ ) {
						A[ r ][ c ] -= f * A[ col ][ c ];
					}
				}
			}
		}
		return A.map( function ( row, idx ) {
			return row[ 8 ] / row[ idx ];
		} );
	}

	function project( hm, x, y ) {
		const d = hm[ 6 ] * x + hm[ 7 ] * y + 1;
		return [
			( hm[ 0 ] * x + hm[ 1 ] * y + hm[ 2 ] ) / d,
			( hm[ 3 ] * x + hm[ 4 ] * y + hm[ 5 ] ) / d,
		];
	}

	/**
	 * The alignment patterns nearest an estimate, nearest first (at most four): the pixels whose 5×5 template along
	 * the code's own axes matches (a dark centre, the light ring at one module, the dark ring at two; at most one
	 * miss), grouped, each group's centroid.
	 *
	 * @param {Uint8Array} bits Bits.
	 * @param {number}     w    Width.
	 * @param {number}     h    Height.
	 * @param {number}     ex   Estimated x.
	 * @param {number}     ey   Estimated y.
	 * @param {number[]}   ux   One module along the code's rows, in pixels [ x, y ].
	 * @param {number[]}   uy   One module along the code's columns, in pixels [ x, y ].
	 * @return {Object[]} [ { x, y, d } ].
	 */
	function findAlignment( bits, w, h, ex, ey, ux, uy ) {
		const module = Math.sqrt( ux[ 0 ] * ux[ 0 ] + ux[ 1 ] * ux[ 1 ] );
		const r = Math.ceil( module * 7 );
		function at( x, y ) {
			x = Math.round( x );
			y = Math.round( y );
			return x < 0 || y < 0 || x >= w || y >= h ? -1 : bits[ y * w + x ];
		}
		const groups = [];
		for ( let y = Math.round( ey - r ); y <= ey + r; y++ ) {
			for ( let x = Math.round( ex - r ); x <= ex + r; x++ ) {
				if ( 1 !== at( x, y ) ) {
					continue;
				}
				let miss = 0;
				for ( let ty = -2; ty <= 2 && miss < 2; ty++ ) {
					for ( let tx = -2; tx <= 2 && miss < 2; tx++ ) {
						const ring = Math.max( Math.abs( tx ), Math.abs( ty ) );
						if ( 1 === ring || ( 0 === tx % 2 && 0 === ty % 2 ) ) {
							miss +=
								( 1 === ring ? 0 : 1 ) !==
								at(
									x + tx * ux[ 0 ] + ty * uy[ 0 ],
									y + tx * ux[ 1 ] + ty * uy[ 1 ]
								)
									? 1
									: 0;
						}
					}
				}
				if ( miss > 1 ) {
					continue;
				}
				let joined = false;
				for ( let g = 0; g < groups.length && ! joined; g++ ) {
					if (
						Math.abs( groups[ g ].sx / groups[ g ].n - x ) <=
							module &&
						Math.abs( groups[ g ].sy / groups[ g ].n - y ) <= module
					) {
						groups[ g ].sx += x;
						groups[ g ].sy += y;
						groups[ g ].n++;
						joined = true;
					}
				}
				if ( ! joined ) {
					groups.push( { sx: x, sy: y, n: 1 } );
				}
			}
		}
		return groups
			.map( function ( g ) {
				const cx = g.sx / g.n;
				const cy = g.sy / g.n;
				return {
					x: cx,
					y: cy,
					d: ( cx - ex ) * ( cx - ex ) + ( cy - ey ) * ( cy - ey ),
				};
			} )
			.sort( function ( p, q ) {
				return p.d - q.d;
			} )
			.slice( 0, 4 );
	}

	function tryDimension( bits, w, h, f, dim, module ) {
		if ( dim < 21 || dim > 97 ) {
			return null;
		}
		const tl = f[ 0 ];
		const tr = f[ 1 ];
		const bl = f[ 2 ];
		const corner = [ tr.x - tl.x + bl.x, tr.y - tl.y + bl.y ];
		const src = [
			[ 3.5, 3.5 ],
			[ dim - 3.5, 3.5 ],
			[ 3.5, dim - 3.5 ],
		];
		const dst = [
			[ tl.x, tl.y ],
			[ tr.x, tr.y ],
			[ bl.x, bl.y ],
		];
		const candidates = [];
		if ( dim > 21 ) {
			// Estimate the alignment pattern from the three finders (affine), then look for it.
			const k = ( dim - 10 ) / ( dim - 7 );
			const ex = tl.x + k * ( tr.x - tl.x ) + k * ( bl.x - tl.x );
			const ey = tl.y + k * ( tr.y - tl.y ) + k * ( bl.y - tl.y );
			const ux = [
				( tr.x - tl.x ) / ( dim - 7 ),
				( tr.y - tl.y ) / ( dim - 7 ),
			];
			const uy = [
				( bl.x - tl.x ) / ( dim - 7 ),
				( bl.y - tl.y ) / ( dim - 7 ),
			];
			findAlignment( bits, w, h, ex, ey, ux, uy ).forEach(
				function ( al ) {
					candidates.push( [
						[ dim - 6.5, dim - 6.5 ],
						[ al.x, al.y ],
					] );
				}
			);
		}
		candidates.push( [ [ dim - 3.5, dim - 3.5 ], corner ] );
		for ( let c = 0; c < candidates.length; c++ ) {
			const hm = homography(
				src.concat( [ candidates[ c ][ 0 ] ] ),
				dst.concat( [ candidates[ c ][ 1 ] ] )
			);
			if ( null === hm ) {
				continue;
			}
			var grid = [];
			let inside = true;
			for ( let y = 0; y < dim && inside; y++ ) {
				const row = [];
				for ( let x = 0; x < dim; x++ ) {
					const p = project( hm, x + 0.5, y + 0.5 );
					const px = Math.round( p[ 0 ] );
					const py = Math.round( p[ 1 ] );
					if ( px < 0 || py < 0 || px >= w || py >= h ) {
						inside = false;
						break;
					}
					row.push( 1 === bits[ py * w + px ] );
				}
				grid.push( row );
			}
			if ( ! inside ) {
				continue;
			}
			const text = decodeGrid( function ( gx, gy ) {
				return grid[ gy ][ gx ];
			}, dim );
			if ( null !== text ) {
				return text;
			}
		}
		return null;
	}

	/**
	 * Reads a code from bits (1 = dark).
	 *
	 * @param {Uint8Array} bits Bits.
	 * @param {number}     w    Width.
	 * @param {number}     h    Height.
	 * @return {string|null} Text.
	 */
	function decodeBits( bits, w, h ) {
		const f = pickThree( findFinders( bits, w, h ) );
		if ( null === f ) {
			return null;
		}
		// A finder's runs along the rows and columns are longer than 7 modules when the code is rotated.
		const angle = Math.atan2( f[ 1 ].y - f[ 0 ].y, f[ 1 ].x - f[ 0 ].x );
		const module =
			( ( f[ 0 ].size + f[ 1 ].size + f[ 2 ].size ) / 3 ) *
			Math.max(
				Math.abs( Math.cos( angle ) ),
				Math.abs( Math.sin( angle ) )
			);
		let dim =
			Math.round(
				( dist( f[ 0 ], f[ 1 ] ) + dist( f[ 0 ], f[ 2 ] ) ) / 2 / module
			) + 7;
		switch ( dim & 3 ) {
			case 0:
				dim++;
				break;
			case 2:
				dim--;
				break;
			case 3:
				dim -= 2;
				break;
		}
		const tries = [ dim, dim + 4, dim - 4, dim + 8, dim - 8 ];
		for ( let t = 0; t < tries.length; t++ ) {
			const text = tryDimension( bits, w, h, f, tries[ t ], module );
			if ( null !== text ) {
				return text;
			}
		}
		return null;
	}

	/**
	 * Reads a code from an image ({ data, width, height }).
	 *
	 * @param {Object} image ImageData.
	 * @return {string|null} Text.
	 */
	function decode( image ) {
		if ( ! image || ! image.data || ! image.width || ! image.height ) {
			return null;
		}
		try {
			return decodeBits(
				binarize( image.data, image.width, image.height ),
				image.width,
				image.height
			);
		} catch ( e ) {
			return null;
		}
	}

	root.RoosterLmsQr = {
		decode,
		decodeBits,
		rsCorrect,
	};
} )( 'undefined' !== typeof window ? window : globalThis );
