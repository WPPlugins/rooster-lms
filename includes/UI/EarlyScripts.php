<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class EarlyScripts {

	private static ?array $held = null;

	public static function after( string $html, string $js ): string {
		if ( null !== self::$held ) {
			self::$held[] = $js;
			return $html;
		}
		return $html . wp_get_inline_script_tag( $js );
	}

	public static function hold(): void {
		self::$held = self::$held ?? array();
	}

	public static function release(): array {
		$held       = self::$held ?? array();
		self::$held = null;
		return $held;
	}

	public static function print_escaped( callable $markup ): void {
		self::hold();
		try {
			$html = (string) $markup();
		} finally {
			$scripts = self::release();
		}
		echo wp_kses( $html, Kses::front() );
		foreach ( $scripts as $js ) {
			wp_print_inline_script_tag( $js );
		}
	}
}
