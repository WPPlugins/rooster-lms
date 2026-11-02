<?php

namespace RoosterLMS\Skills;

use RoosterLMS\Assessment\EffectiveSkill;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class FromCategories {

	public const UNDO_MAX = 1000;

	public function create( Actor $actor ): array {
		SkillService::authorize( $actor );
		$categories = Services::question_categories()->all();
		$made       = array();
		$skipped    = 0;
		Transaction::run(
			static function () use ( $categories, $actor, &$made, &$skipped ): void {
				$made    = array();
				$skipped = 0;
				foreach ( $categories as $category ) {
					$row = Db::row( 'SELECT id, name, state, skill_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'question_categories' ), $category['id'] );
					if ( null === $row || 1 !== (int) $row['state'] ) {
						continue;
					}
					if ( null !== $row['skill_id'] ) {
						++$skipped;
						continue;
					}
					$skill = Services::skills()->create( array( 'name' => (string) $row['name'] ), $actor );
					Db::query( 'UPDATE %i SET skill_id = %d, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), $skill->id, Transaction::now(), (int) $row['id'] );
					$made[] = array(
						'category_id' => (int) $row['id'],
						'skill_id'    => $skill->id,
					);
				}
				if ( array() !== $made ) {
					EffectiveSkill::recompute_all();
				}
			}
		);
		Services::question_categories()->forget();
		Services::skill_repo()->forget();
		return array(
			'made'    => $made,
			'skipped' => $skipped,
		);
	}

	public function undo( array $pairs, Actor $actor ): array {
		SkillService::authorize( $actor );
		$clean = array();
		foreach ( $pairs as $pair ) {
			$category = (int) ( $pair['category_id'] ?? 0 );
			$skill    = (int) ( $pair['skill_id'] ?? 0 );
			if ( $category > 0 && $skill > 0 ) {
				$clean[ $category . ':' . $skill ] = array(
					'category_id' => $category,
					'skill_id'    => $skill,
				);
			}
		}
		if ( count( $clean ) > self::UNDO_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		$undone = array();
		$kept   = array();
		foreach ( $clean as $pair ) {
			try {
				Transaction::run(
					static function () use ( $pair, $actor ): void {
						$category = $pair['category_id'];
						$skill    = $pair['skill_id'];
						$linked   = Db::value( 'SELECT skill_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'question_categories' ), $category );
						if ( (string) $skill !== (string) $linked || null === Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'skills' ), $skill ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unlinked' ) );
						}
						$others  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE skill_id = %d AND id <> %d', Db::table( 'question_categories' ), $skill, $category );
						$prereqs = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE skill_id = %d OR prereq_id = %d', Db::table( 'skill_prereqs' ), $skill, $skill );
						if ( $others > 0 || $prereqs > 0 ) {
							DomainError::raise( ErrorCode::IN_USE, array( 'uses' => array( Uses::line( 'used elsewhere', $others + $prereqs ) ) ) );
						}
						Db::query( 'UPDATE %i SET skill_id = NULL, updated_at = %s WHERE id = %d', Db::table( 'question_categories' ), Transaction::now(), $category );
						Services::skills()->delete( $skill, $actor );
					}
				);
				$undone[] = $pair;
			} catch ( DomainError $e ) {
				unset( $e );
				$kept[] = $pair;
			}
		}
		Services::question_categories()->forget();
		Services::skill_repo()->forget();
		return array(
			'undone' => $undone,
			'kept'   => $kept,
		);
	}
}
