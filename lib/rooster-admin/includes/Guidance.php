<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Guidance {

	public const HANDLE = 'rooster-admin-guidance';

	public const ROLES = array( 'essential', 'guidance', 'reference' );

	public const TABLE_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]{0,119}$/';

	public const KEY_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,59}$/';

	public const MAX_SHOWN = 60;

	public const HIDE_MAX = 32;

	public static function level(): string {
		return Prefs::guidance( get_current_user_id() );
	}

	public static function body_class( $classes ): string {
		$classes  = is_string( $classes ) ? $classes : '';
		$registry = Library::registry();
		if ( null === $registry || '' === $registry->current_product() || 'compact' !== self::level() ) {
			return $classes;
		}
		return $classes . ' rooster-admin-guidance-compact';
	}

	public static function enqueue(): void {
		$registry = Library::registry();
		if ( null === $registry || '' === $registry->current_product() ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			Library::asset( 'assets/guidance' . Library::suffix() . '.js' ),
			array( Library::HANDLE ),
			Library::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, 'var roosterAdminGuidance = ' . wp_json_encode( self::script_data(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	public static function script_data(): array {
		return array(
			'level' => self::level(),
			'l10n'  => array(
				'switch'  => self::labels(),
				/* translators: %s: what the tip explains (a field's label, a card's title). */
				'about'   => __( 'About %s', 'rooster-lms' ),
				'why'     => __( 'Why?', 'rooster-lms' ),
				'guided'  => __( 'Guided: every explanation shown', 'rooster-lms' ),
				'compact' => __( 'Compact: explanations as info icons', 'rooster-lms' ),
			),
		);
	}

	public static function labels(): array {
		return array(
			'name'    => __( 'Compact explanations', 'rooster-lms' ),
			'guided'  => __( 'Explanations: shown in full. Switch to compact', 'rooster-lms' ),
			'compact' => __( 'Explanations: compact, as info icons. Switch to guided', 'rooster-lms' ),
		);
	}

	public static function button(): string {
		$level   = self::level();
		$compact = 'compact' === $level;
		$labels  = self::labels();
		Icons::svg( $compact ? 'message-square-text' : 'info' );
		return '<li class="rooster-admin-topbar__item"><button type="button" class="rooster-admin-iconlink is-guidance" data-ra-guidance="' . esc_attr( $level ) . '" aria-pressed="' . ( $compact ? 'true' : 'false' ) . '" aria-label="' . esc_attr( $labels['name'] ) . '" data-ra-tip="' . esc_attr( $labels[ $level ] ) . '">'
			. Icons::svg( $compact ? 'info' : 'message-square-text', 18, 'rooster-admin-icon rooster-admin-icon--guidance' ) . '</button></li>';
	}

	public static function role( string $role ): array {
		return array( 'data-ra-role' => in_array( $role, self::ROLES, true ) ? $role : 'guidance' );
	}

	public static function text( string $text, string $role = 'guidance', array $opts = array() ): string {
		$role  = in_array( $role, self::ROLES, true ) ? $role : 'guidance';
		$id    = (string) ( $opts['id'] ?? wp_unique_id( 'rooster-admin-guidance-' ) );
		$inner = '' !== (string) ( $opts['html'] ?? '' ) ? (string) $opts['html'] : esc_html( $text );
		$more  = '' !== (string) ( $opts['more'] ?? '' ) ? ' ' . self::learn_more( (string) $opts['more'], array( 'label' => (string) ( $opts['more_label'] ?? '' ) ) ) : '';
		$why   = '';
		if ( 'guidance' === $role ) {
			$about = (string) ( $opts['about'] ?? '' );
			$ask   = (string) ( $opts['question'] ?? '' );
			if ( '' === $ask && preg_match( '#^\s*<(strong|b)>([^<]{1,60})</\1>#u', $inner, $lead ) ) {
				$ask = rtrim( trim( html_entity_decode( $lead[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), '.:· ' );
			}
			$ask = '' !== $ask ? $ask : __( 'Why?', 'rooster-lms' );
			$why   = '<button type="button" class="rooster-admin-tipbtn is-why" aria-expanded="false" aria-describedby="' . esc_attr( $id ) . '" data-ra-toggletip=""' . ( '' !== $about ? ' aria-label="' . esc_attr( $ask . ' ' . $about ) . '"' : '' ) . '>'
				. Icons::svg( 'info', 15 ) . '<span>' . esc_html( $ask ) . '</span></button>';
		}
		return '<div class="rooster-admin-guidance is-' . $role . '" data-ra-role="' . $role . '">' . $why . '<span class="rooster-admin-guidance__text" id="' . esc_attr( $id ) . '">' . $inner . '</span>' . $more . '</div>';
	}

	public static function tip( string $text, string $about, array $opts = array() ): string {
		$id = (string) ( $opts['id'] ?? wp_unique_id( 'rooster-admin-tip-' ) );
		/* translators: %s: what the tip explains. */
		$name = sprintf( __( 'About %s', 'rooster-lms' ), $about );
		return '<button type="button" class="rooster-admin-tipbtn" aria-label="' . esc_attr( $name ) . '" aria-expanded="false" aria-describedby="' . esc_attr( $id ) . '" data-ra-toggletip="">' . Icons::svg( 'info', 15 ) . '</button>'
			. '<span class="rooster-admin-tipbtn__text" id="' . esc_attr( $id ) . '" hidden>' . esc_html( $text ) . '</span>';
	}

	public static function learn_more( string $url, array $opts = array() ): string {
		$label = '' !== (string) ( $opts['label'] ?? '' ) ? (string) $opts['label'] : __( 'Learn more', 'rooster-lms' );
		return '<a class="rooster-admin-learnmore" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . Icons::ui( 'external', 13 ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
	}

	public static function row_buttons( array $items, string $row ): string {
		$items = array_values( array_filter( $items, static fn( $item ): bool => is_array( $item ) && '' !== (string) ( $item['label'] ?? '' ) ) );
		usort( $items, static fn( array $a, array $b ): int => (int) ! empty( $a['destructive'] ) <=> (int) ! empty( $b['destructive'] ) );
		$html = '';
		foreach ( $items as $item ) {
			$label = (string) $item['label'];
			$attrs = ( is_array( $item['attrs'] ?? null ) ? $item['attrs'] : array() ) + ( '' !== $row ? array( 'aria-label' => $label . ' ' . $row ) : array() );
			$about = (string) ( $item['description'] ?? '' );
			if ( '' !== $about ) {
				$attrs += array(
					'data-ra-tip'      => $about,
					'aria-description' => $about,
				);
			}
			$html .= Ui::button(
				$label,
				array(
					'size'     => 'sm',
					'class'    => ! empty( $item['destructive'] ) ? 'is-destructive' : '',
					'icon'     => (string) ( $item['icon'] ?? '' ),
					'href'     => (string) ( $item['url'] ?? '' ),
					'disabled' => ! empty( $item['disabled'] ),
					'reason'   => (string) ( $item['reason'] ?? '' ),
					'attrs'    => $attrs,
				)
			);
		}
		return '' === $html ? '' : '<span class="rooster-admin-table__buttons">' . $html . '</span>';
	}

	public static function columns( string $table, array $columns, array $opts = array() ): string {
		Library::table_engine();
		$shown   = array_map( 'strval', (array) ( $opts['shown'] ?? array_column( $columns, 'key' ) ) );
		$default = array_map( 'strval', (array) ( $opts['default'] ?? $shown ) );
		$offset  = isset( $opts['offset'] ) ? max( 0, (int) $opts['offset'] ) : ( ! empty( $opts['selectable'] ) ? 1 : 0 );
		$total   = count( $columns );
		$on      = 0;
		$checks  = '';
		foreach ( array_values( $columns ) as $i => $col ) {
			$key    = (string) ( $col['key'] ?? '' );
			$place  = $i + 1 + $offset;
			$fixed  = 0 === $i || ! empty( $col['always'] ) || $place > self::HIDE_MAX;
			$is_on  = $fixed || in_array( $key, $shown, true );
			$on    += $is_on ? 1 : 0;
			$why    = $fixed ? $table . '-always-' . $place : '';
			$name   = (string) ( $col['label'] ?? '' );
			$name   = '' !== $name ? $name : (string) ( $col['sr_label'] ?? '' );
			$name   = '' !== $name ? $name : ( 'actions' === ( $col['type'] ?? '' ) ? __( 'Actions', 'rooster-lms' ) : $key );
			$checks .= '<label class="rooster-admin-check"><input type="checkbox" value="' . esc_attr( $key ) . '" data-ra-place="' . (int) $place . '" data-ra-default="' . ( $fixed || in_array( $key, $default, true ) ? '1' : '0' ) . '"' . ( $is_on ? ' checked' : '' ) . ( $fixed ? ' disabled aria-describedby="' . esc_attr( $why ) . '"' : '' ) . ' />'
				. '<span>' . esc_html( $name ) . '</span>' . ( $fixed ? ' <span class="rooster-admin-reason" id="' . esc_attr( $why ) . '">' . esc_html__( 'Always shown', 'rooster-lms' ) . '</span>' : '' ) . '</label>';
		}
		/* translators: 1: the columns shown, 2: the table's columns. */
		$count = __( 'Columns %1$s of %2$s', 'rooster-lms' );
		$label = (string) ( $opts['label'] ?? __( 'Columns of the table', 'rooster-lms' ) );
		$panel = $table . '-columns';
		return '<div class="rooster-admin-columns" data-ra-columns="' . esc_attr( $table ) . '" data-ra-count="' . esc_attr( $count ) . '">'
			. '<button type="button" class="rooster-admin-button rooster-admin-button--sm" popovertarget="' . esc_attr( $panel ) . '" aria-controls="' . esc_attr( $panel ) . '">' . Icons::ui( 'columns', 15 ) . '<span data-ra-columns-count="">' . esc_html( sprintf( $count, number_format_i18n( $on ), number_format_i18n( $total ) ) ) . '</span></button>'
			. '<div class="rooster-admin-columns__panel" id="' . esc_attr( $panel ) . '" popover="auto" role="group" aria-label="' . esc_attr( $label ) . '"><div class="rooster-admin-columns__head"><span>' . esc_html__( 'Columns shown', 'rooster-lms' ) . '</span>'
			. Ui::button( __( 'Reset to defaults', 'rooster-lms' ), array( 'variant' => 'ghost', 'size' => 'sm', 'attrs' => array( 'data-ra-columns-reset' => '' ) ) ) . '</div>'
			. '<div class="rooster-admin-checks is-grid">' . $checks . '</div></div></div>';
	}

	public static function shown( string $table, array $columns, ?array $default = null ): array {
		$keys     = array_values( array_map( 'strval', array_column( $columns, 'key' ) ) );
		$default  = null === $default ? $keys : array_values( array_intersect( $keys, array_map( 'strval', $default ) ) );
		$registry = Library::registry();
		$product  = null !== $registry ? $registry->current_product() : '';
		$user     = get_current_user_id();
		if ( '' === $product || $user <= 0 || 1 !== preg_match( self::TABLE_PATTERN, $table ) ) {
			return $default;
		}
		$saved = Prefs::get( $user, Prefs::TABLES, $product, array() );
		$mine  = is_array( $saved ) && is_array( $saved[ $table ] ?? null ) ? self::clean_shown( $saved[ $table ] ) : null;
		return null === $mine ? $default : array_values( array_intersect( $keys, $mine ) );
	}

	public static function clean_shown( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_SHOWN || array_values( $value ) !== $value ) {
			return null;
		}
		$out = array();
		foreach ( $value as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
				return null;
			}
			if ( ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	public static function store( array $tables, string $table, ?array $keys ): array {
		$out = array();
		foreach ( $tables as $id => $set ) {
			$clean = is_string( $id ) && 1 === preg_match( self::TABLE_PATTERN, $id ) && $id !== $table ? self::clean_shown( $set ) : null;
			if ( null !== $clean ) {
				$out[ $id ] = $clean;
			}
		}
		if ( null !== $keys ) {
			$out[ $table ] = array_values( $keys );
		}
		while ( count( $out ) > 1 && strlen( (string) wp_json_encode( $out ) ) > ( Prefs::LIMITS[ Prefs::TABLES ] ?? Prefs::MAX_BYTES ) ) {
			array_shift( $out );
		}
		return $out;
	}

	public static function export( array $opts ): string {
		$id     = (string) ( $opts['id'] ?? wp_unique_id( 'rooster-admin-export-' ) );
		$scope  = (string) ( $opts['scope'] ?? '' );
		$reason = (string) ( $opts['reason'] ?? '' );
		$prefix = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $opts['prefix'] ?? '' ) );
		$cols   = 'visible' === ( $opts['columns'] ?? '' ) ? $prefix . 'columns' : '';
		$sheets = 'sheets' === ( $opts['views'] ?? '' ) ? $prefix . 'sheets' : '';
		$shown  = '' !== $cols && is_array( $opts['shown'] ?? null ) ? implode( ',', array_filter( array_map( 'strval', $opts['shown'] ), static fn( string $key ): bool => 1 === preg_match( self::KEY_PATTERN, $key ) ) ) : '';
		$words  = '' !== $sheets ? (string) ( $opts['sheets'] ?? __( 'Every view, one sheet each', 'rooster-lms' ) ) : '';
		$html   = '';
		foreach ( array( 'csv' => __( 'Export CSV', 'rooster-lms' ), 'xlsx' => __( 'Export XLSX', 'rooster-lms' ) ) as $format => $label ) {
			$url   = (string) ( $opts[ $format ] ?? '' );
			$own   = 'xlsx' === $format && '' !== $words;
			$url   = '' !== $url && '' !== $shown ? add_query_arg( $cols, rawurlencode( $shown ), $url ) : $url;
			$url   = '' !== $url && $own ? add_query_arg( $sheets, '1', $url ) : $url;
			$attrs = ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ) + array( 'data-ra-export' => $format );
			if ( '' !== $scope || $own ) {
				$attrs['data-ra-tip'] = trim( $scope . ( $own ? ' ' . $words : '' ) );
			}
			$descr = trim( ( '' !== $scope ? $id . '-scope' : '' ) . ( $own ? ' ' . $id . '-sheets' : '' ) . ( '' !== $reason ? ' ' . $id . '-why' : '' ) );
			if ( '' !== $descr ) {
				$attrs['aria-describedby'] = $descr;
			}
			$html .= Ui::button(
				$label,
				array(
					'size'     => 'sm',
					'icon'     => 'download',
					'href'     => '' !== $reason ? '' : $url,
					'disabled' => '' !== $reason,
					'attrs'    => $attrs,
				)
			);
		}
		/* translators: %s: how many rows are ticked. */
		$picked = (string) ( $opts['picked'] ?? __( 'Exports the %s rows you ticked', 'rooster-lms' ) );
		return '<span class="rooster-admin-export" data-ra-scope="' . esc_attr( $scope ) . '" data-ra-picked="' . esc_attr( $picked ) . '"' . ( '' !== $scope ? ' data-ra-scope-id="' . esc_attr( $id . '-scope' ) . '"' : '' )
			. ( '' !== $cols ? ' data-ra-export-columns="' . esc_attr( $cols ) . '"' : '' )
			. ( '' !== $sheets ? ' data-ra-export-views="' . esc_attr( $sheets ) . '" data-ra-sheets="' . esc_attr( $words ) . '" data-ra-sheets-id="' . esc_attr( $id . '-sheets' ) . '"' : '' ) . '>' . $html
			. ( '' !== $scope ? '<span class="screen-reader-text" id="' . esc_attr( $id . '-scope' ) . '">' . esc_html( $scope ) . '</span>' : '' )
			. ( '' !== $words ? '<span class="screen-reader-text" id="' . esc_attr( $id . '-sheets' ) . '">' . esc_html( $words ) . '</span>' : '' )
			. ( '' !== $reason ? '<span class="rooster-admin-export__why" id="' . esc_attr( $id . '-why' ) . '">' . esc_html( $reason ) . '</span>' : '' ) . '</span>';
	}

	public static function total( $value, int $decimals = 2 ): string {
		if ( is_array( $value ) && isset( $value['html'] ) ) {
			return (string) $value['html'];
		}
		if ( is_int( $value ) ) {
			return esc_html( number_format_i18n( $value ) );
		}
		if ( is_float( $value ) ) {
			return esc_html( number_format_i18n( $value, max( 0, $decimals ) ) );
		}
		return esc_html( is_scalar( $value ) ? (string) $value : '' );
	}
}
