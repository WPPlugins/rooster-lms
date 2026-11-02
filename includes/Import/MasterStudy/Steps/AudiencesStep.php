<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\OrgService;

defined( 'ABSPATH' ) || exit;

final class AudiencesStep extends BaseStep {

	public function key(): string {
		return 'audiences';
	}

	private function source(): array {
		$raw = get_option( Schema::OPT_AUDIENCES, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$slug = is_array( $row ) ? OrgService::slug( (string) ( $row['slug'] ?? '' ) ) : '';
			$name = is_array( $row ) ? trim( GreekEntities::decode( (string) ( $row['label'] ?? '' ) ) ) : '';
			if ( '' === $slug || '' === $name || isset( $out[ $slug ] ) ) {
				continue;
			}
			$specs = array();
			foreach ( (array) ( $row['specialties'] ?? array() ) as $spec ) {
				$spec = OrgService::slug( (string) $spec );
				if ( '' !== $spec ) {
					$specs[] = $spec;
				}
			}
			$specs = array_values( array_unique( $specs ) );
			sort( $specs );
			$out[ $slug ] = array(
				'name'        => $name,
				'specialties' => $specs,
			);
		}
		return $out;
	}

	private function job_roles( array $slugs ): array {
		$out = array();
		foreach ( $this->entries( 'specialty', $slugs ) as $slug => $entry ) {
			$out[ $slug ] = $entry->object_id;
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$items   = $this->source();
		$entries = $this->entries( 'audience', array_keys( $items ) );
		$out     = array(
			'create'            => 0,
			'update'            => 0,
			'unchanged'         => 0,
			'unknown_specialty' => 0,
		);
		$all     = array();
		foreach ( $items as $item ) {
			$all = array_merge( $all, $item['specialties'] );
		}
		$known = array_keys( $this->job_roles( $all ) );
		foreach ( (array) get_option( Schema::OPT_SPECIALTIES, array() ) as $row ) {
			if ( is_array( $row ) && isset( $row['slug'] ) ) {
				$known[] = OrgService::slug( (string) $row['slug'] );
			}
		}
		foreach ( $items as $slug => $item ) {
			$out['unknown_specialty'] += count( array_diff( $item['specialties'], $known ) );
			$entry                     = $entries[ $slug ] ?? null;
			++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( count( $items ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$items = $this->source();
		$slugs = array_keys( $items );
		$start = '' === $after ? 0 : (int) array_search( $after, $slugs, true ) + 1;
		$sum   = array();
		$last  = null;
		foreach ( array_slice( $slugs, $start, max( 1, $limit ) ) as $slug ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one( $c, $slug, $items[ $slug ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $slug;
		}
		$this->totals( $c, $sum );
		if ( null === $last ) {
			return null;
		}
		$index = array_search( $last, $slugs, true );
		return false === $index || $index + 1 >= count( $slugs ) ? null : $last;
	}

	private function one( ImportContext $c, string $slug, array $item ): string {
		$sum   = self::checksum( $item );
		$entry = $this->entry( 'audience', $slug );
		$known = $this->job_roles( $item['specialties'] );
		$roles = array_values( array_unique( array_values( $known ) ) );
		sort( $roles );
		$unknown = count( array_diff( $item['specialties'], array_keys( $known ) ) );
		if ( $unknown > 0 ) {
			$this->finding(
				$c,
				'unknown_specialty',
				ImportObject::AUDIENCE,
				null === $entry ? 0 : $entry->object_id,
				array(
					'step'  => 'audiences',
					'count' => $unknown,
				)
			);
		}
		$existing = null;
		foreach ( Services::audience_repo()->all() as $audience ) {
			if ( ( null !== $entry && $audience->id === $entry->object_id ) || ( null === $entry && $audience->slug === $slug ) ) {
				$existing = $audience;
				break;
			}
		}
		if ( null !== $entry && null !== $existing && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		return (string) Transaction::run(
			function () use ( $c, $slug, $item, $roles, $sum, $entry, $existing ): string {
			$prev = null;
				$mode = $entry->mode ?? LedgerMode::COPIED;
				if ( null === $existing ) {
					$id   = Services::audiences()->create( $item['name'], $slug, $roles, $c->actor )->id;
					$mode = LedgerMode::COPIED;
				} else {
					$id = $existing->id;
					if ( null === $entry ) {
						$mode = LedgerMode::ADOPTED;
						$prev = array(
							'name'         => $existing->name,
							'job_role_ids' => $existing->job_role_ids,
						);
					}
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'audiences' ), $id );
					Db::query( 'UPDATE %i SET name = %s WHERE id = %d', Db::table( 'audiences' ), mb_substr( $item['name'], 0, 190 ), $id );
					self::write_roles( $id, $roles );
					Services::audience_repo()->forget();
				}
				$c->ledger->put( 'audience', $slug, ImportObject::AUDIENCE, $id, $sum, $mode, $prev, $c->run->id );
				return null === $entry ? 'created' : 'updated';
			}
		);
	}

	private static function write_roles( int $id, array $roles ): void {
		global $wpdb;
		Db::query( 'DELETE FROM %i WHERE audience_id = %d', Db::table( 'audience_job_roles' ), $id );
		$values = array();
		foreach ( $roles as $role ) {
			$values[] = SqlPart::of( '(%d, %d)', $id, (int) $role );
		}
		if ( array() !== $values ) {
			Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (audience_id, job_role_id) VALUES ', Db::table( 'audience_job_roles' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::AUDIENCE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				return (array) Transaction::run(
					static function () use ( $entries ): array {
				$done = array();
						foreach ( $entries as $entry ) {
							$done[] = $entry->object_id;
							if ( LedgerMode::ADOPTED === $entry->mode && is_array( $entry->prev ) ) {
								Db::query( 'UPDATE %i SET name = %s WHERE id = %d', Db::table( 'audiences' ), (string) ( $entry->prev['name'] ?? '' ), $entry->object_id );
								self::write_roles( $entry->object_id, array_map( 'intval', (array) ( $entry->prev['job_role_ids'] ?? array() ) ) );
								continue;
							}
							foreach ( array( 'audience_job_roles', 'course_audiences' ) as $table ) {
								Db::query( 'DELETE FROM %i WHERE audience_id = %d', Db::table( $table ), $entry->object_id );
							}
							Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::AUDIENCE, array( $entry->object_id ) );
							Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'audiences' ), $entry->object_id );
						}
						Services::audience_repo()->forget();
						return $done;
					}
				);
			}
		);
	}
}
