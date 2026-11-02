<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Content\ContentPipeline;
use RoosterLMS\Import\Lms\Content\Rules\LearnPressRules;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class ContentStep extends LpStep {

	public function key(): string {
		return 'content';
	}

	protected function source_type(): string {
		return 'content';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LP_CONTENT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$from    = self::after_id( $after );
		$adopted = array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'import_map' ), Reader::SOURCE, 'post', ImportObject::POST->value, $from, $limit ) );
		$tagged  = array_map( 'intval', Db::col( "SELECT ID FROM %i WHERE ID > %d AND post_type NOT IN ('revision', 'attachment', 'nav_menu_item') AND post_status NOT IN ('auto-draft', 'inherit', 'trash') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT %d", $wpdb->posts, $from, '%' . $wpdb->esc_like( '[learn_press_' ) . '%', '%' . $wpdb->esc_like( '[learnpress_' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:learnpress/' ) . '%', $limit ) );
		$ids     = array_values( array_unique( array_merge( $adopted, $tagged ) ) );
		sort( $ids );
		$ids = array_slice( $ids, 0, $limit );
		if ( array() === $ids ) {
			return array();
		}
		$posts   = Reader::posts( $ids );
		$entries = $c->ledger->get_many( 'content', array_map( 'strval', $ids ) );
		$types   = Reader::original_types( $ids );
		$out     = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $posts[ $id ] ) ) {
				continue;
			}
			$entry      = $entries[ (string) $id ] ?? null;
			$out[ $id ] = array(
				'content' => null !== $entry && is_string( $entry->prev['post_content'] ?? null ) ? $entry->prev['post_content'] : $posts[ $id ]['content'],
				'lesson'  => Reader::LESSON === ( $types[ $id ] ?? '' ),
				'author'  => (int) $posts[ $id ]['author'],
				'adopted' => in_array( $id, $adopted, true ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$post     = (int) $key;
		$original = (string) $data['content'];
		$trusted  = ContentPipeline::trusted( (bool) ( $data['adopted'] ?? true ), (int) ( $data['author'] ?? 0 ) );
		$html     = null;
		if ( $data['lesson'] && null !== LessonsStep::video( $original ) ) {
			$unit = Maps::units( array( $post ) )[ $post ] ?? 0;
			if ( $unit > 0 && null !== Db::value( 'SELECT id FROM %i WHERE owner_type = %d AND owner_id = %d AND role = %d', Db::table( 'media' ), MediaOwner::UNIT->value, $unit, MediaRole::PRIMARY->value ) ) {
				$html = '';
				$this->totals( $c, array( 'video_bodies' => 1 ) );
			}
		}
		if ( null === $html ) {
			$pipeline = ContentPipeline::for_source( Reader::SOURCE, new LearnPressRules(), $trusted );
			$result   = $pipeline->convert( $original );
			$html     = (string) $result['html'];
			$this->sanitised( $c, $post, (array) $result['report'] );
			foreach ( array_diff_key( (array) $result['report'], array_flip( array( 'kses_removed', 'kses_attributes', 'iframe_dropped' ) ) ) as $tag => $n ) {
				$this->finding(
					$c,
					'content_tag',
					ImportObject::POST,
					$post,
					array(
						'tag'   => (string) $tag,
						'count' => (int) $n,
					)
				);
			}
		}
		$current = Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $post );
		if ( null === $current ) {
			return null;
		}
		if ( $html === $original ) {
			return new LmsWrite( ImportObject::LP_CONTENT, $post, null !== $entry ? $entry->mode : LedgerMode::COPIED, null !== $entry ? $entry->prev : null );
		}
		if ( $html !== (string) $current ) {
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $html, $post );
			clean_post_cache( $post );
		}
		return new LmsWrite( ImportObject::LP_CONTENT, $post, LedgerMode::ADOPTED, array( 'post_content' => $original ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		global $wpdb;
		$n = (int) Db::value( 'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s)', $wpdb->postmeta, '_elementor_data', '%' . $wpdb->esc_like( '"widgetType":"learnpress' ) . '%', '%' . $wpdb->esc_like( '"widgetType":"thim-ekits-' ) . '%' );
		if ( $n > 0 ) {
			$this->finding( $c, 'elementor_learnpress_widgets', ImportObject::ELEMENTOR, 0, array( 'count' => $n ) );
		}
		return null;
	}

	public static function restore( array $entries ): array {
		global $wpdb;
		$done = array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry->prev ) && is_string( $entry->prev['post_content'] ?? null ) ) {
				Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $entry->prev['post_content'], $entry->object_id );
				clean_post_cache( $entry->object_id );
			}
			$done[] = $entry->object_id;
		}
		return $done;
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		return self::restore( $entries );
	}
}
