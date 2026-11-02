<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\ObjectType;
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
use RoosterLMS\Import\Lms\Content\ContentPipeline;
use RoosterLMS\Import\Lms\Content\Rules\LearnDashRules;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class ContentStep extends LdStep {

	private const PATTERNS = array( '[ld_', '[learndash', '<!-- wp:learndash/', '[course_content', '[student', '[visitor', '[course_complete', '[course_inprogress', '[course_notstarted' );

	private const NEVER = array( 'revision', 'attachment', 'nav_menu_item', 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'sfwd-question', 'sfwd-certificates', 'sfwd-assignment', 'sfwd-essays', 'sfwd-transactions', 'groups', 'rooster_cert_tpl' );

	public function key(): string {
		return 'content';
	}

	protected function source_type(): string {
		return 'content';
	}

	protected function object_type(): ImportObject {
		return ImportObject::POST;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$after   = self::after_id( $after );
		$adopted = SqlPart::of( 'SELECT object_id AS ID FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND mode = %d AND object_id > %d', Db::table( 'import_map' ), LdSite::SOURCE, 'post', ImportObject::POST->value, LedgerMode::ADOPTED->value, $after );
		$like    = array();
		foreach ( self::PATTERNS as $pattern ) {
			$like[] = SqlPart::of( 'post_content LIKE %s', '%' . $wpdb->esc_like( $pattern ) . '%' );
		}
		$others = SqlPart::of( 'SELECT ID FROM %i WHERE ID > %d AND post_status NOT IN (%s, %s) AND post_type NOT IN (' . implode( ',', array_fill( 0, count( self::NEVER ), '%s' ) ) . ')', array_merge( array( $wpdb->posts, $after, 'auto-draft', 'trash' ), self::NEVER ) )->add( ' AND (' )->add( SqlPart::join( ' OR ', $like ) )->add( ')' );
		$ids    = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT ID FROM (' )->add( $adopted )->add( ' UNION ' )->add( $others )->add( SqlPart::of( ') x ORDER BY ID LIMIT %d', max( 1, $limit ) ) ) ) );
		$posts  = LdSite::posts( $ids );
		$prev   = self::entries( $c, 'content', $ids );
		$adopt  = self::entries( $c, 'post', $ids );
		$out    = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $posts[ $id ] ) ) {
				continue;
			}
			$entry      = $prev[ (string) $id ] ?? null;
			$orig       = null !== $entry && is_array( $entry->prev ) && is_string( $entry->prev['post_content'] ?? null ) ? $entry->prev['post_content'] : $posts[ $id ]['content'];
			$out[ $id ] = array(
				'type'    => $posts[ $id ]['type'],
				'content' => $orig,
				'author'  => $posts[ $id ]['author'],
				'adopted' => LedgerMode::ADOPTED === ( $adopt[ (string) $id ]->mode ?? null ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$post     = (int) $key;
		$trusted  = ContentPipeline::trusted( (bool) ( $data['adopted'] ?? true ), (int) $data['author'] );
		$pipeline = ContentPipeline::for_source( LdSite::SOURCE, new LearnDashRules(), $trusted );
		$result   = $pipeline->convert( (string) $data['content'] );
		$html     = $result['html'];
		$this->sanitised( $c, $post, $result['report'] );
		$sum = array();
		foreach ( $result['report'] as $report => $n ) {
			$sum[ 'content:' . $report ] = (int) $n;
			if ( str_starts_with( (string) $report, 'unknown_' ) ) {
				$this->finding(
					$c,
					'content_unknown_tag',
					ImportObject::POST,
					$post,
					array(
						'tag'   => sanitize_text_field( (string) $report ),
						'count' => (int) $n,
					)
				);
			}
		}
		if ( \RoosterLMS\Content\PostTypes::LESSON === $data['type'] ) {
			$unit  = (int) ( LdSite::objects_of( ObjectType::UNIT, array( $post ) )[ $post ] ?? 0 );
			$video = $unit > 0 && null === Services::media_repo()->for_owner( MediaOwner::UNIT, $unit, MediaRole::PRIMARY ) ? $pipeline->extract_media( $html ) : null;
			if ( null !== $video ) {
				try {
					$row = Services::media()->set(
						MediaOwner::UNIT,
						$unit,
						MediaRole::PRIMARY,
						array(
							'kind'   => MediaKind::VIDEO,
							'source' => $video['media']['source']->value,
							'url'    => $video['media']['url'],
							'embed'  => $video['media']['embed'],
							'ref'    => $video['media']['ref'],
						),
						$c->actor,
						(int) $data['author']
					);
					self::put( $c, 'cmedia', $key, ImportObject::MEDIA, $row->id );
					$html                 = $video['html'];
					$sum['content:video'] = 1;
				} catch ( DomainError $e ) {
					$this->finding( $c, 'video_refused', ImportObject::UNIT, $unit );
				}
			}
		}
		$this->totals( $c, $sum );
		$current = (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post );
		if ( $html === $current && null === $entry ) {
			return null;
		}
		if ( null === $entry ) {
			self::put( $c, 'content_prev', $key, ImportObject::POST, $post, '', LedgerMode::ADOPTED, array( 'post_content' => $current ) );
		}
		if ( $html !== $current ) {
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $html, $post );
			clean_post_cache( $post );
		}
		return new LmsWrite( ImportObject::POST, $post, LedgerMode::ADOPTED, array( 'post_content' => (string) $data['content'] ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		global $wpdb;
		$n = (int) Db::value( 'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s)', $wpdb->postmeta, '_elementor_data', '%' . $wpdb->esc_like( '"widgetType":"ld-' ) . '%', '%' . $wpdb->esc_like( '"widgetType":"learndash' ) . '%' );
		if ( $n > 0 ) {
			$this->finding( $c, 'elementor_learndash_widgets', ImportObject::ELEMENTOR, 0, array( 'count' => $n ) );
		}
		return null;
	}

	protected function undo_phases( ImportContext $c ): array {
		$restore = static function ( array $entries ): array {
			global $wpdb;
			$done = array();
			foreach ( $entries as $e ) {
				if ( is_array( $e->prev ) && is_string( $e->prev['post_content'] ?? null ) ) {
					Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $e->prev['post_content'], $e->object_id );
					clean_post_cache( $e->object_id );
				}
				$done[] = $e->object_id;
			}
			return $done;
		};
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::MEDIA,
				'cmedia',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids  = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					$own  = array_map( 'intval', Db::col( SqlPart::of( 'SELECT owner_id FROM %i WHERE owner_type = %d', Db::table( 'media' ), MediaOwner::UNIT->value )->add( SqlPart::and_in( 'id', $ids ) ) ) );
					Services::media()->purge_owners( MediaOwner::UNIT, $own );
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::POST, 'content_prev', $cur, $deadline, $restore ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::POST, 'content', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
