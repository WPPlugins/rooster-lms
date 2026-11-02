<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;

defined( 'ABSPATH' ) || exit;

final class Verify {

	public const OPTION = 'rooster_lms_h5p_verify';

	public const LIBRARIES = array(
		'H5P.DragText'                     => 1,
		'H5P.Blanks'                       => 1,
		'H5P.MultiChoice'                  => 1,
		'H5P.SingleChoiceSet'              => 1,
		'H5P.TrueFalse'                    => 1,
		'H5P.MarkTheWords'                 => 1,
		'H5P.SortParagraphs'               => 0,
		'H5P.ImageSequencing'              => 1,
		'H5P.DragQuestion'                 => 1,
		'H5P.MultiMediaChoice'             => 0,
		'H5P.ImageChoice'                  => 1,
		'H5P.ImageHotspotQuestion'         => 1,
		'H5P.ImageMultipleHotspotQuestion' => 1,
	);

	private const BUILT = array(
		'H5P.SingleChoiceSet'              => true,
		'H5P.ImageHotspotQuestion'         => true,
		'H5P.ImageMultipleHotspotQuestion' => true,
	);

	private const SPACE = '\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	private static array $decoded = array();

	public static function machine( string $library ): string {
		return explode( ' ', trim( $library ) )[0];
	}

	public static function supports( string $library ): bool {
		$parts = explode( ' ', trim( $library ) );
		$major = self::LIBRARIES[ $parts[0] ] ?? null;
		return null !== $major && isset( $parts[1] ) && 1 === preg_match( '/^(\d+)\.\d+$/', $parts[1], $m ) && (int) $m[1] === $major;
	}

	public static function score( string $library, array|string $params, string $response ): ?array {
		if ( ! self::supports( $library ) ) {
			return null;
		}
		$machine = self::machine( $library );
		$p = is_array( $params ) ? $params : self::decode( $params );
		if ( null === $p ) {
			return null;
		}
		$out = match ( $machine ) {
			'H5P.DragText'                     => self::drag_text( $p, $response ),
			'H5P.Blanks'                       => self::blanks( $p, $response ),
			'H5P.MultiChoice'                  => self::multi_choice( $p, $response ),
			'H5P.SingleChoiceSet'              => self::single_choice_set( $p, $response ),
			'H5P.TrueFalse'                    => self::true_false( $p, $response ),
			'H5P.MarkTheWords'                 => self::mark_the_words( $p, $response ),
			'H5P.SortParagraphs'               => self::sort_paragraphs( $p, $response ),
			'H5P.ImageSequencing'              => self::image_sequencing( $p, $response ),
			'H5P.DragQuestion'                 => self::drag_question( $p, $response ),
			'H5P.ImageHotspotQuestion'         => self::hotspot( $p, $response ),
			'H5P.ImageMultipleHotspotQuestion' => self::hotspots( $p, $response ),
			default                            => self::image_choice( $p, $response ),
		};
		if ( null === $out || ! ( $out['max'] > 0 ) ) {
			return null;
		}
		$max = (float) $out['max'];
		$raw = max( 0.0, min( $max, (float) $out['raw'] ) );
		return array(
			'raw'     => round( $raw, 4 ),
			'max'     => round( $max, 4 ),
			'success' => $out['success'] ?? $raw >= $max,
		);
	}

	public static function share( ?array $h5p, array $h ): ?float {
		$score = self::of( $h5p, $h );
		return null === $score ? null : round( $score['raw'] / $score['max'], 4 );
	}

	public static function apply( ?array $h5p, array $h ): array {
		unset( $h['verified'], $h['client'] );
		$score = self::of( $h5p, $h );
		if ( null === $score ) {
			return $h;
		}
		$client        = isset( $h['scaled'] ) && is_numeric( $h['scaled'] ) ? (float) $h['scaled'] : 0.0;
		$h['raw']      = $score['raw'];
		$h['max']      = $score['max'];
		$h['scaled']   = round( $score['raw'] / $score['max'], 4 );
		$h['success']  = $score['success'];
		$h['verified'] = true;
		$h['client']   = round( max( 0.0, min( 1.0, $client ) ), 4 );
		return $h;
	}

	public static function mismatched( array $h ): bool {
		return ! empty( $h['verified'] ) && isset( $h['client'] ) && abs( (float) $h['client'] - (float) ( $h['scaled'] ?? 0.0 ) ) > 0.00005;
	}

	public static function record( array $pinned ): void {
		$tally = array();
		foreach ( $pinned as $answer ) {
			$key = $answer['key'] ?? null;
			$h   = $answer['response']['h'] ?? null;
			if ( ! $key instanceof QuestionKey || QuestionType::H5P !== $key->type || ! is_array( $h ) || empty( $h['verified'] ) ) {
				continue;
			}
			$library                         = self::machine( (string) ( $key->h5p['library'] ?? '' ) );
			$tally[ $library ]['verified']   = ( $tally[ $library ]['verified'] ?? 0 ) + 1;
			$tally[ $library ]['mismatched'] = ( $tally[ $library ]['mismatched'] ?? 0 ) + ( self::mismatched( $h ) ? 1 : 0 );
		}
		if ( array() === $tally ) {
			return;
		}
		\RoosterLMS\Data\Transaction::after_commit( static fn() => self::add( $tally ) );
	}

	private static function add( array $tally ): void {
		$stats = get_option( self::OPTION, array() );
		$stats = is_array( $stats ) ? $stats : array();
		foreach ( $tally as $library => $counts ) {
			$stats[ $library ] = array(
				'verified'   => (int) ( $stats[ $library ]['verified'] ?? 0 ) + $counts['verified'],
				'mismatched' => (int) ( $stats[ $library ]['mismatched'] ?? 0 ) + $counts['mismatched'],
			);
		}
		update_option( self::OPTION, $stats, false );
	}

	public static function counts(): array {
		$stats = get_option( self::OPTION, array() );
		return is_array( $stats ) ? $stats : array();
	}

	private static function of( ?array $h5p, array $h ): ?array {
		if ( null === $h5p || array() === $h || ! is_string( $h5p['params'] ?? null ) || '' === $h5p['params'] ) {
			return null;
		}
		return self::score( (string) ( $h5p['library'] ?? '' ), $h5p['params'], is_scalar( $h['response'] ?? null ) ? (string) $h['response'] : '' );
	}

	private static function decode( string $json ): ?array {
		$hash = md5( $json );
		if ( ! array_key_exists( $hash, self::$decoded ) ) {
			if ( count( self::$decoded ) >= 32 ) {
				self::$decoded = array();
			}
			$value                  = json_decode( $json, true );
			self::$decoded[ $hash ] = is_array( $value ) ? $value : null;
		}
		return self::$decoded[ $hash ];
	}

	private static function items( $value ): array {
		return is_array( $value ) ? array_values( $value ) : array();
	}

	private static function flag( array $p, string $name, bool $fallback ): bool {
		$value = is_array( $p['behaviour'] ?? null ) ? ( $p['behaviour'][ $name ] ?? null ) : null;
		return is_bool( $value ) ? $value : $fallback;
	}

	private static function number( array $p, string $name, float $fallback ): float {
		$value = is_array( $p['behaviour'] ?? null ) ? ( $p['behaviour'][ $name ] ?? null ) : null;
		return is_numeric( $value ) ? (float) $value : $fallback;
	}

	private static function indexes( string $response, int $count ): array {
		$out = array();
		foreach ( Responses::choice( $response ) as $id ) {
			if ( 1 === preg_match( '/^\d+$/', $id ) && (int) $id < $count && ! in_array( (int) $id, $out, true ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	private static function trim( string $text ): string {
		return (string) preg_replace( '/^[' . self::SPACE . ']+|[' . self::SPACE . ']+$/u', '', $text );
	}

	private static function rtrim( string $text ): string {
		return (string) preg_replace( '/[' . self::SPACE . ']+$/u', '', $text );
	}

	private static function remove_first( string $text, string $needle ): string {
		$at = '' === $needle ? false : strpos( $text, $needle );
		return false === $at ? $text : substr_replace( $text, '', $at, strlen( $needle ) );
	}

	private static function text_of( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::trim( (string) preg_replace( '/[' . self::SPACE . ']+/u', ' ', $text ) );
	}

	private static function distance( string $a, string $b ): int {
		if ( $a === $b ) {
			return 0;
		}
		$s = mb_str_split( $a );
		$t = mb_str_split( $b );
		$n = count( $s );
		$m = count( $t );
		if ( 0 === $n || 0 === $m ) {
			return max( $n, $m );
		}
		$d = array();
		for ( $i = 0; $i <= $n; $i++ ) {
			$d[ $i ] = array( 0 => $i );
		}
		for ( $j = 0; $j <= $m; $j++ ) {
			$d[0][ $j ] = $j;
		}
		for ( $i = 1; $i <= $n; $i++ ) {
			for ( $j = 1; $j <= $m; $j++ ) {
				$cost          = $s[ $i - 1 ] === $t[ $j - 1 ] ? 0 : 1;
				$d[ $i ][ $j ] = min( $d[ $i - 1 ][ $j ] + 1, $d[ $i ][ $j - 1 ] + 1, $d[ $i - 1 ][ $j - 1 ] + $cost );
				if ( $i > 1 && $j > 1 && $s[ $i - 1 ] === $t[ $j - 2 ] && $s[ $i - 2 ] === $t[ $j - 1 ] ) {
					$d[ $i ][ $j ] = min( $d[ $i ][ $j ], $d[ $i - 2 ][ $j - 2 ] + $cost );
				}
			}
		}
		return $d[ $n ][ $m ];
	}

	private static function drag_text( array $p, string $response ): ?array {
		$text = is_string( $p['textField'] ?? null ) ? (string) preg_replace( '/\r\n|\n|\r/', '<br/>', $p['textField'] ) : '';
		$want = array();
		foreach ( (array) preg_split( '/(\*.*?\*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $part ) {
			$part = (string) $part;
			if ( '' !== $part && str_starts_with( $part, '*' ) && str_ends_with( $part, '*' ) ) {
				$want[] = self::drag_text_word( $part );
			}
		}
		if ( array() === $want ) {
			return null;
		}
		$given = Responses::fill_in( $response );
		$right = 0;
		foreach ( $want as $i => $word ) {
			$right += isset( $given[ $i ] ) && '' !== $given[ $i ] && $given[ $i ] === $word ? 1 : 0;
		}
		return array(
			'raw' => $right,
			'max' => count( $want ),
		);
	}

	private static function drag_text_word( string $part ): string {
		$tips  = preg_match_all( '/(:([^\\\\*]+))/u', $part, $tip ) ? $tip[0] : array();
		$right = preg_match_all( '/(\\\\\\+([^\\\\*:]+))/u', $part, $plus ) ? $plus[0] : array();
		$wrong = preg_match_all( '/(\\\\-([^\\\\*:]+))/u', $part, $minus ) ? $minus[0] : array();
		$word  = $part;
		if ( str_starts_with( $word, '*' ) ) {
			$word = substr( $word, 1 );
		}
		if ( str_ends_with( $word, '*' ) ) {
			$word = substr( $word, 0, -1 );
		}
		foreach ( array( $tips, $right, $wrong ) as $matches ) {
			if ( array() !== $matches ) {
				$word = self::remove_first( $word, implode( ',', $matches ) );
			}
		}
		return self::rtrim( $word );
	}

	private static function blanks( array $p, string $response ): ?array {
		$case     = self::flag( $p, 'caseSensitive', true );
		$spelling = self::flag( $p, 'acceptSpellingErrors', false );
		$blanks   = array();
		foreach ( self::items( $p['questions'] ?? null ) as $question ) {
			if ( ! is_string( $question ) ) {
				continue;
			}
			$start = strpos( $question, '*' );
			while ( false !== $start ) {
				$end = strpos( $question, '*', $start + 1 );
				if ( false === $end ) {
					break;
				}
				$content = (string) preg_replace( '/<\/?[a-z]*\d?>/i', '', substr( $question, $start + 1, $end - $start - 1 ) );
				if ( '' !== $content ) {
					$colon     = strpos( $content, ':' );
					$solutions = array();
					foreach ( explode( '/', false === $colon ? $content : substr( $content, 0, $colon ) ) as $solution ) {
						$solution    = self::trim( html_entity_decode( self::trim( $solution ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
						$solutions[] = $case ? $solution : mb_strtolower( $solution, 'UTF-8' );
					}
					$blanks[] = $solutions;
				}
				$start = strpos( $question, '*', $end + 1 );
			}
		}
		if ( array() === $blanks ) {
			return null;
		}
		$given = Responses::fill_in( $response );
		$right = 0;
		foreach ( $blanks as $i => $solutions ) {
			$answer = self::trim( str_replace( '&nbsp;', ' ', (string) ( $given[ $i ] ?? '' ) ) );
			$answer = $case ? $answer : mb_strtolower( $answer, 'UTF-8' );
			foreach ( $solutions as $solution ) {
				$ok = $answer === $solution;
				if ( ! $ok && $spelling ) {
					$length = mb_strlen( $solution );
					$edits  = self::distance( $answer, $solution );
					$ok     = ( $length > 9 && $edits <= 2 ) || ( $length > 3 && $edits <= 1 );
				}
				if ( $ok ) {
					++$right;
					break;
				}
			}
		}
		return array(
			'raw' => $right,
			'max' => count( $blanks ),
		);
	}

	private static function multi_choice( array $p, string $response ): ?array {
		$answers = array_values( array_filter( self::items( $p['answers'] ?? null ), 'is_array' ) );
		if ( array() === $answers ) {
			return null;
		}
		$weight  = is_numeric( $p['weight'] ?? null ) ? (float) $p['weight'] : 1.0;
		$type    = is_array( $p['behaviour'] ?? null ) && is_string( $p['behaviour']['type'] ?? null ) ? $p['behaviour']['type'] : 'auto';
		$single  = self::flag( $p, 'singlePoint', true );
		$pass    = self::number( $p, 'passPercentage', 100.0 );
		$correct = 0;
		$right   = 0.0;
		foreach ( $answers as $answer ) {
			if ( ! empty( $answer['correct'] ) ) {
				++$correct;
				$right += is_numeric( $answer['weight'] ?? null ) ? (float) $answer['weight'] : 1.0;
			}
		}
		$blank  = 0 === $correct;
		$radio  = 'auto' === $type ? 1 === $correct : 'single' === $type;
		$calc   = $blank ? $weight : $right;
		$max    = ! $radio && ! $single ? $calc : $weight;
		$chosen = self::indexes( $response, count( $answers ) );
		$score  = 0.0;
		foreach ( $chosen as $i ) {
			$w      = is_numeric( $answers[ $i ]['weight'] ?? null ) ? (float) $answers[ $i ]['weight'] : 1.0;
			$score += ! empty( $answers[ $i ]['correct'] ) ? $w : -$w;
		}
		$score = max( 0.0, $score );
		if ( array() === $chosen && $blank ) {
			$score = $weight;
		}
		if ( $single ) {
			$score = $calc > 0 && 100 * $score / $calc >= $pass ? $weight : 0.0;
		}
		return array(
			'raw'     => $score,
			'max'     => $max,
			'success' => $max > 0 && 100 * $score / $max >= $pass,
		);
	}

	private static function single_choice_set( array $p, string $response ): ?array {
		$questions = array_values( array_filter( self::items( $p['choices'] ?? null ), static fn( $c ): bool => is_array( $c ) && ! empty( $c['answers'] ) ) );
		$given     = Responses::split( $response );
		$right     = 0;
		foreach ( array_keys( $questions ) as $i ) {
			$right += '0' === trim( (string) ( $given[ $i ] ?? '' ) ) ? 1 : 0;
		}
		$pass = self::number( $p, 'passPercentage', 100.0 );
		return array() === $questions ? null : array(
			'raw'     => $right,
			'max'     => count( $questions ),
			'success' => 100 * $right / count( $questions ) >= $pass,
		);
	}

	private static function true_false( array $p, string $response ): ?array {
		$want = 'false' === ( $p['correct'] ?? 'true' ) ? false : true;
		return array(
			'raw' => Responses::true_false( $response ) === $want ? 1 : 0,
			'max' => 1,
		);
	}

	private static function mark_the_words( array $p, string $response ): ?array {
		$html = is_string( $p['textField'] ?? null ) ? $p['textField'] : '';
		if ( '' === trim( $html ) ) {
			return null;
		}
		$answers = array();
		$count   = 0;
		foreach ( (array) preg_split( '/<[^>]*>/', $html ) as $node ) {
			$text = str_replace( array( '&nbsp;', "\r\n", "\n", "\r" ), ' ', html_entity_decode( (string) $node, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( ! preg_match_all( '/ \*[^* ]+\* |[^' . self::SPACE . ']+/u', $text, $tokens ) ) {
				continue;
			}
			foreach ( $tokens[0] as $entry ) {
				$entry  = self::trim( $entry );
				$prefix = preg_match( '/^[\[\({⟨¿¡“"«„]+/u', $entry, $m ) ? mb_strlen( $m[0] ) : 0;
				$suffix = preg_match( '/[",….:;?!\]\)}⟩»”]+$/u', $entry, $m ) ? mb_strlen( $m[0] ) : 0;
				$length = mb_strlen( $entry ) - $prefix - $suffix;
				$word   = $length > 0 ? mb_substr( $entry, $prefix, $length ) : '';
				if ( '' === $word ) {
					continue;
				}
				if ( self::marked( $word ) ) {
					$answers[ $count ] = true;
				}
				++$count;
			}
		}
		if ( 0 === $count ) {
			return null;
		}
		$right = 0;
		$wrong = 0;
		foreach ( self::indexes( $response, $count ) as $i ) {
			isset( $answers[ $i ] ) ? ++$right : ++$wrong;
		}
		$blank = array() === $answers;
		if ( $blank && 0 === $wrong ) {
			$right = 1;
		}
		return array(
			'raw' => max( $right - $wrong, 0 ),
			'max' => $blank ? 1 : count( $answers ),
		);
	}

	private static function marked( string $word ): bool {
		$sliced = $word;
		$at     = strpos( $word, '*' );
		while ( false !== $at ) {
			if ( strpos( $word, '*', $at + 1 ) === $at + 1 ) {
				$sliced = substr( $word, 0, $at ) . substr( $word, $at + 2 );
			}
			$at = strpos( $word, '*', $at + 1 );
		}
		$chars = mb_str_split( $sliced );
		$n     = count( $chars );
		return $n > 2 && '*' === $chars[0] && ( '*' === $chars[ $n - 1 ] || '*' === $chars[ $n - 2 ] );
	}

	private static function sort_paragraphs( array $p, string $response ): ?array {
		$paragraphs = self::items( $p['paragraphs'] ?? null );
		$count      = count( $paragraphs );
		if ( $count < 2 ) {
			return null;
		}
		$mode    = is_array( $p['behaviour'] ?? null ) && 'positions' === ( $p['behaviour']['scoringMode'] ?? '' ) ? 'positions' : 'transitions';
		$penalty = self::flag( $p, 'applyPenalties', true );
		$dupes   = self::flag( $p, 'duplicatesInterchangeable', true );
		$max     = 'positions' === $mode ? $count : $count - 1;
		$order   = array();
		foreach ( Responses::split( $response ) as $id ) {
			$order[] = 1 === preg_match( '/^\d+$/', trim( $id ) ) ? (int) trim( $id ) : -1;
		}
		$sorted = $order;
		sort( $sorted );
		if ( range( 0, $count - 1 ) !== $sorted ) {
			return array(
				'raw' => 0,
				'max' => $max,
			);
		}
		$texts = array_map( static fn( $t ): string => self::text_of( is_string( $t ) ? $t : '' ), $paragraphs );
		$now   = array_map( static fn( int $i ): string => $texts[ $i ], $order );
		$score = 0;
		if ( 'positions' === $mode ) {
			foreach ( $order as $at => $i ) {
				$ok     = $i === $at || ( $dupes && $now[ $at ] === $texts[ $at ] );
				$score += $ok ? 1 : ( $penalty ? -1 : 0 );
			}
		} else {
			for ( $e = 0; $e < $count - 1; $e++ ) {
				$pair = false;
				for ( $s = 0; $s < $count - 1 && ! $pair; $s++ ) {
					$pair = $texts[ $s ] === $now[ $e ] && $texts[ $s + 1 ] === $now[ $e + 1 ];
				}
				$score += ( $dupes && $pair ) || $order[ $e ] === $order[ $e + 1 ] - 1 ? 1 : 0;
			}
		}
		return array(
			'raw' => max( 0, $score ),
			'max' => $max,
		);
	}

	private static function image_sequencing( array $p, string $response ): ?array {
		$cards = array_filter( self::items( $p['sequenceImages'] ?? null ), static fn( $c ): bool => is_array( $c ) && is_array( $c['image'] ?? null ) && isset( $c['image']['path'] ) );
		if ( array() === $cards ) {
			return null;
		}
		$right = 0;
		foreach ( Responses::split( $response ) as $at => $item ) {
			$right += 1 === preg_match( '/^item_(\d+)$/', trim( $item ), $m ) && (int) $m[1] === $at ? 1 : 0;
		}
		return array(
			'raw' => $right,
			'max' => count( $cards ),
		);
	}

	private static function drag_question( array $p, string $response ): ?array {
		$task     = is_array( $p['question']['task'] ?? null ) ? $p['question']['task'] : array();
		$elements = self::items( $task['elements'] ?? null );
		$zones    = self::items( $task['dropZones'] ?? null );
		if ( array() === $elements || array() === $zones ) {
			return null;
		}
		$right = array();
		$blank = true;
		foreach ( $zones as $z => $zone ) {
			foreach ( self::items( is_array( $zone ) ? ( $zone['correctElements'] ?? null ) : null ) as $element ) {
				if ( is_numeric( $element ) ) {
					$right[ (int) $element ][] = $z;
					$blank                     = false;
				}
			}
		}
		$placed = array();
		foreach ( Responses::split( $response ) as $pair ) {
			$parts = explode( Responses::PAIR, $pair );
			if ( 2 !== count( $parts ) || 1 !== preg_match( '/^\d+$/', trim( $parts[0] ) ) || 1 !== preg_match( '/^\d+$/', trim( $parts[1] ) ) ) {
				continue;
			}
			$zone    = (int) trim( $parts[0] );
			$element = (int) trim( $parts[1] );
			$allowed = is_array( $elements[ $element ] ?? null ) ? array_map( 'intval', array_filter( self::items( $elements[ $element ]['dropZones'] ?? null ), 'is_numeric' ) ) : array();
			if ( ! in_array( $zone, $allowed, true ) || ( isset( $placed[ $element ] ) && empty( $elements[ $element ]['multiple'] ) ) ) {
				continue;
			}
			$placed[ $element ][] = $zone;
		}
		$points = $blank ? 1 : 0;
		$raw    = $blank ? 1 : 0;
		foreach ( $placed as $element => $at ) {
			foreach ( $at as $zone ) {
				$ok      = in_array( $zone, $right[ $element ] ?? array(), true );
				$points += $ok ? 1 : -1;
				$raw    += $ok ? 1 : 0;
			}
		}
		$points = max( 0, $points );
		if ( array() === $placed && $blank ) {
			$points = 1;
		}
		$calc = 0;
		if ( $blank ) {
			$calc = 1;
		} else {
			foreach ( $elements as $n => $element ) {
				if ( ! empty( $right[ $n ] ) ) {
					$calc += is_array( $element ) && ! empty( $element['multiple'] ) ? count( $right[ $n ] ) : 1;
				}
			}
		}
		$single = self::flag( $p, 'singlePoint', false );
		if ( $single ) {
			$points = $points === $calc ? 1 : 0;
		}
		return array(
			'raw' => self::flag( $p, 'applyPenalties', true ) || $single ? $points : $raw,
			'max' => $single ? 1 : $calc,
		);
	}

	private static function image_choice( array $p, string $response ): ?array {
		$options = self::items( $p['options'] ?? null );
		if ( array() === $options ) {
			return null;
		}
		$right = 0;
		foreach ( $options as $option ) {
			$right += is_array( $option ) && ! empty( $option['correct'] ) ? 1 : 0;
		}
		$type   = is_array( $p['behaviour'] ?? null ) && is_string( $p['behaviour']['questionType'] ?? null ) ? $p['behaviour']['questionType'] : 'auto';
		$radio  = 'auto' === $type ? 1 === $right : 'single' === $type;
		$single = self::flag( $p, 'singlePoint', false );
		$pass   = self::number( $p, 'passPercentage', 100.0 );
		$blank  = 0 === $right;
		$max    = $single || $radio || $blank ? 1 : $right;
		$chosen = self::indexes( $response, max( 2, count( $options ) ) );
		$is     = static fn( int $i ): bool => is_array( $options[ $i ] ?? null ) && ! empty( $options[ $i ]['correct'] );
		if ( $single && 0.0 === $pass ) {
			$score = 1;
		} elseif ( array() === $chosen ) {
			$score = $blank ? 1 : 0;
		} elseif ( $radio ) {
			$score = $is( (int) end( $chosen ) ) ? 1 : 0;
		} else {
			$score = 0;
			foreach ( $chosen as $i ) {
				$score += $is( $i ) ? 1 : -1;
			}
			$score = max( 0, $score );
			if ( $single ) {
				$score = $right > 0 && 100 * $score / $right >= $pass ? 1 : 0;
			}
		}
		return array(
			'raw'     => $score,
			'max'     => $max,
			'success' => 100 * $score / $max >= $pass,
		);
	}

	private static function hotspot( array $p, string $response ): ?array {
		$spots = self::items( $p['imageHotspotQuestion']['hotspotSettings']['hotspot'] ?? null );
		$parts = explode( Responses::PAIR, trim( $response ) );
		if ( array() === $spots ) {
			return null;
		}
		if ( 2 !== count( $parts ) || ! is_numeric( trim( $parts[0] ) ) || ! is_numeric( trim( $parts[1] ) ) ) {
			return array(
				'raw' => 0,
				'max' => 1,
			);
		}
		$x   = (float) trim( $parts[0] );
		$y   = (float) trim( $parts[1] );
		$hit = null;
		foreach ( $spots as $spot ) {
			$shape = is_array( $spot ) && is_array( $spot['computedSettings'] ?? null ) ? $spot['computedSettings'] : array();
			$left  = (float) ( $shape['x'] ?? 0 );
			$top   = (float) ( $shape['y'] ?? 0 );
			$w     = (float) ( $shape['width'] ?? 0 );
			$h     = (float) ( $shape['height'] ?? 0 );
			if ( $w <= 0 || $h <= 0 ) {
				continue;
			}
			if ( 'ellipse' === ( $shape['figure'] ?? '' ) ) {
				$dx     = ( $x - ( $left + $w / 2 ) ) / ( $w / 2 );
				$dy     = ( $y - ( $top + $h / 2 ) ) / ( $h / 2 );
				$inside = $dx * $dx + $dy * $dy <= 1.0;
			} else {
				$inside = $x >= $left && $x <= $left + $w && $y >= $top && $y <= $top + $h;
			}
			if ( $inside ) {
				$hit = $spot;
			}
		}
		return array(
			'raw' => null !== $hit && ! empty( $hit['userSettings']['correct'] ) ? 1 : 0,
			'max' => 1,
		);
	}

	private static function hotspots( array $p, string $response ): ?array {
		$settings = is_array( $p['imageMultipleHotspotQuestion']['hotspotSettings'] ?? null ) ? $p['imageMultipleHotspotQuestion']['hotspotSettings'] : array();
		$spots    = self::items( $settings['hotspot'] ?? null );
		$right    = array_keys( array_filter( $spots, static fn( $s ): bool => is_array( $s ) && ! empty( $s['userSettings']['correct'] ) ) );
		$wanted   = is_numeric( $settings['numberHotspots'] ?? null ) ? (int) $settings['numberHotspots'] : 0;
		$max      = $wanted > 0 && $wanted <= count( $right ) ? $wanted : count( $right );
		if ( 0 === $max ) {
			return null;
		}
		$found = count( array_intersect( self::indexes( $response, count( $spots ) ), $right ) );
		return array(
			'raw' => min( $max, $found ),
			'max' => $max,
		);
	}
}
