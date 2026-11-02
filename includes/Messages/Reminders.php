<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Reminders {

	public const MAX_OWN = 10;

	public static function course_of( ScopeType $type, int $id ): int {
		if ( ScopeType::COURSE === $type ) {
			return $id;
		}
		foreach ( Services::live_session_repo()->for_unit( $id ) as $s ) {
			if ( $s->course_id > 0 ) {
				return $s->course_id;
			}
		}
		return 0;
	}

	public static function state( ScopeType $type, int $id ): array {
		$course = self::course_of( $type, $id );
		$rows   = Scope::of_scope( $type, $id, $course );
		$out    = array(
			'scope'     => $type->slug(),
			'id'        => $id,
			'course_id' => $course,
			'inherited' => array(),
			'own'       => array(),
		);
		foreach ( $rows['inherited'] as $pair ) {
			$t                  = $pair['row'];
			$o                  = $pair['override'];
			$out['inherited'][] = array(
				'id'          => $t->id,
				'name'        => '' !== $t->custom_name ? $t->custom_name : Catalog::label( $t->msg_key, $t->side ),
				'side'        => $t->side->slug(),
				'timing'      => $t->timing->slug(),
				'offset_min'  => $t->offset_min,
				'at_time'     => $t->at_time,
				'enabled'     => null === $o ? $t->enabled : $o->enabled,
				'site_on'     => $t->enabled,
				'override_id' => null === $o ? 0 : $o->id,
				'scope'       => $t->scope_type->slug(),
			);
		}
		foreach ( $rows['own'] as $t ) {
			$full         = TemplateRepository::full( $t->id ) ?? $t;
			$out['own'][] = array(
				'id'           => $t->id,
				'name'         => $t->custom_name,
				'side'         => $t->side->slug(),
				'timing'       => $t->timing->slug(),
				'offset_min'   => $t->offset_min,
				'at_time'      => $t->at_time,
				'min_lead_min' => $t->min_lead_min,
				'enabled'      => $t->enabled,
				'only_this'    => $t->only_this,
				'staff_roles'  => StaffRoles::slugs( $t->staff_roles ),
				'subject'      => $full->subject,
				'body'         => $full->body,
			);
		}
		return $out;
	}

	public static function save( ScopeType $type, int $id, array $input, Actor $actor ): array {
		TemplateService::authorize_scope( $actor, $type, $id );
		$service = new TemplateService();
		$state   = Scope::of_scope( $type, $id, self::course_of( $type, $id ) );
		$byid    = array();
		foreach ( $state['inherited'] as $pair ) {
			$byid[ $pair['row']->id ] = $pair;
		}
		foreach ( (array) ( $input['inherited'] ?? array() ) as $want ) {
			$tid = (int) ( is_array( $want ) ? ( $want['id'] ?? 0 ) : 0 );
			if ( ! isset( $byid[ $tid ] ) ) {
				continue;
			}
			$on       = ! empty( $want['enabled'] );
			$base     = $byid[ $tid ]['row'];
			$override = $byid[ $tid ]['override'];
			if ( $on === $base->enabled ) {
				if ( null !== $override ) {
					$service->delete( $override->id, $actor );
				}
				continue;
			}
			if ( null === $override ) {
				$service->create(
					array(
						'parent_id'   => $base->id,
						'scope_type'  => $type->slug(),
						'scope_ids'   => array( $id ),
						'scope_owner' => true,
						'enabled'     => $on,
						'sort'        => $base->sort,
					),
					$actor
				);
			} elseif ( $override->enabled !== $on ) {
				$service->update( $override->id, array( 'enabled' => $on ), $actor );
			}
		}
		$keep = array();
		$own  = array_slice( array_values( array_filter( (array) ( $input['own'] ?? array() ), 'is_array' ) ), 0, self::MAX_OWN );
		$mine = array();
		foreach ( $state['own'] as $t ) {
			$mine[ $t->id ] = $t;
		}
		foreach ( $own as $row ) {
			$side = Side::from_slug( (string) ( $row['side'] ?? 'learner' ) ) ?? Side::LEARNER;
			$data = array(
				'msg_key'      => Template::CUSTOM,
				'trigger_key'  => Template::LIVE_LESSON,
				'side'         => $side->slug(),
				'timing'       => (string) ( $row['timing'] ?? 'before' ),
				'offset_min'   => (int) ( $row['offset_min'] ?? 60 ),
				'at_time'      => (string) ( $row['at_time'] ?? '' ),
				'min_lead_min' => (int) ( $row['min_lead_min'] ?? 0 ),
				'enabled'      => ! array_key_exists( 'enabled', $row ) || ! empty( $row['enabled'] ),
				'only_this'    => ! empty( $row['only_this'] ),
				'staff_roles'  => Side::STAFF === $side ? (array) ( $row['staff_roles'] ?? array( 'trainers' ) ) : array(),
				'scope_type'   => $type->slug(),
				'scope_ids'    => array( $id ),
				'scope_owner'  => true,
			);
			$text = Catalog::reminder_text( $side );
			$name = trim( (string) ( $row['name'] ?? '' ) );

			$data['custom_name'] = '' !== $name ? $name : self::name( $data['timing'], $data['offset_min'], $data['at_time'], $side );
			$data['subject']     = '' !== trim( (string) ( $row['subject'] ?? '' ) ) ? (string) $row['subject'] : $text['subject'];
			$data['body']        = '' !== trim( (string) ( $row['body'] ?? '' ) ) ? (string) $row['body'] : $text['body'];
			$rid                 = (int) ( $row['id'] ?? 0 );
			if ( $rid > 0 && isset( $mine[ $rid ] ) ) {
				$service->update( $rid, array_diff_key( $data, array_flip( array( 'msg_key', 'scope_owner' ) ) ), $actor );
				$keep[] = $rid;
			} elseif ( $rid > 0 ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			} else {
				$keep[] = $service->create( $data, $actor )->id;
			}
		}
		foreach ( array_keys( $mine ) as $rid ) {
			if ( array_key_exists( 'own', $input ) && ! in_array( $rid, $keep, true ) ) {
				$service->delete( $rid, $actor );
			}
		}
		return self::state( $type, $id );
	}

	public static function name( string $timing, int $offset_min, string $at_time, Side $side ): string {
		$abs = abs( $offset_min );
		if ( 'at_time' === $timing ) {
			$days = intdiv( $abs, 1440 );
			$text = 0 === $days
				/* translators: %s: time of day. */
				? sprintf( __( 'On the day at %s', 'rooster-lms' ), $at_time )
				: sprintf(
					/* translators: 1: number of days, 2: time of day. */
					$offset_min < 0 ? _n( '%1$s day before at %2$s', '%1$s days before at %2$s', $days, 'rooster-lms' ) : _n( '%1$s day after at %2$s', '%1$s days after at %2$s', $days, 'rooster-lms' ),
					number_format_i18n( $days ),
					$at_time
				);
		} else {
			if ( 0 === $abs % 1440 && $abs > 0 ) {
				/* translators: %s: number of days. */
				$span = sprintf( _n( '%s day', '%s days', intdiv( $abs, 1440 ), 'rooster-lms' ), number_format_i18n( intdiv( $abs, 1440 ) ) );
			} elseif ( 0 === $abs % 60 && $abs > 0 ) {
				/* translators: %s: number of hours. */
				$span = sprintf( _n( '%s hour', '%s hours', intdiv( $abs, 60 ), 'rooster-lms' ), number_format_i18n( intdiv( $abs, 60 ) ) );
			} else {
				/* translators: %s: number of minutes. */
				$span = sprintf( _n( '%s minute', '%s minutes', $abs, 'rooster-lms' ), number_format_i18n( $abs ) );
			}
			/* translators: %s: a span of time, e.g. "2 hours". */
			$text = sprintf( 'after' === $timing ? __( '%s after the lesson starts', 'rooster-lms' ) : __( '%s before', 'rooster-lms' ), $span );
		}
		/* translators: %s: when a reminder goes, e.g. "2 hours before". */
		return mb_substr( Side::STAFF === $side ? sprintf( __( 'Staff reminder: %s', 'rooster-lms' ), $text ) : sprintf( __( 'Reminder: %s', 'rooster-lms' ), $text ), 0, 190 );
	}
}
