<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\OrgService;

defined( 'ABSPATH' ) || exit;

final class JobRolesStep extends BaseStep {

	public function key(): string {
		return 'job_roles';
	}

	private function source(): array {
		$raw = get_option( Schema::OPT_SPECIALTIES, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$slug  = is_array( $row ) ? OrgService::slug( (string) ( $row['slug'] ?? '' ) ) : '';
			$label = is_array( $row ) ? trim( (string) ( $row['label'] ?? '' ) ) : '';
			if ( '' === $slug || '' === $label || isset( $out[ $slug ] ) ) {
				continue;
			}
			$out[ $slug ] = array(
				'label'  => $label,
				'string' => null,
			);
		}
		foreach ( $this->site->strings( 'Specialty', array_keys( $out ) ) as $slug => $string ) {
			if ( isset( $out[ $slug ] ) ) {
				$out[ $slug ]['string'] = $string;
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$items   = $this->source();
		$entries = $this->entries( 'specialty', array_keys( $items ) );
		$out     = array(
			'create'       => 0,
			'update'       => 0,
			'unchanged'    => 0,
			'translations' => 0,
		);
		foreach ( $items as $slug => $item ) {
			list( $name, $others ) = $this->names( $item['label'], $item['string'] );
			$out['translations']  += count( $others );
			$entry                 = $entries[ $slug ] ?? null;
			$sum                   = self::checksum( array( $slug, $name, $others ) );
			++$out[ null === $entry ? 'create' : ( $entry->checksum === $sum ? 'unchanged' : 'update' ) ];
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
		$slice = array_slice( $slugs, $start, max( 1, $limit ) );
		$sum   = array();
		$last  = null;
		foreach ( $slice as $slug ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one( $c, $slug, $items[ $slug ]['label'], $items[ $slug ]['string'] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $slug;
		}
		$this->totals( $c, $sum );
		if ( null === $last ) {
			return null;
		}
		$next = array_search( $last, $slugs, true );
		return false === $next || $next + 1 >= count( $slugs ) ? null : $last;
	}

	private function one( ImportContext $c, string $slug, string $label, ?array $wpml ): string {
		list( $name, $others ) = $this->names( $label, $wpml );
		$sum                   = self::checksum( array( $slug, $name, $others ) );
		$entry                 = $this->entry( 'specialty', $slug );
		$repo                  = Services::job_role_repo();
		$existing              = null !== $entry ? ( $repo->get_many( array( $entry->object_id ) )[ $entry->object_id ] ?? null ) : $repo->find_by_slug( $slug );
		if ( null !== $entry && null !== $existing && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		return (string) Transaction::run(
			function () use ( $c, $slug, $name, $others, $sum, $entry, $existing ): string {
				$prev = null;
				$mode = $entry->mode ?? LedgerMode::COPIED;
				if ( null === $existing ) {
					$role = Services::job_roles()->create( $name, $slug, $c->actor );
					$mode = LedgerMode::COPIED;
				} else {
					$role = $existing;
					if ( null === $entry ) {
						$mode = LedgerMode::ADOPTED;
						$prev = array( 'name' => $existing->name );
					}
					if ( $existing->name !== $name ) {
						$role = Services::job_roles()->rename( $existing->id, $name, $c->actor );
					}
				}
				foreach ( $others as $lang => $value ) {
					Services::strings()->set( TextObject::JOB_ROLE, $role->id, 'name', $lang, $value, $c->actor );
				}
				$c->ledger->put( 'specialty', $slug, ImportObject::JOB_ROLE, $role->id, $sum, $mode, $prev, $c->run->id );
				return null === $entry ? 'created' : 'updated';
			}
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::JOB_ROLE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				return (array) Transaction::run(
					static function () use ( $entries ): array {
				$copied = array();
						$done   = array();
						foreach ( $entries as $entry ) {
							$done[] = $entry->object_id;
							if ( LedgerMode::ADOPTED === $entry->mode && isset( $entry->prev['name'] ) ) {
								Db::query( 'UPDATE %i SET name = %s WHERE id = %d', Db::table( 'job_roles' ), (string) $entry->prev['name'], $entry->object_id );
							} elseif ( LedgerMode::COPIED === $entry->mode ) {
								$copied[] = $entry->object_id;
							}
						}
						if ( array() !== $copied ) {
							foreach ( array( 'audience_job_roles', 'access_rules', 'org_job_roles' ) as $table ) {
								Db::query( 'DELETE FROM %i WHERE job_role_id IN (' . implode( ',', array_fill( 0, count( $copied ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $copied ) );
							}
							Db::query( 'UPDATE %i SET job_role_id = NULL WHERE job_role_id IN (' . implode( ',', array_fill( 0, count( $copied ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ) ), $copied ) );
							Services::strings()->delete_objects( TextObject::JOB_ROLE, $copied );
							Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $copied ), '%d' ) ) . ')', array_merge( array( Db::table( 'job_roles' ) ), $copied ) );
						}
						Services::job_role_repo()->forget();
						Services::programme_gate()->forget();
						return $done;
					}
				);
			}
		);
	}
}
