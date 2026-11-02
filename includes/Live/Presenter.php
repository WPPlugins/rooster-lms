<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Presenter {

	public static function session( Session $s, string $title, ?Occurrence $next, \DateTimeImmutable $now, bool $editor, bool $joiner, array $org_ids = array() ): array {
		$rule = null;
		try {
			$rule = Rrule::parse( $s->rrule );
		} catch ( RruleError $e ) {
			unset( $e );
		}
		$out = array(
			'id'              => $s->id,
			'title'           => $title,
			'placement'       => $s->placement->slug(),
			'unit_id'         => $s->unit_id,
			'course_id'       => $s->course_id,
			'provider'        => $s->provider->slug(),
			'state'           => $s->state->slug(),
			'timezone'        => $s->timezone,
			'scheduled'       => $s->is_scheduled(),
			'starts_local'    => $s->starts_local,
			'starts_at'       => self::iso( $s->starts_at ),
			'ends_at'         => self::iso( $s->ends_at ),
			'duration_min'    => $s->duration_min,
			'rrule'           => $s->rrule,
			'recurrence'      => null === $rule ? null : $rule->to_array(),
			'recurrence_text' => Recurrence::summary( $s->rrule, $s->timezone ),
			'join_before_min' => $s->join_before_min,
			'certificate_tpl'     => $s->certificate_tpl_id,
			'certificate_rule'    => $s->certificate_rule->slug(),
			'certificate_min_pct' => $s->certificate_min_pct,
			'next'            => null === $next ? null : self::occurrence( $next, $s, $now ),
			'can_edit'        => $editor,
			'can_join'        => $joiner || $editor,
			'links'           => array(
				'join' => $joiner || $editor ? JoinRoute::url( $s ) : '',
				'ics'  => $joiner || $editor ? self::ics_url( $s ) : '',
				'page' => JoinRoute::context_url( $s ),
			),
		);
		if ( $editor || ( $joiner && self::joinable( $s, $next, $now ) ) ) {
			$out['password'] = $s->password;
		}
		if ( $editor ) {
			$out['join_url']     = $s->join_url;
			$out['provider_ref'] = $s->provider_ref;
			$out['has_host_url'] = '' !== $s->host_url_sealed;
			$out['org_ids']      = $org_ids;
			$out['orgs_only']    = $s->orgs_only;
			$out['options']      = (object) $s->options;
		}
		return $out;
	}

	public static function occurrence( Occurrence $o, Session $s, \DateTimeImmutable $now ): array {
		$start = $o->start()->getTimestamp();
		return array(
			'id'        => $o->id,
			'starts_at' => self::iso( $o->starts_at ),
			'ends_at'   => self::iso( $o->ends_at ),
			'start_ms'  => $start * 1000,
			'open_ms'   => ( $start - max( 0, $s->join_before_min ) * 60 ) * 1000,
			'end_ms'    => $o->end()->getTimestamp() * 1000,
			'local'     => Schedule::is_zone( $s->timezone ) ? Schedule::local_of_utc( $o->start(), $s->timezone ) : null,
			'state'     => $o->is_cancelled() ? 'cancelled' : $o->live_state( $s->join_before_min, $now )->slug(),
		);
	}

	private static function joinable( Session $s, ?Occurrence $o, \DateTimeImmutable $now ): bool {
		return null !== $o && SessionState::CANCELLED !== $s->state && ! $o->is_cancelled()
			&& $o->live_state( $s->join_before_min, $now )->can_join();
	}

	public static function ics_url( Session $s, int $occurrence_id = 0 ): string {
		return IcsRoute::url( $s, $occurrence_id );
	}

	public static function iso( ?string $utc ): ?string {
		return null === $utc || '' === $utc ? null : str_replace( ' ', 'T', substr( $utc, 0, 19 ) ) . 'Z';
	}
}
