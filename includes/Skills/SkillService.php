<?php

namespace RoosterLMS\Skills;

use RoosterLMS\Assessment\EffectiveSkill;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class SkillService {

	public const CAP = 'rooster_lms_manage_skills';

	public const NAME_MAX = 190;

	public const SLUG_MAX = 100;

	public const LABEL_MAX = 64;

	public const TIME_MAX = 65535;

	public const THETA_MAX = 9.99;

	public const PREREQS_MAX = 50;

	private const LABELS = array( 'code', 'framework', 'level_label' );

	public static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! Users::can( $actor->user_id, self::CAP ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function create( array $data, Actor $actor ): Skill {
		self::authorize( $actor );
		$name   = self::clean_name( (string) ( $data['name'] ?? '' ) );
		$fields = self::clean_fields( $data );
		$parent = max( 0, (int) ( $data['parent_id'] ?? 0 ) );
		$typed  = isset( $data['slug'] ) && '' !== trim( (string) $data['slug'] );
		$base   = $typed ? Slug::clean( (string) $data['slug'], self::SLUG_MAX, '-' ) : self::slug_base( $name );
		if ( '' === $base ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
		}
		$uuid = strtolower( trim( (string) ( $data['uuid'] ?? '' ) ) );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
		} elseif ( ! wp_is_uuid( $uuid ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'uuid' ) );
		}
		$state = ! empty( $data['archived'] ) ? SkillState::ARCHIVED : SkillState::ACTIVE;
		if ( true !== \RoosterLMS\Core\Settings::get( 'skills_in_use' ) ) {
			\RoosterLMS\Core\Settings::update( array( 'skills_in_use' => true ) );
		}
		try {
			$id = (int) Transaction::run(
				static function () use ( $name, $fields, $parent, $typed, $base, $uuid, $state ): int {
					$table = Db::table( 'skills' );
					$paths = array();
					if ( $parent > 0 ) {
						$row = Db::row( 'SELECT id, state FROM %i WHERE id = %d FOR UPDATE', $table, $parent );
						if ( null === $row || SkillState::ACTIVE->value !== (int) $row['state'] ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
						}
						$paths = Db::rows( 'SELECT ancestor_id, depth FROM %i WHERE descendant_id = %d FOR UPDATE', Db::table( 'skill_paths' ), $parent );
					}
					if ( null !== Db::value( 'SELECT id FROM %i WHERE uuid = %s FOR UPDATE', $table, $uuid ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'uuid' ) );
					}
					$taken = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', $table, $c );
					if ( $typed && $taken( $base ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$slug     = $typed ? $base : Slug::unique( $base, $taken, self::SLUG_MAX, '-' );
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE parent_id = %d FOR UPDATE', $table, $parent ) + 1;
					$now      = Transaction::now();
					Db::query(
						SqlPart::of(
							'INSERT INTO %i (uuid, parent_id, slug, name, code, framework, level_label, default_time_sec, mastery_theta, state, position, created_at, updated_at) VALUES (%s, %d, %s, %s, %s, %s, %s, ',
							$table,
							$uuid,
							$parent,
							$slug,
							$name,
							$fields['code'],
							$fields['framework'],
							$fields['level_label']
						)
							->add( self::nullable_int( $fields['default_time_sec'] ) )
							->add( ', ' )
							->add( self::nullable_theta( $fields['mastery_theta'] ) )
							->add( ', %d, %d, %s, %s)', $state->value, $position, $now, $now )
					);
					$id     = Db::insert_id();
					$values = array( SqlPart::of( '(%d, %d, 0)', $id, $id ) );
					foreach ( $paths as $path ) {
						$values[] = SqlPart::of( '(%d, %d, %d)', (int) $path['ancestor_id'], $id, (int) $path['depth'] + 1 );
					}
					Db::query( SqlPart::of( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES ', Db::table( 'skill_paths' ) )->add( SqlPart::join( ', ', $values ) ) );
					return $id;
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				DomainError::raise( ErrorCode::SLUG_TAKEN );
			}
			throw $e;
		}
		Services::strings()->register( TextObject::SKILL, $id, $name );
		$this->forget();
		return $this->must( $id );
	}

	public function update( int $id, array $patch, Actor $actor ): Skill {
		self::authorize( $actor );
		$name   = array_key_exists( 'name', $patch ) ? self::clean_name( (string) $patch['name'] ) : null;
		$slug   = array_key_exists( 'slug', $patch ) ? trim( (string) $patch['slug'] ) : null;
		$fields = self::clean_fields( $patch, true );
		$state  = array_key_exists( 'archived', $patch ) ? ( ! empty( $patch['archived'] ) ? SkillState::ARCHIVED : SkillState::ACTIVE ) : null;
		$old    = null;
		try {
			Transaction::run(
				static function () use ( $id, $name, $slug, $fields, $state, &$old ): void {
					$table = Db::table( 'skills' );
					$row   = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $id );
					if ( null === $row ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$old   = Skill::from_row( $row );
					$set   = array();
					$taken = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s AND id <> %d FOR UPDATE', $table, $c, $id );
					if ( null !== $name && $name !== $old->name ) {
						$set[] = SqlPart::of( 'name = %s', $name );
					}
					$new_slug = $old->slug;
					if ( null !== $slug && '' !== $slug ) {
						$new_slug = Slug::clean( $slug, self::SLUG_MAX, '-' );
						if ( '' === $new_slug ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
						}
						if ( $new_slug !== $old->slug && $taken( $new_slug ) ) {
							DomainError::raise( ErrorCode::SLUG_TAKEN );
						}
					} elseif ( null !== $slug || ( null !== $name && $name !== $old->name && Slug::follows( $old->slug, $old->name, self::SLUG_MAX, '-' ) ) ) {
						$new_slug = Slug::unique( self::slug_base( $name ?? $old->name ), $taken, self::SLUG_MAX, '-' );
					}
					if ( $new_slug !== $old->slug ) {
						$set[] = SqlPart::of( 'slug = %s', $new_slug );
					}
					foreach ( self::LABELS as $key ) {
						if ( array_key_exists( $key, $fields ) && $fields[ $key ] !== $old->$key ) {
							$set[] = SqlPart::of( '%i = %s', $key, $fields[ $key ] );
						}
					}
					if ( array_key_exists( 'default_time_sec', $fields ) && $fields['default_time_sec'] !== $old->default_time_sec ) {
						$set[] = SqlPart::of( 'default_time_sec = ' )->add( self::nullable_int( $fields['default_time_sec'] ) );
					}
					if ( array_key_exists( 'mastery_theta', $fields ) && $fields['mastery_theta'] !== $old->mastery_theta ) {
						$set[] = SqlPart::of( 'mastery_theta = ' )->add( self::nullable_theta( $fields['mastery_theta'] ) );
					}
					if ( null !== $state && $state !== $old->state ) {
						$set[] = SqlPart::of( 'state = %d', $state->value );
					}
					if ( array() === $set ) {
						return;
					}
					$set[] = SqlPart::of( 'updated_at = %s', Transaction::now() );
					Db::query( SqlPart::of( 'UPDATE %i SET ', $table )->add( SqlPart::join( ', ', $set ) )->add( ' WHERE id = %d', $id ) );
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				DomainError::raise( ErrorCode::SLUG_TAKEN );
			}
			throw $e;
		}
		if ( null !== $name && $old instanceof Skill && $name !== $old->name ) {
			Services::strings()->register( TextObject::SKILL, $id, $name, '', $old->name );
		}
		$this->forget();
		return $this->must( $id );
	}

	public function archive( int $id, bool $archived, Actor $actor ): Skill {
		return $this->update( $id, array( 'archived' => $archived ), $actor );
	}

	public function move( int $id, int $parent_id, int $position, Actor $actor ): Skill {
		self::authorize( $actor );
		$parent_id = max( 0, $parent_id );
		Transaction::run(
			static function () use ( $id, $parent_id, $position ): void {
				$table = Db::table( 'skills' );
				$paths = Db::table( 'skill_paths' );
				$node  = Db::row( 'SELECT id, parent_id FROM %i WHERE id = %d', $table, $id );
				if ( null === $node ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$lock = array_values( array_unique( array_filter( array( $id, (int) $node['parent_id'], $parent_id ) ) ) );
				sort( $lock );
				$rows = array();
				foreach ( Db::rows( SqlPart::of( 'SELECT id, parent_id, state FROM %i WHERE id IN (', $table )->add( SqlPart::in_list( $lock ) )->add( ') ORDER BY id FOR UPDATE' ) ) as $row ) {
					$rows[ (int) $row['id'] ] = $row;
				}
				if ( ! isset( $rows[ $id ] ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old_parent = (int) $rows[ $id ]['parent_id'];
				if ( $parent_id > 0 ) {
					if ( $parent_id === $id ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
					}
					if ( ! isset( $rows[ $parent_id ] ) || SkillState::ACTIVE->value !== (int) $rows[ $parent_id ]['state'] ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
					}
					if ( null !== Db::value( 'SELECT depth FROM %i WHERE ancestor_id = %d AND descendant_id = %d FOR UPDATE', $paths, $id, $parent_id ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
					}
				}
				$siblings  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d ORDER BY position, id FOR UPDATE', $table, $parent_id ) );
				$others    = array_values( array_diff( $siblings, array( $id ) ) );
				$index     = $position <= 0 || $position > count( $others ) + 1 ? count( $others ) : $position - 1;
				$new_order = $others;
				array_splice( $new_order, $index, 0, array( $id ) );
				if ( $old_parent === $parent_id ) {
					self::write_positions( $new_order );
					return;
				}
				$subtree = array();
				foreach ( Db::rows( 'SELECT descendant_id, depth FROM %i WHERE ancestor_id = %d FOR UPDATE', $paths, $id ) as $path ) {
					$subtree[ (int) $path['descendant_id'] ] = (int) $path['depth'];
				}
				$subtree[ $id ] = 0;
				$old_up         = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 FOR UPDATE', $paths, $id ) );
				if ( array() !== $old_up ) {
					foreach ( array_chunk( array_keys( $subtree ), 500 ) as $chunk ) {
						Db::query( SqlPart::of( 'DELETE FROM %i WHERE descendant_id IN (', $paths )->add( SqlPart::in_list( $chunk ) )->add( ') AND ancestor_id IN (' )->add( SqlPart::in_list( $old_up ) )->add( ')' ) );
					}
				}
				if ( $parent_id > 0 ) {
					$values = array();
					foreach ( Db::rows( 'SELECT ancestor_id, depth FROM %i WHERE descendant_id = %d FOR UPDATE', $paths, $parent_id ) as $up ) {
						foreach ( $subtree as $descendant => $depth ) {
							$values[] = SqlPart::of( '(%d, %d, %d)', (int) $up['ancestor_id'], $descendant, (int) $up['depth'] + $depth + 1 );
						}
					}
					foreach ( array_chunk( $values, 500 ) as $chunk ) {
						Db::query( SqlPart::of( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES ', $paths )->add( SqlPart::join( ', ', $chunk ) ) );
					}
				}
				Db::query( 'UPDATE %i SET parent_id = %d, updated_at = %s WHERE id = %d', $table, $parent_id, Transaction::now(), $id );
				self::write_positions( array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND id <> %d ORDER BY position, id FOR UPDATE', $table, $old_parent, $id ) ) );
				self::write_positions( $new_order );
			}
		);
		$this->forget();
		return $this->must( $id );
	}

	public function set_prereqs( int $id, array $prereq_ids, Actor $actor ): array {
		self::authorize( $actor );
		$want = array_values( array_unique( array_map( 'intval', $prereq_ids ) ) );
		sort( $want );
		if ( count( $want ) > self::PREREQS_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		Transaction::run(
			static function () use ( $id, $want ): void {
				$table = Db::table( 'skill_prereqs' );
				if ( null === Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'skills' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$graph = array();
				foreach ( Db::rows( 'SELECT skill_id, prereq_id FROM %i ORDER BY skill_id, prereq_id FOR UPDATE', $table ) as $edge ) {
					$graph[ (int) $edge['skill_id'] ][] = (int) $edge['prereq_id'];
				}
				$current = $graph[ $id ] ?? array();
				if ( array() !== $want ) {
					$states = array();
					foreach ( Db::rows( SqlPart::of( 'SELECT id, state FROM %i WHERE id IN (', Db::table( 'skills' ) )->add( SqlPart::in_list( $want ) )->add( ')' ) ) as $row ) {
						$states[ (int) $row['id'] ] = (int) $row['state'];
					}
					foreach ( $want as $prereq ) {
						if ( $prereq === $id || ! isset( $states[ $prereq ] ) || ( SkillState::ACTIVE->value !== $states[ $prereq ] && ! in_array( $prereq, $current, true ) ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'prereq' ) );
						}
					}
				}
				$graph[ $id ] = $want;
				if ( self::reaches( $graph, $want, $id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
				}
				if ( $current === $want ) {
					return;
				}
				Db::query( 'DELETE FROM %i WHERE skill_id = %d', $table, $id );
				if ( array() !== $want ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (skill_id, prereq_id) VALUES ', $table )->add( SqlPart::join( ', ', array_map( static fn( int $p ): SqlPart => SqlPart::of( '(%d, %d)', $id, $p ), $want ) ) ) );
				}
			}
		);
		$this->forget();
		return $want;
	}

	public function delete( int $id, Actor $actor ): void {
		self::authorize( $actor );
		Transaction::run(
			static function () use ( $id ): void {
				$table = Db::table( 'skills' );
				$row   = Db::row( 'SELECT id, parent_id, name, position FROM %i WHERE id = %d FOR UPDATE', $table, $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$children = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE parent_id = %d', $table, $id );
				$direct   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE skill_id = %d AND state IN (1, 4)', Db::table( 'questions' ), $id );
				$through  = (int) Db::value( 'SELECT COUNT(*) FROM %i q JOIN %i c ON c.id = q.category_id WHERE c.skill_id = %d AND q.skill_id IS NULL AND q.state IN (1, 4)', Db::table( 'questions' ), Db::table( 'question_categories' ), $id );
				$draws    = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE skill_id = %d', Db::table( 'question_draws' ), $id );
				Uses::refuse(
					(string) $row['name'],
					Uses::of(
						'skill',
						$id,
						array(
							/* translators: %s: number of sub-skills. */
							Uses::line( sprintf( _n( 'has %s sub-skill', 'has %s sub-skills', $children, 'rooster-lms' ), number_format_i18n( $children ) ), $children ),
							/* translators: %s: number of questions. */
							Uses::line( sprintf( _n( 'used by %s question', 'used by %s questions', $direct, 'rooster-lms' ), number_format_i18n( $direct ) ), $direct ),
							/* translators: %s: number of questions. */
							Uses::line( sprintf( _n( 'used by %s question through its category', 'used by %s questions through their categories', $through, 'rooster-lms' ), number_format_i18n( $through ) ), $through ),
							/* translators: %s: number of quiz draws. */
							Uses::line( sprintf( _n( 'used by %s quiz draw', 'used by %s quiz draws', $draws, 'rooster-lms' ), number_format_i18n( $draws ) ), $draws ),
						)
					)
				);
				Db::query( 'UPDATE %i SET skill_id = NULL WHERE skill_id = %d', Db::table( 'question_categories' ), $id );
				Db::query( 'UPDATE %i SET skill_id = NULL WHERE skill_id = %d', Db::table( 'questions' ), $id );
				Db::query( 'DELETE FROM %i WHERE ancestor_id = %d OR descendant_id = %d', Db::table( 'skill_paths' ), $id, $id );
				Db::query( 'DELETE FROM %i WHERE skill_id = %d OR prereq_id = %d', Db::table( 'skill_prereqs' ), $id, $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', $table, $id );
				Db::query( 'UPDATE %i SET position = position - 1 WHERE parent_id = %d AND position > %d', $table, (int) $row['parent_id'], (int) $row['position'] );
				EffectiveSkill::recompute_skill( $id );
				Services::strings()->delete_objects( TextObject::SKILL, array( $id ) );
				Uses::deleted( 'skill', $id );
				Transaction::after_commit(
					static function () use ( $id ): void {
						do_action( 'rooster_lms_skill_deleted', $id );
					}
				);
			}
		);
		$this->forget();
	}

	public static function reaches( array $graph, array $from, int $target ): bool {
		$seen  = array();
		$stack = array_values( $from );
		while ( array() !== $stack ) {
			$node = (int) array_pop( $stack );
			if ( $node === $target ) {
				return true;
			}
			if ( isset( $seen[ $node ] ) ) {
				continue;
			}
			$seen[ $node ] = true;
			foreach ( $graph[ $node ] ?? array() as $next ) {
				$stack[] = (int) $next;
			}
		}
		return false;
	}

	private static function write_positions( array $order ): void {
		if ( array() === $order ) {
			return;
		}
		$current = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT id, position FROM %i WHERE id IN (', Db::table( 'skills' ) )->add( SqlPart::in_list( $order ) )->add( ')' ) ) as $row ) {
			$current[ (int) $row['id'] ] = (int) $row['position'];
		}
		$cases = array();
		$ids   = array();
		foreach ( $order as $i => $id ) {
			if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$cases[] = SqlPart::of( 'WHEN %d THEN %d', $id, $i + 1 );
				$ids[]   = $id;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		Db::query(
			SqlPart::of( 'UPDATE %i SET position = CASE id ', Db::table( 'skills' ) )
				->add( SqlPart::join( ' ', $cases ) )
				->add( ' END WHERE id IN (' )
				->add( SqlPart::in_list( $ids ) )
				->add( ')' )
		);
	}

	public static function clean_name( string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		return $name;
	}

	public static function clean_fields( array $data, bool $only = false ): array {
		$out = array();
		foreach ( self::LABELS as $key ) {
			if ( $only && ! array_key_exists( $key, $data ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) ( $data[ $key ] ?? '' ) ) );
			if ( mb_strlen( $value ) > self::LABEL_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => $key ) );
			}
			$out[ $key ] = $value;
		}
		if ( ! $only || array_key_exists( 'default_time_sec', $data ) ) {
			$time = $data['default_time_sec'] ?? null;
			if ( null === $time || '' === $time ) {
				$out['default_time_sec'] = null;
			} elseif ( ! is_scalar( $time ) || ! ctype_digit( (string) $time ) || (int) $time < 1 || (int) $time > self::TIME_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'default_time_sec' ) );
			} else {
				$out['default_time_sec'] = (int) $time;
			}
		}
		if ( ! $only || array_key_exists( 'mastery_theta', $data ) ) {
			$theta = $data['mastery_theta'] ?? null;
			if ( null === $theta || '' === $theta ) {
				$out['mastery_theta'] = null;
			} elseif ( ! is_numeric( $theta ) || abs( (float) $theta ) > self::THETA_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'mastery_theta' ) );
			} else {
				$out['mastery_theta'] = round( (float) $theta, 2 );
			}
		}
		return $out;
	}

	public static function slug_base( string $name ): string {
		$base = Slug::from_name( $name, self::SLUG_MAX, '-' );
		return '' !== $base ? $base : 'skill';
	}

	private static function nullable_int( ?int $value ): SqlPart {
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%d', $value );
	}

	private static function nullable_theta( ?float $value ): SqlPart {
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', number_format( $value, 2, '.', '' ) );
	}

	private function must( int $id ): Skill {
		$skill = Services::skill_repo()->get( $id );
		if ( null === $skill ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $skill;
	}

	private function forget(): void {
		Services::skill_repo()->forget();
	}
}
