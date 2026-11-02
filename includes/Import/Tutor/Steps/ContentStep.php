<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Content\ContentPipeline;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Questions;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class ContentStep extends TutorStep {

	private const ELEMENTOR = '_elementor_data';

	public function key(): string {
		return 'content';
	}

	protected function source_type(): string {
		return 'content';
	}

	protected function object_type(): ImportObject {
		return ImportObject::POST;
	}

	private static function post_ids( ImportContext $c, int $after, int $limit ): array {
		global $wpdb;
		$excluded = RawReader::excluded_statuses( $c->options );
		$sql      = SqlPart::of(
			'SELECT ID FROM %i WHERE ID > %d AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ") AND post_type <> 'revision' AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s )",
			array_merge( array( $wpdb->posts, $after ), $excluded, array( '%' . $wpdb->esc_like( '[tutor_' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:tutor' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:tutor-gutenberg' ) . '%' ) )
		);
		$ids      = array_map( 'intval', Db::col( $sql->add( SqlPart::of( ' ORDER BY ID LIMIT %d', max( 1, $limit ) ) ) ) );
		$ids      = array_merge( $ids, array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE meta_key = %s AND post_id > %d AND meta_value LIKE %s ORDER BY post_id LIMIT %d', $wpdb->postmeta, self::ELEMENTOR, $after, '%' . $wpdb->esc_like( '"widgetType":"etlms-' ) . '%', max( 1, $limit ) ) ) );
		$ids      = array_merge( $ids, array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE source_lms = %s AND source_type IN (%s, %s) AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'import_map' ), 'tutor', 'post', 'content', $after, max( 1, $limit ) ) ) );
		$ids      = RawReader::ids( $ids );
		return array_slice( $ids, 0, max( 1, $limit ) );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$ids = self::post_ids( $c, self::after_id( $after ), $limit );
		if ( array() === $ids ) {
			return array();
		}
		$rows    = array();
		$authors = array();
		foreach ( Db::rows( 'SELECT ID, post_author, post_content FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$rows[ (int) $row['ID'] ]    = (string) $row['post_content'];
			$authors[ (int) $row['ID'] ] = (int) $row['post_author'];
		}
		$adopted = $c->ledger->get_many( 'post', array_map( 'strval', $ids ) );
		$meta    = RawReader::post_meta( $ids, array( self::ELEMENTOR ) );
		$entries = $c->ledger->get_many( 'content', array_map( 'strval', $ids ) );
		$out     = array();
		foreach ( $ids as $id ) {
			$prev       = $entries[ (string) $id ]->prev ?? null;
			$content    = self::without_questions( is_array( $prev ) && is_string( $prev['post_content'] ?? null ) ? $prev['post_content'] : ( $rows[ $id ] ?? '' ) );
			$elementor  = is_array( $prev ) && array_key_exists( 'elementor', $prev ) ? $prev['elementor'] : ( isset( $meta[ $id ][ self::ELEMENTOR ] ) ? self::raw_meta( $id ) : null );
			$out[ $id ] = array(
				'content'   => $content,
				'elementor' => $elementor,
				'author'    => $authors[ $id ] ?? 0,
				'adopted'   => LedgerMode::ADOPTED === ( $adopted[ (string) $id ]->mode ?? null ),
			);
		}
		return $out;
	}

	private static function without_questions( string $content ): string {
		return str_contains( $content, '<!-- wp:rooster-lms/question ' ) ? Questions::strip( $content ) : $content;
	}

	private static function raw_meta( int $post_id ): ?string {
		global $wpdb;
		$value = Db::value( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1', $wpdb->postmeta, $post_id, self::ELEMENTOR );
		return null === $value ? null : (string) $value;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$post    = (int) $key;
		$trusted = ContentPipeline::trusted( (bool) ( $data['adopted'] ?? true ), (int) ( $data['author'] ?? 0 ) );
		$pipe    = ContentPipeline::for_source( 'tutor', $this->source->content_rules(), $trusted );
		$current = (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post );
		$blocks  = array();
		if ( preg_match_all( '#<!-- wp:rooster-lms/question (?:(?!-->).)*?/-->#s', $current, $m ) ) {
			$blocks = $m[0];
		}
		$out    = $pipe->convert( (string) $data['content'] );
		$html   = $this->lesson_media( $c, $post, $out['html'], $pipe );
		$report = array_diff_key( $out['report'], array_flip( array( 'kses_removed', 'kses_attributes', 'iframe_dropped' ) ) );
		$this->sanitised( $c, $post, $out['report'] );
		if ( array() !== $blocks ) {
			$html = ( '' !== trim( $html ) ? rtrim( $html ) . "\n\n" : '' ) . implode( "\n\n", $blocks );
		}
		if ( $html !== $current ) {
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $html, $post );
			clean_post_cache( $post );
		}
		if ( is_string( $data['elementor'] ) && '' !== $data['elementor'] ) {
			$doc = $pipe->convert_elementor( $data['elementor'] );
			foreach ( $doc['report'] as $k => $n ) {
				$report[ $k ] = ( $report[ $k ] ?? 0 ) + $n;
			}
			if ( $doc['changed'] || self::raw_meta( $post ) !== $doc['json'] ) {
				Db::query( 'UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $doc['json'], $post, self::ELEMENTOR );
				wp_cache_delete( $post, 'post_meta' );
			}
		}
		foreach ( $report as $code => $n ) {
			if ( ! str_ends_with( (string) $code, ':shortcode' ) && ! str_ends_with( (string) $code, ':block' ) && ! str_ends_with( (string) $code, ':widget' ) ) {
				$this->finding(
					$c,
					'content_converted',
					ImportObject::POST,
					$post,
					array(
						'code'  => substr( (string) $code, 0, 120 ),
						'count' => (int) $n,
					)
				);
			}
		}
		$prev = $entry?->prev ?? array(
			'post_content' => (string) $data['content'],
			'elementor'    => $data['elementor'],
		);
		return new LmsWrite( ImportObject::POST, $post, LedgerMode::ADOPTED, $prev );
	}

	private function lesson_media( ImportContext $c, int $post, string $html, ContentPipeline $pipe ): string {
		$unit = (int) ( Reader::objects( ObjectType::UNIT, array( $post ) )[ $post ] ?? 0 );
		if ( $unit <= 0 ) {
			return $html;
		}
		$row = Services::unit_repo()->get_many( array( $unit ) )[ $unit ] ?? null;
		if ( null === $row || UnitType::LESSON !== $row->type || (int) $row->home_post_id !== $post || null !== Services::media_repo()->for_owner( MediaOwner::UNIT, $unit, MediaRole::PRIMARY ) ) {
			return $html;
		}
		$found = $pipe->extract_media( $html );
		if ( null === $found ) {
			return $html;
		}
		try {
			$media = Services::media()->set(
				MediaOwner::UNIT,
				$unit,
				MediaRole::PRIMARY,
				array(
					'kind'   => MediaKind::VIDEO,
					'source' => $found['media']['source'],
					'url'    => $found['media']['url'],
					'embed'  => $found['media']['embed'],
					'ref'    => $found['media']['ref'],
				),
				$c->actor,
				max( 0, (int) get_post_field( 'post_author', $post, 'raw' ) )
			);
			$this->put( $c, 'content_media', (string) $post, ImportObject::MEDIA, $media->id );
			return $found['html'];
		} catch ( DomainError $e ) {
			$this->finding( $c, 'lesson_video_refused', ImportObject::UNIT, $unit, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			return $html;
		}
	}

	protected function undo_plan(): array {
		return array(
			array(
				'content_media',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					self::delete_ids( 'media', self::object_ids( $entries ) );
					Services::media_repo()->forget();
				},
			),
			array(
				'content',
				static function ( ImportContext $c, array $entries ): void {
					global $wpdb;
					unset( $c );
					foreach ( $entries as $entry ) {
						$post    = (int) $entry->source_key;
						$prev    = is_array( $entry->prev ) ? $entry->prev : array();
						$current = (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post );
						$blocks  = preg_match_all( '#<!-- wp:rooster-lms/question (?:(?!-->).)*?/-->#s', $current, $m ) ? $m[0] : array();
						$body    = (string) ( $prev['post_content'] ?? '' );
						if ( array() !== $blocks ) {
							$body = ( '' !== trim( $body ) ? rtrim( $body ) . "\n\n" : '' ) . implode( "\n\n", $blocks );
						}
						Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $body, $post );
						if ( is_string( $prev['elementor'] ?? null ) ) {
							Db::query( 'UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $prev['elementor'], $post, self::ELEMENTOR );
							wp_cache_delete( $post, 'post_meta' );
						}
						clean_post_cache( $post );
					}
				},
			),
		);
	}
}
