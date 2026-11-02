<?php

namespace RoosterLMS\Admin;

defined( 'ABSPATH' ) || exit;

final class PrintPage {

	private const BAR_CSS = '.bar{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;margin:0 0 1.75em;padding:0 0 1em;border-bottom:1px solid #e3e3e3;font:14px/1.4 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#555}.bar button{display:inline-flex;align-items:center;gap:.5em;min-height:40px;padding:0 1.15em;border:1px solid #111;border-radius:8px;background:#111;color:#fff;font:600 14px/1 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;cursor:pointer;box-shadow:0 1px 2px rgba(0,0,0,.18)}.bar button:hover{background:#333;border-color:#333}.bar button:focus-visible{outline:2px solid #111;outline-offset:2px}.bar svg{width:18px;height:18px;flex:none}@media print{.bar{display:none}}';

	private const PRINTER = '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg>';

	public static function out( string $title, string $css, string $body ): void {
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><title>' . esc_html( $title ) . '</title>';
		\RoosterLMS\Core\Output::style( 'rooster-lms-print-page', $css . self::BAR_CSS );
		echo '</head><body>';
		echo wp_kses( '<p class="bar"><button type="button" data-rl-print>' . self::PRINTER . esc_html__( 'Print', 'rooster-lms' ) . '</button><span>' . esc_html__( 'To keep a file, choose “Save as PDF” in the print window.', 'rooster-lms' ) . '</span></p>' . $body, self::allowed() );
		wp_print_inline_script_tag( '(function(){var b=document.querySelector("[data-rl-print]");if(b){b.addEventListener("click",function(){window.print();});}})();' );
		echo '</body></html>';
	}

	public static function allowed(): array {
		$allowed            = wp_kses_allowed_html( 'post' );
		$allowed['button']  = array(
			'type'          => true,
			'data-rl-print' => true,
		);
		$allowed['section'] = array( 'class' => true );
		$allowed['span']    = array_merge( (array) ( $allowed['span'] ?? array() ), array( 'aria-hidden' => true ) );
		$allowed['th']      = array_merge( (array) ( $allowed['th'] ?? array() ), array( 'scope' => true ) );
		$allowed['svg']     = array(
			'viewbox'         => true,
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'aria-hidden'     => true,
			'focusable'       => true,
		);
		$allowed['path']    = array( 'd' => true );
		$allowed['rect']    = array(
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
		);
		return $allowed;
	}
}
