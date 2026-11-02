<?php

namespace RoosterLMS\Domain;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class Uses {

	public const ORG               = 'org';
	public const ORG_UNIT          = 'org_unit';
	public const JOB_ROLE          = 'job_role';
	public const AUDIENCE          = 'audience';
	public const ACCESS_TEMPLATE   = 'access_template';
	public const PLAN              = 'plan';
	public const VENUE             = 'venue';
	public const LIVE_SESSION      = 'live_session';
	public const FEEDBACK_FORM     = 'feedback_form';
	public const REGISTRATION_FORM = 'registration_form';
	public const COHORT            = 'cohort';
	public const OFFERING          = 'offering';
	public const MESSAGE_TEMPLATE  = 'message_template';
	public const PERSON            = 'person';
	public const PERSON_GROUP      = 'person_group';
	public const PERSON_ROLE       = 'person_role';
	public const PERSON_TAG        = 'person_tag';
	public const PERSON_GROUP_TYPE = 'person_group_type';
	public const QUESTION = 'question';

	public const REF_FLOW = 'flow';

	public const TITLES_MAX = 5;

	private const NEEDLES_MAX = 20;

	public const ELEMENTOR_DATA = '_elementor_data';

	private const BATCH = 1000;

	public static function kinds(): array {
		return array( self::ORG, self::ORG_UNIT, self::JOB_ROLE, self::AUDIENCE, self::ACCESS_TEMPLATE, self::PLAN, self::VENUE, self::LIVE_SESSION, self::FEEDBACK_FORM, self::REGISTRATION_FORM, self::COHORT, self::OFFERING, self::MESSAGE_TEMPLATE, self::PERSON, self::PERSON_GROUP, self::PERSON_ROLE, self::PERSON_TAG, self::PERSON_GROUP_TYPE );
	}

	public static function line( string $label, int $count ): array {
		return array(
			'label' => $label,
			'count' => $count,
		);
	}

	public static function of( string $kind, int $id, array $lines ): array {
		$own = self::normalize( $lines );
		$filtered = apply_filters( 'rooster_lms_object_uses', $own, $kind, $id );
		$out      = self::normalize( is_array( $filtered ) ? $filtered : array() );
		foreach ( array_reverse( $own ) as $line ) {
			if ( ! in_array( $line, $out, true ) ) {
				array_unshift( $out, $line );
			}
		}
		return $out;
	}

	public static function refuse( string $name, array $lines ): void {
		$lines = self::normalize( $lines );
		if ( array() !== $lines ) {
			DomainError::raise(
				ErrorCode::IN_USE,
				array(
					'name' => $name,
					'uses' => $lines,
				)
			);
		}
	}

	public static function hold_reference( string $kind, int $id ): bool {
		if ( $id <= 0 ) {
			return true;
		}
		return false !== apply_filters( 'rooster_lms_lock_reference', true, $kind, $id );
	}

	public static function sentence( array $lines ): string {
		$labels = array_column( self::normalize( $lines ), 'label' );
		return array() === $labels ? '' : wp_sprintf_l( '%l', $labels );
	}

	public static function message( string $name, array $lines ): string {
		$uses = self::sentence( $lines );
		if ( '' === $name ) {
			/* translators: %s: the uses, e.g. "held by 12 members and used by 3 access rules". */
			return '' === $uses ? ErrorCode::IN_USE->message() : sprintf( __( 'It is still in use: %s.', 'rooster-lms' ), $uses );
		}
		if ( '' === $uses ) {
			/* translators: %s: the name of the item, already in quotes. */
			return sprintf( __( '%s is still in use.', 'rooster-lms' ), self::quote( $name ) );
		}
		/* translators: 1: the name of the item, already in quotes; 2: the uses, e.g. "held by 12 members and used by 3 access rules". */
		return sprintf( __( '%1$s is still in use: %2$s.', 'rooster-lms' ), self::quote( $name ), $uses );
	}

	public static function quote( string $name ): string {
		/* translators: %s: a name quoted inside a sentence. */
		return sprintf( __( '“%s”', 'rooster-lms' ), $name );
	}

	public static function of_error( DomainError $e ): array {
		if ( ErrorCode::IN_USE !== $e->error ) {
			return array(
				'name' => '',
				'uses' => array(),
			);
		}
		return array(
			'name' => is_string( $e->data['name'] ?? null ) ? (string) $e->data['name'] : '',
			'uses' => self::normalize( is_array( $e->data['uses'] ?? null ) ? $e->data['uses'] : array() ),
		);
	}

	public static function posts_containing( array $needles, int $limit = self::TITLES_MAX, string $regexp = '', array $widget = array() ): array {
		global $wpdb;
		$needles = self::needles( $needles );
		$w_type  = is_string( $widget['type'] ?? null ) ? (string) $widget['type'] : '';
		$w_find  = '' === $w_type ? array() : self::needles( (array) ( $widget['needles'] ?? array() ) );
		$out     = array(
			'count'  => 0,
			'titles' => array(),
		);
		if ( array() === $needles && array() === $w_find ) {
			return $out;
		}
		$like  = static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%';
		$parts = array();
		$args  = array();
		if ( array() !== $needles ) {
			$part = '(' . implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) ) . ')';
			$args = array_map( $like, $needles );
			if ( '' !== $regexp ) {
				$part  .= ' AND post_content REGEXP %s';
				$args[] = $regexp;
			}
			$parts[] = '(' . $part . ')';
		}
		if ( array() !== $w_find ) {
			$w_like = str_ends_with( $w_type, '*' ) ? '"widgetType":"' . substr( $w_type, 0, -1 ) : '"widgetType":"' . $w_type . '"';
			$part   = 'ID IN (SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s AND (' . implode( ' OR ', array_fill( 0, count( $w_find ), 'meta_value LIKE %s' ) ) . ')';
			$args   = array_merge( $args, array( $wpdb->postmeta, self::ELEMENTOR_DATA, $like( $w_like ) ), array_map( $like, $w_find ) );
			$w_re   = is_string( $widget['regexp'] ?? null ) ? (string) $widget['regexp'] : '';
			if ( '' !== $w_re ) {
				$part  .= ' AND meta_value REGEXP %s';
				$args[] = $w_re;
			}
			$parts[] = $part . ')';
		}
		$where = "post_type <> 'revision' AND post_status NOT IN ('trash', 'auto-draft', 'inherit') AND (" . implode( ' OR ', $parts ) . ')';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is built above from constant fragments and placeholders only; every value is a replacement.
		$out['count'] = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE ' . $where, array_merge( array( $wpdb->posts ), $args ) );
		if ( $out['count'] > 0 && $limit > 0 ) {
			$rows = Db::rows( 'SELECT ID, post_title FROM %i WHERE ' . $where . ' ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts ), $args, array( min( $limit, 50 ) ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			foreach ( $rows as $row ) {
				$title = trim( (string) $row['post_title'] );
				/* translators: %d: post ID. */
				$out['titles'][] = '' !== $title ? $title : sprintf( __( '#%d (no title)', 'rooster-lms' ), (int) $row['ID'] );
			}
		}
		return $out;
	}

	public static function posts_line( array $found ): array {
		$count  = max( 0, (int) ( $found['count'] ?? 0 ) );
		$titles = array_map( array( self::class, 'quote' ), array_map( 'strval', (array) ( $found['titles'] ?? array() ) ) );
		$list   = array() === $titles ? '' : wp_sprintf_l( '%l', $titles );
		if ( '' !== $list && $count > count( $titles ) ) {
			/* translators: %s: the titles shown, e.g. "“Home”, “Prices” and “Shop”". */
			$list = sprintf( __( '%s and others', 'rooster-lms' ), $list );
		}
		$label = '' === $list
			/* translators: %s: number of pages or posts. */
			? sprintf( _n( 'used in %s page or post', 'used in %s pages or posts', $count, 'rooster-lms' ), number_format_i18n( $count ) )
			/* translators: 1: number of pages or posts, 2: their titles. */
			: sprintf( _n( 'used in %1$s page or post (%2$s)', 'used in %1$s pages or posts (%2$s)', $count, 'rooster-lms' ), number_format_i18n( $count ), $list );
		return self::line( $label, $count );
	}

	public static function block_needles( string $attr, int $id ): array {
		$key = '"' . $attr . '":';
		return array( $key . $id . ',', $key . $id . '}', $key . '"' . $id . '"' );
	}

	public static function shortcode_needles( string $attr, int $id ): array {
		return array( $attr . '="' . $id . '"', $attr . "='" . $id . "'", $attr . '=' . $id . ' ', $attr . '=' . $id . ']', $attr . '=' . $id . '/' );
	}

	public static function shortcode_regexp( string $tag, string $attr, int $id ): string {
		return '\\[' . self::word( $tag ) . '([[:space:]][^]]*)?[[:space:]]' . self::word( $attr ) . '[[:space:]]*=[[:space:]]*("|\')?[[:space:]]*[+-]?0*' . $id . '([^0-9]|$)';
	}

	public static function block_regexp( string $block, string $attr, int $id ): string {
		return 'wp:rooster-lms/' . self::word( $block ) . '[[:space:]][^>]*"' . self::word( $attr ) . '"[[:space:]]*:[[:space:]]*"?0*' . $id . '([^0-9]|$)';
	}

	private static function word( string $name ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $name );
	}

	public static function widget( string $block, array $needles, string $regexp = '' ): array {
		return array(
			'type'    => '*' === $block ? 'rooster-lms-*' : ( 1 === preg_match( '/^[a-z0-9-]+$/', $block ) ? 'rooster-lms-' . $block : '' ),
			'needles' => self::needles( $needles ),
			'regexp'  => $regexp,
		);
	}

	private static function needles( array $needles ): array {
		$out = array();
		foreach ( $needles as $needle ) {
			if ( is_scalar( $needle ) && '' !== (string) $needle && ! in_array( (string) $needle, $out, true ) ) {
				$out[] = (string) $needle;
			}
		}
		return array_slice( $out, 0, self::NEEDLES_MAX );
	}

	public static function deleted( string $kind, int $id ): void {
		$kind = sanitize_key( $kind );
		if ( $id <= 0 || '' === $kind ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'object_id' ) );
		}
		Transaction::run(
			static function () use ( $kind, $id ): void {
			foreach ( self::text_objects( $kind ) as $type ) {
					Services::strings()->delete_objects( $type, array( $id ) );
				}
				foreach ( self::import_objects( $kind ) as $type ) {
					do {
						$gone = Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d LIMIT %d', Db::table( 'import_map' ), $type->value, $id, self::BATCH );
					} while ( $gone >= self::BATCH );
				}
				if ( self::ORG_UNIT === $kind ) {
					Db::query( 'DELETE FROM %i WHERE unit_id = %d', Db::table( 'org_unit_settings' ), $id );
				}
				\RoosterLMS\Persons\Impact::deleted( $kind, $id );
				Transaction::after_commit(
					static function () use ( $kind, $id ): void {
						do_action( 'rooster_lms_object_deleted', $kind, $id );
					}
				);
			}
		);
	}

	public static function questions_deleted( array $question_ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $question_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return;
		}
		Transaction::after_commit(
			static function () use ( $ids ): void {
				foreach ( $ids as $id ) {
					do_action( 'rooster_lms_object_deleted', self::QUESTION, $id );
				}
			}
		);
	}

	public static function text_objects( string $kind ): array {
		return match ( $kind ) {
			self::ORG => array( TextObject::ORG ),
			self::ORG_UNIT => array( TextObject::LOCATION ),
			self::JOB_ROLE => array( TextObject::JOB_ROLE ),
			self::AUDIENCE => array( TextObject::AUDIENCE ),
			self::ACCESS_TEMPLATE => array( TextObject::TEMPLATE ),
			self::PLAN => array( TextObject::PLAN ),
			self::VENUE => array( TextObject::VENUE ),
			self::LIVE_SESSION => array( TextObject::LIVE_SESSION ),
			self::REGISTRATION_FORM => array( TextObject::REGISTRATION_FORM ),
			self::MESSAGE_TEMPLATE => array( TextObject::MESSAGE ),
			self::PERSON => array( TextObject::PERSON ),
			self::PERSON_GROUP => array( TextObject::PERSON_GROUP ),
			self::PERSON_ROLE => array( TextObject::PERSON_ROLE ),
			self::PERSON_TAG => array( TextObject::PERSON_TAG ),
			self::PERSON_GROUP_TYPE => array( TextObject::PERSON_GROUP_TYPE ),
			default => array(),
		};
	}

	public static function import_objects( string $kind ): array {
		return match ( $kind ) {
			self::ORG => array(),
			self::ORG_UNIT => array( ImportObject::LOCATION, ImportObject::ORG_UNIT ),
			self::JOB_ROLE => array( ImportObject::JOB_ROLE ),
			self::AUDIENCE => array( ImportObject::AUDIENCE ),
			self::ACCESS_TEMPLATE => array( ImportObject::TEMPLATE ),
			self::VENUE => array( ImportObject::VENUE ),
			self::LIVE_SESSION => array( ImportObject::LIVE_SESSION ),
			self::COHORT => array( ImportObject::COHORT ),
			self::OFFERING => array( ImportObject::OFFERING ),
			self::PERSON => array(),
			self::PERSON_GROUP => array( ImportObject::PERSON_GROUP ),
			self::PERSON_GROUP_TYPE => array( ImportObject::PERSON_GROUP_TYPE ),
			default => array(),
		};
	}

	private static function normalize( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || ! is_string( $line['label'] ?? null ) || '' === $line['label'] || ! is_numeric( $line['count'] ?? null ) || (int) $line['count'] <= 0 ) {
				continue;
			}
			$out[] = self::line( (string) $line['label'], (int) $line['count'] );
		}
		return $out;
	}
}
