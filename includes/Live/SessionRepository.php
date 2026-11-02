<?php

namespace RoosterLMS\Live;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class SessionRepository {

	public const MAX_DURATION_MIN = 1440;

	public const VIEWS = array( 'upcoming', 'running', 'past', 'unscheduled' );

	public const ADMIN_VIEWS = array( 'upcoming', 'running', 'past', 'unscheduled', 'trash' );

	private array $memo = array();

	private array $orgs = array();

	private array $titles = array();

	private array $texts = array();

	public function get( int $id ): ?Session {
		if ( $id <= 0 ) {
			return null;
		}
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->memo ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->memo[ $id ] = null;
			}
			$this->prime(
				Db::rows(

						'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
						array_merge( array( Db::table( 'live_sessions' ) ), $miss )

				)
			);
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->memo[ $id ] ) {
				$out[ $id ] = $this->memo[ $id ];
			}
		}
		return $out;
	}

	public function for_unit( int $unit_id ): array {
		return $this->for_units( array( $unit_id ) )[ $unit_id ] ?? array();
	}

	public function for_units( array $unit_ids ): array {
		$unit_ids = CourseRepository::ids( $unit_ids );
		if ( array() === $unit_ids ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') AND state <> %d ORDER BY unit_id, starts_at IS NULL, starts_at, id',
				array_merge( array( Db::table( 'live_sessions' ) ), $unit_ids, array( SessionState::TRASHED->value ) )

		);
		$out  = array();
		foreach ( $this->prime( $rows ) as $session ) {
			$out[ $session->unit_id ][] = $session;
		}
		return $out;
	}

	public function for_course( int $course_id ): array {
		if ( $course_id <= 0 ) {
			return array();
		}
		return $this->prime(
			Db::rows(

					'SELECT * FROM %i WHERE course_id = %d AND state IN (%d, %d) ORDER BY starts_at IS NULL, starts_at, id',
					Db::table( 'live_sessions' ),
					$course_id,
					SessionState::ACTIVE->value,
					SessionState::CANCELLED->value

			)
		);
	}

	public function course_ended( int $course_id, \DateTimeImmutable $now ): bool {
		if ( $course_id <= 0 ) {
			return false;
		}
		$row = Db::row(

				'SELECT COUNT(*) AS sessions, COALESCE(SUM(s.starts_at IS NULL OR EXISTS (SELECT 1 FROM %i o WHERE o.session_id = s.id AND o.state = %d AND o.ends_at > %s)), 0) AS ahead FROM %i s WHERE s.course_id = %d AND s.state = %d',
				Db::table( 'live_occurrences' ),
				Occurrence::SCHEDULED,
				self::utc( $now ),
				Db::table( 'live_sessions' ),
				$course_id,
				SessionState::ACTIVE->value

		);
		return null !== $row && (int) $row['sessions'] > 0 && 0 === (int) $row['ahead'];
	}

	public function by_eroom_post( int $post_id ): ?Session {
		if ( $post_id <= 0 ) {
			return null;
		}
		$rows = $this->prime( Db::rows( 'SELECT * FROM %i WHERE eroom_post_id = %d', Db::table( 'live_sessions' ), $post_id ) );
		return $rows[0] ?? null;
	}

	public function occurrences( int $session_id, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = Schedule::MAX_OCCURRENCES ): array {
		$limit = min( max( 0, $limit ), Schedule::MAX_OCCURRENCES );
		if ( $session_id <= 0 || $limit <= 0 || $to <= $from ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE session_id = %d AND ends_at > %s AND starts_at < %s ORDER BY starts_at LIMIT %d',
				Db::table( 'live_occurrences' ),
				$session_id,
				self::utc( $from ),
				self::utc( $to ),
				$limit

		);
		return array_map( array( Occurrence::class, 'from_row' ), $rows );
	}

	public function occurrence( int $occurrence_id ): ?Occurrence {
		if ( $occurrence_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'live_occurrences' ), $occurrence_id );
		return null === $row ? null : Occurrence::from_row( $row );
	}

	public function next_occurrences( array $session_ids, \DateTimeImmutable $now ): array {
		$session_ids = CourseRepository::ids( $session_ids );
		if ( array() === $session_ids ) {
			return array();
		}
		$table = Db::table( 'live_occurrences' );
		$rows  = Db::rows(

				'SELECT o.* FROM %i o JOIN (SELECT session_id, MIN(starts_at) AS first_start FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $session_ids ), '%d' ) ) . ') AND state = %d AND ends_at > %s GROUP BY session_id) f ON f.session_id = o.session_id AND f.first_start = o.starts_at',
				array_merge( array( $table, $table ), $session_ids, array( Occurrence::SCHEDULED, self::utc( $now ) ) )

		);
		$out   = array();
		foreach ( $rows as $row ) {
			$o                     = Occurrence::from_row( $row );
			$out[ $o->session_id ] = $o;
		}
		return $out;
	}

	public function last_occurrences( array $session_ids, \DateTimeImmutable $now ): array {
		$session_ids = CourseRepository::ids( $session_ids );
		if ( array() === $session_ids ) {
			return array();
		}
		$table = Db::table( 'live_occurrences' );
		$rows  = Db::rows(

				'SELECT o.* FROM %i o JOIN (SELECT session_id, MAX(starts_at) AS last_start FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $session_ids ), '%d' ) ) . ') AND starts_at < %s GROUP BY session_id) f ON f.session_id = o.session_id AND f.last_start = o.starts_at',
				array_merge( array( $table, $table ), $session_ids, array( self::utc( $now ) ) )

		);
		$out   = array();
		foreach ( $rows as $row ) {
			$o                     = Occurrence::from_row( $row );
			$out[ $o->session_id ] = $o;
		}
		return $out;
	}

	public function upcoming_for_user( int $user_id, int $limit, \DateTimeImmutable $now, int $course_id = 0, int $org_id = 0 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$limit = max( 1, min( 100, $limit ) );
		global $wpdb;
		$where = Services::live_visibility()->sql_for_user( $user_id, 's' );
		if ( $course_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND s.course_id = %d', $course_id ) );
		}
		if ( $org_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND ' )->add( self::org_members_may_join( $org_id ) ) );
		}
		$now_utc = self::utc( $now );
		$rows    = Db::rows(
			SqlPart::of(
				'SELECT s.*, o.id AS o_id, o.starts_at AS o_starts_at, o.ends_at AS o_ends_at, o.provider_ref AS o_provider_ref, o.state AS o_state
				FROM %i o JOIN %i s ON s.id = o.session_id
				WHERE o.state = %d AND o.starts_at >= %s AND o.ends_at > %s AND s.state = %d AND ',
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				Occurrence::SCHEDULED,
				gmdate( 'Y-m-d H:i:s', $now->getTimestamp() - self::MAX_DURATION_MIN * 60 ),
				$now_utc,
				SessionState::ACTIVE->value
			)->add( $where )->add( SqlPart::of( ' ORDER BY o.starts_at, o.id LIMIT %d', $limit ) )
		);
		$out     = array();
		foreach ( $rows as $row ) {
			$session = $this->prime( array( $row ) )[0];
			$out[]   = new Upcoming(
				$session,
				new Occurrence( (int) $row['o_id'], $session->id, (string) $row['o_starts_at'], (string) $row['o_ends_at'], (string) $row['o_provider_ref'], (int) $row['o_state'] )
			);
		}
		return $out;
	}

	public function next_for_user( int $user_id, \DateTimeImmutable $now, int $course_id = 0 ): ?Upcoming {
		return $this->upcoming_for_user( $user_id, 1, $now, $course_id )[0] ?? null;
	}

	public function list_for_admin( int $user_id, array $filters, \DateTimeImmutable $now, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$view  = in_array( $filters['view'] ?? '', self::ADMIN_VIEWS, true ) ? (string) $filters['view'] : 'upcoming';
		$now_s = self::utc( $now );
		$occ   = Db::table( 'live_occurrences' );
		$where = Services::live_visibility()->sql_for_editor( $user_id, 's' )->add( 'trash' === $view ? SqlPart::of( ' AND s.state = %d', SessionState::TRASHED->value ) : SqlPart::of( ' AND s.state <> %d', SessionState::TRASHED->value ) );
		$key = SqlPart::of( '' );
		switch ( $view ) {
			case 'trash':
				$order = 's.updated_at DESC, s.id DESC';
				break;
			case 'unscheduled':
				$where = $where->add( ' AND s.starts_at IS NULL' );
				$order  = 's.id DESC';
				break;
			case 'running':
				$where = $where->add( SqlPart::of( ' AND s.state = %d', SessionState::ACTIVE->value ) );
				$key    = SqlPart::of( '(SELECT MIN(o.starts_at) FROM %i o WHERE o.session_id = s.id AND o.state = %d AND o.starts_at <= %s AND o.ends_at > %s)', $occ, Occurrence::SCHEDULED, $now_s, $now_s );
				$order  = 'rl_key ASC, s.id ASC';
				break;
			case 'past':
				$where = $where->add( SqlPart::of( ' AND s.starts_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.session_id = s.id AND o.ends_at > %s)', $occ, $now_s ) );
				$key    = SqlPart::of( '(SELECT MAX(o.starts_at) FROM %i o WHERE o.session_id = s.id)', $occ );
				$order  = 'rl_key DESC, s.id DESC';
				break;
			default:
				$key   = SqlPart::of( '(SELECT MIN(o.starts_at) FROM %i o WHERE o.session_id = s.id AND o.starts_at > %s)', $occ, $now_s );
				$order = 'rl_key ASC, s.id ASC';
				break;
		}
		$sorts = array(
			'when'       => 's.starts_at IS NULL, s.starts_at',
			'duration'   => 's.duration_min',
			'recurrence' => "s.rrule = '', s.rrule",
			'provider'   => 's.provider',
			'placement'  => 's.placement',
		);
		if ( isset( $sorts[ (string) ( $filters['orderby'] ?? '' ) ] ) ) {
			$sort_dir = 'desc' === (string) ( $filters['order'] ?? '' ) ? 'DESC' : 'ASC';
			$order    = $sorts[ (string) $filters['orderby'] ] . ' ' . $sort_dir . ', s.id ' . $sort_dir;
		}
		$provider = ProviderKey::from_slug( (string) ( $filters['provider'] ?? '' ) );
		if ( null !== $provider ) {
			$where = $where->add( SqlPart::of( ' AND s.provider = %d', $provider->value ) );
		}
		$course = (int) ( $filters['course'] ?? 0 );
		if ( $course > 0 ) {
			$where = $where->add( SqlPart::of( ' AND s.course_id = %d', $course ) );
		}
		$org = (int) ( $filters['org'] ?? 0 );
		if ( $org > 0 ) {
			$where = $where->add( SqlPart::of( ' AND EXISTS (SELECT 1 FROM %i so WHERE so.session_id = s.id AND so.org_id = %d)', Db::table( 'live_session_orgs' ), $org ) );
		}
		$state = (string) ( $filters['state'] ?? '' );
		if ( 'cancelled' === $state ) {
			$where = $where->add( SqlPart::of( ' AND s.state = %d', SessionState::CANCELLED->value ) );
		} elseif ( 'active' === $state ) {
			$where = $where->add( SqlPart::of( ' AND s.state = %d', SessionState::ACTIVE->value ) );
		}
		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where = $where->add( SqlPart::of(
				' AND ( EXISTS (SELECT 1 FROM %i t WHERE t.object_type = %d AND t.object_id = s.id AND t.field = %s AND t.value LIKE %s) OR ( s.placement = %d AND EXISTS (SELECT 1 FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND op.object_id = s.unit_id AND p.post_title LIKE %s) ) )',
				Db::table( 'translations' ),
				TextObject::LIVE_SESSION->value,
				'title',
				$like,
				Placement::LESSON->value,
				Db::table( 'object_posts' ),
				$wpdb->posts,
				ObjectType::UNIT->value,
				$like
			) );
		}
		$inner = SqlPart::of( 'FROM %i s WHERE ', Db::table( 'live_sessions' ) )->add( $where );
		if ( ! $key->is_empty() ) {
			$inner = $inner->add( SqlPart::of( ' AND ' )->add( $key )->add( ' IS NOT NULL' ) );
		}
		$select = SqlPart::of( 'SELECT s.*' )->add( ! $key->is_empty() ? SqlPart::of( ', ' )->add( $key )->add( ' AS rl_key ' ) : SqlPart::of( ' ' ) );
		$limit  = max( 1, min( 500, $limit ) );
		$rows   = Db::rows( $select->add( $inner )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $limit, max( 0, $offset ) ) ) );
		if ( 0 === $offset && count( $rows ) < $limit ) {
			$total = count( $rows );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $inner ) );
		}
		return array(
			'rows'  => $this->prime( $rows ),
			'total' => $total,
		);
	}

	public function trash_count( int $user_id ): int {
		global $wpdb;
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i s WHERE ', Db::table( 'live_sessions' ) )->add( Services::live_visibility()->sql_for_editor( $user_id, 's' ) )->add( SqlPart::of( ' AND s.state = %d', SessionState::TRASHED->value ) ) );
	}

	public function org_ids( int $session_id ): array {
		return $this->org_ids_many( array( $session_id ) )[ $session_id ] ?? array();
	}

	public function org_ids_many( array $session_ids ): array {
		$session_ids = CourseRepository::ids( $session_ids );
		$miss        = array_values( array_filter( $session_ids, fn( int $id ): bool => ! array_key_exists( $id, $this->orgs ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->orgs[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT session_id, org_id FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') ORDER BY session_id, org_id',
					array_merge( array( Db::table( 'live_session_orgs' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->orgs[ (int) $row['session_id'] ][] = (int) $row['org_id'];
			}
		}
		$out = array();
		foreach ( $session_ids as $id ) {
			if ( array() !== $this->orgs[ $id ] ) {
				$out[ $id ] = $this->orgs[ $id ];
			}
		}
		return $out;
	}

	public function titles( array $sessions, string $lang = '' ): array {
		$lang    = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$default = Language::normalize( Providers::current()->default_language() );
		$own     = array();
		$units   = array();
		foreach ( $sessions as $s ) {
			if ( ! $s instanceof Session || isset( $this->titles[ $lang . ':' . $s->id ] ) ) {
				continue;
			}
			if ( Placement::LESSON === $s->placement && $s->unit_id > 0 ) {
				$units[ $s->unit_id ][] = $s->id;
			} else {
				$own[] = $s->id;
			}
		}
		if ( array() !== $own || array() !== $units ) {
			$this->load_titles( $own, $units, $lang, $default );
		}
		$out = array();
		foreach ( $sessions as $s ) {
			if ( $s instanceof Session ) {
				$out[ $s->id ] = $this->titles[ $lang . ':' . $s->id ] ?? self::fallback_title();
			}
		}
		return $out;
	}

	public function title( Session $s, string $lang = '' ): string {
		return $this->titles( array( $s ), $lang )[ $s->id ] ?? self::fallback_title();
	}

	public static function fallback_title(): string {
		return __( 'Live session', 'rooster-lms' );
	}

	public function forget(): void {
		$this->memo   = array();
		$this->orgs   = array();
		$this->titles = array();
		$this->texts  = array();
	}

	public function search_texts( array $sessions ): array {
		$this->titles( $sessions );
		$out = array();
		foreach ( $sessions as $s ) {
			if ( $s instanceof Session ) {
				$out[ $s->id ] = $this->texts[ $s->id ] ?? array();
			}
		}
		return $out;
	}

	public function prime( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$session                    = Session::from_row( $row );
			$this->memo[ $session->id ] = $session;
			$out[]                      = $session;
		}
		return $out;
	}

	private function load_titles( array $own, array $units, string $lang, string $fallback ): void {
		global $wpdb;
		$parts = array();
		if ( array() !== $own ) {
			$parts[] = SqlPart::of(
				"(SELECT 's' AS k, object_id AS id, lang, value FROM %i WHERE object_type = %d AND field = %s AND object_id IN (" . implode( ',', array_fill( 0, count( $own ), '%d' ) ) . '))',
				array_merge( array( Db::table( 'translations' ), TextObject::LIVE_SESSION->value, 'title' ), $own )
			);
		}
		if ( array() !== $units ) {
			$ids     = array_keys( $units );
			$parts[] = SqlPart::of(
				"(SELECT 'u' AS k, op.object_id AS id, op.lang, p.post_title AS value FROM %i op JOIN %i p ON p.ID = op.post_id AND p.post_status NOT IN ('trash', 'auto-draft') WHERE op.object_type = %d AND op.object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . '))',
				array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value ), $ids )
			);
		}
		$found = array();
		foreach ( Db::rows( SqlPart::join( ' UNION ALL ', $parts ) ) as $row ) {
			$value = trim( wp_strip_all_tags( html_entity_decode( (string) $row['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' === $value ) {
				continue;
			}
			$found[ (string) $row['k'] . ':' . (int) $row['id'] ][ Language::normalize( (string) $row['lang'] ) ] = $value;
		}
		$pick = static function ( array $by_lang ) use ( $lang, $fallback ): ?string {
			if ( array() === $by_lang ) {
				return null;
			}
			return $by_lang[ $lang ] ?? $by_lang[ $fallback ] ?? reset( $by_lang );
		};
		$base = array();
		foreach ( $own as $id ) {
			$by_lang     = $found[ 's:' . $id ] ?? array();
			$base[ $id ] = $by_lang[ $fallback ] ?? ( array() === $by_lang ? '' : (string) reset( $by_lang ) );
		}
		foreach ( Services::strings()->translate_many( TextObject::LIVE_SESSION, $base, $lang ) as $id => $title ) {
			$this->titles[ $lang . ':' . $id ] = '' !== $title ? $title : self::fallback_title();
			$this->texts[ $id ]                = array_values( $found[ 's:' . $id ] ?? array() );
		}
		foreach ( $units as $unit_id => $session_ids ) {
			$title = $pick( $found[ 'u:' . $unit_id ] ?? array() ) ?? self::fallback_title();
			foreach ( $session_ids as $id ) {
				$this->titles[ $lang . ':' . $id ] = $title;
				$this->texts[ $id ]                = array_values( $found[ 'u:' . $unit_id ] ?? array() );
			}
		}
	}

	private static function org_members_may_join( int $org_id ): SqlPart {
		global $wpdb;
		$listed = SqlPart::of( '( s.orgs_only = 0 OR EXISTS (SELECT 1 FROM %i lo2 WHERE lo2.session_id = s.id AND lo2.org_id = %d) )', Db::table( 'live_session_orgs' ), $org_id );
		$course = SqlPart::of( 's.course_id IN (SELECT oc2.course_id FROM %i oc2 WHERE oc2.org_id = %d)', Db::table( 'org_catalogue' ), $org_id );
		return SqlPart::of( '( ' )->add( $listed )->add( ' AND ( s.placement = ' . Placement::STANDALONE->value . ' OR ' )->add( $course )->add( ' ) )' );
	}

	public static function utc( \DateTimeImmutable $t ): string {
		return gmdate( 'Y-m-d H:i:s', $t->getTimestamp() );
	}
}
