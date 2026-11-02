<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\Steps\LessonsStep as MsLessons;

defined( 'ABSPATH' ) || exit;

final class AssignmentsStep extends LdStep {

	public function key(): string {
		return 'assignments';
	}

	protected function source_type(): string {
		return 'asg';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ASSIGNMENT;
	}

	public static function upload_settings( array $posts ): array {
		$out = array();
		foreach ( array( LdSite::LESSON, LdSite::TOPIC ) as $type ) {
			foreach ( LdSite::settings( $posts, $type ) as $post => $s ) {
				if ( ! LdSite::on( $s['lesson_assignment_upload'] ?? '' ) ) {
					continue;
				}
				$on           = $s['lesson_assignment_points_enabled'] ?? ( $s['assignment_points_enabled'] ?? '' );
				$amount       = $s['lesson_assignment_points_amount'] ?? ( $s['assignment_points_amount'] ?? 0 );
				$out[ $post ] = array(
					'points' => LdSite::on( $on ),
					'amount' => RawReader::int( $amount ),
					'tries'  => RawReader::int( $s['assignment_upload_limit_count'] ?? 0 ),
					'auto'   => LdSite::on( $s['auto_approve_assignment'] ?? '' ),
					'types'  => RawReader::str( $s['assignment_upload_limit_extensions'] ?? '' ),
					'size'   => RawReader::str( $s['assignment_upload_limit_size'] ?? '' ),
				);
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = array();
		foreach ( $this->site( $c )->lesson_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $groups ), 200 ) as $chunk ) {
			$settings = self::upload_settings( $chunk );
			$posts    = LdSite::posts( array_keys( $settings ) );
			foreach ( $chunk as $home ) {
				if ( ! isset( $settings[ $home ] ) ) {
					continue;
				}
				$out[ $home ] = $settings[ $home ] + array(
					'title'  => (string) ( $posts[ $home ]['title'] ?? '' ),
					'status' => (string) ( $posts[ $home ]['status'] ?? 'publish' ),
					'author' => (int) ( $posts[ $home ]['author'] ?? 0 ),
				);
				if ( count( $out ) >= $limit ) {
					return $out;
				}
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		self::tree_locks( true, true );
		$lesson_entry = self::entry( $c, 'unit', $key );
		if ( null === $lesson_entry ) {
			$this->finding( $c, 'lesson_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		/* translators: %s: the lesson's title. */
		$title = sprintf( __( '%s: assignment', 'rooster-lms' ), (string) $data['title'] );
		$post  = (int) ( self::entry( $c, 'asgpost', $key )->object_id ?? 0 );
		$unit  = null !== $entry && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ? $entry->object_id : 0;
		if ( $post > 0 && false !== get_post_status( $post ) ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'          => $post,
						'post_title'  => $title,
						'post_status' => in_array( $data['status'], array( 'publish', 'draft', 'private', 'pending', 'future' ), true ) ? $data['status'] : 'draft',
					)
				)
			);
		} else {
			$post = (int) wp_insert_post(
				wp_slash(
					array(
						'post_type'    => PostTypes::LESSON,
						'post_status'  => in_array( $data['status'], array( 'publish', 'draft', 'private', 'pending', 'future' ), true ) ? $data['status'] : 'draft',
						'post_title'   => $title,
						'post_content' => '',
						'post_author'  => (int) $data['author'],
					)
				)
			);
			if ( $post <= 0 ) {
				$this->finding( $c, 'assignment_not_created', ImportObject::POST, (int) $key );
				return null;
			}
			self::put( $c, 'asgpost', $key, ImportObject::POST, $post );
		}
		if ( $unit <= 0 ) {
			$unit = Services::courses()->ensure_unit_for_post( $post );
			Services::courses()->sync_post_state( $post );
		}
		if ( $unit <= 0 ) {
			$this->finding( $c, 'assignment_not_created', ImportObject::POST, (int) $key );
			return null;
		}
		Services::courses()->set_unit_type( $unit, UnitType::ASSIGNMENT, $c->actor );
		try {
			Services::assignments()->save_settings( $unit, (int) $data['tries'] > 0 ? min( 65535, (int) $data['tries'] ) : null, null, null, false, $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'assignment_settings', ImportObject::UNIT, $unit, array( 'code' => $e->error->value ) );
		}
		if ( $data['auto'] ) {
			$this->finding( $c, 'assignment_auto_approve', ImportObject::UNIT, $unit );
		}
		if ( '' !== $data['types'] || '' !== $data['size'] ) {
			$this->finding( $c, 'assignment_upload_limits', ImportObject::UNIT, $unit );
		}
		$this->place( $c, $lesson_entry->object_id, $unit );
		return new LmsWrite( ImportObject::ASSIGNMENT, $unit );
	}

	private function place( ImportContext $c, int $lesson, int $unit ): void {
		foreach ( Db::rows( 'SELECT id, course_id, section_id FROM %i WHERE unit_id = %d AND state = %d ORDER BY id', Db::table( 'items' ), $lesson, ItemState::ACTIVE->value ) as $row ) {
			$course  = (int) $row['course_id'];
			$section = null === $row['section_id'] ? null : (int) $row['section_id'];
			$item    = (int) ( Services::curriculum()->add_units( $course, array( $unit ), $section, $c->actor )[ $unit ] ?? 0 );
			if ( $item <= 0 ) {
				continue;
			}
			$sections = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course ) );
			$by       = array();
			foreach ( Db::rows( 'SELECT id, section_id FROM %i WHERE course_id = %d AND state = %d ORDER BY position, id', Db::table( 'items' ), $course, ItemState::ACTIVE->value ) as $it ) {
				if ( (int) $it['id'] === $item ) {
					continue;
				}
				$sid          = null === $it['section_id'] ? 0 : (int) $it['section_id'];
				$by[ $sid ][] = (int) $it['id'];
				if ( (int) $it['id'] === (int) $row['id'] ) {
					$by[ $sid ][] = $item;
				}
			}
			$list = array();
			foreach ( array_merge( array( 0 ), $sections ) as $sid ) {
				foreach ( $by[ $sid ] ?? array() as $id ) {
					$list[] = array(
						'item_id'    => $id,
						'section_id' => 0 === $sid ? null : $sid,
					);
				}
			}
			try {
				Services::curriculum()->apply_layout( $course, new CurriculumLayout( $sections, $list ), $c->actor );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'assignment_layout_failed', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
			}
		}
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return array() !== Services::unit_repo()->get_many( array( $entry->object_id ) );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::ASSIGNMENT,
				'asg',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'submissions' ) )->add( SqlPart::and_in( 'unit_id', $ids ) ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'unit_materials' ) )->add( SqlPart::and_in( 'unit_id', $ids ) ) );
					MsLessons::delete_units( $ids );
					return $ids;
				},
				50
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::POST,
				'asgpost',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$done = array();
					foreach ( $entries as $e ) {
						if ( PostTypes::LESSON === get_post_type( $e->object_id ) ) {
							wp_delete_post( $e->object_id, true );
						}
						$done[] = $e->object_id;
					}
					return $done;
				},
				50
			),
		);
	}
}
