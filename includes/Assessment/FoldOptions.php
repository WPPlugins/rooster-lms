<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class FoldOptions {

	public function __construct( public readonly AccentFold $accents = AccentFold::CAPS, public readonly bool $homoglyphs = true ) {}

	public static function from_array( array $a ): self {
		$accents    = is_string( $a['accents'] ?? null ) ? ( AccentFold::tryFrom( $a['accents'] ) ?? AccentFold::CAPS ) : AccentFold::CAPS;
		$homoglyphs = array_key_exists( 'homoglyphs', $a ) ? (bool) $a['homoglyphs'] : true;
		return new self( $accents, $homoglyphs );
	}

	public function to_array(): array {
		return array(
			'accents'    => $this->accents->value,
			'homoglyphs' => $this->homoglyphs,
		);
	}
}
