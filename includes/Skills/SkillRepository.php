<?php

namespace RoosterLMS\Skills;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class SkillRepository {

	private ?array $all = null;

	private ?array $prereqs = null;

	public function all(): array {
		if ( null === $this->all ) {
			$this->all = array();
			foreach ( Db::rows( 'SELECT id, uuid, parent_id, slug, name, code, framework, level_label, default_time_sec, mastery_theta, state, position, created_at, updated_at FROM %i ORDER BY parent_id, position, id', Db::table( 'skills' ) ) as $row ) {
				$skill                   = Skill::from_row( $row );
				$this->all[ $skill->id ] = $skill;
			}
		}
		return $this->all;
	}

	public function active(): array {
		return array_filter( $this->all(), static fn( Skill $s ): bool => $s->is_active() );
	}

	public function get( int $id ): ?Skill {
		return $id > 0 ? ( $this->all()[ $id ] ?? null ) : null;
	}

	public function by_uuid( string $uuid ): ?Skill {
		$uuid = strtolower( trim( $uuid ) );
		if ( '' === $uuid ) {
			return null;
		}
		foreach ( $this->all() as $skill ) {
			if ( strtolower( $skill->uuid ) === $uuid ) {
				return $skill;
			}
		}
		return null;
	}

	public function tree(): array {
		$children = array();
		$all      = $this->all();
		foreach ( $all as $skill ) {
			$parent                = isset( $all[ $skill->parent_id ] ) ? $skill->parent_id : 0;
			$children[ $parent ][] = $skill;
		}
		$out  = array();
		$walk = static function ( int $parent_id, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent_id ] ?? array() as $skill ) {
				$out[] = array(
					'skill' => $skill,
					'depth' => $depth,
				);
				if ( $depth < 64 ) {
					$walk( $skill->id, $depth + 1 );
				}
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	public function names( array $ids, string $lang = '' ): array {
		$all      = $this->all();
		$defaults = array();
		foreach ( $ids as $id ) {
			if ( isset( $all[ (int) $id ] ) ) {
				$defaults[ (int) $id ] = $all[ (int) $id ]->name;
			}
		}
		if ( array() === $defaults || '' === $lang ) {
			return $defaults;
		}
		return Services::strings()->translate_many( TextObject::SKILL, $defaults, $lang );
	}

	public function path_label( int $id, string $lang = '' ): string {
		$all   = $this->all();
		$chain = array();
		$seen  = array();
		while ( isset( $all[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			array_unshift( $chain, $id );
			$id = $all[ $id ]->parent_id;
		}
		$names = $this->names( $chain, $lang );
		return implode( ' › ', array_map( static fn( int $i ): string => $names[ $i ] ?? '', $chain ) );
	}

	public function descendants( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array_fill_keys( $ids, array() );
		foreach ( Db::rows( SqlPart::of( 'SELECT ancestor_id, descendant_id FROM %i WHERE ancestor_id IN (', Db::table( 'skill_paths' ) )->add( SqlPart::in_list( $ids ) )->add( ') ORDER BY ancestor_id, depth, descendant_id' ) ) as $row ) {
			$out[ (int) $row['ancestor_id'] ][] = (int) $row['descendant_id'];
		}
		return $out;
	}

	public function prereqs(): array {
		if ( null === $this->prereqs ) {
			$this->prereqs = array();
			foreach ( Db::rows( 'SELECT skill_id, prereq_id FROM %i ORDER BY skill_id, prereq_id', Db::table( 'skill_prereqs' ) ) as $row ) {
				$this->prereqs[ (int) $row['skill_id'] ][] = (int) $row['prereq_id'];
			}
		}
		return $this->prereqs;
	}

	public function question_counts(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT eff_skill_id, COUNT(*) AS n FROM %i WHERE eff_skill_id > 0 AND state IN (1, 4) GROUP BY eff_skill_id', Db::table( 'questions' ) ) as $row ) {
			$out[ (int) $row['eff_skill_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function forget(): void {
		$this->all     = null;
		$this->prereqs = null;
	}
}
