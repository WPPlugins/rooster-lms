/**
 * The slug that follows the name (PERSONS-PLAN PE-D06), in the browser: the same rules as the server's
 * RoosterLMS\I18n\Slug (Greek transliterated after ELOT 743, Latin accents removed, one separator between words, cut
 * at a separator near the end), so the address under the name shows what the save will store. slug-fixtures.json
 * holds the cases both sides are tested against (slug.test.js here, PE/A/SlugParityTest in PHPUnit).
 *
 * A slug follows its name while it is what the previous name gives (or that made unique: "-2", "-3" …); once typed by
 * hand it is kept. The server decides again on save (PersonPage::posted_slug()).
 */

const GREEK = {
	α: 'a',
	β: 'v',
	γ: 'g',
	δ: 'd',
	ε: 'e',
	ζ: 'z',
	η: 'i',
	θ: 'th',
	ι: 'i',
	κ: 'k',
	λ: 'l',
	μ: 'm',
	ν: 'n',
	ξ: 'x',
	ο: 'o',
	π: 'p',
	ρ: 'r',
	σ: 's',
	ς: 's',
	τ: 't',
	υ: 'y',
	φ: 'f',
	χ: 'ch',
	ψ: 'ps',
	ω: 'o',
	ϊ: 'i',
	ϋ: 'y',
};

const TONOS = {
	ά: 'α',
	έ: 'ε',
	ή: 'η',
	ί: 'ι',
	ό: 'ο',
	ύ: 'υ',
	ώ: 'ω',
	ΐ: 'ϊ',
	ΰ: 'ϋ',
};

const VOICED = 'αεηιουωάέήίόύώϊϋΐΰβγδζλμνρ';

/**
 * Latin letters remove_accents() turns into more than the base letter (the en_US form).
 */
const LATIN = {
	ß: 'ss',
	æ: 'ae',
	œ: 'oe',
	ø: 'o',
	đ: 'd',
	ð: 'd',
	ł: 'l',
	þ: 'th',
	ı: 'i',
	ŋ: 'n',
};

/**
 * Greek letters in Latin (ELOT 743), as Slug::transliterate(): αυ / ευ / ηυ → av / ev / iv before a vowel or a
 * voiced consonant, else af / ef / if; ου → ou; γγ, γξ, γχ → ng, nx, nch; μπ → b at a word's start. Lower case.
 *
 * @param {string} text Text.
 * @return {string} Transliterated text.
 */
export function transliterate( text ) {
	let lower = String( text ).toLowerCase();
	if ( ! /[Ͱ-Ͽἀ-῿]/.test( lower ) ) {
		return lower;
	}
	if ( /[ἀ-῿]/.test( lower ) ) {
		lower = lower
			.normalize( 'NFD' )
			.replace( /[̀-̇̉-ͯ]/g, '' )
			.normalize( 'NFC' );
	}
	const chars = Array.from( lower );
	let out = '';
	for ( let i = 0; i < chars.length; i++ ) {
		const c = chars[ i ];
		const next = chars[ i + 1 ] || '';
		if (
			[ 'α', 'ε', 'η' ].includes( c ) &&
			[ 'υ', 'ύ' ].includes( next )
		) {
			const after = chars[ i + 2 ] || '';
			out +=
				GREEK[ c ] + ( after && VOICED.includes( after ) ? 'v' : 'f' );
			i++;
			continue;
		}
		if ( c === 'ο' && [ 'υ', 'ύ' ].includes( next ) ) {
			out += 'ou';
			i++;
			continue;
		}
		if ( c === 'γ' && [ 'γ', 'ξ', 'χ' ].includes( next ) ) {
			out += 'n';
			continue;
		}
		if (
			c === 'μ' &&
			next === 'π' &&
			( i === 0 || ! /\p{L}/u.test( chars[ i - 1 ] ) )
		) {
			out += 'b';
			i++;
			continue;
		}
		const base = TONOS[ c ] || c;
		out += GREEK[ base ] !== undefined ? GREEK[ base ] : c;
	}
	return out;
}

/**
 * Latin accents removed (remove_accents() with a fixed locale).
 *
 * @param {string} text Text.
 * @return {string} Text.
 */
export function removeAccents( text ) {
	return Array.from( String( text ) )
		.map( ( c ) => {
			const lower = c.toLowerCase();
			if ( LATIN[ lower ] !== undefined ) {
				return c === lower
					? LATIN[ lower ]
					: LATIN[ lower ].toUpperCase();
			}
			return c;
		} )
		.join( '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' );
}

/**
 * A slug cut to max characters, at the last separator in its second half when there is one (Slug::cut()).
 *
 * @param {string} slug      Slug (ASCII).
 * @param {number} max       Longest.
 * @param {string} separator Separator.
 * @return {string} Slug.
 */
function cut( slug, max, separator ) {
	if ( slug.length <= max ) {
		return slug;
	}
	let out = slug.slice( 0, max );
	const at = out.lastIndexOf( separator );
	const next = slug.charAt( max ) || separator;
	if ( at !== -1 && at >= Math.floor( max / 2 ) && next !== separator ) {
		out = out.slice( 0, at );
	}
	return trimSeparator( out, separator );
}

/**
 * A string without the separator at its ends.
 *
 * @param {string} text      Text.
 * @param {string} separator Separator.
 * @return {string} Text.
 */
function trimSeparator( text, separator ) {
	let out = text;
	while ( out.startsWith( separator ) ) {
		out = out.slice( 1 );
	}
	while ( out.endsWith( separator ) ) {
		out = out.slice( 0, -1 );
	}
	return out;
}

/**
 * A name's slug (Slug::from_name()).
 *
 * @param {string} name      Name.
 * @param {number} max       Longest slug.
 * @param {string} separator '-' or '_'.
 * @return {string} Slug ('' when nothing is left).
 */
export function fromName( name, max = 40, separator = '_' ) {
	const sep = separator === '-' ? '-' : '_';
	const plain = String( name ).replace( /<[^>]*>/g, '' );
	const text = removeAccents( transliterate( plain ) ).toLowerCase();
	const slug = trimSeparator( text.replace( /[^a-z0-9]+/g, sep ), sep );
	return cut( slug, Math.max( 1, max ), sep );
}

/**
 * Whether a slug is base or one of the forms Slug::unique() makes of it ("base-2" …, the base cut to fit).
 *
 * @param {string} slug      Slug.
 * @param {string} base      The slug its name gives.
 * @param {number} max       Longest slug.
 * @param {string} separator Separator.
 * @return {boolean} Whether it is.
 */
export function isFormOf( slug, base, max = 40, separator = '_' ) {
	if ( ! base || ! slug ) {
		return false;
	}
	if ( slug === base ) {
		return true;
	}
	const sep = separator === '-' ? '-' : '_';
	const match = new RegExp(
		'^.+' + ( sep === '-' ? '\\-' : '_' ) + '([0-9]+)$'
	).exec( slug );
	if ( ! match ) {
		return false;
	}
	const suffix = sep + match[ 1 ];
	const head = trimSeparator(
		base.slice( 0, Math.max( 1, max - suffix.length ) ),
		sep
	);
	return head + suffix === slug;
}

/**
 * Whether a slug still follows its name (Slug::follows()).
 *
 * @param {string} slug         The slug.
 * @param {string} previousName The name it was made from.
 * @param {number} max          Longest slug.
 * @param {string} separator    Separator.
 * @return {boolean} Whether it follows.
 */
export function follows( slug, previousName, max = 40, separator = '_' ) {
	return (
		slug === '' ||
		isFormOf(
			slug,
			fromName( previousName, max, separator ),
			max,
			separator
		)
	);
}

/**
 * The name a form's slug follows: given + family name (persons; the honorific is left out), else the name field.
 *
 * @param {Element} form The form.
 * @return {string} Name.
 */
export function formName( form ) {
	const value = ( key ) => {
		const input = form.querySelector( '[data-rl-name="' + key + '"]' );
		return input ? input.value.trim() : '';
	};
	if ( form.querySelector( '[data-rl-name="family_name"]' ) ) {
		return ( value( 'given_name' ) + ' ' + value( 'family_name' ) ).trim();
	}
	return value( 'name' );
}

/**
 * Sets up the slug boxes of a document: the address preview follows the name while the slug follows it; "Edit"
 * shows the field (aria-expanded); typing a slug stops the following.
 *
 * @param {Document|Element} root Root.
 * @return {number} Boxes set up.
 */
export function initSlug( root ) {
	let n = 0;
	root.querySelectorAll( '[data-rl-slug-box]' ).forEach( ( box ) => {
		const input = box.querySelector( '[data-rl-slug]' );
		if ( ! input || box.dataset.rlSlugReady ) {
			return;
		}
		const form = box.closest( 'form' ) || root;
		const preview = box.querySelector( '[data-rl-slug-preview]' );
		const field = box.querySelector( '[data-rl-slug-field]' );
		const edit = box.querySelector( '[data-rl-slug-edit]' );
		// PE-G2: a published person's stored slug: the note shows while the address would change.
		const moved = box.querySelector( '[data-rl-slug-moved]' );
		const stored =
			box.dataset.rlSlugStored !== undefined
				? String( box.dataset.rlSlugStored )
				: null;
		box.dataset.rlSlugReady = '1';
		n++;
		const max = Number( box.dataset.rlSlugMax ) || 100;
		let following = box.dataset.rlSlugFollows === '1';
		const show = () => {
			if ( preview ) {
				preview.textContent = input.value;
			}
			if ( moved && stored !== null ) {
				moved.hidden = input.value === stored;
			}
		};
		if ( field && edit ) {
			field.hidden = true;
			edit.addEventListener( 'click', () => {
				field.hidden = ! field.hidden;
				edit.setAttribute(
					'aria-expanded',
					field.hidden ? 'false' : 'true'
				);
				if ( ! field.hidden ) {
					input.focus();
				}
			} );
		}
		form.addEventListener( 'input', ( event ) => {
			const target = event.target;
			if ( target === input ) {
				following = false;
				show();
				return;
			}
			if (
				following &&
				target.matches &&
				target.matches( '[data-rl-name]' ) &&
				target.dataset.rlName !== 'honorific'
			) {
				input.value = fromName( formName( form ), max, '-' );
				show();
			}
		} );
	} );
	return n;
}
