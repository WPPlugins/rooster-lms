<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class GreekEntities {

	private static ?array $map = null;

	public static function decode( string $text ): string {
		if ( '' === $text || ! str_contains( $text, '&' ) ) {
			return $text;
		}
		$text = strtr( $text, self::map() );
		return (string) preg_replace_callback(
			'/&#(?:([0-9]{3,5})|[xX]([0-9a-fA-F]{3,4}));/',
			static function ( array $m ): string {
				$code = '' !== $m[1] ? (int) $m[1] : (int) hexdec( $m[2] );
				if ( ( $code >= 0x0370 && $code <= 0x03FF ) || ( $code >= 0x1F00 && $code <= 0x1FFF ) ) {
					return (string) mb_chr( $code, 'UTF-8' );
				}
				return $m[0];
			},
			$text
		);
	}

	public static function affects( string $text ): bool {
		return self::decode( $text ) !== $text;
	}

	public static function map(): array {
		if ( null !== self::$map ) {
			return self::$map;
		}
		$lower     = array(
			'alpha'   => 'α',
			'beta'    => 'β',
			'gamma'   => 'γ',
			'delta'   => 'δ',
			'epsilon' => 'ε',
			'zeta'    => 'ζ',
			'eta'     => 'η',
			'theta'   => 'θ',
			'iota'    => 'ι',
			'kappa'   => 'κ',
			'lambda'  => 'λ',
			'mu'      => 'μ',
			'nu'      => 'ν',
			'xi'      => 'ξ',
			'omicron' => 'ο',
			'pi'      => 'π',
			'rho'     => 'ρ',
			'sigma'   => 'σ',
			'sigmaf'  => 'ς',
			'tau'     => 'τ',
			'upsilon' => 'υ',
			'phi'     => 'φ',
			'chi'     => 'χ',
			'psi'     => 'ψ',
			'omega'   => 'ω',
		);
		$upper     = array(
			'Alpha'   => 'Α',
			'Beta'    => 'Β',
			'Gamma'   => 'Γ',
			'Delta'   => 'Δ',
			'Epsilon' => 'Ε',
			'Zeta'    => 'Ζ',
			'Eta'     => 'Η',
			'Theta'   => 'Θ',
			'Iota'    => 'Ι',
			'Kappa'   => 'Κ',
			'Lambda'  => 'Λ',
			'Mu'      => 'Μ',
			'Nu'      => 'Ν',
			'Xi'      => 'Ξ',
			'Omicron' => 'Ο',
			'Pi'      => 'Π',
			'Rho'     => 'Ρ',
			'Sigma'   => 'Σ',
			'Tau'     => 'Τ',
			'Upsilon' => 'Υ',
			'Phi'     => 'Φ',
			'Chi'     => 'Χ',
			'Psi'     => 'Ψ',
			'Omega'   => 'Ω',
		);
		self::$map = array();
		foreach ( array_merge( $lower, $upper ) as $name => $letter ) {
			self::$map[ '&' . $name . ';' ] = $letter;
		}
		return self::$map;
	}
}
