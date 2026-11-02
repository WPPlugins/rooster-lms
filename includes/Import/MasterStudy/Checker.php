<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\MasterStudy\Steps\PackagesStep;
use RoosterLMS\Notify\NotificationStatus;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Checker {

	public function __construct( private readonly Site $site = new Site() ) {}

	public function run( int $sample = 10 ): array {
		$out = array(
			'hotels'   => $this->hotels(),
			'checks'   => array(),
			'problems' => array(),
		);
		foreach ( $out['hotels'] as $row ) {
			if ( 'differs' === $row['result'] ) {
				$out['problems'][] = 'hotel:' . $row['hotel'];
			}
		}
		$ma = array_merge(
			CheckerRows\Content::rows( $this->site ),
			CheckerRows\Media::rows( $this->site ),
			CheckerRows\Community::rows( $this->site ),
			CheckerRows\Assessment::rows( $this->site ),
			CheckerRows\General::rows( $this->site ),
			CheckerRows\External::rows( $this->site )
		);
		$ma = array_merge( $ma, Inventory::rows( $this->site ) );
		foreach ( array_merge( $this->placeholders(), $this->content(), $this->quizzes(), $this->packages( $sample ), $this->notifications(), $ma ) as $check ) {
			$out['checks'][] = $check;
			if ( 'no' === $check['ok'] ) {
				$out['problems'][] = $check['check'];
			}
		}
		return $out;
	}

	public function hotels(): array {
		$figures = LmsRmFigures::per_hotel( $this->site );
		$orgs    = $this->site->orgs_of( array_keys( $figures ) );
		$admins  = Reader::administrators();
		$scope   = array() !== $admins ? OrgScope::for_user( $admins[0] ) : null;
		$out     = array();
		foreach ( $figures as $home => $src ) {
			$org = $orgs[ $home ] ?? 0;
			$dst = array(
				'assigned'    => 0,
				'in_progress' => 0,
				'completed'   => 0,
			);
			if ( $org > 0 ) {
				if ( null !== $scope && null === $scope->unit_scope( $org, OrgScope::REPORT_MASK ) ) {
					$counts = Services::org_report()->counts( $scope, $org );
					$dst    = array(
						'assigned'    => $counts->assigned,
						'in_progress' => $counts->in_progress,
						'completed'   => $counts->completed,
					);
				} else {
					$dst = self::stats( $org );
				}
			}
			$diff   = abs( $src['assignments'] - $dst['assigned'] );
			$status = abs( $src['completed'] - $dst['completed'] ) + abs( $src['in_progress'] - $dst['in_progress'] );
			$result = 0 === $diff && 0 === $status ? 'equal' : ( 0 === $diff && $status <= 2 * $src['cross'] ? 'documented' : 'differs' );
			$out[]  = array(
				'hotel'               => $home,
				'org'                 => $org,
				'lmsrm_assignments'   => $src['assignments'],
				'rooster_assigned'    => $dst['assigned'],
				'lmsrm_completed'     => $src['completed'],
				'rooster_completed'   => $dst['completed'],
				'lmsrm_in_progress'   => $src['in_progress'],
				'rooster_in_progress' => $dst['in_progress'],
				'cross'               => $src['cross'],
				'result'              => $result,
			);
		}
		return $out;
	}

	private static function stats( int $org ): array {
		$row = Db::row( 'SELECT COALESCE(SUM(assigned), 0) AS a, COALESCE(SUM(in_progress), 0) AS i, COALESCE(SUM(completed), 0) AS c FROM %i WHERE org_id = %d', Db::table( 'org_course_stats' ), $org );
		return array(
			'assigned'    => (int) ( $row['a'] ?? 0 ),
			'in_progress' => (int) ( $row['i'] ?? 0 ),
			'completed'   => (int) ( $row['c'] ?? 0 ),
		);
	}

	private function placeholders(): array {
		$found = 0;
		foreach ( $this->site->hotels() as $group ) {
			$org = $this->site->orgs_of( array( $group->home ) )[ $group->home ] ?? 0;
			if ( $org <= 0 ) {
				continue;
			}
			foreach ( $group->ids() as $hotel ) {
				$user = $this->site->placeholder( $hotel );
				if ( $user > 0 ) {
					$found += (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND user_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $org, $user );
					$found += (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org, $user );
				}
			}
		}
		return array( self::row( 'placeholder_learners', 0, $found ) );
	}

	private function content(): array {
		$terms    = $this->site->terms();
		$courses  = $this->site->courses();
		$term_ids = array();
		$post_ids = array();
		foreach ( $terms as $group ) {
			$term_ids = array_merge( $term_ids, $group->ids() );
		}
		foreach ( $courses as $group ) {
			$post_ids = array_merge( $post_ids, $group->ids() );
		}
		$categories = array();
		foreach ( array_chunk( Reader::ids( $term_ids ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::col( 'SELECT category_id FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_terms' ) ), $chunk ) ) as $id ) {
				$categories[ (int) $id ] = true;
			}
		}
		$mapped_terms   = 0;
		$mapped_posts   = Site::objects_of( ObjectType::COURSE, $post_ids );
		$course_objects = array_unique( array_values( $mapped_posts ) );
		foreach ( array_chunk( Reader::ids( $term_ids ), Reader::CHUNK ) as $chunk ) {
			$mapped_terms += (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_terms' ) ), $chunk ) );
		}
		return array(
			self::row( 'category_groups', count( $terms ), count( $categories ) ),
			self::row( 'category_terms', count( $term_ids ), $mapped_terms ),
			self::row( 'course_groups', count( $courses ), count( $course_objects ) ),
			self::row( 'course_posts', count( $post_ids ), count( $mapped_posts ) ),
		);
	}

	private function quizzes(): array {
		$groups = $this->site->quizzes();
		$posts  = array();
		foreach ( $groups as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		$units = array_values( array_unique( Site::objects_of( ObjectType::UNIT, $posts ) ) );
		$quiz  = 0;
		if ( array() !== $units ) {
			$quiz = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_type = %d AND id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'units' ), UnitType::QUIZ->value ), $units ) );
		}
		$rows     = $this->site->has( Schema::USER_QUIZZES ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id > 0', Schema::table( Schema::USER_QUIZZES ) ) : 0;
		$accounts = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), Schema::SOURCE, 'quiz_attempt' );
		return array(
			self::row( 'quiz_groups', count( $groups ), $quiz ),
			self::row( 'quiz_attempt_rows', $rows, $accounts ),
		);
	}

	private function packages( int $sample ): array {
		$courses = $this->site->courses();
		$ids     = array();
		foreach ( $courses as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta     = Reader::post_meta( $ids, array( Schema::COURSE_SCORM ) );
		$expected = 0;
		foreach ( $courses as $group ) {
			foreach ( $group->ids() as $id ) {
				if ( isset( $meta[ $id ][ Schema::COURSE_SCORM ] ) ) {
					++$expected;
					break;
				}
			}
		}
		$rows   = Db::rows( "SELECT source_type, source_key, object_id FROM %i WHERE source_lms = %s AND source_type IN ('package_item', 'pkg_lesson') AND object_type = %d AND checksum <> %s ORDER BY object_id", Db::table( 'import_map' ), Schema::SOURCE, ImportObject::ITEM->value, PackagesStep::DROPPED );
		$items  = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['object_id'], $rows ) ) );
		$active = array();
		if ( array() !== $items ) {
			$active = array_flip( array_map( 'intval', Db::col( 'SELECT i.id FROM %i i JOIN %i u ON u.id = i.unit_id WHERE i.state = 1 AND u.unit_type = %d AND i.id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ), Db::table( 'units' ), UnitType::PACKAGE->value ), $items ) ) ) );
		}
		$with_items = array();
		$lessons    = 0;
		$placed     = 0;
		foreach ( $rows as $r ) {
			$lesson   = 'pkg_lesson' === $r['source_type'];
			$lessons += $lesson ? 1 : 0;
			if ( isset( $active[ (int) $r['object_id'] ] ) ) {
				$placed += $lesson ? 1 : 0;
				$with_items[ strtok( (string) $r['source_key'], ':' ) ] = true;
			}
		}
		$out   = array( self::row( 'package_items', $expected, count( $with_items ) ) );
		$out[] = self::row( 'package_lessons', $lessons, $placed );
		$items = array_keys( $active );
		$sources  = new PackageSource( (string) wp_upload_dir( null, false )['basedir'] );
		$rise     = 0;
		$complete = 0;
		$seen     = array();
		foreach ( $courses as $group ) {
			foreach ( PackagesStep::folders( $group, $meta ) as $rel ) {
				if ( isset( $seen[ $rel ] ) ) {
					continue;
				}
				$seen[ $rel ] = true;
				$assets       = PackageSource::assets( $sources->choose( $rel ) );
				if ( null !== $assets ) {
					++$rise;
					$complete += 0 === $assets['missing_count'] ? 1 : 0;
				}
			}
		}
		$out[] = self::row( 'scorm_assets_complete', $rise, $complete );
		$n     = min( max( 0, $sample ), count( $items ) );
		if ( $n > 0 ) {
			$ok   = 0;
			$lang = $this->site->default_lang();
			foreach ( array_slice( $items, 0, $n ) as $item ) {
				$check = ProBridge::launch_check( $item, $lang );
				$ok   += $check['binding'] && $check['launchable'] && $check['readable'] ? 1 : 0;
			}
			$out[] = self::row( 'scorm_sample_launchable', $n, $ok );
		}
		return $out;
	}

	private function notifications(): array {
		$pending = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE status = %d', Db::table( 'notifications' ), NotificationStatus::PENDING->value );
		return array( self::row( 'pending_notifications', 0, $pending ) );
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
