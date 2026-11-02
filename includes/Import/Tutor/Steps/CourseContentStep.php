<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\CourseInfo\CourseDetails;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\CourseInfo\FileAccess;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Import\Tutor\Video;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class CourseContentStep extends TutorStep {

	public const POINTS = array(
		Schema::M_BENEFITS     => CoursePointKind::LEARN,
		Schema::M_REQUIREMENTS => CoursePointKind::REQUIREMENT,
		Schema::M_AUDIENCE     => CoursePointKind::AUDIENCE,
		Schema::M_MATERIALS    => CoursePointKind::INCLUDES,
	);

	public function key(): string {
		return 'course_content';
	}

	protected function source_type(): string {
		return 'course_content';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE_TEXT;
	}

	public static function lines( $text ): array {
		$text  = str_replace( array( '<br>', '<br/>', '<br />', '</p>', '</li>' ), "\n", RawReader::str( $text ) );
		$lines = array();
		$split = preg_split( '/\r\n|\r|\n/', wp_strip_all_tags( $text ) );
		foreach ( false === $split ? array() : $split as $line ) {
			$line = trim( (string) preg_replace( '/^\s*(?:[-*•·]|\d+[.)])\s+/u', '', html_entity_decode( $line, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return CourseDetails::clean_points( $lines );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$groups = array();
		foreach ( Reader::course_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		if ( array() === $groups ) {
			return array();
		}
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta  = RawReader::post_meta( $ids, array_merge( array_keys( self::POINTS ), array( Schema::M_VIDEO, Schema::M_ATTACHMENTS, Schema::M_COMING_SOON, Schema::M_CS_CURRICULUM, Schema::M_CS_THUMBNAIL ) ) );
		$posts = array();
		foreach ( Db::rows( 'SELECT ID, post_status, post_date, post_date_gmt, post_author FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$posts[ (int) $row['ID'] ] = $row;
		}
		$out = array();
		foreach ( $groups as $home => $group ) {
			$points = array();
			foreach ( self::POINTS as $key => $kind ) {
				foreach ( $group->members as $lang => $id ) {
					$list = self::lines( $meta[ $id ][ $key ] ?? '' );
					if ( array() !== $list ) {
						$points[ $kind->value ][ (string) $lang ] = $list;
					}
				}
			}
			$m     = $meta[ $home ] ?? array();
			$files = array();
			$raw   = $m[ Schema::M_ATTACHMENTS ] ?? array();
			$list  = is_array( $raw ) ? $raw : ( is_numeric( $raw ) ? array( $raw ) : array() );
			foreach ( $list as $attachment ) {
				if ( RawReader::int( $attachment ) > 0 ) {
					$files[] = RawReader::int( $attachment );
				}
			}
			$post         = $posts[ $home ] ?? array();
			$soon         = RawReader::flag( $m[ Schema::M_COMING_SOON ] ?? '' ) || 'future' === ( $post['post_status'] ?? '' );
			$launch       = $soon ? self::utc_or_local( $post['post_date_gmt'] ?? '', $post['post_date'] ?? '' ) : null;
			$out[ $home ] = array(
				'home_lang' => $group->home_lang(),
				'points'    => $points,
				'video'     => Video::media( $m[ Schema::M_VIDEO ] ?? null ),
				'files'     => array_values( array_unique( $files ) ),
				'soon'      => $soon,
				'launch'    => $launch,
				'flags'     => $soon ? ( ComingSoonFlag::ON->value | ( RawReader::flag( $m[ Schema::M_CS_CURRICULUM ] ?? '' ) ? ComingSoonFlag::SHOW_DETAILS->value : 0 ) ) : 0,
				'cs_image'  => RawReader::int( $m[ Schema::M_CS_THUMBNAIL ] ?? 0 ),
				'author'    => (int) ( $post['post_author'] ?? 0 ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course = (int) ( Reader::objects( \RoosterLMS\Content\ObjectType::COURSE, array( (int) $key ) )[ (int) $key ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$old     = Services::course_repo()->get( $course );
		$prev    = null === $entry && null !== $old ? array(
			'flags'  => $old->coming_soon_flags,
			'launch' => $old->available_from,
		) : null;
		$home    = (string) $data['home_lang'];
		$details = Services::course_details();
		$strings = Services::strings();
		foreach ( self::POINTS as $kind ) {
			$all  = (array) ( $data['points'][ $kind->value ] ?? array() );
			$list = array_values( (array) ( $all[ $home ] ?? ( array() === $all ? array() : reset( $all ) ) ) );
			$ids  = $details->write_points( $course, $kind, $list );
			foreach ( $ids as $i => $id ) {
				$strings->register( TextObject::COURSE_POINT, $id, $list[ $i ], 'text' );
			}
			foreach ( $all as $lang => $texts ) {
				if ( (string) $lang === $home || array() === $ids ) {
					continue;
				}
				if ( count( (array) $texts ) !== count( $ids ) ) {
					$this->finding(
						$c,
						'points_count_differs',
						ImportObject::COURSE,
						$course,
						array(
							'lang' => (string) $lang,
							'kind' => $kind->value,
						)
					);
					continue;
				}
				foreach ( array_values( (array) $texts ) as $i => $text ) {
					$strings->import_translation( TextObject::COURSE_POINT, $ids[ $i ], $list[ $i ], (string) $lang, (string) $text, true, 'text' );
				}
			}
		}
		if ( $data['soon'] ) {
			if ( null === $data['launch'] ) {
				Db::query( 'UPDATE %i SET coming_soon_flags = %d WHERE id = %d', Db::table( 'courses' ), (int) $data['flags'], $course );
			} else {
				Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), (int) $data['flags'], (string) $data['launch'], $course );
			}
			if ( (int) $data['cs_image'] > 0 ) {
				$this->finding( $c, 'coming_soon_image', ImportObject::COURSE, $course, array( 'attachment' => (int) $data['cs_image'] ) );
			}
		}
		Services::course_repo()->forget( array( $course ) );
		Services::gate()->forget();
		if ( null !== $data['video'] ) {
			try {
				$media = Services::media()->set( MediaOwner::COURSE, $course, MediaRole::INTRO, (array) $data['video'], $c->actor, max( 0, (int) $data['author'] ) );
				$this->put( $c, 'course_intro', $key, ImportObject::MEDIA, $media->id, self::checksum( $data['video'] ) );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'intro_video_refused', ImportObject::COURSE, $course, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			}
		}
		$this->files( $c, $key, $course, (array) $data['files'], (int) $data['author'] );
		return new LmsWrite( ImportObject::COURSE_TEXT, $course, LedgerMode::COPIED, $prev );
	}

	private function files( ImportContext $c, string $home, int $course, array $files, int $author ): void {
		$keys    = array_map( static fn( int $a ): string => $home . ':' . $a, $files );
		$entries = $c->ledger->get_many( 'course_file', $keys );
		foreach ( $files as $attachment ) {
			$fkey = $home . ':' . $attachment;
			$e    = $entries[ $fkey ] ?? null;
			if ( null !== $e && null !== Services::course_files()->get( $e->object_id ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( $attachment ) ) {
				$this->finding( $c, 'course_file_missing', ImportObject::COURSE, $course, array( 'attachment' => $attachment ) );
				continue;
			}
			if ( ! AttachmentAccess::can_use( max( 0, $author ), $attachment ) ) {
				$this->finding( $c, 'course_file_refused', ImportObject::COURSE, $course, array( 'attachment' => $attachment ) );
				continue;
			}
			$title = self::line( get_post_field( 'post_title', $attachment, 'raw' ) );
			$title = '' !== $title ? $title : wp_basename( (string) get_attached_file( $attachment ) );
			$title = '' !== $title ? $title : (string) $attachment;
			$id    = Services::course_files()->insert( $course, $attachment, '', $title, FileAccess::ENROLLED, 0 );
			Services::strings()->register( TextObject::COURSE_FILE, $id, $title, 'title' );
			$this->put( $c, 'course_file', $fkey, ImportObject::COURSE_FILE, $id, self::checksum( $attachment ) );
		}
	}

	protected function undo_plan(): array {
		return array(
			array(
				'course_file',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					Services::course_files()->delete_rows( self::object_ids( $entries ) );
				},
			),
			array(
				'course_intro',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					self::delete_ids( 'media', self::object_ids( $entries ) );
					Services::media_repo()->forget();
				},
			),
			array(
				'course_content',
				static function ( ImportContext $c, array $entries ): void {
				unset( $c );
					foreach ( $entries as $entry ) {
						$course = $entry->object_id;
						$points = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d', Db::table( 'course_points' ), $course ) );
						Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_points' ), $course );
						Services::strings()->delete_objects( TextObject::COURSE_POINT, $points );
						if ( is_array( $entry->prev ) ) {
							$launch = $entry->prev['launch'] ?? null;
							if ( null === $launch ) {
								Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = NULL WHERE id = %d', Db::table( 'courses' ), (int) ( $entry->prev['flags'] ?? 0 ), $course );
							} else {
								Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), (int) ( $entry->prev['flags'] ?? 0 ), (string) $launch, $course );
							}
						}
					}
					Services::course_details()->forget();
					Services::course_repo()->forget();
				},
			),
		);
	}
}
