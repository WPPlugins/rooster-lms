<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Core\Output;
use RoosterLMS\Live\Lesson\QrCode;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class QrImage {

	public const SCALE = 16;

	private const CSS = 'html,body{margin:0;height:100%;background:#fff;color:#111;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
		. '.rl-qr-show{min-height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2vh;padding:2vh 2vw;box-sizing:border-box;text-align:center}'
		. '.rl-qr-show h1{margin:0;font-size:clamp(20px,4vh,48px);font-weight:600}'
		. '.rl-qr-show__code svg{display:block;width:min(70vh,90vw);height:auto}'
		. '.rl-qr-show__link{font-size:clamp(18px,3.4vh,40px);font-weight:600;word-break:break-all}'
		. '.rl-qr-show__note{margin:0;max-width:60em;font-size:clamp(14px,2.2vh,24px);color:#333}'
		. '.rl-qr-show__full{font:inherit;font-size:14px;padding:6px 14px;border:1px solid #888;border-radius:6px;background:#fff;cursor:pointer}'
		. '@media (display-mode:fullscreen){.rl-qr-show__full{display:none}}';

	public static function png( string $text, int $scale = self::SCALE ): string {
		$scale  = max( 1, min( 40, $scale ) );
		$matrix = QrCode::matrix( $text );
		$n      = count( $matrix );
		$side   = $n + 8;
		$raw    = '';
		for ( $y = 0; $y < $side; $y++ ) {
			$line = "\0";
			for ( $x = 0; $x < $side; $x++ ) {
				$dark  = $y >= 4 && $x >= 4 && $y < $n + 4 && $x < $n + 4 && ! empty( $matrix[ $y - 4 ][ $x - 4 ] );
				$line .= str_repeat( $dark ? "\x00" : "\xFF", $scale );
			}
			$raw .= str_repeat( $line, $scale );
		}
		$px = $side * $scale;
		return "\x89PNG\r\n\x1a\n"
			. self::chunk( 'IHDR', pack( 'NNCCCCC', $px, $px, 8, 0, 0, 0, 0 ) )
			. self::chunk( 'IDAT', (string) gzcompress( $raw, 9 ) )
			. self::chunk( 'IEND', '' );
	}

	public static function svg_file( string $text, string $title ): string {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . QrCode::svg( $text, $title ) . "\n";
	}

	public static function download( string $text, string $format, string $filename, string $title ): void {
		$svg  = 'svg' === $format;
		$body = $svg ? self::svg_file( $text, $title ) : self::png( $text );
		nocache_headers();
		header( 'Content-Type: ' . ( $svg ? 'image/svg+xml; charset=utf-8' : 'image/png' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . ( $svg ? '.svg' : '.png' ) . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		Output::body( $body );
		exit;
	}

	public static function show_html( string $text, string $title, string $note ): string {
		try {
			$svg = QrCode::svg( $text, $title );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			$svg = '';
		}
		return '<main class="rl-qr-show"><h1>' . esc_html( $title ) . '</h1><div class="rl-qr-show__code">' . $svg . '</div>'
			. '<div class="rl-qr-show__link">' . esc_html( preg_replace( '#^https?://#', '', $text ) ) . '</div>'
			. ( '' !== $note ? '<p class="rl-qr-show__note">' . esc_html( $note ) . '</p>' : '' )
			. '<button type="button" class="rl-qr-show__full" data-rl-qr-full>' . esc_html__( 'Full screen', 'rooster-lms' ) . '</button></main>';
	}

	public static function show( string $text, string $title, string $note ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: no-referrer' );
		echo '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', (string) determine_locale() ) ) . '"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex, nofollow" />'
			. '<title>' . esc_html( $title ) . '</title>';
		Output::style( 'rooster-lms-qr-show', self::CSS );
		echo '</head><body>';
		echo wp_kses( self::show_html( $text, $title, $note ), Kses::front() );
		wp_print_inline_script_tag( 'document.addEventListener("click",function(e){if(e.target&&e.target.closest&&e.target.closest("[data-rl-qr-full]")&&document.documentElement.requestFullscreen){document.documentElement.requestFullscreen();}});' );
		echo '</body></html>';
		exit;
	}

	private static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}
}
