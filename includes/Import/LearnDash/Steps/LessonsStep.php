<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\VideoSource;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Media\MediaSource;

defined( 'ABSPATH' ) || exit;

final class LessonsStep extends LdStep {

	public function key(): string {
		return 'lessons';
	}

	protected function source_type(): string {
		return 'lesson';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LESSON_FIELDS;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = array();
		foreach ( $this->site( $c )->lesson_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
				if ( count( $groups ) >= $limit ) {
					break;
				}
			}
		}
		$homes = array_keys( $groups );
		$posts = LdSite::posts( $homes );
		$sl    = LdSite::settings( $homes, LdSite::LESSON );
		$st    = LdSite::settings( $homes, LdSite::TOPIC );
		$grid  = RawReader::post_meta( $homes, array( '_learndash_course_grid_duration' ) );
		$out   = array();
		foreach ( $groups as $home => $group ) {
			$topic        = LdSite::TOPIC === ( $posts[ $home ]['type'] ?? '' ) || ( ! isset( $sl[ $home ] ) && isset( $st[ $home ] ) );
			$s            = ( $topic ? ( $st[ $home ] ?? array() ) : ( $sl[ $home ] ?? array() ) );
			$timer        = LdSite::on( $s['forced_lesson_time_enabled'] ?? '1' ) ? RawReader::str( $s['forced_lesson_time'] ?? '' ) : '';
			$out[ $home ] = array(
				'video'     => LdSite::on( $s['lesson_video_enabled'] ?? '' ) ? RawReader::str( $s['lesson_video_url'] ?? '' ) : '',
				'shown'     => strtoupper( RawReader::str( $s['lesson_video_shown'] ?? '' ) ),
				'sample'    => ! $topic && LdSite::on( $s['sample_lesson'] ?? '' ),
				'timer'     => $timer,
				'grid'      => RawReader::int( $grid[ $home ]['_learndash_course_grid_duration'] ?? 0 ),
				'materials' => LdSite::on( $s['lesson_materials_enabled'] ?? ( '' !== RawReader::str( $s['lesson_materials'] ?? '' ) ? 'on' : '' ) ) ? RawReader::str( $s['lesson_materials'] ?? '' ) : '',
				'schedule'  => RawReader::str( $s['lesson_schedule'] ?? '' ),
				'days'      => RawReader::int( $s['visible_after'] ?? 0 ),
				'date'      => LdSite::date( $s['visible_after_specific_date'] ?? '' ),
				'author'    => (int) ( $posts[ $home ]['author'] ?? 0 ),
			);
		}
		return $out;
	}

	public static function seconds( string $value ): ?int {
		$value = strtolower( trim( $value ) );
		if ( 1 === preg_match( '/^(?:\d+\s*[hms]\s*)+$/', $value ) && preg_match_all( '/(\d+)\s*([hms])/', $value, $m, PREG_SET_ORDER ) ) {
			$sec = 0;
			foreach ( $m as $part ) {
				$sec += (int) $part[1] * array(
					'h' => 3600,
					'm' => 60,
					's' => 1,
				)[ $part[2] ];
			}
			return $sec > 0 ? $sec : null;
		}
		return VideoSource::duration( $value );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$unit_entry = self::entry( $c, 'unit', $key );
		$unit       = null === $unit_entry ? null : ( Services::unit_repo()->get_many( array( $unit_entry->object_id ) )[ $unit_entry->object_id ] ?? null );
		if ( null === $unit ) {
			$this->finding( $c, 'lesson_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$unit_id = (int) $unit->id;
		$this->video( $c, $key, $unit_id, (string) $data['video'], (string) $data['shown'], (int) $data['author'] );
		$seconds = '' !== $data['timer'] ? self::seconds( (string) $data['timer'] ) : null;
		if ( null !== $seconds ) {
			$this->finding( $c, 'lesson_timer', ImportObject::UNIT, $unit_id, array( 'seconds' => $seconds ) );
		} elseif ( (int) $data['grid'] > 0 ) {
			$seconds = (int) $data['grid'];
		}
		if ( null !== $seconds ) {
			Services::media()->update_lesson( $unit_id, array( 'duration_sec' => $seconds ), $c->actor );
		}
		$this->materials( $c, $key, $unit_id, (string) $data['materials'], (int) $data['author'] );
		$items = self::placements( array( $unit_id ) )[ $unit_id ] ?? array();
		if ( $data['sample'] ) {
			foreach ( array_keys( $items ) as $item ) {
				Services::curriculum()->set_item_flags( $item, null, true, $c->actor );
			}
		}
		$rule = self::drip( (string) $data['schedule'], (int) $data['days'], $data['date'] );
		if ( null !== $rule ) {
			foreach ( $items as $item => $course ) {
				foreach ( $this->with_children( $c, (int) $key, $item, $course ) as $target ) {
					Services::curriculum()->set_item_rules( $target, $rule, $c->actor );
					self::put( $c, 'drip', (string) $target, ImportObject::ITEM_DRIP, $target );
				}
			}
		}
		return new LmsWrite( ImportObject::LESSON_FIELDS, $unit_id );
	}

	public static function drip( string $schedule, int $days, ?string $date ): ?ItemRules {
		if ( $days > 0 && 'visible_after_specific_date' !== $schedule ) {
			return new ItemRules( UnlockRule::DAYS_AFTER_ENROLMENT, min( 65535, $days ) );
		}
		if ( null !== $date && 'visible_after' !== $schedule ) {
			return new ItemRules( UnlockRule::ON_DATE, null, $date );
		}
		return null;
	}

	private function video( ImportContext $c, string $key, int $unit, string $value, string $shown, int $author ): void {
		$media = '' !== $value ? VideoSource::parse( $value ) : null;
		if ( null === $media ) {
			if ( '' !== $value ) {
				$this->finding( $c, 'video_unreadable', ImportObject::UNIT, $unit );
			}
			return;
		}
		$measured = in_array( $media['source'], array( MediaSource::YOUTUBE, MediaSource::VIMEO, MediaSource::EXTERNAL ), true );
		try {
			$row = Services::media()->set(
				MediaOwner::UNIT,
				$unit,
				MediaRole::PRIMARY,
				array(
					'kind'             => MediaKind::VIDEO,
					'source'           => $media['source']->value,
					'url'              => $media['url'],
					'embed'            => $media['embed'],
					'ref'              => $media['ref'],
					'required_percent' => $measured ? 100 : 0,
				),
				$c->actor,
				$author
			);
			self::put( $c, 'lmedia', $key, ImportObject::MEDIA, $row->id );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'video_refused', ImportObject::UNIT, $unit, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			return;
		}
		if ( 'AFTER' === $shown ) {
			$this->finding( $c, 'video_after_steps', ImportObject::UNIT, $unit );
		}
	}

	public static function links( string $html ): array {
		$out = array();
		if ( preg_match_all( '#<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $link ) {
				$url = esc_url_raw( html_entity_decode( $link[1], ENT_QUOTES ) );
				if ( '' === $url ) {
					continue;
				}
				$out[] = array(
					'url'        => $url,
					'title'      => mb_substr( trim( wp_strip_all_tags( html_entity_decode( $link[2], ENT_QUOTES ) ) ), 0, 190 ),
					'attachment' => (int) attachment_url_to_postid( $url ),
				);
			}
		}
		$rest = trim( wp_strip_all_tags( (string) preg_replace( '#<a\b[^>]*>.*?</a>#is', '', $html ) ) );
		return array( $out, '' !== $rest );
	}

	private function materials( ImportContext $c, string $key, int $unit, string $html, int $author ): void {
		if ( '' === trim( $html ) ) {
			return;
		}
		[ $links, $text ] = self::links( $html );
		if ( $text ) {
			$this->finding( $c, 'materials_text', ImportObject::UNIT, $unit );
		}
		$have = array();
		foreach ( Services::materials()->for_unit( $unit ) as $m ) {
			$have[] = (int) $m->attachment_id > 0 ? 'a' . (int) $m->attachment_id : 'u' . (string) $m->url;
		}
		foreach ( $links as $n => $link ) {
			$sig = $link['attachment'] > 0 ? 'a' . $link['attachment'] : 'u' . $link['url'];
			if ( in_array( $sig, $have, true ) ) {
				continue;
			}
			if ( $link['attachment'] > 0 && ! AttachmentAccess::can_use( max( 0, $author ), $link['attachment'], true ) ) {
				$this->finding( $c, 'material_refused', ImportObject::UNIT, $unit, array( 'attachment' => $link['attachment'] ) );
				continue;
			}
			try {
				$material = Services::materials()->add( $unit, $link['attachment'], $link['attachment'] > 0 ? '' : $link['url'], $link['title'], MaterialRelease::BEFORE, $c->actor );
				self::put( $c, 'mat', $key . ':' . $n, ImportObject::MATERIAL, (int) $material->id );
				$have[] = $sig;
			} catch ( DomainError $e ) {
				$this->finding( $c, 'material_refused', ImportObject::UNIT, $unit, array( 'code' => $e->error->value ) );
			}
		}
	}

	public static function placements( array $units ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $units ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT id, unit_id, course_id FROM %i WHERE state = %d', Db::table( 'items' ), ItemState::ACTIVE->value )->add( SqlPart::and_in( 'unit_id', $chunk ) )->add( ' ORDER BY id' ) ) as $row ) {
				$out[ (int) $row['unit_id'] ][ (int) $row['id'] ] = (int) $row['course_id'];
			}
		}
		return $out;
	}

	private function with_children( ImportContext $c, int $lesson, int $item, int $course ): array {
		$out  = array( $item );
		$home = (int) ( Services::course_repo()->get( $course )->home_post_id ?? 0 );
		if ( $home <= 0 ) {
			return $out;
		}
		$children = array();
		foreach ( $this->site( $c )->tree( $home )['lessons'] as $l ) {
			if ( (int) $l['id'] !== $lesson ) {
				continue;
			}
			foreach ( $l['topics'] as $topic ) {
				$children[] = $topic['id'];
				$children   = array_merge( $children, $topic['quizzes'] );
			}
			$children = array_merge( $children, $l['quizzes'] );
		}
		if ( array() === $children ) {
			return $out;
		}
		$units = array_merge( LdSite::objects_of( ObjectType::UNIT, $children ) );
		global $wpdb;
		foreach ( Db::col( SqlPart::of( 'SELECT id FROM %i WHERE course_id = %d AND state = %d', Db::table( 'items' ), $course, ItemState::ACTIVE->value )->add( SqlPart::and_in( 'unit_id', array_values( $units ) ) ) ) as $id ) {
			$out[] = (int) $id;
		}
		return array_values( array_unique( $out ) );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::MATERIAL,
				'mat',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Transaction::run( static fn() => Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'unit_materials' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) );
					Services::materials()->forget();
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::MEDIA,
				'lmedia',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids    = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					$owners = array_map( 'intval', Db::col( SqlPart::of( 'SELECT owner_id FROM %i WHERE owner_type = %d', Db::table( 'media' ), MediaOwner::UNIT->value )->add( SqlPart::and_in( 'id', $ids ) ) ) );
					Services::media()->purge_owners( MediaOwner::UNIT, $owners );
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::ITEM_DRIP, 'drip', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 500 ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::LESSON_FIELDS, 'lesson', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 500 ),
		);
	}
}
