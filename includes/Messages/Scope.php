<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Scope {

	private static array $categories = array();

	public static function reset(): void {
		self::$categories = array();
	}

	public static function covers( Template $t, int $course_id, int $unit_id ): bool {
		return match ( $t->scope_type ) {
			ScopeType::SITE => true,
			ScopeType::COURSE => $course_id > 0 && in_array( $course_id, $t->scope_ids, true ),
			ScopeType::LESSON => $unit_id > 0 && in_array( $unit_id, $t->scope_ids, true ),
			ScopeType::CATEGORY => $course_id > 0 && array() !== array_intersect( $t->scope_ids, self::categories( $course_id ) ),
		};
	}

	public static function categories( int $course_id ): array {
		if ( ! isset( self::$categories[ $course_id ] ) ) {
			self::$categories[ $course_id ] = array_map(
				'intval',
				Db::col(

						'SELECT DISTINCT p.ancestor_id FROM %i o JOIN %i p ON p.descendant_id = o.category_id WHERE o.object_type = %d AND o.object_id = %d /* outside-tx */',
						Db::table( 'category_objects' ),
						Db::table( 'category_paths' ),
						ObjectType::COURSE->value,
						$course_id

				)
			);
		}
		return self::$categories[ $course_id ];
	}

	public static function applicable( string $trigger, ?Side $side, int $course_id, int $unit_id, ?bool $timed = null ): array {
		$out = array();
		foreach ( TemplateRepository::all() as $t ) {
			if ( ! $t->is_default() || $t->msg_key !== $trigger || ( null !== $side && $t->side !== $side ) ) {
				continue;
			}
			$effective = self::effective( $t, $course_id, $unit_id );
			if ( null !== $effective && $effective->enabled && ! self::replaced( $t, $course_id, $unit_id ) ) {
				$out[] = $effective;
			}
		}
		foreach ( TemplateRepository::all() as $t ) {
			if ( ! $t->is_custom() || $t->is_override() || $t->trigger_key !== $trigger || ( null !== $side && $t->side !== $side ) || ! $t->enabled || ! self::covers( $t, $course_id, $unit_id ) ) {
				continue;
			}
			$effective = self::effective( $t, $course_id, $unit_id );
			if ( null !== $effective && $effective->enabled ) {
				$out[] = $effective;
			}
		}
		if ( null !== $timed ) {
			$out = array_values( array_filter( $out, static fn( Template $t ): bool => $t->is_timed() === $timed ) );
		}
		return $out;
	}

	public static function reminders( int $course_id, int $unit_id ): array {
		$out  = array();
		$rows = TemplateRepository::all();
		foreach ( array(
			'live_reminder_24h' => 1440,
			'live_reminder_1h'  => 60,
		) as $key => $minutes ) {
			if ( null === TemplateRepository::default_row( $key, Side::LEARNER ) ) {
				$rows[] = new Template( 0, $key, Side::LEARNER, 1, '', 0, true, '', '', '', Template::HTML, '', Timing::BEFORE, $minutes, '', 0, ScopeType::SITE, array(), false, 0, 0, 0, '' );
			}
		}
		foreach ( $rows as $t ) {
			if ( $t->is_override() || ! $t->on_live_lesson() || ! self::covers( $t, $course_id, $unit_id ) ) {
				continue;
			}
			if ( $t->is_default() && self::replaced( $t, $course_id, $unit_id ) ) {
				continue;
			}
			$effective = self::effective( $t, $course_id, $unit_id );
			if ( null !== $effective && $effective->enabled ) {
				$out[] = $effective;
			}
		}
		return $out;
	}

	public static function effective( Template $t, int $course_id, int $unit_id ): ?Template {
		if ( $t->id <= 0 ) {
			return $t;
		}
		$best = null;
		foreach ( TemplateRepository::overrides_of( $t->id ) as $o ) {
			if ( self::covers( $o, $course_id, $unit_id ) && ( null === $best || $o->scope_type->rank() > $best->scope_type->rank() ) ) {
				$best = $o;
			}
		}
		return $best ?? $t;
	}

	public const REPLACES = array(
		'live_changed'   => 'live_changed',
		'live_cancelled' => 'live_cancelled',
		'live_recorded'  => 'recording_available',
	);

	public static function replaced( Template $t, int $course_id, int $unit_id ): bool {
		foreach ( TemplateRepository::all() as $c ) {
			if ( ! $c->is_custom() || ! $c->only_this || ! $c->enabled || $c->side !== $t->side || ! self::covers( $c, $course_id, $unit_id ) ) {
				continue;
			}
			if ( $c->is_timed() ? ( $c->on_live_lesson() && $t->on_live_lesson() ) : ( self::REPLACES[ $c->trigger_key ] ?? '' ) === $t->msg_key ) {
				return true;
			}
		}
		return false;
	}

	public static function default_replaced( string $key, int $course_id, int $unit_id ): bool {
		$t = TemplateRepository::default_row( $key, Side::LEARNER );
		if ( null === $t ) {
			return false;
		}
		if ( self::replaced( $t, $course_id, $unit_id ) ) {
			return true;
		}
		$effective = self::effective( $t, $course_id, $unit_id );
		return $effective->id !== $t->id;
	}

	public static function of_scope( ScopeType $type, int $id, int $course_id = 0 ): array {
		$course = ScopeType::COURSE === $type ? $id : $course_id;
		$unit   = ScopeType::LESSON === $type ? $id : 0;
		$out    = array(
			'inherited' => array(),
			'own'       => array(),
		);
		foreach ( TemplateRepository::all() as $t ) {
			if ( $t->is_override() || ! $t->on_live_lesson() ) {
				continue;
			}
			$own = $t->scope_type === $type && array( $id ) === $t->scope_ids;
			if ( $own ) {
				$out['own'][] = $t;
				continue;
			}
			if ( ! self::covers( $t, $course, $unit ) ) {
				continue;
			}
			$override = null;
			foreach ( TemplateRepository::overrides_of( $t->id ) as $o ) {
				if ( $o->scope_type === $type && array( $id ) === $o->scope_ids ) {
					$override = $o;
				}
			}
			$out['inherited'][] = array(
				'row'      => $t,
				'override' => $override,
			);
		}
		return $out;
	}
}
