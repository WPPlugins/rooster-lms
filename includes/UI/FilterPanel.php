<?php

namespace RoosterLMS\UI;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class FilterPanel {

	private const JS = '(function(){var c=function(d){var s=(d.getAttribute("data-rl-filters-skip")||"").split(" "),n=0;d.querySelectorAll("select, input[type=checkbox], input[type=search]").forEach(function(e){if(-1!==s.indexOf((e.name||"").replace("[]",""))){return;}if("checkbox"===e.type){n+=e.checked?1:0;return;}if("search"===e.type){n+=""===e.value?0:1;return;}n+=[].some.call(e.selectedOptions||[],function(o){return""!==o.value;})?1:0;});var b=d.querySelector("[data-rl-filters-count]");if(b){b.textContent="("+n+")";b.hidden=0===n;}};document.querySelectorAll("details[data-rl-filters]:not([data-rl-seen])").forEach(function(d){d.setAttribute("data-rl-seen","");d.addEventListener("change",function(){c(d);});document.addEventListener("rooster-lms-table:updated",function(){c(d);});});})();';

	public static function wanted(): bool {
		return ComboShell::front() && function_exists( 'rooster_device_class' ) && 'mobile' === rooster_device_class();
	}

	public static function html( string $inner, int $active, string $skip = '' ): string {
		return '<details class="rooster-lms-filters" data-rl-filters' . ( '' !== $skip ? ' data-rl-filters-skip="' . esc_attr( $skip ) . '"' : '' ) . '>'
			. '<summary class="rooster-lms-filters__toggle"><svg class="rooster-lms-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M7 12h10M10 18h4"/></svg>'
			. esc_html__( 'Filters', 'rooster-lms' ) . ' <span class="rooster-lms-filters__count" data-rl-filters-count' . ( $active > 0 ? '' : ' hidden' ) . '>(' . esc_html( Format::number( $active ) ) . ')</span></summary>'
			. '<div class="rooster-lms-filters__panel">' . $inner . '</div></details>';
	}

	public static function early( string $html ): string {
		return str_contains( $html, 'data-rl-filters' ) ? EarlyScripts::after( $html, self::JS ) : $html;
	}
}
