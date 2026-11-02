<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\OrgService;

defined( 'ABSPATH' ) || exit;

final class TemplatesStep extends BaseStep {

	public const DETAIL_IDS = 20;

	public function key(): string {
		return 'templates';
	}

	private function templates(): array {
		if ( ! $this->site->has( Schema::TEMPLATES ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, name, is_master, parent_template_id, company_id, is_active FROM %i ORDER BY is_master DESC, id', Schema::table( Schema::TEMPLATES ) ) as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	private function describe( array $row ): array {
		$master = 1 === (int) $row['is_master'] || null === $row['company_id'];
		$org    = $master ? 0 : ( $this->site->orgs_of( array( (int) $row['company_id'] ) )[ (int) $row['company_id'] ] ?? -1 );
		$source = null;
		if ( ! $master && null !== $row['parent_template_id'] && (int) $row['parent_template_id'] > 0 ) {
			$source = $this->entry( 'template', (string) (int) $row['parent_template_id'] )->object_id ?? null;
		}
		$entries = $this->site->has( Schema::TEMPLATE_ENTRIES )
			? Db::rows( 'SELECT specialty, course_id, lesson_id FROM %i WHERE template_id = %d ORDER BY id', Schema::table( Schema::TEMPLATE_ENTRIES ), (int) $row['id'] )
			: array();
		$specs   = array();
		$courses = array();
		$lessons = array();
		foreach ( $entries as $e ) {
			$specs[]   = OrgService::slug( (string) $e['specialty'] );
			$courses[] = (int) $e['course_id'];
			$lessons[] = (int) $e['lesson_id'];
		}
		$roles = array();
		foreach ( $this->entries( 'specialty', array_unique( $specs ) ) as $slug => $entry ) {
			$roles[ $slug ] = $entry->object_id;
		}
		$course_of = Site::objects_of( ObjectType::COURSE, $courses );
		$unit_of   = Site::objects_of( ObjectType::UNIT, array_filter( $lessons ) );
		$placed    = self::placements( array_values( $course_of ), array_values( $unit_of ) );
		$rules     = array();
		$unmapped  = array();
		$stale     = array(
			'unknown_specialty' => 0,
			'stale_course'      => 0,
			'stale_lesson'      => 0,
		);
		foreach ( $entries as $e ) {
			$role   = $roles[ OrgService::slug( (string) $e['specialty'] ) ] ?? 0;
			$course = $course_of[ (int) $e['course_id'] ] ?? 0;
			if ( $role <= 0 ) {
				++$stale['unknown_specialty'];
				continue;
			}
			if ( $course <= 0 ) {
				++$stale['stale_course'];
				continue;
			}
			$lesson = (int) $e['lesson_id'];
			$item   = 0;
			if ( $lesson > 0 ) {
				$item = $placed[ $course . ':' . ( $unit_of[ $lesson ] ?? 0 ) ] ?? 0;
				if ( $item <= 0 ) {
					++$stale['stale_lesson'];
					$unmapped[ $lesson ] = $lesson;
					continue;
				}
			}
			$rules[ $role . ':' . $course . ':' . $item ] = array( $role, $course, $item );
		}
		foreach ( $rules as $key => $rule ) {
			if ( $rule[2] > 0 && isset( $rules[ $rule[0] . ':' . $rule[1] . ':0' ] ) ) {
				unset( $rules[ $key ] );
			}
		}
		ksort( $rules );
		ksort( $unmapped );
		return array(
			'org'      => $org,
			'source'   => $source,
			'name'     => trim( GreekEntities::decode( (string) $row['name'] ) ),
			'active'   => ! $master && 1 === (int) $row['is_active'],
			'rules'    => array_values( $rules ),
			'stale'    => $stale,
			'unmapped' => array_slice( array_values( $unmapped ), 0, self::DETAIL_IDS ),
		);
	}

	private static function placements( array $courses, array $units ): array {
		$courses = Reader::ids( $courses );
		$out     = array();
		if ( array() === $courses ) {
			return $out;
		}
		foreach ( array_chunk( Reader::ids( $units ), Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') AND unit_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ), ItemState::ACTIVE->value ), $courses, $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] = (int) $row['id'];
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$out = array(
			'masters'           => 0,
			'instances'         => 0,
			'rules'             => 0,
			'unknown_specialty' => 0,
			'stale_course'      => 0,
			'stale_lesson'      => 0,
		);
		$all = $this->templates();
		foreach ( $all as $row ) {
			$item = $this->describe( $row );
			++$out[ 0 === $item['org'] ? 'masters' : 'instances' ];
			$out['rules'] += count( $item['rules'] );
			foreach ( $item['stale'] as $k => $n ) {
				$out[ $k ] += $n;
			}
		}
		return new StepCount( count( $all ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$all   = $this->templates();
		$ids   = array_keys( $all );
		$start = '' === $after ? 0 : (int) array_search( (int) $after, $ids, true ) + 1;
		$sum   = array();
		$last  = null;
		foreach ( array_slice( $ids, $start, max( 1, min( $limit, 20 ) ) ) as $id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one( $c, $id, $this->describe( $all[ $id ] ) );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $id;
		}
		$this->totals( $c, $sum );
		if ( null === $last ) {
			return null;
		}
		$index = array_search( $last, $ids, true );
		return false === $index || $index + 1 >= count( $ids ) ? null : (string) $last;
	}

	private function one( ImportContext $c, int $id, array $item ): string {
		if ( $item['org'] < 0 ) {
			$this->finding( $c, 'template_hotel_missing', ImportObject::TEMPLATE, $id );
			return 'skipped';
		}
		if ( $item['org'] > 0 && '' !== Services::org_repo()->deleted_name( (int) $item['org'] ) ) {
			$this->finding( $c, 'template_org_deleted', ImportObject::TEMPLATE, $id );
			return 'skipped';
		}
		foreach ( $item['stale'] as $check => $n ) {
			if ( $n > 0 ) {
				$detail = array( 'count' => $n );
				if ( 'stale_lesson' === $check ) {
					$detail['lessons'] = $item['unmapped'];
				}
				$this->finding( $c, $check, ImportObject::TEMPLATE, $id, $detail );
			}
		}
		$sum   = self::checksum( $item );
		$entry = $this->entry( 'template', (string) $id );
		$have  = null === $entry ? null : Services::access_rule_repo()->template( $entry->object_id );
		if ( null !== $entry && null !== $have && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		Transaction::run(
			static function () use ( $c, $id, $item, $sum, $have ): int {
				global $wpdb;
				$org  = (int) $item['org'];
				$name = mb_substr( '' !== $item['name'] ? (string) $item['name'] : 'Template ' . $id, 0, 190 );
				$now  = Transaction::now();
				if ( $org > 0 ) {
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org );
				}
				if ( null === $have ) {
					if ( null === $item['source'] ) {
						Db::query( 'INSERT INTO %i (org_id, source_id, name, updated_at) VALUES (%d, NULL, %s, %s)', Db::table( 'access_templates' ), $org, $name, $now );
					} else {
						Db::query( 'INSERT INTO %i (org_id, source_id, name, updated_at) VALUES (%d, %d, %s, %s)', Db::table( 'access_templates' ), $org, (int) $item['source'], $name, $now );
					}
					$template_id = Db::insert_id();
				} else {
					$template_id = $have->id;
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'access_templates' ), $template_id );
					Db::query( 'UPDATE %i SET name = %s, updated_at = %s WHERE id = %d', Db::table( 'access_templates' ), $name, $now, $template_id );
				}
				Db::query( 'DELETE FROM %i WHERE template_id = %d', Db::table( 'access_rules' ), $template_id );
				foreach ( array_chunk( (array) $item['rules'], 500 ) as $chunk ) {
					$values = array();
					foreach ( $chunk as $rule ) {
						$values[] = SqlPart::of( '(%d, %d, %d, %d)', $template_id, (int) $rule[0], (int) $rule[1], (int) $rule[2] );
					}
					Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (template_id, job_role_id, course_id, item_id) VALUES ', Db::table( 'access_rules' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				if ( $org > 0 && $item['active'] ) {
					Db::query( 'UPDATE %i SET access_tpl_id = %d WHERE id = %d', Db::table( 'orgs' ), $template_id, $org );
				}
				$c->ledger->put( 'template', (string) $id, ImportObject::TEMPLATE, $template_id, $sum, LedgerMode::COPIED, null, $c->run->id );
				return $template_id;
			}
		);
		if ( (int) $item['org'] > 0 ) {
			Services::org_repo()->forget( (int) $item['org'] );
		}
		Services::programme_gate()->forget();
		return null === $entry ? 'created' : 'updated';
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::TEMPLATE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
				Transaction::run(
					static function () use ( $ids ): void {
				Db::query( 'UPDATE %i SET access_tpl_id = NULL WHERE access_tpl_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'orgs' ) ), $ids ) );
						Db::query( 'DELETE FROM %i WHERE template_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'access_rules' ) ), $ids ) );
						Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'access_templates' ) ), $ids ) );
						Services::strings()->delete_objects( TextObject::TEMPLATE, $ids );
					}
				);
				Services::programme_gate()->forget();
				return $ids;
			},
			100
		);
	}
}
