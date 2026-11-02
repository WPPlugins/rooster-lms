<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Content\ContentPipeline;
use RoosterLMS\Import\Lms\Content\Rules\LearnPressRules;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class LessonsStep extends LpStep {

	public function key(): string {
		return 'lessons';
	}

	protected function source_type(): string {
		return 'lesson';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LESSON_FIELDS;
	}

	public static function video( string $content ): ?array {
		$found = ( new ContentPipeline( new LearnPressRules(), true ) )->extract_media( $content );
		return null === $found ? null : $found['media'];
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$page = self::page( Reader::groups( Reader::LESSON, PostTypes::LESSON, $this->opts( $c ) ), $after, $limit );
		if ( array() === $page ) {
			return array();
		}
		$homes = array_keys( $page );
		$posts = Reader::posts( $homes );
		$meta  = Reader::meta( $homes, array( '_lp_duration', '_lp_preview' ) );
		$files = Reader::files( $homes, Reader::LESSON );
		$kept  = $c->ledger->get_many( 'content', array_map( 'strval', $homes ) );
		$out   = array();
		foreach ( $page as $home => $group ) {
			$prev         = $kept[ (string) $home ]->prev['post_content'] ?? null;
			$video        = self::video( is_string( $prev ) ? $prev : (string) ( $posts[ $home ]['content'] ?? '' ) );
			$out[ $home ] = array(
				'members'  => $group->members,
				'author'   => (int) ( $posts[ $home ]['author'] ?? 0 ),
				'duration' => Reader::seconds( $meta[ $home ]['_lp_duration'] ?? '' ),
				'preview'  => Reader::yes( $meta[ $home ]['_lp_preview'] ?? '' ),
				'video'    => null === $video ? null : array(
					'source' => $video['source']->value,
					'url'    => (string) $video['url'],
					'embed'  => (string) $video['embed'],
					'ref'    => (string) $video['ref'],
				),
				'files'    => $files[ $home ] ?? array(),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$unit_entry = $this->entry( $c, 'unit', $key );
		$unit       = null === $unit_entry ? null : ( Services::unit_repo()->lesson_fields( array( $unit_entry->object_id ) )[ $unit_entry->object_id ] ?? null );
		if ( null === $unit ) {
			$this->finding( $c, 'lesson_not_in_course', ImportObject::POST, (int) $key );
			return null;
		}
		$id   = $unit_entry->object_id;
		$prev = null !== $entry && is_array( $entry->prev ) ? $entry->prev : array(
			'duration_sec' => $unit->duration_sec,
			'lesson_kind'  => null === $unit->lesson_kind ? null : $unit->lesson_kind->value,
		);
		if ( null !== $data['duration'] ) {
			Services::media()->update_lesson( $id, array( 'duration_sec' => (int) $data['duration'] ), $c->actor );
		}
		if ( is_array( $data['video'] ) ) {
			try {
				$media = Services::media()->set(
					MediaOwner::UNIT,
					$id,
					MediaRole::PRIMARY,
					array(
						'kind'   => MediaKind::VIDEO,
						'source' => (int) $data['video']['source'],
						'url'    => (string) $data['video']['url'],
						'embed'  => (string) $data['video']['embed'],
						'ref'    => (string) $data['video']['ref'],
					),
					$c->actor,
					max( 0, (int) $data['author'] )
				);
				$this->put( $c, 'lesson_media', $key, ImportObject::MEDIA, $media->id, self::checksum( $data['video'] ) );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'lesson_video_refused', ImportObject::UNIT, $id, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			}
		}
		if ( $data['preview'] ) {
			foreach ( Maps::placements( array( $id ) )[ $id ] ?? array() as $placement ) {
				$item = Services::curriculum_repo()->items( array( $placement['item'] ) )[ $placement['item'] ] ?? null;
				if ( null === $item || $item->is_preview ) {
					continue;
				}
				Services::curriculum()->set_item_flags( $item->id, null, true, $c->actor );
				$this->put( $c, 'preview', (string) $item->id, ImportObject::ITEM_PREVIEW, $item->id, '1', LedgerMode::ADOPTED, array( 'is_preview' => 0 ) );
			}
		}
		$this->materials( $c, $id, (array) $data['files'], (int) $data['author'] );
		Services::unit_repo()->forget( array( $id ) );
		return new LmsWrite( ImportObject::LESSON_FIELDS, $id, LedgerMode::ADOPTED, $prev );
	}

	private function materials( ImportContext $c, int $unit, array $files, int $author ): void {
		$uploads = wp_upload_dir( null, false );
		foreach ( $files as $file ) {
			$key   = (string) $file['id'];
			$entry = $this->entry( $c, 'material', $key );
			if ( null !== $entry && null !== Services::materials()->get( $entry->object_id ) ) {
				continue;
			}
			$path  = trim( (string) $file['path'] );
			$title = mb_substr( '' !== trim( (string) $file['name'] ) ? trim( wp_strip_all_tags( (string) $file['name'] ) ) : wp_basename( $path ), 0, 190 );
			$url   = '';
			$att   = 0;
			if ( 'external' === $file['method'] || ( 1 === preg_match( '#^https?://#i', $path ) && ! str_starts_with( $path, (string) $uploads['baseurl'] ) ) ) {
				$url = esc_url_raw( $path, array( 'http', 'https' ) );
			} else {
				$address = 1 === preg_match( '#^https?://#i', $path ) ? $path : trailingslashit( (string) $uploads['baseurl'] ) . ltrim( str_replace( wp_normalize_path( (string) $uploads['basedir'] ), '', wp_normalize_path( $path ) ), '/' );
				$att     = (int) attachment_url_to_postid( $address );
			}
			if ( '' === $url && $att <= 0 ) {
				$this->finding( $c, 'material_not_in_library', ImportObject::UNIT, $unit, array( 'file' => (int) $file['id'] ) );
				continue;
			}
			if ( $att > 0 && ! AttachmentAccess::can_use( max( 0, $author ), $att ) ) {
				$this->finding( $c, 'material_refused', ImportObject::UNIT, $unit, array( 'file' => (int) $file['id'] ) );
				continue;
			}
			$material = Services::materials()->add( $unit, $att, $url, '' !== $title ? $title : (string) $file['id'], MaterialRelease::BEFORE, $c->actor );
			$this->put( $c, 'material', $key, ImportObject::MATERIAL, $material->id, self::checksum( $file ) );
		}
	}

	protected function undo_plan(): array {
		return array(
			array(
				'material',
				ImportObject::MATERIAL,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						if ( null !== Services::materials()->get( $entry->object_id ) ) {
							Services::materials()->remove( $entry->object_id, $c->actor );
						}
						$done[] = $entry->object_id;
					}
					return $done;
				},
			),
			array(
				'preview',
				ImportObject::ITEM_PREVIEW,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						Db::query( 'UPDATE %i SET is_preview = %d WHERE id = %d', Db::table( 'items' ), (int) ( $entry->prev['is_preview'] ?? 0 ), $entry->object_id );
						$done[] = $entry->object_id;
					}
					Services::curriculum_repo()->forget();
					return $done;
				},
			),
			array(
				'lesson_media',
				ImportObject::MEDIA,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() !== $ids ) {
						Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'media_progress' ) )->add( SqlPart::and_in( 'media_id', $ids ) ) );
						Db::query( SqlPart::of( 'DELETE FROM %i WHERE owner_type = %d', Db::table( 'media' ), MediaOwner::UNIT->value )->add( SqlPart::and_in( 'id', $ids ) ) );
					}
					Services::media_repo()->forget();
					return $ids;
				},
			),
			array(
				'lesson',
				ImportObject::LESSON_FIELDS,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						$p = is_array( $entry->prev ) ? $entry->prev : array();
						if ( isset( $p['duration_sec'] ) && null !== $p['duration_sec'] ) {
							Db::query( 'UPDATE %i SET duration_sec = %d, lesson_kind = %d WHERE id = %d', Db::table( 'units' ), (int) $p['duration_sec'], (int) ( $p['lesson_kind'] ?? 1 ), $entry->object_id );
						} else {
							Db::query( 'UPDATE %i SET duration_sec = NULL, lesson_kind = %d WHERE id = %d', Db::table( 'units' ), (int) ( $p['lesson_kind'] ?? 1 ), $entry->object_id );
						}
						$done[] = $entry->object_id;
					}
					Services::unit_repo()->forget();
					return $done;
				},
			),
		);
	}
}
