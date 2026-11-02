<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class QuestionCategories {

	public const NAME_MAX = 190;

	private ?array $all = null;

	public function all( bool $archived = false ): array {
		if ( null === $this->all ) {
			$this->all = array();
			foreach ( Db::rows( 'SELECT id, slug, name, position, state, skill_id FROM %i ORDER BY position, id', Db::table( 'question_categories' ) ) as $row ) {
				$this->all[ (int) $row['id'] ] = array(
					'id'       => (int) $row['id'],
					'slug'     => (string) $row['slug'],
					'name'     => (string) $row['name'],
					'position' => (int) $row['position'],
					'state'    => (int) $row['state'],
					'skill_id' => null === $row['skill_id'] ? null : (int) $row['skill_id'],
				);
			}
		}
		return $archived ? $this->all : array_filter( $this->all, static fn( array $c ): bool => 1 === $c['state'] );
	}

	public function get( int $id ): ?array {
		return $this->all( true )[ $id ] ?? null;
	}

	public function by_slug( string $slug ): ?array {
		foreach ( $this->all( true ) as $c ) {
			if ( $c['slug'] === $slug ) {
				return $c;
			}
		}
		return null;
	}

	private static function editor( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! \RoosterLMS\Domain\Users::can( $actor->user_id, 'edit_others_rooster_quizzes' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function create( string $name, Actor $actor, string $slug = '' ): array {
		unset( $actor );
		$name      = self::clean_name( $name );
		$base      = sanitize_title( '' !== $slug ? $slug : $name );
		$base      = '' !== $base ? mb_substr( $base, 0, 180 ) : 'category';
		$id        = (int) Transaction::run(
			static function () use ( $name, $base ): int {
			$now  = Transaction::now();
				$slug = $base;
				$n    = 1;
				while ( null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', Db::table( 'question_categories' ), $slug ) ) {
					++$n;
					$slug = $base . '-' . $n;
				}
				$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i', Db::table( 'question_categories' ) ) + 1;
				Db::query( 'INSERT INTO %i (slug, name, position, state, created_at, updated_at) VALUES (%s, %s, %d, 1, %s, %s)', Db::table( 'question_categories' ), $slug, $name, $position, $now, $now );
				return Db::insert_id();
			}
		);
		$this->all = null;
		return (array) $this->get( $id );
	}

	public function rename( int $id, string $name, Actor $actor ): array {
		self::editor( $actor );
		$name = self::clean_name( $name );
		$this->must( $id );
		Db::query( 'UPDATE %i SET name = %s, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), $name, Transaction::now(), $id );
		$this->all = null;
		return (array) $this->get( $id );
	}

	public function archive( int $id, bool $archived, Actor $actor ): array {
		self::editor( $actor );
		$this->must( $id );
		Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), $archived ? 3 : 1, Transaction::now(), $id );
		$this->all = null;
		return (array) $this->get( $id );
	}

	public function delete( int $id, Actor $actor ): void {
		self::editor( $actor );
		$category = $this->must( $id );
		Transaction::run(
			static function () use ( $id, $category ): void {
			Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'question_categories' ), $id );
				$questions = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE category_id = %d', Db::table( 'questions' ), $id );
				$draws     = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE category_id = %d', Db::table( 'question_draws' ), $id );
				Uses::refuse(
					$category['name'],
					Uses::of(
						'question_category',
						$id,
						array(
							/* translators: %s: number of questions. */
							Uses::line( sprintf( _n( 'used by %s question', 'used by %s questions', $questions, 'rooster-lms' ), number_format_i18n( $questions ) ), $questions ),
							/* translators: %s: number of quiz draws. */
							Uses::line( sprintf( _n( 'drawn from by %s quiz', 'drawn from by %s quizzes', $draws, 'rooster-lms' ), number_format_i18n( $draws ) ), $draws ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'question_categories' ), $id );
				Uses::deleted( 'question_category', $id );
			}
		);
		$this->all = null;
	}

	public function set_skill( int $category_id, ?int $skill_id, Actor $actor ): array {
		\RoosterLMS\Skills\SkillService::authorize( $actor );
		$skill_id = null !== $skill_id && $skill_id > 0 ? $skill_id : null;
		$this->must( $category_id );
		Transaction::run(
			static function () use ( $category_id, $skill_id ): void {
				$current = Db::row( 'SELECT id, skill_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'question_categories' ), $category_id );
				if ( null === $current ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$was = null === $current['skill_id'] ? null : (int) $current['skill_id'];
				if ( $was === $skill_id ) {
					return;
				}
				if ( null !== $skill_id && 1 !== (int) Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'skills' ), $skill_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'skill' ) );
				}
				if ( null === $skill_id ) {
					Db::query( 'UPDATE %i SET skill_id = NULL, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), Transaction::now(), $category_id );
				} else {
					Db::query( 'UPDATE %i SET skill_id = %d, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), $skill_id, Transaction::now(), $category_id );
				}
				EffectiveSkill::recompute_category( $category_id );
			}
		);
		$this->all = null;
		return (array) $this->get( $category_id );
	}

	private function must( int $id ): array {
		$category = $this->get( $id );
		if ( null === $category ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $category;
	}

	private static function clean_name( string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		return $name;
	}

	public function forget(): void {
		$this->all = null;
	}
}
