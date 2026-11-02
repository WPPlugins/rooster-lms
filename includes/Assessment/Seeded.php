<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Seeded {

	public static function shuffle( array $values, string $seed ): array {
		$values = array_values( $values );
		$state  = crc32( $seed ) & 0xFFFFFFFF;
		if ( 0 === $state ) {
			$state = 0x9E3779B9;
		}
		for ( $i = count( $values ) - 1; $i > 0; $i-- ) {
			$state       ^= ( $state << 13 ) & 0xFFFFFFFF;
			$state       ^= $state >> 17;
			$state       ^= ( $state << 5 ) & 0xFFFFFFFF;
			$state       &= 0xFFFFFFFF;
			$j            = $state % ( $i + 1 );
			$tmp          = $values[ $i ];
			$values[ $i ] = $values[ $j ];
			$values[ $j ] = $tmp;
		}
		return $values;
	}
}
