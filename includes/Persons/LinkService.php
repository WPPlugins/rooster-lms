<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

class LinkService {

	public const MAX_ROWS = 500;

	public function replace_for_target( PersonTarget $type, int $target_id, array $rows, Actor $actor, string $expect = '' ): array {
		PersonCaps::require( $actor, 'rooster_lms_link_persons', $type->value, $target_id );
		$rows = self::rows( $rows, false );
		if ( ! Targets::exists( $type, $target_id ) ) {
			self::invalid_target( $type, $target_id );
		}
		$persons = self::persons_of( array_column( $rows, 'person_id' ) );
		foreach ( $rows as $i => $row ) {
			if ( ! isset( $persons[ $row['person_id'] ] ) ) {
				self::invalid( 'person', $i );
			}
		}
		self::check_roles( $rows );
		$order = array();
		foreach ( $rows as $i => $row ) {
			if ( ! isset( $order[ $row['person_id'] ] ) ) {
				$order[ $row['person_id'] ] = count( $order );
			}
			$rows[ $i ]['target_type'] = $type;
			$rows[ $i ]['target_id']   = $target_id;
			$rows[ $i ]['position']    = $order[ $row['person_id'] ];
		}
		self::check_overlap( $rows );
		$result = Transaction::run(
			static function () use ( $type, $target_id, $rows, $actor, $expect ): array {
			$current = self::links_rows( Db::rows( 'SELECT * FROM %i WHERE target_type = %d AND target_id = %d ORDER BY position, id FOR UPDATE', Db::table( 'person_links' ), $type->value, $target_id ) );
				if ( '' !== $expect && self::hash( $current ) !== $expect ) {
					self::conflict( $current );
				}
				$on = array();
				foreach ( $current as $link ) {
					$on[ $link->person_id ] = true;
				}
				foreach ( $rows as $i => $row ) {
					if ( ! isset( $on[ $row['person_id'] ] ) && ! self::may_pick( $actor, $row['person_id'] ) ) {
						DomainError::raise(
							ErrorCode::FORBIDDEN,
							array(
								'reason' => 'person',
								'row'    => $i,
							)
						);
					}
				}
				return self::apply( $current, $rows );
			}
		);
		return $this->done( $result, Services::person_repo()->links_to( $type, array( $target_id ), null ) );
	}

	public function replace_for_person( int $person_id, array $rows, Actor $actor, string $expect = '' ): array {
		PersonCaps::require( $actor, 'rooster_lms_edit_person', $person_id );
		$rows = self::rows( $rows, true );
		if ( null === ( self::persons_of( array( $person_id ) )[ $person_id ] ?? null ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$by_type = array();
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['person_id']                                    = $person_id;
			$by_type[ $row['target_type']->value ][ $row['target_id'] ] = $row['target_type'];
		}
		foreach ( $by_type as $value => $targets ) {
			$type   = PersonTarget::from( $value );
			$states = Targets::states( $type, array_keys( $targets ) );
			foreach ( $rows as $i => $row ) {
				if ( $row['target_type'] === $type && ! isset( $states[ $row['target_id'] ] ) ) {
					self::invalid_target( $type, $row['target_id'], $i );
				}
			}
		}
		self::check_roles( $rows );
		self::check_overlap( $rows );
		$result = Transaction::run(
			static function () use ( $person_id, $rows, $actor, $expect ): array {
				global $wpdb;
				$current = self::links_rows( Db::rows( 'SELECT * FROM %i WHERE person_id = %d ORDER BY target_type, target_id, position, id FOR UPDATE', Db::table( 'person_links' ), $person_id ) );
				if ( '' !== $expect && self::hash( $current ) !== $expect ) {
					self::conflict( $current );
				}
				$old = array();
				foreach ( $current as $link ) {
					$old[ $link->target_type->value . ':' . $link->target_id ][] = self::signature( $link->role_id, $link->label, $link->starts_on, $link->ends_on, $link->state->value );
				}
				$new     = array();
				$targets = array();
				foreach ( $rows as $row ) {
					$key             = $row['target_type']->value . ':' . $row['target_id'];
					$new[ $key ][]   = self::signature( $row['role_id'], $row['label'], $row['starts_on'], $row['ends_on'], $row['state']->value );
					$targets[ $key ] = $row['target_type'];
				}
				foreach ( $current as $link ) {
					$targets[ $link->target_type->value . ':' . $link->target_id ] = $link->target_type;
				}
				foreach ( $targets as $key => $type ) {
					$a = $old[ $key ] ?? array();
					$b = $new[ $key ] ?? array();
					sort( $a );
					sort( $b );
					if ( $a !== $b && ! $actor->is_trusted() ) {
						PersonCaps::require( $actor, 'rooster_lms_link_persons', $type->value, (int) explode( ':', $key )[1] );
					}
				}
				$places = array();
				foreach ( $current as $link ) {
					$places[ $link->target_type->value . ':' . $link->target_id ] = $link->position;
				}
				$missing = array_diff_key( $new, $places );
				if ( array() !== $missing ) {
					$where = array();
					foreach ( array_keys( $missing ) as $key ) {
						list( $t, $id ) = array_map( 'intval', explode( ':', $key ) );
						$where[]        = SqlPart::of( '(target_type = %d AND target_id = %d)', $t, $id );
					}
					foreach ( Db::rows( SqlPart::of( 'SELECT target_type, target_id, MAX(position) AS top FROM %i WHERE ', Db::table( 'person_links' ) )->add( SqlPart::join( ' OR ', $where )->add( ' GROUP BY target_type, target_id FOR UPDATE' ) ) ) as $top ) {
						$places[ (int) $top['target_type'] . ':' . (int) $top['target_id'] ] = (int) $top['top'] + 1;
					}
				}
				foreach ( $rows as $i => $row ) {
					$rows[ $i ]['position'] = $places[ $row['target_type']->value . ':' . $row['target_id'] ] ?? 0;
				}
				return self::apply( $current, $rows );
			}
		);
		$this->forget_caps();
		return $this->done( $result, Services::person_repo()->links_of( $person_id ) );
	}

	public function add( int $person_id, PersonTarget $type, int $target_id, array $fields, Actor $actor ): PersonLink {
		return $this->add_tracked( $person_id, $type, $target_id, $fields, $actor )[0];
	}

	public function add_tracked( int $person_id, PersonTarget $type, int $target_id, array $fields, Actor $actor ): array {
		PersonCaps::require( $actor, 'rooster_lms_link_persons', $type->value, $target_id );
		if ( null === ( self::persons_of( array( $person_id ) )[ $person_id ] ?? null ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$row = self::rows( array( array( 'person_id' => $person_id ) + $fields ), false )[0];
		self::check_roles( array( $row ) );
		$states = Targets::states( $type, array( $target_id ) );
		if ( ! isset( $states[ $target_id ] ) ) {
			self::invalid_target( $type, $target_id );
		}
		list( $id, $created ) = Transaction::run(
			static function () use ( $person_id, $type, $target_id, $row, $actor, $states ): array {
				global $wpdb;
				$current = self::links_rows( Db::rows( 'SELECT * FROM %i WHERE target_type = %d AND target_id = %d ORDER BY position, id FOR UPDATE', Db::table( 'person_links' ), $type->value, $target_id ) );
				$place   = null;
				$top     = -1;
				foreach ( $current as $link ) {
					$top = max( $top, $link->position );
					if ( $link->person_id !== $person_id ) {
						continue;
					}
					$place = $link->position;
					if ( $link->role_id === $row['role_id'] && LinkState::ACTIVE === $link->state && LinkState::ACTIVE === $row['state'] && self::overlaps( $link->starts_on, $link->ends_on, $row['starts_on'], $row['ends_on'] ) ) {
						return array( $link->id, false );
					}
				}
				if ( null === $place && ! self::may_pick( $actor, $person_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'person' ) );
				}
				if ( ! $states[ $target_id ] ) {
					self::invalid_target( $type, $target_id );
				}
				$row['target_type'] = $type;
				$row['target_id']   = $target_id;
				$row['position']    = $place ?? $top + 1;
				Db::query( SqlPart::of( 'INSERT INTO %i (person_id, target_type, target_id, role_id, label, position, starts_on, ends_on, state, created_at) VALUES ', Db::table( 'person_links' ) )->add( self::values( $row, Transaction::now() ) ) );
				return array( Db::insert_id(), true );
			}
		);
		$id                   = (int) $id;
		$link                 = null;
		foreach ( Services::person_repo()->links_of( $person_id ) as $one ) {
			if ( $one->id === $id ) {
				$link = $one;
			}
		}
		if ( null === $link ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( '' !== $link->label ) {
			Services::strings()->register( TextObject::PERSON_LINK, $link->id, $link->label );
		}
		if ( $created ) {
			Cache::bump();
		}
		return array( $link, (bool) $created );
	}

	public function remove_target( PersonTarget $type, int $target_id ): int {
		if ( $target_id <= 0 ) {
			return 0;
		}
		$gone = (int) Transaction::run(
			static function () use ( $type, $target_id ): int {
			$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE target_type = %d AND target_id = %d ORDER BY id FOR UPDATE', Db::table( 'person_links' ), $type->value, $target_id ) );
				if ( array() === $ids ) {
					return 0;
				}
				Db::query( 'DELETE FROM %i WHERE target_type = %d AND target_id = %d', Db::table( 'person_links' ), $type->value, $target_id );
				Services::strings()->delete_objects( TextObject::PERSON_LINK, $ids );
				return count( $ids );
			}
		);
		if ( $gone > 0 ) {
			Cache::bump();
		}
		return $gone;
	}

	public static function hash( array $links ): string {
		usort( $links, static fn( PersonLink $a, PersonLink $b ): int => array( $a->target_type->value, $a->target_id, $a->position, $a->id ) <=> array( $b->target_type->value, $b->target_id, $b->position, $b->id ) );
		$rows = array();
		foreach ( $links as $link ) {
			$rows[] = array( $link->person_id, $link->target_type->value, $link->target_id, $link->role_id, $link->label, $link->position, $link->starts_on, $link->ends_on, $link->state->value );
		}
		return substr( md5( (string) wp_json_encode( $rows ) ), 0, 16 );
	}

	public static function rows( $rows, bool $by_target ): array {
		if ( ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'rows' ) );
		}
		$out = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'rows',
						'row'    => $i,
					)
				);
			}
			$type   = null;
			$target = 0;
			$person = 0;
			if ( $by_target ) {
				$raw    = $row['target_type'] ?? null;
				$type   = $raw instanceof PersonTarget ? $raw : ( is_string( $raw ) && ! is_numeric( $raw ) ? PersonTarget::from_slug( $raw ) : PersonTarget::tryFrom( (int) $raw ) );
				$target = (int) ( $row['target_id'] ?? 0 );
			} else {
				$person = (int) ( $row['person_id'] ?? 0 );
			}
			$state  = $row['state'] ?? 'active';
			$state  = $state instanceof LinkState ? $state : ( is_string( $state ) ? LinkState::from_slug( $state ) : LinkState::tryFrom( (int) $state ) );
			$starts = PersonLink::date( $row['starts_on'] ?? null );
			$ends   = PersonLink::date( $row['ends_on'] ?? null );
			if ( ( $by_target && ( null === $type || $target <= 0 ) ) || ( ! $by_target && $person <= 0 ) || null === $state || ( null !== $starts && null !== $ends && $ends < $starts ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'rows',
						'row'    => $i,
					)
				);
			}
			$out[] = array(
				'person_id'   => $person,
				'target_type' => $type,
				'target_id'   => $target,
				'role_id'     => max( 0, (int) ( $row['role_id'] ?? 0 ) ),
				'label'       => mb_substr( trim( sanitize_text_field( is_scalar( $row['label'] ?? '' ) ? (string) ( $row['label'] ?? '' ) : '' ) ), 0, 190 ),
				'starts_on'   => $starts,
				'ends_on'     => $ends,
				'state'       => $state,
			);
		}
		return $out;
	}

	public static function overlaps( ?string $s1, ?string $e1, ?string $s2, ?string $e2 ): bool {
		return ( null === $s1 || null === $e2 || $s1 <= $e2 ) && ( null === $s2 || null === $e1 || $s2 <= $e1 );
	}

	private static function apply( array $current, array $rows ): array {
		global $wpdb;
		$used    = array();
		$updates = array();
		$inserts = array();
		$labels  = array();
		foreach ( $rows as $row ) {
			$match = null;
			foreach ( array( true, false ) as $same_start ) {
				foreach ( $current as $link ) {
					if ( isset( $used[ $link->id ] ) || $link->person_id !== $row['person_id'] || $link->target_type !== $row['target_type'] || $link->target_id !== $row['target_id'] || $link->role_id !== $row['role_id'] ) {
						continue;
					}
					if ( $same_start && $link->starts_on !== $row['starts_on'] ) {
						continue;
					}
					$match = $link;
					break 2;
				}
			}
			if ( null === $match ) {
				$inserts[] = $row;
				continue;
			}
			$used[ $match->id ] = true;
			if ( $match->label !== $row['label'] || $match->position !== $row['position'] || $match->starts_on !== $row['starts_on'] || $match->ends_on !== $row['ends_on'] || $match->state !== $row['state'] ) {
				$updates[ $match->id ] = $row;
				if ( $match->label !== $row['label'] ) {
					$labels[ $match->id ] = array( $row['label'], $match->label );
				}
			}
		}
		$gone = array();
		foreach ( $current as $link ) {
			if ( ! isset( $used[ $link->id ] ) ) {
				$gone[] = $link->id;
			}
		}
		if ( array() !== $inserts ) {
			$need = array();
			foreach ( $inserts as $row ) {
				$need[ $row['target_type']->value ][] = $row['target_id'];
			}
			foreach ( $need as $value => $ids ) {
				$type   = PersonTarget::from( (int) $value );
				$states = Targets::states( $type, $ids, true );
				foreach ( array_unique( $ids ) as $id ) {
					if ( empty( $states[ $id ] ) ) {
						self::invalid_target( $type, (int) $id );
					}
				}
			}
		}
		if ( array() !== $gone ) {
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'person_links' ) )->add( SqlPart::and_in( 'id', $gone ) ) );
			Services::strings()->delete_objects( TextObject::PERSON_LINK, $gone );
		}
		if ( array() !== $updates ) {
			$cases = array(
				'position'  => array(),
				'label'     => array(),
				'starts_on' => array(),
				'ends_on'   => array(),
				'state'     => array(),
			);
			foreach ( $updates as $id => $row ) {
				$cases['position'][]  = SqlPart::of( 'WHEN %d THEN %d', $id, $row['position'] );
				$cases['label'][]     = SqlPart::of( 'WHEN %d THEN %s', $id, $row['label'] );
				$cases['starts_on'][] = null === $row['starts_on'] ? SqlPart::of( 'WHEN %d THEN NULL', $id ) : SqlPart::of( 'WHEN %d THEN %s', $id, $row['starts_on'] );
				$cases['ends_on'][]   = null === $row['ends_on'] ? SqlPart::of( 'WHEN %d THEN NULL', $id ) : SqlPart::of( 'WHEN %d THEN %s', $id, $row['ends_on'] );
				$cases['state'][]     = SqlPart::of( 'WHEN %d THEN %d', $id, $row['state']->value );
			}
			$set = array();
			foreach ( $cases as $column => $whens ) {
				$set[] = SqlPart::of( '%i = CASE id ', $column )->add( SqlPart::join( ' ', $whens )->add( ' END' ) );
			}
			Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'person_links' ) )->add( SqlPart::join( ', ', $set ) )->add( ' WHERE id' )->add( Sql::in( array_keys( $updates ) ) ) );
		}
		if ( array() !== $inserts ) {
			$now    = Transaction::now();
			$values = array_map( static fn( array $row ): SqlPart => self::values( $row, $now ), $inserts );
			Db::query( SqlPart::of( 'INSERT INTO %i (person_id, target_type, target_id, role_id, label, position, starts_on, ends_on, state, created_at) VALUES ', Db::table( 'person_links' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		return array(
			'changed' => array() !== $gone || array() !== $updates || array() !== $inserts,
			'labels'  => $labels,
			'kept'    => $used,
		);
	}

	private static function values( array $row, string $now ): SqlPart {
		global $wpdb;
		return SqlPart::of( '(' )->add( SqlPart::join(
			', ',
			array(
				SqlPart::of( '%d, %d, %d, %d, %s, %d', $row['person_id'], $row['target_type']->value, $row['target_id'], $row['role_id'], $row['label'], $row['position'] ),
				null === $row['starts_on'] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $row['starts_on'] ),
				null === $row['ends_on'] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $row['ends_on'] ),
				SqlPart::of( '%d, %s', $row['state']->value, $now ),
			)
		) )->add( ')' );
	}

	private function done( array $result, array $fresh ): array {
		if ( ! empty( $result['changed'] ) ) {
			Services::person_repo()->forget();
			$strings = Services::strings();
			foreach ( $result['labels'] as $id => $pair ) {
				if ( '' !== $pair[0] ) {
					$strings->register( TextObject::PERSON_LINK, (int) $id, $pair[0], '', $pair[1] );
				}
			}
			foreach ( $fresh as $link ) {
				if ( '' !== $link->label && ! isset( $result['kept'][ $link->id ] ) ) {
					$strings->register( TextObject::PERSON_LINK, $link->id, $link->label );
				}
			}
			Cache::bump();
		}
		return array(
			'links'   => $fresh,
			'hash'    => self::hash( $fresh ),
			'changed' => ! empty( $result['changed'] ),
		);
	}

	private static function links_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null !== $link ) {
				$out[] = $link;
			}
		}
		return $out;
	}

	private static function persons_of( array $ids ): array {
		$repo = Services::person_repo();
		$repo->forget();
		PersonCaps::prime( $ids );
		return $repo->get_many( $ids );
	}

	private static function may_pick( Actor $actor, int $person_id ): bool {
		return $actor->is_trusted() || PersonCaps::pickable( $actor->user_id, $person_id );
	}

	private static function check_roles( array $rows ): void {
		$ids = array_values( array_filter( array_unique( array_map( static fn( array $r ): int => (int) $r['role_id'], $rows ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		$known = Services::person_vocabularies()->get_many( Vocabulary::ROLE, $ids );
		foreach ( $rows as $i => $row ) {
			if ( $row['role_id'] > 0 && ! isset( $known[ $row['role_id'] ] ) ) {
				self::invalid( 'role', $i );
			}
		}
	}

	private static function check_overlap( array $rows ): void {
		$seen = array();
		foreach ( $rows as $i => $row ) {
			if ( LinkState::ACTIVE !== $row['state'] ) {
				continue;
			}
			$key = $row['person_id'] . ':' . $row['target_type']->value . ':' . $row['target_id'] . ':' . $row['role_id'];
			foreach ( $seen[ $key ] ?? array() as $other ) {
				if ( self::overlaps( $other['starts_on'], $other['ends_on'], $row['starts_on'], $row['ends_on'] ) ) {
					self::invalid( 'overlap', $i );
				}
			}
			$seen[ $key ][] = $row;
		}
	}

	private static function signature( int $role, string $label, ?string $starts, ?string $ends, int $state ): string {
		return $role . '|' . $label . '|' . $starts . '|' . $ends . '|' . $state;
	}

	private static function conflict( array $current ): never {
		DomainError::raise(
			ErrorCode::CONFLICT,
			array(
				'hash'  => self::hash( $current ),
				'links' => $current,
			)
		);
	}

	private static function invalid( string $reason, int $row ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason' => $reason,
				'row'    => $row,
			)
		);
	}

	private static function invalid_target( PersonTarget $type, int $id, ?int $row = null ): never {
		$data = array(
			'target_type' => $type->slug(),
			'target_id'   => $id,
		);
		if ( null !== $row ) {
			$data['row'] = $row;
		}
		DomainError::raise( ErrorCode::INVALID_TARGET, $data );
	}

	private function forget_caps(): void {
		PersonCaps::forget();
	}
}
