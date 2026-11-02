<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\Templates;

defined( 'ABSPATH' ) || exit;

final class WizardPlanner {

	private const USER_CHUNK = 1000;

	public static function validate( WizardRequest $req ): void {
		$template = Templates::all()[ $req->template ] ?? null;
		if ( null === $template || empty( $template['offered'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		if ( ! in_array( $req->path, WizardRequest::PATHS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'path' ) );
		}
		if ( array() === $req->items() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => WizardRequest::PATH_NAMES === $req->path ? 'names' : 'empty' ) );
		}
		if ( WizardRequest::PATH_CATEGORIES === $req->path ) {
			$found = Services::category_repo()->get_many( $req->category_ids );
			foreach ( $req->category_ids as $id ) {
				$category = $found[ $id ] ?? null;
				if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy || 0 !== $category->depth ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'      => 'category',
							'category_id' => $id,
						)
					);
				}
			}
		}
		if ( WizardRequest::PATH_INHERIT === $req->path ) {
			$found = Services::org_repo()->get_many( $req->org_ids );
			foreach ( $req->org_ids as $id ) {
				$org = $found[ $id ] ?? null;
				if ( null === $org || OrgStatus::PENDING === $org->status ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'org',
							'org_id' => $id,
						)
					);
				}
			}
		}
	}

	public static function name_index(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT id, name FROM %i WHERE status IN (%d, %d, %d) ORDER BY status = %d DESC, id /* outside-tx */', Db::table( 'orgs' ), OrgStatus::ACTIVE->value, OrgStatus::SUSPENDED->value, OrgStatus::ARCHIVED->value, OrgStatus::ACTIVE->value ) as $row ) {
			$key = Fold::fold( (string) $row['name'] );
			if ( '' !== $key && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = (int) $row['id'];
			}
		}
		return $out;
	}

	public static function category_names( array $ids, string $lang = '' ): array {
		$out = array();
		foreach ( Services::category_resolver()->nodes( $ids, '' !== $lang ? $lang : Names::default_language() ) as $id => $node ) {
			$out[ $id ] = (string) $node->name;
		}
		return $out;
	}

	public static function resolve( WizardRequest $req, int $i, array $names, array $labels ): array {
		$item = $req->items()[ $i ];
		if ( WizardRequest::PATH_INHERIT === $req->path ) {
			$org = Services::org_repo()->get( (int) $item );
			return array(
				'item'        => (int) $item,
				'category_id' => 0,
				'name'        => null === $org ? '' : $org->name,
				'org_id'      => (int) $item,
				'action'      => 'apply',
				'found'       => '',
			);
		}
		$category = WizardRequest::PATH_CATEGORIES === $req->path ? (int) $item : 0;
		$name     = WizardRequest::PATH_CATEGORIES === $req->path ? (string) ( $labels[ $category ] ?? '' ) : (string) $item;
		$linked   = $category > 0 ? CategoryLinks::org_for( $category ) : 0;
		if ( $linked > 0 ) {
			return array(
				'item'        => $item,
				'category_id' => $category,
				'name'        => $name,
				'org_id'      => $linked,
				'action'      => 'link',
				'found'       => 'category_linked',
			);
		}
		$same = $names[ Fold::fold( $name ) ] ?? 0;
		return array(
			'item'        => $item,
			'category_id' => $category,
			'name'        => $name,
			'org_id'      => $same,
			'action'      => $same > 0 ? 'link' : 'create',
			'found'       => $same > 0 ? 'name_exists' : '',
		);
	}

	public static function courses( int $category_id, bool $subtree ): array {
		return self::courses_many( array( $category_id ), $subtree )[ $category_id ] ?? array();
	}

	public static function courses_many( array $category_ids, bool $subtree ): array {
		$wanted = array();
		foreach ( $category_ids as $id ) {
			if ( (int) $id > 0 ) {
				$wanted[ (int) $id ] = true;
			}
		}
		if ( array() === $wanted ) {
			return array();
		}
		$of = array();
		if ( $subtree ) {
			$parent = array();
			$active = array();
			foreach ( Services::category_repo()->tree( CategoryTaxonomy::COURSE ) as $category ) {
				$parent[ $category->id ] = $category->parent_id;
				$active[ $category->id ] = $category->is_active();
			}
			foreach ( $parent as $id => $unused ) {
				if ( empty( $active[ $id ] ) ) {
					continue;
				}
				$node = $id;
				$seen = 0;
				while ( $node > 0 && $seen++ < 64 ) {
					if ( isset( $wanted[ $node ] ) ) {
						$of[ $id ][] = $node;
					}
					$node = (int) ( $parent[ $node ] ?? 0 );
				}
			}
		} else {
			foreach ( array_keys( $wanted ) as $id ) {
				$of[ $id ] = array( $id );
			}
		}
		if ( array() === $of ) {
			return array();
		}
		global $wpdb;
		$out  = array();
		$rows = Db::rows(
			SqlPart::of( 'SELECT DISTINCT co.category_id, co.object_id FROM %i co JOIN %i c ON c.id = co.object_id AND c.state = %d WHERE co.object_type = %d', Db::table( 'category_objects' ), Db::table( 'courses' ), ObjectState::ACTIVE->value, ObjectType::COURSE->value )->add( SqlPart::and_in( 'co.category_id', array_keys( $of ) ) )->add( ' /* outside-tx */' )
		);
		foreach ( $rows as $row ) {
			foreach ( $of[ (int) $row['category_id'] ] ?? array() as $root ) {
				$out[ $root ][ (int) $row['object_id'] ] = (int) $row['object_id'];
			}
		}
		foreach ( $out as $root => $set ) {
			ksort( $set );
			$out[ $root ] = array_values( $set );
		}
		return $out;
	}

	public static function learners( array $course_ids ): array {
		return self::learners_many( array( 0 => $course_ids ) )[0] ?? array();
	}

	public static function learners_many( array $groups ): array {
		$all = array();
		foreach ( $groups as $courses ) {
			foreach ( $courses as $course ) {
				$all[ (int) $course ] = true;
			}
		}
		if ( array() === $all ) {
			return array();
		}
		global $wpdb;
		$by_course = array();
		$rows      = Db::rows(
			SqlPart::of( 'SELECT DISTINCT course_id, user_id FROM %i WHERE status = %d', Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value )->add( SqlPart::and_in( 'course_id', array_keys( $all ) ) )->add( ' /* outside-tx */' )
		);
		foreach ( $rows as $row ) {
			$by_course[ (int) $row['course_id'] ][] = (int) $row['user_id'];
		}
		$out = array();
		foreach ( $groups as $key => $courses ) {
			$users = array();
			foreach ( $courses as $course ) {
				foreach ( $by_course[ (int) $course ] ?? array() as $user ) {
					$users[ $user ] = $user;
				}
			}
			ksort( $users );
			$out[ $key ] = array_values( $users );
		}
		return $out;
	}

	public static function member_plan( array $desired, array $orgs ): array {
		$users = array();
		foreach ( $desired as $wanted ) {
			foreach ( array_keys( $wanted ) as $user ) {
				$users[ (int) $user ] = true;
			}
		}
		$users   = array_keys( $users );
		$current = array();
		$multi   = array();
		global $wpdb;
		foreach ( array_chunk( $users, self::USER_CHUNK ) as $chunk ) {
			$rows = Db::rows(
				SqlPart::of( 'SELECT m.user_id, m.org_id, m.roles, o.settings FROM %i m JOIN %i o ON o.id = m.org_id WHERE m.left_at IS NULL', Db::table( 'org_members' ), Db::table( 'orgs' ) )->add( SqlPart::and_in( 'm.user_id', $chunk ) )->add( ' /* outside-tx */' )
			);
			foreach ( $rows as $row ) {
				$current[ (int) $row['user_id'] ][ (int) $row['org_id'] ] = (int) $row['roles'];
				$multi[ (int) $row['org_id'] ]                           = OrgSettings::from_json( null === $row['settings'] ? null : (string) $row['settings'] )->multi_org;
			}
		}
		$run_orgs = array_filter( array_map( 'intval', $orgs ) );
		foreach ( Services::org_repo()->get_many( array_values( $run_orgs ) ) as $org ) {
			$multi[ $org->id ] = $org->settings->multi_org;
		}
		$key_of = array_flip( $run_orgs );
		$adds   = array();
		$out    = array();
		$need   = array();
		$people = array();
		$count  = 0;
		foreach ( $users as $user ) {
			$mine    = $current[ $user ] ?? array();
			$outside = array_diff_key( $mine, $key_of );
			$blocked = false;
			foreach ( array_keys( $outside ) as $other ) {
				$blocked = $blocked || empty( $multi[ $other ] );
			}
			if ( $blocked ) {
				$out[] = $user;
				continue;
			}
			$involved = array();
			foreach ( $mine as $org_id => $roles ) {
				if ( isset( $key_of[ $org_id ] ) ) {
					$involved[ $key_of[ $org_id ] ] = true;
				}
			}
			$adding = false;
			foreach ( $desired as $key => $wanted ) {
				if ( ! isset( $wanted[ $user ] ) ) {
					continue;
				}
				$org_id = (int) ( $orgs[ $key ] ?? 0 );
				$before = $org_id > 0 ? (int) ( $mine[ $org_id ] ?? 0 ) : 0;
				$after  = $before | (int) $wanted[ $user ];
				$involved[ $key ] = true;
				if ( $after !== $before ) {
					$adds[ $key ][ $user ] = array( $after, $before );
					$adding                = true;
					++$count;
				}
			}
			if ( ! $adding ) {
				continue;
			}
			$people[ $user ] = true;
			if ( count( $outside ) + count( $involved ) >= 2 ) {
				foreach ( array_keys( $involved ) as $key ) {
					$org_id = (int) ( $orgs[ $key ] ?? 0 );
					if ( 0 === $org_id || empty( $multi[ $org_id ] ) ) {
						$need[ $key ] = true;
					}
				}
			}
		}
		return array(
			'adds'        => $adds,
			'elsewhere'   => $out,
			'multi'       => array_keys( $need ),
			'people'      => count( $people ),
			'memberships' => $count,
		);
	}
}
