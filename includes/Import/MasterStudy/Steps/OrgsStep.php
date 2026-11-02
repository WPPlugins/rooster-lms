<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\OrgStructure;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Import\UndoGuard;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgService;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldRules;
use RoosterLMS\Orgs\Registration\FieldSet;

defined( 'ABSPATH' ) || exit;

final class OrgsStep extends BaseStep implements UndoGuard {

	private const META = array(
		Schema::HOTEL_LOGO,
		Schema::HOTEL_COLOR,
		Schema::HOTEL_DISPLAY,
		Schema::HOTEL_FOOTER,
		Schema::HOTEL_MAX_USERS,
		Schema::HOTEL_REQUIRED,
		Schema::HOTEL_SPECIALTIES,
		Schema::HOTEL_LOCATIONS,
	);

	public function key(): string {
		return 'orgs';
	}

	public static function taken_ids( Site $site ): array {
		$homes = array_map( static fn( Group $g ): int => $g->home, $site->hotels() );
		if ( array() === $homes ) {
			return array();
		}
		$taken = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $homes ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'orgs' ) ), $homes ) ) );
		$ours  = $site->orgs_of( $taken );
		$out   = array();
		foreach ( $taken as $id ) {
			if ( ( $ours[ $id ] ?? 0 ) !== $id ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	private function describe( Group $group, array $meta, array $posts ): array {
		$home   = $group->home;
		$m      = $meta[ $home ] ?? array();
		$names  = array();
		$locs   = array();
		$strset = array();
		foreach ( $group->members as $lang => $id ) {
			if ( $id !== $home && isset( $posts[ $id ] ) ) {
				$names[ $lang ] = GreekEntities::decode( $posts[ $id ]['title'] );
			}
		}
		$addresses = array();
		foreach ( is_array( $m[ Schema::HOTEL_LOCATIONS ] ?? null ) ? $m[ Schema::HOTEL_LOCATIONS ] : array() as $loc ) {
			$id   = is_array( $loc ) ? sanitize_title( (string) ( $loc['id'] ?? '' ) ) : '';
			$name = is_array( $loc ) ? trim( GreekEntities::decode( (string) ( $loc['name'] ?? '' ) ) ) : '';
			if ( '' !== $id && '' !== $name && ! isset( $locs[ $id ] ) ) {
				$locs[ $id ] = $name;
				$strset[]    = $home . ':' . $id;
				$addresses[ $id ] = is_scalar( $loc['address'] ?? null ) ? trim( GreekEntities::decode( (string) $loc['address'] ) ) : '';
			}
		}
		$loc_strings = $this->site->strings( 'Location', $strset );
		$loc_names   = array();
		foreach ( $locs as $id => $name ) {
			$pair = $this->names( $name, $loc_strings[ $home . ':' . $id ] ?? null );
			if ( '' !== $addresses[ $id ] ) {
				$pair[] = $addresses[ $id ];
			}
			$loc_names[ $id ] = $pair;
		}
		$required = $m[ Schema::HOTEL_REQUIRED ] ?? null;
		$fields   = null;
		if ( is_array( $required ) ) {
			$fields = array();
			foreach ( $required as $field ) {
				$field    = 'specialty' === $field ? 'job_role' : (string) $field;
				$fields[] = $field;
			}
			$fields = array_values( array_intersect( FieldSet::LEGACY, $fields ) );
		}
		$specs = array();
		foreach ( (array) ( $m[ Schema::HOTEL_SPECIALTIES ] ?? array() ) as $spec ) {
			$spec = OrgService::slug( (string) $spec );
			if ( '' !== $spec ) {
				$specs[] = $spec;
			}
		}
		$specs = array_values( array_unique( $specs ) );
		sort( $specs );
		return array(
			'members'   => $group->members,
			'name'      => trim( GreekEntities::decode( $posts[ $home ]['title'] ?? '' ) ),
			'slug'      => (string) ( $posts[ $home ]['slug'] ?? '' ),
			'names'     => $names,
			'logo'      => Reader::int( $m[ Schema::HOTEL_LOGO ] ?? 0 ),
			'color'     => Reader::str( $m[ Schema::HOTEL_COLOR ] ?? '' ),
			'display'   => trim( GreekEntities::decode( Reader::str( $m[ Schema::HOTEL_DISPLAY ] ?? '' ) ) ),
			'footer'    => GreekEntities::decode( is_scalar( $m[ Schema::HOTEL_FOOTER ] ?? '' ) ? (string) ( $m[ Schema::HOTEL_FOOTER ] ?? '' ) : '' ),
			'seats'     => Reader::int( $m[ Schema::HOTEL_MAX_USERS ] ?? 0 ),
			'required'  => $fields,
			'specs'     => $specs,
			'locations' => $loc_names,
		);
	}

	private function describe_many( array $groups ): array {
		global $wpdb;
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$ids   = Reader::ids( $ids );
		$posts = array();
		foreach ( array_chunk( $ids, Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_title, post_name FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
				$posts[ (int) $row['ID'] ] = array(
					'title' => (string) $row['post_title'],
					'slug'  => (string) $row['post_name'],
				);
			}
		}
		$meta = Reader::post_meta( array_map( static fn( Group $g ): int => $g->home, $groups ), self::META );
		$out  = array();
		foreach ( $groups as $group ) {
			$out[ $group->home ] = $this->describe( $group, $meta, $posts );
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->site->hotels();
		$info    = $this->describe_many( $groups );
		$entries = $this->entries( 'hotel', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$out     = array(
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'posts'     => 0,
			'locations' => 0,
		);
		foreach ( $groups as $group ) {
			$item              = $info[ $group->home ];
			$entry             = $entries[ (string) $group->home ] ?? null;
			$out['posts']     += count( $group->members );
			$out['locations'] += count( $item['locations'] );
			++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		$out['taken'] = count( self::taken_ids( $this->site ) );
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->hotels(), $after, min( $limit, 20 ) );
		if ( array() === $page ) {
			return null;
		}
		$info = $this->describe_many( $page );
		$sum  = array();
		$last = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one( $c, $group, $info[ $group->home ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $group->home;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $item ): string {
		$id    = $group->home;
		$sum   = self::checksum( $item );
		$entry = $this->entry( 'hotel', (string) $id );
		$org   = Services::org_repo()->get( $id );
		if ( null === $org && '' !== Services::org_repo()->deleted_name( $id ) ) {
			$this->finding( $c, 'org_deleted', ImportObject::ORG, $id );
			return 'skipped';
		}
		$units = array() !== (array) $item['locations'];
		if ( null !== $entry && null !== $org && $entry->checksum === $sum ) {
			OrgStructure::settle( $c, $id, $units, $entry->run_id );
			return 'unchanged';
		}
		if ( null !== $org && null === $entry ) {
			$this->finding( $c, 'org_id_taken', ImportObject::ORG, $id );
			return 'skipped';
		}
		$name = '' !== $item['name'] ? $item['name'] : 'Hotel ' . $id;
		if ( null === $org ) {
			Transaction::run(
				function () use ( $c, $id, $name, $item, $group, $units ): void {
					Services::orgs()->create_with_id( $id, $name, (string) $item['slug'], $c->actor, OrgStructure::base( $units ) );
					foreach ( $group->ids() as $post_id ) {
						$c->ledger->put( 'hotel', (string) $post_id, ImportObject::ORG, $id, '', LedgerMode::COPIED, null, $c->run->id );
					}
				}
			);
		} elseif ( mb_substr( sanitize_text_field( $name ), 0, 190 ) !== $org->name ) {
			Services::orgs()->update( $id, $name, $org->slug, $c->actor );
		}
		Services::org_repo()->forget( $id );
		$org = Services::org_repo()->get( $id );
		if ( null === $org ) {
			return 'skipped';
		}
		Services::orgs()->set_details( $id, $item['seats'] > 0 ? (int) $item['seats'] : null, $org->timezone, $org->lang, $c->actor );
		$logo = (int) $item['logo'];
		if ( $logo > 0 && ( 'attachment' !== get_post_type( $logo ) || ! wp_attachment_is_image( $logo ) ) ) {
			$this->finding( $c, 'logo_missing', ImportObject::ORG, $id, array( 'attachment' => $logo ) );
			$logo = 0;
		}
		$color = OrgService::color( (string) $item['color'] );
		if ( null === $color ) {
			$this->finding( $c, 'bad_color', ImportObject::ORG, $id );
			$color = '';
		}
		Services::orgs()->set_branding( $id, $logo > 0 ? $logo : null, $color, (string) $item['footer'], $org->settings->sender_name, $c->actor );
		$patch = array(
			'display_name'       => (string) $item['display'],
			'instructor_reports' => true,
		);
		if ( is_array( $item['required'] ) && ! OrgSettings::regf_ready() ) {
			$patch['required_fields'] = $item['required'];
		}
		Services::orgs()->update_settings( $id, $patch, $c->actor );
		foreach ( (array) $item['names'] as $lang => $value ) {
			if ( '' !== trim( (string) $value ) ) {
				Services::strings()->set( TextObject::ORG, $id, 'name', (string) $lang, (string) $value, $c->actor );
			}
		}
		$this->job_roles( $c, $id, (array) $item['specs'] );
		OrgStructure::settle( $c, $id, $units, $entry->run_id ?? $c->run->id, true );
		$this->locations( $c, $id, (array) $item['locations'] );
		OrgStructure::settle( $c, $id, $units, $entry->run_id ?? $c->run->id );
		if ( is_array( $item['required'] ) && OrgSettings::regf_ready() ) {
			$this->registration( $c, $id, $item['required'] );
		}
		Transaction::run(
			function () use ( $c, $id, $group, $sum ): void {
				foreach ( $group->ids() as $post_id ) {
					$c->ledger->put( 'hotel', (string) $post_id, ImportObject::ORG, $id, $sum, LedgerMode::COPIED, null, $c->run->id );
				}
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private function registration( ImportContext $c, int $org_id, array $required ): void {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return;
		}
		$stored = FieldSet::for_settings( $org->settings );
		$legacy = FieldSet::from_legacy( $required, $org->settings );
		if ( ! $stored->stored && FieldSet::legacy_is_default( $required ) ) {
			return;
		}
		$entries = array();
		foreach ( $stored->entries as $def ) {
			$entries[] = FieldDef::CORE === $def->entry && in_array( $def->core, array( 'first_name', 'last_name', 'job_role' ), true ) ? ( $legacy->core( $def->core ) ?? $def ) : $def;
		}
		$merged  = $stored->with( $entries, null, $legacy->place );
		$roles   = $merged->core_required( 'job_role' ) ? count( Services::job_role_repo()->for_org( $org_id ) ) : 1;
		$settled = FieldRules::settle( $merged, $org->settings, $roles )['set'];
		$before  = $stored->to_array();
		$after   = $settled->to_array();
		unset( $before['rev'], $after['rev'] );
		if ( $before === $after ) {
			return;
		}
		Services::orgs()->update_settings( $org_id, array( 'registration' => $settled->with( $settled->entries, $stored->rev + 1 )->to_array() ), $c->actor );
	}

	private function job_roles( ImportContext $c, int $org_id, array $specs ): void {
		$known = array();
		foreach ( $this->entries( 'specialty', $specs ) as $entry ) {
			$known[] = $entry->object_id;
		}
		$known = Reader::ids( $known );
		if ( count( $known ) < count( $specs ) ) {
			$this->finding(
				$c,
				'unknown_specialty',
				ImportObject::ORG,
				$org_id,
				array(
					'step'  => 'orgs',
					'count' => count( $specs ) - count( $known ),
				)
			);
		}
		Transaction::run(
			static function () use ( $org_id, $known ): void {
				global $wpdb;
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
				if ( array() === $known ) {
					Db::query( 'DELETE FROM %i WHERE org_id = %d', Db::table( 'org_job_roles' ), $org_id );
					return;
				}
				Db::query( 'DELETE FROM %i WHERE org_id = %d AND job_role_id NOT IN (' . implode( ',', array_fill( 0, count( $known ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_job_roles' ), $org_id ), $known ) );
				$values = array();
				foreach ( $known as $role ) {
					$values[] = SqlPart::of( '(%d, %d)', $org_id, $role );
				}
				Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (org_id, job_role_id) VALUES ', Db::table( 'org_job_roles' ) )->add( SqlPart::join( ', ', $values ) ) );
			}
		);
		Services::job_role_repo()->forget();
		Services::programme_gate()->forget();
	}

	private function locations( ImportContext $c, int $org_id, array $locs ): void {
		$keys    = array_map( static fn( $id ): string => $org_id . ':' . $id, array_keys( $locs ) );
		$entries = $this->entries( 'location', $keys );
		foreach ( $locs as $loc_id => $pair ) {
			list( $name, $others ) = $pair;
			$address               = (string) ( $pair[2] ?? '' );
			$key                   = $org_id . ':' . $loc_id;
			$sum                   = self::checksum( $pair );
			$entry                 = $entries[ $key ] ?? null;
			$existing              = null === $entry ? null : Services::location_repo()->get( $entry->object_id );
			if ( null !== $entry && null !== $existing && $entry->checksum === $sum ) {
				continue;
			}
			Transaction::run(
				function () use ( $c, $org_id, $key, $name, $others, $address, $sum, $existing ): void {
					if ( null === $existing ) {
						$location = Services::locations()->create( $org_id, $name, $c->actor, $address );
					} elseif ( $existing->name !== $name || $existing->address !== $address ) {
						$location = Services::locations()->rename( $existing->id, $name, $c->actor, $address );
					} else {
						$location = $existing;
					}
					foreach ( $others as $lang => $value ) {
						Services::strings()->set( TextObject::LOCATION, $location->id, 'name', (string) $lang, (string) $value, $c->actor );
					}
					$c->ledger->put( 'location', $key, ImportObject::LOCATION, $location->id, $sum, LedgerMode::COPIED, null, $c->run->id );
				}
			);
		}
	}

	public function before_undo( ImportContext $c ): void {
		$blocked = array();
		$seen    = array();
		$after   = 0;
		do {
			$entries = $c->ledger->of_run( $c->run->id, ImportObject::ORG, $after, 200 );
			foreach ( $entries as $entry ) {
				$org_id = (int) $entry->object_id;
				if ( $org_id <= 0 || isset( $seen[ $org_id ] ) ) {
					continue;
				}
				$seen[ $org_id ] = true;
				$keys            = array_map( static fn( array $b ): string => $b['key'], OrgDeletion::addon_blockers( $org_id ) );
				if ( array() !== $keys ) {
					$blocked[ $org_id ] = $keys;
				}
			}
			$after = array() === $entries ? $after : (int) end( $entries )->object_id;
			$full  = 200 === count( $entries );
		} while ( $full );
		if ( array() === $blocked ) {
			return;
		}
		foreach ( $blocked as $org_id => $keys ) {
			$this->finding( $c, 'undo_org_blocked', ImportObject::ORG, $org_id, array( 'blockers' => $keys ) );
		}
		$undo_run = (int) ( $c->options['undo_run'] ?? 0 );
		if ( $undo_run > 0 ) {
			Services::runs()->add_totals(
				$undo_run,
				array(
					'blocked_orgs' => count( $blocked ),
					'error'        => array(
						'code'   => ErrorCode::INVALID->value,
						'detail' => 'org_delete_blocked',
					),
				)
			);
		}
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason'   => 'org_delete_blocked',
				'org_ids'  => array_keys( $blocked ),
				'blockers' => $blocked,
			)
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::ORG, $cur, $deadline, static fn( array $entries ): array => self::delete_orgs( $entries, (int) ( $c->options['undo_run'] ?? $c->run->id ), (int) ( $c->options['undo_actor'] ?? $c->run->actor_id ) ), 10 ),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::LOCATION,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Services::strings()->delete_objects( TextObject::LOCATION, $ids );
						Services::location_repo()->forget();
						return $ids;
					},
					200
				),
			)
		);
	}

	public static function delete_orgs( array $entries, int $run_id = 0, int $actor_id = 0 ): array {
		$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
		foreach ( $ids as $org_id ) {
			OrgDeletion::deleting( $org_id, OrgDeletion::context( $org_id, $run_id ), $actor_id );
			Transaction::run(
				static function () use ( $org_id, $actor_id ): void {
				$totals    = array();
					$templates = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE org_id = %d ORDER BY id FOR UPDATE', Db::table( 'access_templates' ), $org_id ) );
					$locations = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE org_id = %d AND depth > 0 ORDER BY id FOR UPDATE', Db::table( 'org_units' ), $org_id ) );
					if ( array() !== $templates ) {
						Db::query( 'DELETE FROM %i WHERE template_id IN (' . implode( ',', array_fill( 0, count( $templates ), '%d' ) ) . ')', array_merge( array( Db::table( 'access_rules' ) ), $templates ) );
						Services::strings()->delete_objects( TextObject::TEMPLATE, $templates );
					}
					Services::strings()->delete_objects( TextObject::LOCATION, $locations );
					Uses::deleted( Uses::ORG, $org_id );
					$totals['org_unit_paths']      = Db::query( 'DELETE p FROM %i p JOIN %i u ON u.id = p.descendant_id WHERE u.org_id = %d', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $org_id );
					$totals['offering_enrolments'] = Db::query( 'DELETE oe FROM %i oe JOIN %i o ON o.id = oe.offering_id WHERE o.org_id = %d', Db::table( 'offering_enrolments' ), Db::table( 'offerings' ), $org_id );
					$totals['cohort_members']      = Db::query( 'DELETE cm FROM %i cm JOIN %i c ON c.id = cm.cohort_id WHERE c.org_id = %d', Db::table( 'cohort_members' ), Db::table( 'cohorts' ), $org_id );
					$totals['member_placements'] = Services::placement_repo()->delete_for_org( $org_id );
					foreach ( array( 'access_templates', 'org_members', 'org_locations', 'org_units', 'org_unit_catalogue', 'role_assignments', 'offerings', 'cohorts', 'assessment_policies', 'org_job_roles', 'org_catalogue', 'grants', 'org_course_stats', 'notifications', 'events' ) as $table ) {
						$totals[ $table ] = Db::query( 'DELETE FROM %i WHERE org_id = %d', Db::table( $table ), $org_id );
					}
					$totals['unit_stats'] = UnitStats::delete_org( $org_id );
					$totals['orgs']       = Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'orgs' ), $org_id );
					$totals               = array_filter( $totals );
					Transaction::after_commit(
						static function () use ( $org_id, $totals, $actor_id ): void {
							OrgDeletion::deleted( $org_id, $totals, 0, $actor_id );
						}
					);
				}
			);
			Services::org_repo()->forget( $org_id );
			\RoosterLMS\Orgs\OrgUnitRepository::bump( $org_id );
		}
		Services::member_repo()->forget_all();
		Services::placement_repo()->forget();
		Services::location_repo()->forget();
		Services::visibility()->forget();
		Services::visibility()->bump( true );
		OrgScope::forget();
		return $ids;
	}
}
