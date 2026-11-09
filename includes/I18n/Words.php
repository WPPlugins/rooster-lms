<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Words {

	public static function in_sentence( string $title ): string {
		$parts = preg_split( '/(\s+)/u', trim( $title ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( is_array( $parts ) ? $parts : array( $title ) as $part ) {
			if ( '' === trim( $part ) || ( mb_strlen( $part, 'UTF-8' ) > 1 && mb_strtoupper( $part, 'UTF-8' ) === $part ) ) {
				$out .= $part;
				continue;
			}
			$out .= mb_strtolower( mb_substr( $part, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $part, 1, null, 'UTF-8' );
		}
		return $out;
	}
}
