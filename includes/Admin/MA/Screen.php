<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class Screen {

	public const HANDLE = 'rooster-lms-ma-screens';

	public const COURSE_LIMIT = 500;

	private static ?array $courses = null;

	public static function enqueue(): void {
		\RoosterLMS\UI\Assets::enqueue_admin();
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin/ma-screens.css', ROOSTER_LMS_FILE ), array( \RoosterLMS\UI\Assets::ADMIN_STYLE ), ROOSTER_LMS_VERSION );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/admin/ma-screens.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			self::HANDLE,
			'roosterLmsMa',
			array(
				'root'  => esc_url_raw( rest_url( 'rooster-lms/v1/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'l10n'  => array(
					'saved'   => __( 'Saved.', 'rooster-lms' ),
					'moved'   => __( 'Order saved.', 'rooster-lms' ),
					'undo'    => __( 'Undo', 'rooster-lms' ),
					'undone'  => __( 'Undone.', 'rooster-lms' ),
					'failed'  => __( 'Not saved: the change was refused or the connection failed. Nothing was changed.', 'rooster-lms' ),
					'saving'  => __( 'Saving…', 'rooster-lms' ),
					'loading' => __( 'Loading…', 'rooster-lms' ),
					'up'      => __( 'Moved up.', 'rooster-lms' ),
					'down'    => __( 'Moved down.', 'rooster-lms' ),
					'none'    => __( 'No band', 'rooster-lms' ),
				),
			)
		);
	}

	public static function courses(): array {
		if ( null === self::$courses ) {
			self::$courses = array();
			$ids           = Services::course_repo()->reportable_ids( self::COURSE_LIMIT );
			foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $id => $entry ) {
				self::$courses[ (int) $id ] = (string) $entry['title'];
			}
			asort( self::$courses, SORT_NATURAL | SORT_FLAG_CASE );
		}
		return self::$courses;
	}

	public static function course_options( string $all ): array {
		$out = array( '' => $all );
		foreach ( self::courses() as $id => $title ) {
			$out[ (string) $id ] = $title;
		}
		return $out;
	}

	public static function course_titles( array $ids ): array {
		$out = array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $id => $entry ) {
			$out[ (int) $id ] = (string) $entry['title'];
		}
		return $out;
	}

	public static function unit_titles( array $ids ): array {
		$out = array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::UNIT, $ids, Switcher::current() ) as $id => $entry ) {
			$out[ (int) $id ] = (string) $entry['title'];
		}
		return $out;
	}

	public static function names( array $ids ): array {
		return QuizScreens::names( $ids );
	}

	public static function order_cell( string $name ): string {
		/* translators: %s: the name of a row (an FAQ's question, a level's label). */
		$up = sprintf( __( 'Move “%s” up', 'rooster-lms' ), $name );
		/* translators: %s: the name of a row (an FAQ's question, a level's label). */
		$down = sprintf( __( 'Move “%s” down', 'rooster-lms' ), $name );
		return '<td class="rooster-lms-ma-order"><span class="rooster-lms-ma-handle" data-rl-ma-handle="1" aria-hidden="true" title="' . esc_attr__( 'Drag to reorder', 'rooster-lms' ) . '"></span>'
			. '<button type="button" class="rooster-lms-ma-move" data-rl-ma-move="up" aria-label="' . esc_attr( $up ) . '"><span aria-hidden="true">↑</span></button>'
			. '<button type="button" class="rooster-lms-ma-move" data-rl-ma-move="down" aria-label="' . esc_attr( $down ) . '"><span aria-hidden="true">↓</span></button></td>';
	}

	public static function inline( string $path, string $field, string $value, string $label, array $opts = array() ): string {
		$type  = (string) ( $opts['type'] ?? 'text' );
		$extra = (array) ( $opts['extra'] ?? array() );
		$attrs = ' data-rl-ma-path="' . esc_attr( $path ) . '" data-rl-ma-field="' . esc_attr( $field ) . '" data-rl-ma-method="' . esc_attr( (string) ( $opts['method'] ?? 'PATCH' ) ) . '"'
			. ( array() !== $extra ? ' data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( $extra ) ) . '"' : '' )
			. ' aria-label="' . esc_attr( $label ) . '" class="rooster-lms-ma-inline ' . esc_attr( (string) ( $opts['class'] ?? '' ) ) . '"';
		if ( 'select' === $type ) {
			$html = '<select' . $attrs . ' data-rl-ma-value="' . esc_attr( $value ) . '">';
			foreach ( (array) ( $opts['options'] ?? array() ) as $key => $text ) {
				$html .= '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $value, false ) . '>' . esc_html( (string) $text ) . '</option>';
			}
			return $html . '</select>';
		}
		$max = (int) ( $opts['max'] ?? 0 );
		return '<input type="' . esc_attr( $type ) . '"' . $attrs . ' value="' . esc_attr( $value ) . '" data-rl-ma-value="' . esc_attr( $value ) . '"'
			. ( $max > 0 && 'text' === $type ? ' maxlength="' . esc_attr( (string) $max ) . '"' : '' )
			. ( 'number' === $type ? ' min="' . esc_attr( (string) ( $opts['min'] ?? 0 ) ) . '" max="' . esc_attr( (string) ( $opts['max_value'] ?? 100000 ) ) . '" step="1"' : '' )
			. ( 'text' === $type ? ' dir="auto"' : '' ) . ' />';
	}

	public static function call_button( string $label, string $path, string $method, array $body = array(), string $confirm = '', string $class = '', bool $row = false ): string {
		$base = $row && \RoosterLMS\UI\Ui::kit_markup() ? 'rooster-admin-table__action' : 'button-link';
		return '<button type="button" class="rooster-lms-ma-call ' . esc_attr( $base ) . ' ' . esc_attr( $class ) . '" data-rl-ma-call="' . esc_attr( $path ) . '" data-rl-ma-method="' . esc_attr( $method ) . '"'
			. ' data-rl-ma-body="' . esc_attr( (string) wp_json_encode( (object) $body ) ) . '"'
			. ( '' !== $confirm ? ' data-rl-ma-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
	}

	public static function actions_line( array $buttons ): string {
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return '<div class="rooster-admin-table__actions" data-rl-row-actions="">' . implode( '', $buttons ) . '</div>';
		}
		return '<div class="row-actions rooster-lms-row-actions rooster-lms-ma-actions">' . implode( ' <span aria-hidden="true">|</span> ', $buttons ) . '</div>';
	}

	public static function stars( int $rating ): string {
		$rating = max( 0, min( 5, $rating ) );
		/* translators: %s: a rating from 1 to 5. */
		$text = sprintf( _n( '%s star', '%s stars', $rating, 'rooster-lms' ), number_format_i18n( $rating ) );
		return '<span class="rooster-lms-ma-stars" role="img" aria-label="' . esc_attr( $text ) . '"><span aria-hidden="true">' . esc_html( str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating ) ) . '</span></span>';
	}

	public static function excerpt( string $html, int $len = 140 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		return mb_strlen( $text ) > $len ? rtrim( mb_substr( $text, 0, $len - 1 ) ) . '…' : $text;
	}

	public static function when( ?string $utc ): string {
		return QuizScreens::when( $utc );
	}

	public static function percent( ?float $pct ): string {
		return QuizScreens::score( $pct );
	}

	public static function bulk_run( array $ids, callable $call, string $back ): void {
		$done   = 0;
		$failed = array();
		foreach ( $ids as $id ) {
			try {
				$call( (int) $id );
				++$done;
			} catch ( \RoosterLMS\Domain\DomainError $e ) {
				$failed[] = array(
					'name'     => '#' . (int) $id,
					'sentence' => $e->error->message(),
				);
			} catch ( \RoosterLMS\Data\DbError $e ) {
				$failed[] = array(
					'name'     => '#' . (int) $id,
					'sentence' => \RoosterLMS\Domain\ErrorCode::DB->message(),
				);
			}
		}
		if ( array() !== $failed ) {
			\RoosterLMS\Admin\Notices::set_detail( 'w2_bulk_updated', array( 'items' => $failed ) );
		}
		\RoosterLMS\Admin\AdminPost::redirect( $back, 'w2_bulk_updated', array( $done, 0, count( $failed ) ) );
	}

	public static function forget(): void {
		self::$courses = null;
	}
}
