<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class DurationParser {

	public const MAX = 3600000;

	private const UNITS = array(
		'h'             => 3600,
		'hr'            => 3600,
		'hrs'           => 3600,
		'hour'          => 3600,
		'hours'         => 3600,
		'std'           => 3600,
		'stunde'        => 3600,
		'stunden'       => 3600,
		'ω'             => 3600,
		'ώ'             => 3600,
		'ωρ'            => 3600,
		'ώρ'            => 3600,
		'ωρα'           => 3600,
		'ώρα'           => 3600,
		'ωρες'          => 3600,
		'ώρες'          => 3600,
		'ωρών'          => 3600,
		'ωρων'          => 3600,
		'm'             => 60,
		'min'           => 60,
		'mins'          => 60,
		'minute'        => 60,
		'minutes'       => 60,
		'minuten'       => 60,
		"'"             => 60,
		'’'             => 60,
		'λ'             => 60,
		'λεπ'           => 60,
		'λεπτ'          => 60,
		'λεπτό'         => 60,
		'λεπτο'         => 60,
		'λεπτά'         => 60,
		'λεπτα'         => 60,
		'λεπτών'        => 60,
		'λεπτων'        => 60,
		's'             => 1,
		'sec'           => 1,
		'secs'          => 1,
		'second'        => 1,
		'seconds'       => 1,
		'sek'           => 1,
		'sekunden'      => 1,
		'"'             => 1,
		'δ'             => 1,
		'δευτ'          => 1,
		'δευτερόλεπτο'  => 1,
		'δευτερόλεπτα'  => 1,
		'δευτερολεπτα'  => 1,
		'δευτερολέπτων' => 1,
	);

	public static function parse( string $text ): ?int {
		$s = mb_strtolower( trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 'UTF-8' );
		$s = (string) preg_replace( '/\s+/u', ' ', str_replace( "\xc2\xa0", ' ', $s ) );
		if ( '' === $s ) {
			return null;
		}
		if ( preg_match( '/^(\d{1,3}):([0-5]\d)(?::([0-5]\d))?$/', $s, $m ) ) {
			return self::bound( (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ( $m[3] ?? 0 ) );
		}
		if ( preg_match( '/^(\d+(?:[.,]\d+)?)$/', $s, $m ) ) {
			return self::bound( (int) round( (float) str_replace( ',', '.', $m[1] ) * 60 ) );
		}
		$rest = (string) preg_replace( '/\b(and|και|und)\b|&|,(?!\d)|\+/u', ' ', $s );
		if ( ! preg_match_all( "/(\d+(?:[.,]\d+)?)\s*([\p{L}'’\"]+)\.?/u", $rest, $all, PREG_SET_ORDER ) ) {
			return null;
		}
		$total = 0.0;
		foreach ( $all as $part ) {
			$unit = self::UNITS[ $part[2] ] ?? null;
			if ( null === $unit ) {
				return null;
			}
			$total += (float) str_replace( ',', '.', $part[1] ) * $unit;
		}
		$left = (string) preg_replace( '/[\s.]+/u', '', str_replace( array_map( static fn( array $p ): string => $p[0], $all ), '', $rest ) );
		if ( '' !== $left ) {
			return null;
		}
		return self::bound( (int) round( $total ) );
	}

	private static function bound( int $seconds ): ?int {
		return $seconds > 0 && $seconds <= self::MAX ? $seconds : null;
	}
}
