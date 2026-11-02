<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\CourseInfo\FileAccess;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\VideoSource;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class CourseContentStep extends LdStep {

	private const META = array( '_learndash_course_grid_short_description', '_learndash_course_grid_video_embed_code', '_learndash_course_grid_enable_video_preview' );

	public function key(): string {
		return 'course_content';
	}

	protected function source_type(): string {
		return 'ctext';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE_TEXT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$homes = array();
		foreach ( $this->site( $c )->course_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$homes[] = $group->home;
				if ( count( $homes ) >= $limit ) {
					break;
				}
			}
		}
		$settings = $this->site( $c )->course_settings( $homes );
		$meta     = RawReader::post_meta( $homes, self::META );
		$posts    = LdSite::posts( $homes );
		$out      = array();
		foreach ( $homes as $home ) {
			$s            = $settings[ $home ] ?? array();
			$m            = $meta[ $home ] ?? array();
			$short        = RawReader::str( $s['course_short_description'] ?? '' );
			$out[ $home ] = array(
				'materials' => LdSite::on( $s['course_materials_enabled'] ?? ( '' !== RawReader::str( $s['course_materials'] ?? '' ) ? 'on' : '' ) ) ? RawReader::str( $s['course_materials'] ?? '' ) : '',
				'short'     => '' !== $short ? $short : RawReader::str( $m['_learndash_course_grid_short_description'] ?? '' ),
				'video'     => LdSite::on( $m['_learndash_course_grid_enable_video_preview'] ?? '' ) ? RawReader::str( $m['_learndash_course_grid_video_embed_code'] ?? '' ) : '',
				'author'    => (int) ( $posts[ $home ]['author'] ?? 0 ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$course = (int) ( $this->site( $c )->course_map( $c->options )[ (int) $key ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		if ( '' !== trim( (string) $data['materials'] ) ) {
			[ $links, $text ] = LessonsStep::links( (string) $data['materials'] );
			if ( $text ) {
				$this->finding( $c, 'course_materials_text', ImportObject::COURSE, $course );
			}
			foreach ( $links as $n => $link ) {
				if ( null !== self::entry( $c, 'cfile', $key . ':' . $n ) ) {
					continue;
				}
				if ( $link['attachment'] > 0 && ! AttachmentAccess::can_use( max( 0, (int) $data['author'] ), $link['attachment'] ) ) {
					$this->finding( $c, 'course_file_refused', ImportObject::COURSE, $course, array( 'attachment' => $link['attachment'] ) );
					continue;
				}
				try {
					$id = Services::course_files()->insert( $course, $link['attachment'], $link['attachment'] > 0 ? '' : $link['url'], $link['title'], FileAccess::ENROLLED, 0 );
					self::put( $c, 'cfile', $key . ':' . $n, ImportObject::COURSE_FILE, $id );
				} catch ( DomainError $e ) {
					$this->finding( $c, 'course_file_refused', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
				}
			}
		}
		$excerpt = trim( wp_strip_all_tags( (string) $data['short'] ) );
		if ( '' !== $excerpt ) {
			$current = (string) Db::value( 'SELECT post_excerpt FROM %i WHERE ID = %d', $wpdb->posts, (int) $key );
			$own     = self::entry( $c, 'excerpt', $key );
			if ( '' === trim( $current ) || ( null !== $own && $current !== $excerpt ) ) {
				if ( null === $own ) {
					self::put( $c, 'excerpt', $key, ImportObject::EXCERPT, (int) $key, '', LedgerMode::ADOPTED, array( 'post_excerpt' => $current ) );
				}
				Db::query( 'UPDATE %i SET post_excerpt = %s WHERE ID = %d', $wpdb->posts, $excerpt, (int) $key );
				clean_post_cache( (int) $key );
			}
		}
		$media = '' !== $data['video'] ? VideoSource::parse( (string) $data['video'] ) : null;
		if ( null !== $media ) {
			try {
				$row = Services::media()->set(
					MediaOwner::COURSE,
					$course,
					MediaRole::INTRO,
					array(
						'kind'   => MediaKind::VIDEO,
						'source' => $media['source']->value,
						'url'    => $media['url'],
						'embed'  => $media['embed'],
						'ref'    => $media['ref'],
					),
					$c->actor,
					(int) $data['author']
				);
				self::put( $c, 'intro', $key, ImportObject::MEDIA, $row->id );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'intro_video_refused', ImportObject::COURSE, $course, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			}
		}
		return new LmsWrite( ImportObject::COURSE_TEXT, $course );
	}

	protected function undo_phases( ImportContext $c ): array {
		$ids = static fn( array $entries ): array => RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::COURSE_FILE,
				'cfile',
				$cur,
				$deadline,
				static function ( array $entries ) use ( $ids ): array {
					$list = $ids( $entries );
					Services::course_files()->delete_rows( $list );
					return $list;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::MEDIA,
				'intro',
				$cur,
				$deadline,
				static function ( array $entries ) use ( $ids ): array {
					global $wpdb;
					$list = $ids( $entries );
					$own  = array_map( 'intval', Db::col( SqlPart::of( 'SELECT owner_id FROM %i WHERE owner_type = %d', Db::table( 'media' ), MediaOwner::COURSE->value )->add( SqlPart::and_in( 'id', $list ) ) ) );
					Services::media()->purge_owners( MediaOwner::COURSE, $own );
					return $list;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::EXCERPT,
				'excerpt',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$done = array();
					foreach ( $entries as $e ) {
						if ( is_array( $e->prev ) && is_string( $e->prev['post_excerpt'] ?? null ) ) {
							Db::query( 'UPDATE %i SET post_excerpt = %s WHERE ID = %d', $wpdb->posts, $e->prev['post_excerpt'], $e->object_id );
							clean_post_cache( $e->object_id );
						}
						$done[] = $e->object_id;
					}
					return $done;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::COURSE_TEXT, 'ctext', $cur, $deadline, $ids ),
		);
	}
}
