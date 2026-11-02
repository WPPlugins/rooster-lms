<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplatesStep extends BaseStep {

	public const SOURCE_TYPE = 'stm-certificates';

	private const FIELDS = array(
		'student_name' => '{{learner_name}}',
		'course_name'  => '{{course_title}}',
		'code'         => '{{certificate_code}}',
		'current_date' => '{{completed_on}}',
		'end_date'     => '{{completed_on}}',
		'start_date'   => '{{completed_on}}',
		'qrcode'       => '{{verify_url}}',
	);

	public function key(): string {
		return 'certificate_templates';
	}

	private static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows( "SELECT ID, post_title, post_modified_gmt FROM %i WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d", $wpdb->posts, self::SOURCE_TYPE, $after, max( 1, $limit ) );
	}

	public function count( ImportContext $c ): StepCount {
		$rows = self::rows( 0, 1000 );
		$out  = array(
			'templates' => count( $rows ),
			'qrcodes'   => 0,
		);
		foreach ( $rows as $row ) {
			foreach ( self::fields( (int) $row['ID'] ) as $field ) {
				$out['qrcodes'] += 'qrcode' === ( $field['type'] ?? '' ) ? 1 : 0;
			}
		}
		$out['courses'] = count( self::assignments( self::existing_templates( $c ) ) );
		return new StepCount( count( $rows ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::rows( (int) $after, $limit );
		if ( array() === $rows ) {
			$this->totals( $c, $this->assign( $c ) );
			\RoosterLMS\Certificates\TemplateMap::map_all();
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = (int) $row['ID'];
			foreach ( $this->one( $c, $row ) as $slot => $n ) {
				$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + $n;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private static function fields( int $post_id ): array {
		$raw  = (string) get_post_meta( $post_id, 'stm_fields', true );
		$list = json_decode( $raw, true );
		if ( ! is_array( $list ) ) {
			$list = json_decode( wp_unslash( $raw ), true );
		}
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	public static function markup( int $post_id ): array {
		$portrait = 'portrait' === (string) get_post_meta( $post_id, 'stm_orientation', true );
		$width    = $portrait ? 600 : 900;
		$height   = $portrait ? 900 : 600;
		$bg       = (string) wp_get_attachment_image_url( (int) get_post_meta( $post_id, '_thumbnail_id', true ), 'full' );
		$style    = 'position:relative;width:' . $width . 'px;height:' . $height . 'px;margin:0 auto;overflow:hidden;background-color:#fff;'
			. ( '' !== $bg ? 'background-image:url(' . esc_url_raw( $bg ) . ');background-size:100% 100%;background-repeat:no-repeat;' : '' );
		$html     = '<div class="rooster-lms-certificate-layout" style="' . esc_attr( $style ) . '">';
		$qr       = 0;
		foreach ( self::fields( $post_id ) as $field ) {
			$type = (string) ( $field['type'] ?? 'text' );
			$box  = 'position:absolute;left:' . (int) ( $field['x'] ?? 0 ) . 'px;top:' . (int) ( $field['y'] ?? 0 ) . 'px;width:' . max( 1, (int) ( $field['w'] ?? 100 ) ) . 'px;height:' . max( 1, (int) ( $field['h'] ?? 20 ) ) . 'px;z-index:' . (int) ( $field['z'] ?? 1 ) . ';';
			if ( 'image' === $type ) {
				$src = esc_url_raw( (string) ( $field['content'] ?? '' ) );
				if ( '' !== $src ) {
					$html .= '<img src="' . esc_url( $src ) . '" alt="" style="' . esc_attr( $box . 'object-fit:contain;' ) . '">';
				}
				continue;
			}
			$styles = is_array( $field['styles'] ?? null ) ? $field['styles'] : array();
			$text   = $box . 'margin:0;line-height:1.3;overflow:hidden;'
				. 'font-size:' . ( preg_match( '/^\d+(\.\d+)?px$/', (string) ( $styles['fontSize'] ?? '' ) ) ? $styles['fontSize'] : '14px' ) . ';'
				. ( '' !== (string) ( $styles['fontFamily'] ?? '' ) ? 'font-family:' . preg_replace( '/[^A-Za-z0-9 ,\'-]/', '', (string) $styles['fontFamily'] ) . ', sans-serif;' : '' )
				. ( is_array( $styles['color'] ?? null ) && preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) ( $styles['color']['hex'] ?? '' ) ) ? 'color:' . $styles['color']['hex'] . ';' : '' )
				. ( in_array( (string) ( $styles['textAlign'] ?? '' ), array( 'left', 'center', 'right', 'justify' ), true ) ? 'text-align:' . $styles['textAlign'] . ';' : '' )
				. ( true === ( $styles['fontWeight'] ?? false ) || in_array( (string) ( $styles['fontWeight'] ?? '' ), array( 'bold', '600', '700', '800', '900' ), true ) ? 'font-weight:700;' : '' )
				. ( true === ( $styles['fontStyle'] ?? false ) || 'italic' === ( $styles['fontStyle'] ?? '' ) ? 'font-style:italic;' : '' );
			if ( 'qrcode' === $type ) {
				++$qr;
				$text .= 'font-size:10px;word-break:break-all;';
			}
			$content = self::FIELDS[ $type ] ?? esc_html( wp_strip_all_tags( (string) ( $field['content'] ?? '' ) ) );
			$html   .= '<div style="' . esc_attr( $text ) . '">' . $content . '</div>';
		}
		return array(
			'html'    => $html . '</div>',
			'qrcodes' => $qr,
		);
	}

	private function one( ImportContext $c, array $row ): array {
		$key    = (string) (int) $row['ID'];
		$built  = self::markup( (int) $row['ID'] );
		$check  = self::checksum( array( $built['html'], (string) $row['post_title'] ) );
		$entry  = $this->entry( 'certificate_template', $key );
		$out    = $built['qrcodes'] > 0 ? array( 'qrcode_as_link' => $built['qrcodes'] ) : array();
		$source = (int) $row['ID'];
		if ( null !== $entry && $entry->checksum === $check && null !== get_post( $entry->object_id ) ) {
			return $out + array( 'unchanged' => 1 );
		}
		$post_id = null !== $entry && null !== get_post( $entry->object_id ) ? $entry->object_id : 0;
		$result  = Transaction::run(
			function () use ( $c, $key, $built, $check, $row, $post_id, $source ): string {
				$args = array(
					'post_type'    => PostTypes::CERTIFICATE_TPL,
					'post_status'  => 'publish',
					'post_title'   => (string) $row['post_title'],
					'post_content' => $built['html'],
				);
				if ( $post_id > 0 ) {
					$args['ID'] = $post_id;
					wp_update_post( wp_slash( $args ) );
					$c->ledger->put( 'certificate_template', $key, ImportObject::CERT_TEMPLATE, $post_id, $check, LedgerMode::COPIED, null, $c->run->id );
					return 'updated';
				}
				$id = (int) wp_insert_post( wp_slash( $args ), false, false );
				if ( $id <= 0 ) {
					return 'failed';
				}
				self::link_translation( $id, $source );
				$c->ledger->put( 'certificate_template', $key, ImportObject::CERT_TEMPLATE, $id, $check, LedgerMode::COPIED, null, $c->run->id );
				return 'created';
			}
		);
		return $out + array( (string) $result => 1 );
	}

	private static function link_translation( int $template_id, int $design_id ): void {
		if ( ! has_filter( 'wpml_element_language_details' ) ) {
			return;
		}
		$details = apply_filters(
			'wpml_element_language_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			null,
			array(
				'element_id'   => $design_id,
				'element_type' => 'post_' . self::SOURCE_TYPE,
			)
		);
		if ( ! is_object( $details ) || empty( $details->language_code ) ) {
			return;
		}
		$trid = 0;
		$type = 'post_' . self::SOURCE_TYPE;
		foreach ( (array) apply_filters( 'wpml_get_element_translations', array(), (int) $details->trid, $type ) as $sibling ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			if ( ! is_object( $sibling ) || (int) $sibling->element_id === $design_id ) {
				continue;
			}
			$done = (int) ( Db::col( "SELECT object_id FROM %i WHERE source_lms = %s AND source_type = 'certificate_template' AND source_key = %s LIMIT 1", Db::table( 'import_map' ), Schema::SOURCE, (string) (int) $sibling->element_id )[0] ?? 0 );
			if ( $done > 0 ) {
				$trid = (int) apply_filters( 'wpml_element_trid', 0, $done, 'post_' . PostTypes::CERTIFICATE_TPL ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
				break;
			}
		}
		do_action(
			'wpml_set_element_language_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own action.
			array(
				'element_id'    => $template_id,
				'element_type'  => 'post_' . PostTypes::CERTIFICATE_TPL,
				'trid'          => $trid > 0 ? $trid : false,
				'language_code' => (string) $details->language_code,
			)
		);
	}

	private static function existing_templates( ImportContext $c ): array {
		unset( $c );
		$out = array();
		foreach ( Db::rows( "SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = 'certificate_template'", Db::table( 'import_map' ), Schema::SOURCE ) as $row ) {
			$out[ (int) $row['source_key'] ] = (int) $row['object_id'];
		}
		return $out;
	}

	private static function assignments( array $templates ): array {
		if ( array() === $templates ) {
			return array();
		}
		global $wpdb;
		$by_category = array();
		foreach ( array_keys( $templates ) as $design ) {
			$raw = maybe_unserialize( get_post_meta( $design, 'stm_category', true ) );
			$ids = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
			foreach ( $ids as $term ) {
				$term = Reader::int( $term );
				if ( $term > 0 && ! isset( $by_category[ $term ] ) ) {
					$by_category[ $term ] = $design;
				}
			}
		}
		$out = array();
		$map = Db::table( 'object_posts' );
		foreach ( Db::rows( 'SELECT op.object_id AS course_id, op.post_id, pm.meta_value AS chosen FROM %i op LEFT JOIN %i pm ON pm.post_id = op.post_id AND pm.meta_key = %s WHERE op.object_type = %d ORDER BY op.object_id, op.post_id', $map, $wpdb->postmeta, 'course_certificate', ImportObject::COURSE->value ) as $row ) {
			$course = (int) $row['course_id'];
			$chosen = Reader::int( $row['chosen'] ?? 0 );
			if ( isset( $templates[ $chosen ] ) ) {
				$out[ $course ] = $templates[ $chosen ];
				continue;
			}
			if ( isset( $out[ $course ] ) || array() === $by_category ) {
				continue;
			}
			foreach ( wp_get_object_terms( (int) $row['post_id'], get_object_taxonomies( (string) get_post_type( (int) $row['post_id'] ) ), array( 'fields' => 'ids' ) ) as $term ) {
				if ( isset( $by_category[ (int) $term ] ) ) {
					$out[ $course ] = $templates[ $by_category[ (int) $term ] ];
					break;
				}
			}
		}
		return $out;
	}

	private function assign( ImportContext $c ): array {
		global $wpdb;
		$sum = array();
		foreach ( self::assignments( self::existing_templates( $c ) ) as $course => $template ) {
			$row     = Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d', Db::table( 'courses' ), $course );
			$current = null === $row || null === $row['certificate_tpl_id'] ? null : (int) $row['certificate_tpl_id'];
			if ( null !== $current && (int) $current === $template ) {
				$sum['courses_unchanged'] = ( $sum['courses_unchanged'] ?? 0 ) + 1;
				continue;
			}
			Transaction::run(
				static function () use ( $c, $course, $template, $current ): void {
					Db::query( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), $template, $course );
					$c->ledger->put( 'certificate_course', (string) $course, ImportObject::CERT_ASSIGN, $course, (string) $template, LedgerMode::ADOPTED, array( 'certificate_tpl_id' => null === $current ? null : (int) $current ), $c->run->id );
				}
			);
			$sum['courses_assigned'] = ( $sum['courses_assigned'] ?? 0 ) + 1;
		}
		if ( array() !== $sum ) {
			\RoosterLMS\Domain\Services::course_repo()->forget();
		}
		return $sum;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::CERT_ASSIGN,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						$done = array();
						foreach ( $entries as $entry ) {
							$prev = is_array( $entry->prev ) ? ( $entry->prev['certificate_tpl_id'] ?? null ) : null;
							Db::query( null === $prev ? SqlPart::of( 'UPDATE %i SET certificate_tpl_id = NULL WHERE id = %d', Db::table( 'courses' ), $entry->object_id ) : SqlPart::of( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), (int) $prev, $entry->object_id ) );
							$done[] = $entry->object_id;
						}
						return $done;
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::CERT_TEMPLATE,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							wp_delete_post( $entry->object_id, true );
							$done[] = $entry->object_id;
						}
						return $done;
					}
				),
			)
		);
	}
}
