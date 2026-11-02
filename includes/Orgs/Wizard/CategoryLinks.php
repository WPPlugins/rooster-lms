<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Messages\Events;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class CategoryLinks {

	public const SETTINGS_KEY = 'source_categories';

	private const CACHE_KEY = 'ow_category_links';

	private static bool $registered = false;

	private static ?array $entries = null;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_filing_changed', array( self::class, 'on_filing_changed' ), 20, 3 );
		add_action( 'rooster_lms_category_changed', array( self::class, 'on_category_changed' ), 20, 2 );
		add_action( 'rooster_lms_course_state_changed', array( self::class, 'on_course_state_changed' ), 20, 3 );
		add_action( 'rooster_lms_org_deleted', array( self::class, 'forget' ) );
		add_action( 'rooster_lms_org_created', array( self::class, 'forget' ) );
	}

	public static function org_for( int $category_id ): int {
		return (int) ( self::linked()[ $category_id ] ?? 0 );
	}

	public static function linked(): array {
		return array_map( static fn( array $e ): int => $e['org'], self::entries() );
	}

	public static function entries(): array {
		if ( null !== self::$entries ) {
			return self::$entries;
		}
		$cached = wp_cache_get( self::CACHE_KEY, \RoosterLMS\Orgs\OrgUnitRepository::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			self::$entries = $cached;
			return $cached;
		}
		global $wpdb;
		$rows = Db::rows(

				'SELECT id, settings FROM %i WHERE status IN (%d, %d, %d) AND settings LIKE %s ORDER BY id /* outside-tx */',
				Db::table( 'orgs' ),
				OrgStatus::ACTIVE->value,
				OrgStatus::SUSPENDED->value,
				OrgStatus::ARCHIVED->value,
				'%' . $wpdb->esc_like( self::SETTINGS_KEY ) . '%'

		);
		$out  = array();
		foreach ( $rows as $row ) {
			foreach ( (array) OrgSettings::from_json( null === $row['settings'] ? null : (string) $row['settings'] )->source_categories as $entry ) {
				if ( ! isset( $out[ (int) $entry['id'] ] ) ) {
					$out[ (int) $entry['id'] ] = array(
						'org'     => (int) $row['id'],
						'subtree' => (bool) $entry['subtree'],
					);
				}
			}
		}
		self::$entries = $out;
		if ( ! Transaction::in_transaction() ) {
			wp_cache_set( self::CACHE_KEY, $out, \RoosterLMS\Orgs\OrgUnitRepository::CACHE_GROUP, HOUR_IN_SECONDS );
		}
		return $out;
	}

	public static function forget(): void {
		self::$entries = null;
		wp_cache_delete( self::CACHE_KEY, \RoosterLMS\Orgs\OrgUnitRepository::CACHE_GROUP );
	}

	public static function link( int $org_id, int $category_id, bool $subtree, Actor $actor ): void {
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::forget();
		$holder = self::org_for( $category_id );
		if ( $holder > 0 && $holder !== $org_id ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'category_linked',
					'org_id' => $holder,
				)
			);
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$list  = (array) $org->settings->source_categories;
		$found = false;
		foreach ( $list as $i => $entry ) {
			if ( (int) $entry['id'] === $category_id ) {
				$found               = true;
				$list[ $i ]['subtree'] = $subtree;
			}
		}
		if ( ! $found ) {
			$list[] = array(
				'id'      => $category_id,
				'subtree' => $subtree,
			);
		}
		Services::orgs()->update_settings( $org_id, array( self::SETTINGS_KEY => array_values( $list ) ), $actor );
		self::forget();
		Transaction::after_commit( array( self::class, 'forget' ) );
	}

	public static function unlink( int $org_id, int $category_id, Actor $actor ): void {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return;
		}
		$list = (array) $org->settings->source_categories;
		$keep = array_values( array_filter( $list, static fn( array $e ): bool => (int) $e['id'] !== $category_id ) );
		if ( count( $keep ) === count( $list ) ) {
			return;
		}
		Services::orgs()->update_settings( $org_id, array( self::SETTINGS_KEY => array() === $keep ? null : $keep ), $actor );
		self::forget();
		Transaction::after_commit( array( self::class, 'forget' ) );
	}

	public static function orgs_covering( array $category_ids ): array {
		$entries = self::entries();
		if ( array() === $entries || array() === $category_ids ) {
			return array();
		}
		$out    = array();
		$chains = Services::category_repo()->ancestor_ids_many( array_values( array_unique( array_map( 'intval', $category_ids ) ) ) );
		foreach ( $chains as $category_id => $chain ) {
			foreach ( $chain as $ancestor ) {
				$entry = $entries[ (int) $ancestor ] ?? null;
				if ( null !== $entry && ( (int) $ancestor === (int) $category_id || $entry['subtree'] ) ) {
					$out[ $entry['org'] ] = true;
				}
			}
		}
		return $out;
	}

	public static function on_filing_changed( $type, $object_id, $added ): void {
		if ( 'course' !== $type || ! is_array( $added ) || array() === $added ) {
			return;
		}
		self::join( array( (int) $object_id ), self::orgs_covering( array_map( 'intval', $added ) ) );
	}

	public static function on_course_state_changed( $course_id, $old_state, $new_state ): void {
		unset( $old_state );
		if ( ObjectState::ACTIVE->value !== (int) $new_state || array() === self::entries() ) {
			return;
		}
		$filing = Services::category_repo()->filings( ObjectType::COURSE, array( (int) $course_id ) )[ (int) $course_id ] ?? array();
		self::join( array( (int) $course_id ), self::orgs_covering( array_map( 'intval', (array) $filing ) ) );
	}

	public static function on_category_changed( $category_id, $change ): void {
		$category_id = (int) $category_id;
		if ( array() === self::entries() ) {
			return;
		}
		if ( 'deleted' === $change ) {
			$org = self::org_for( $category_id );
			if ( $org > 0 ) {
				Events::silently( static fn() => self::unlink( $org, $category_id, Actor::system() ) );
			}
			return;
		}
		if ( 'moved' !== $change ) {
			return;
		}
		Services::category_repo()->forget();
		$ids = Services::category_repo()->subtree_ids( $category_id );
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$rows = Db::rows(
			SqlPart::of( 'SELECT co.category_id, co.object_id FROM %i co JOIN %i c ON c.id = co.object_id AND c.state = %d WHERE co.object_type = %d', Db::table( 'category_objects' ), Db::table( 'courses' ), ObjectState::ACTIVE->value, ObjectType::COURSE->value )->add( SqlPart::and_in( 'co.category_id', $ids ) )->add( ' /* outside-tx */' )
		);
		$by_category = array();
		foreach ( $rows as $row ) {
			$by_category[ (int) $row['category_id'] ][] = (int) $row['object_id'];
		}
		foreach ( $by_category as $cat => $courses ) {
			self::join( $courses, self::orgs_covering( array( $cat ) ) );
		}
	}

	private static function join( array $course_ids, array $orgs ): void {
		if ( array() === $orgs || array() === $course_ids ) {
			return;
		}
		global $wpdb;
		$active = array_map(
			'intval',
			Db::col( SqlPart::of( 'SELECT id FROM %i WHERE state = %d', Db::table( 'courses' ), ObjectState::ACTIVE->value )->add( SqlPart::and_in( 'id', $course_ids ) )->add( ' /* outside-tx */' ) )
		);
		if ( array() === $active ) {
			return;
		}
		foreach ( Services::org_repo()->get_many( array_keys( $orgs ) ) as $org ) {
			if ( OrgStatus::ACTIVE !== $org->status ) {
				continue;
			}
			Events::silently(
				static function () use ( $org, $active ): void {
					try {
						Services::catalogue()->add( $org->id, $active, Actor::system() );
					} catch ( DomainError $e ) {
						unset( $e );
					}
				}
			);
		}
	}
}
