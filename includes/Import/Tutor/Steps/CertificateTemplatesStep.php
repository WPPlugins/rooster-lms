<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Certificates\TemplateMap;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplatesStep extends TutorStep {

	public const NONE = array( '', 'none', 'off', '0' );

	public function key(): string {
		return 'certificate_templates';
	}

	protected function source_type(): string {
		return 'cert_template';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CERT_TEMPLATE;
	}

	public static function course_templates( array $options ): array {
		$groups = Reader::course_groups( $options );
		$meta   = RawReader::post_meta( array_map( static fn( $g ): int => $g->home, $groups ), array( Schema::M_CERT_TEMPLATE ) );
		$out    = array();
		foreach ( $groups as $group ) {
			$value = sanitize_key( RawReader::str( $meta[ $group->home ][ Schema::M_CERT_TEMPLATE ] ?? '' ) );
			if ( ! in_array( $value, self::NONE, true ) ) {
				$out[ $group->home ] = $value;
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$keys = array_values( array_unique( self::course_templates( $c->options ) ) );
		sort( $keys, SORT_STRING );
		$out = array();
		foreach ( $keys as $key ) {
			if ( $key <= $after ) {
				continue;
			}
			$builder     = preg_match( '/^tutor_cb_(\d+)$/', $key, $m ) ? (int) $m[1] : 0;
			$post        = $builder > 0 ? get_post( $builder ) : null;
			$builder     = null !== $post && Schema::CERTIFICATE === $post->post_type ? $builder : 0;
			$meta        = $builder > 0 ? RawReader::post_meta( array( $builder ), array( '_thumbnail_id', 'tutor_certificate_dimension' ) )[ $builder ] ?? array() : array();
			$out[ $key ] = array(
				'title'      => null !== $post && $builder > 0 ? (string) $post->post_title : ucwords( str_replace( array( '_', '-' ), ' ', $key ) ),
				'background' => RawReader::int( $meta['_thumbnail_id'] ?? 0 ),
				'portrait'   => 'portrait' === RawReader::str( $meta['tutor_certificate_dimension'] ?? '' ),
				'builder'    => $builder,
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public static function markup( array $data ): string {
		$w     = $data['portrait'] ? 600 : 900;
		$h     = $data['portrait'] ? 900 : 600;
		$bg    = (int) $data['background'] > 0 ? (string) wp_get_attachment_image_url( (int) $data['background'], 'full' ) : '';
		$style = 'position:relative;width:' . $w . 'px;height:' . $h . 'px;margin:0 auto;overflow:hidden;background-color:#fff;'
			. ( '' !== $bg ? 'background-image:url(' . esc_url_raw( $bg ) . ');background-size:100% 100%;background-repeat:no-repeat;' : '' );
		$line  = static fn( int $top, int $size, string $text, int $left = 0, int $width = 0, string $align = 'center' ): string => '<div style="' . esc_attr( 'position:absolute;left:' . $left . 'px;top:' . $top . 'px;width:' . ( $width > 0 ? $width : $w ) . 'px;margin:0;line-height:1.3;font-size:' . $size . 'px;text-align:' . $align . ';' ) . '">' . $text . '</div>';
		return '<div class="rooster-lms-certificate-layout" style="' . esc_attr( $style ) . '">'
			. $line( (int) ( $h * 0.36 ), 36, '{{learner_name}}' )
			. $line( (int) ( $h * 0.52 ), 22, '{{course_title}}' )
			. $line( $h - 110, 14, '{{completed_on}}', 60, 300, 'left' )
			. $line( $h - 110, 14, '{{certificate_code}}', $w - 360, 300, 'right' )
			. '</div>';
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$args = array(
			'post_type'    => PostTypes::CERTIFICATE_TPL,
			'post_status'  => 'publish',
			/* translators: %s: a Tutor LMS certificate template's name. */
			'post_title'   => sprintf( __( '%s (Tutor LMS)', 'rooster-lms' ), (string) $data['title'] ),
			'post_content' => self::markup( $data ),
		);
		if ( null !== $entry && null !== get_post( $entry->object_id ) ) {
			$args['ID'] = $entry->object_id;
			wp_update_post( wp_slash( $args ) );
			$id = $entry->object_id;
		} else {
			$id = (int) wp_insert_post( wp_slash( $args ), false, false );
		}
		if ( $id <= 0 ) {
			$this->finding( $c, 'certificate_template_failed', ImportObject::CERT_TEMPLATE, 0, array( 'key' => $key ) );
			return null;
		}
		$this->finding( $c, (int) $data['builder'] > 0 ? 'certificate_builder_approximated' : 'certificate_design_approximated', ImportObject::CERT_TEMPLATE, $id, array( 'key' => $key ) );
		return new LmsWrite( ImportObject::CERT_TEMPLATE, $id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== get_post( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		global $wpdb;
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$templates = Reader::ledger_all( 'cert_template', ImportObject::CERT_TEMPLATE );
		$by_course = self::course_templates( $c->options );
		$courses   = Reader::objects( ObjectType::COURSE, array_keys( $by_course ) );
		foreach ( $by_course as $home => $key ) {
			$course   = $courses[ $home ] ?? 0;
			$template = $templates[ $key ] ?? 0;
			if ( $course <= 0 || $template <= 0 ) {
				continue;
			}
			$row     = Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d', Db::table( 'courses' ), $course );
			$current = null === $row || null === $row['certificate_tpl_id'] ? null : (int) $row['certificate_tpl_id'];
			if ( $current === $template ) {
				continue;
			}
			$old = $c->ledger->get_many( 'cert_course', array( (string) $course ) )[ (string) $course ] ?? null;
			\RoosterLMS\Data\Transaction::run(
				function () use ( $c, $course, $template, $current, $old ): void {
					Db::query( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), $template, $course );
					$this->put( $c, 'cert_course', (string) $course, ImportObject::CERT_ASSIGN, $course, (string) $template, LedgerMode::ADOPTED, $old?->prev ?? array( 'certificate_tpl_id' => $current ) );
				}
			);
		}
		Services::course_repo()->forget();
		TemplateMap::map_all();
		return null;
	}

	protected function undo_plan(): array {
		return array(
			array(
				'cert_course',
				static function ( ImportContext $c, array $entries ): void {
					global $wpdb;
					unset( $c );
					foreach ( $entries as $entry ) {
						$prev = is_array( $entry->prev ) ? ( $entry->prev['certificate_tpl_id'] ?? null ) : null;
						Db::query( null === $prev ? SqlPart::of( 'UPDATE %i SET certificate_tpl_id = NULL WHERE id = %d', Db::table( 'courses' ), $entry->object_id ) : SqlPart::of( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), (int) $prev, $entry->object_id ) );
					}
					Services::course_repo()->forget();
				},
			),
			array(
				'cert_template',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					foreach ( self::object_ids( $entries ) as $post ) {
						wp_delete_post( $post, true );
					}
				},
			),
		);
	}
}
