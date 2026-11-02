<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Certificates\TemplateMap;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplatesStep extends LpStep {

	public const LAYERS = array(
		'student-name'      => '{{learner_name}}',
		'course-name'       => '{{course_title}}',
		'course-start-date' => '{{completed_on}}',
		'course-end-date'   => '{{completed_on}}',
		'current-date'      => '{{completed_on}}',
		'verified-link'     => '{{verify_url}}',
		'qr-code'           => '{{verify_url}}',
	);

	private const WIDTH = 900;

	public function key(): string {
		return 'certificate_templates';
	}

	protected function source_type(): string {
		return 'cert_tpl';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CERT_TEMPLATE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows = RawReader::posts( array( Reader::CERT ), $this->opts( $c ), self::after_id( $after ), $limit, array( 'ID', 'post_title' ) );
		$meta = Reader::meta( array_keys( $rows ), array( '_lp_cert_template', '_lp_cert_background', '_thumbnail_id', '_lp_cert_layers' ) );
		$out  = array();
		foreach ( $rows as $id => $row ) {
			$m      = $meta[ $id ] ?? array();
			$layers = $m['_lp_cert_layers'] ?? array();
			if ( is_string( $layers ) ) {
				$decoded = json_decode( $layers, true );
				$layers  = is_array( $decoded ) ? $decoded : array();
			}
			$background = '';
			foreach ( array( '_lp_cert_template', '_lp_cert_background', '_thumbnail_id' ) as $key ) {
				$background = '' !== $background ? $background : RawReader::str( $m[ $key ] ?? '' );
			}
			$out[ $id ] = array(
				'title'      => (string) $row['post_title'],
				'background' => $background,
				'layers'     => array_values( array_filter( is_array( $layers ) ? $layers : array(), 'is_array' ) ),
			);
		}
		return $out;
	}

	public static function markup( array $data ): array {
		$bg     = (string) $data['background'];
		$att    = ctype_digit( $bg ) ? (int) $bg : (int) attachment_url_to_postid( $bg );
		$url    = $att > 0 ? (string) wp_get_attachment_image_url( $att, 'full' ) : ( 1 === preg_match( '#^https?://#i', $bg ) ? $bg : '' );
		$meta   = $att > 0 ? wp_get_attachment_metadata( $att ) : false;
		$width  = is_array( $meta ) && (int) ( $meta['width'] ?? 0 ) > 0 ? (int) $meta['width'] : self::WIDTH;
		$height = is_array( $meta ) && (int) ( $meta['height'] ?? 0 ) > 0 ? (int) round( self::WIDTH * (int) $meta['height'] / $width ) : 600;
		$scale  = self::WIDTH / $width;
		$style  = 'position:relative;width:' . self::WIDTH . 'px;height:' . $height . 'px;margin:0 auto;overflow:hidden;background-color:#fff;'
			. ( '' !== $url ? 'background-image:url(' . esc_url_raw( $url ) . ');background-size:100% 100%;background-repeat:no-repeat;' : '' );
		$html   = '<div class="rooster-lms-certificate-layout" style="' . esc_attr( $style ) . '">';
		$qr     = 0;
		$skip   = 0;
		foreach ( (array) $data['layers'] as $layer ) {
			$name = strtolower( RawReader::str( $layer['name'] ?? ( $layer['type'] ?? '' ) ) );
			if ( 'custom' === $name || ( '' === $name && '' !== RawReader::str( $layer['text'] ?? '' ) ) ) {
				$content = esc_html( wp_strip_all_tags( RawReader::str( $layer['text'] ?? '' ) ) );
			} elseif ( isset( self::LAYERS[ $name ] ) ) {
				$content = self::LAYERS[ $name ];
				$qr     += 'qr-code' === $name ? 1 : 0;
			} else {
				++$skip;
				continue;
			}
			$size  = (float) ( $layer['fontSize'] ?? 18 );
			$color = RawReader::str( $layer['fill'] ?? ( $layer['color'] ?? '' ) );
			$align = RawReader::str( $layer['textAlign'] ?? '' );
			$box   = 'position:absolute;left:' . (int) round( (float) ( $layer['left'] ?? 0 ) * $scale ) . 'px;top:' . (int) round( (float) ( $layer['top'] ?? 0 ) * $scale ) . 'px;margin:0;line-height:1.3;white-space:nowrap;'
				. 'font-size:' . max( 6, (int) round( $size * $scale ) ) . 'px;'
				. ( '' !== RawReader::str( $layer['fontFamily'] ?? '' ) ? 'font-family:' . preg_replace( '/[^A-Za-z0-9 ,\'-]/', '', RawReader::str( $layer['fontFamily'] ) ) . ', sans-serif;' : '' )
				. ( 1 === preg_match( '/^#[0-9a-fA-F]{3,8}$/', $color ) ? 'color:' . $color . ';' : '' )
				. ( in_array( $align, array( 'left', 'center', 'right' ), true ) ? 'text-align:' . $align . ';' : '' );
			$html .= '<div style="' . esc_attr( $box ) . '">' . $content . '</div>';
		}
		return array(
			'html'    => $html . '</div>',
			'qr'      => $qr,
			'unknown' => $skip,
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$built = self::markup( $data );
		$args  = array(
			'post_type'    => PostTypes::CERTIFICATE_TPL,
			'post_status'  => 'publish',
			'post_title'   => '' !== trim( (string) $data['title'] ) ? (string) $data['title'] : 'LearnPress ' . $key,
			'post_content' => $built['html'],
		);
		$post  = null !== $entry && null !== get_post( $entry->object_id ) ? $entry->object_id : 0;
		if ( $post > 0 ) {
			$args['ID'] = $post;
			wp_update_post( wp_slash( $args ) );
		} else {
			$post = (int) wp_insert_post( wp_slash( $args ), false, false );
		}
		if ( $post <= 0 ) {
			$this->finding( $c, 'certificate_template_failed', ImportObject::POST, (int) $key );
			return null;
		}
		if ( $built['qr'] > 0 ) {
			$this->finding( $c, 'qrcode_as_link', ImportObject::CERT_TEMPLATE, $post );
		}
		if ( $built['unknown'] > 0 ) {
			$this->finding( $c, 'certificate_layer_unknown', ImportObject::CERT_TEMPLATE, $post, array( 'count' => $built['unknown'] ) );
		}
		return new LmsWrite( ImportObject::CERT_TEMPLATE, $post );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return PostTypes::CERTIFICATE_TPL === get_post_type( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$groups = Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) );
		$homes  = array_map( static fn( $g ): int => $g->home, $groups );
		$meta   = Reader::meta( $homes, array( '_lp_cert' ) );
		$sum    = array();
		foreach ( $groups as $group ) {
			$cert = RawReader::int( $meta[ $group->home ]['_lp_cert'] ?? 0 );
			if ( $cert <= 0 ) {
				continue;
			}
			$course = $this->entry( $c, 'course', (string) $group->home );
			$tpl    = $this->entry( $c, 'cert_tpl', (string) $cert );
			if ( null === $course || null === Services::course_repo()->get( $course->object_id ) ) {
				continue;
			}
			if ( null === $tpl ) {
				$this->finding( $c, 'certificate_template_missing', ImportObject::COURSE, $course->object_id, array( 'cert' => $cert ) );
				continue;
			}
			$row     = Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d', Db::table( 'courses' ), $course->object_id );
			$current = null === $row || null === $row['certificate_tpl_id'] ? null : (int) $row['certificate_tpl_id'];
			if ( $current === $tpl->object_id ) {
				self::add( $sum, 'courses_unchanged' );
				continue;
			}
			$known = $this->entry( $c, 'certificate_course', (string) $course->object_id );
			Db::query( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), $tpl->object_id, $course->object_id );
			$this->put( $c, 'certificate_course', (string) $course->object_id, ImportObject::CERT_ASSIGN, $course->object_id, (string) $tpl->object_id, LedgerMode::ADOPTED, null !== $known ? $known->prev : array( 'certificate_tpl_id' => $current ) );
			self::add( $sum, 'courses_assigned' );
		}
		TemplateMap::map_all();
		Services::course_repo()->forget();
		$this->totals( $c, $sum );
		return null;
	}

	protected function undo_plan(): array {
		return array(
			array(
				'certificate_course',
				ImportObject::CERT_ASSIGN,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$done = array();
					foreach ( $entries as $entry ) {
						$prev = is_array( $entry->prev ) ? ( $entry->prev['certificate_tpl_id'] ?? null ) : null;
						Db::query( null === $prev ? SqlPart::of( 'UPDATE %i SET certificate_tpl_id = NULL WHERE id = %d', Db::table( 'courses' ), $entry->object_id ) : SqlPart::of( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), (int) $prev, $entry->object_id ) );
						$done[] = $entry->object_id;
					}
					Services::course_repo()->forget();
					return $done;
				},
			),
			array(
				'cert_tpl',
				ImportObject::CERT_TEMPLATE,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						wp_delete_post( $entry->object_id, true );
						$done[] = $entry->object_id;
					}
					return $done;
				},
			),
		);
	}
}
