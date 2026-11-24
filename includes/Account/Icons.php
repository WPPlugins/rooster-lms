<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class Icons {

	private const PATHS = array(
		'home'         => 'M3 11l9-7 9 7M5 10v10h5v-6h4v6h5V10',
		'book'         => 'M4 5a2 2 0 012-2h13v16H6a2 2 0 00-2 2zM4 21V5M8 7h7',
		'award'        => 'M12 15a6 6 0 100-12 6 6 0 000 12zM8.5 14L7 21l5-3 5 3-1.5-7',
		'quiz'         => 'M5 3h14v18H5zM9 8h6M9 12h6M9 16h3',
		'megaphone'    => 'M3 10v4h4l7 4V6L7 10zM17 9a4 4 0 010 6',
		'chart'        => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
		'users'        => 'M9 11a4 4 0 100-8 4 4 0 000 8zM2 21v-1a6 6 0 0112 0v1M16 3.5a4 4 0 010 7.5M22 21v-1a6 6 0 00-4-5.6',
		'check'        => 'M4 12l5 5L20 6',
		'building'     => 'M4 21V4h11v17M15 9h5v12M8 8h3M8 12h3M8 16h3M2 21h20',
		'gear'         => 'M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z',
		'logout'       => 'M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9',
		'pencil'       => 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4',
		'message'      => 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
		'list'         => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
		'shield'       => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
		'external'     => 'M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6M15 3h6v6M10 14L21 3',
		'dot'          => 'M12 13a1 1 0 100-2 1 1 0 000 2z',
		'menu'         => 'M3 6h18M3 12h18M3 18h18',
		'clock'        => 'M12 22a10 10 0 100-20 10 10 0 000 20zM12 6v6l4 2',
		'trending'     => 'M23 6l-9.5 9.5-5-5L1 18M17 6h6v6',
		'admin'        => 'M3 4h18v12H3zM8 20h8M12 16v4',
		'organisation' => 'M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6',
		'calendar'     => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z',
		'bell'         => 'M6 8a6 6 0 0112 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 003.4 0',
		'mail'         => 'M3 5h18v14H3zM3 7l9 6 9-6',
		'star'         => 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z',
		'bookmark'     => 'M19 21l-7-5-7 5V5a2 2 0 012-2h10a2 2 0 012 2z',
		'sliders'      => 'M21 4h-7M10 4H3M21 12h-9M8 12H3M21 20h-5M12 20H3M14 2v4M8 10v4M16 18v4',
		'presentation' => 'M2 3h20M21 3v11a2 2 0 01-2 2H5a2 2 0 01-2-2V3M7 21l5-5 5 5',
		'layers'       => 'M12 2l10 5-10 5L2 7zM2 17l10 5 10-5M2 12l10 5 10-5',
		'file'         => 'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8zM14 2v6h6M16 13H8M16 17H8',
		'close'        => 'M18 6L6 18M6 6l12 12',
	);

	public static function svg( string $name, string $css = '' ): string {
		$path = self::PATHS[ $name ] ?? '';
		if ( '' === $path ) {
			return '';
		}
		return '<svg class="rooster-lms-account-icon' . ( '' !== $css ? ' ' . esc_attr( $css ) : '' ) . '" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' . esc_attr( $path ) . '"/></svg>';
	}

	public static function names(): array {
		return array_keys( self::PATHS );
	}
}
