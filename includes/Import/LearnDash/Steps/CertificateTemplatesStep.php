<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Content\ContentPipeline;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplatesStep extends LdStep {

	public function key(): string {
		return 'certificate_templates';
	}

	protected function source_type(): string {
		return 'cert';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CERT_TEMPLATE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows = RawReader::posts( array( LdSite::CERTIFICATE ), \RoosterLMS\Import\Lms\LmsSource::options( $c->options ), self::after_id( $after ), $limit, array( 'ID', 'post_title', 'post_content', 'post_status' ) );
		$meta = RawReader::post_meta( array_keys( $rows ), array( '_thumbnail_id', 'learndash_certificate_options' ) );
		$out  = array();
		foreach ( $rows as $id => $row ) {
			$options    = $meta[ $id ]['learndash_certificate_options'] ?? array();
			$out[ $id ] = array(
				'title'      => (string) $row['post_title'],
				'content'    => (string) $row['post_content'],
				'background' => RawReader::int( $meta[ $id ]['_thumbnail_id'] ?? 0 ),
				'portrait'   => is_array( $options ) && 'P' === strtoupper( RawReader::str( $options['pdf_page_orientation'] ?? 'L' ) ),
			);
		}
		return $out;
	}

	public static function convert( string $body ): array {
		$lost      = 0;
		$first     = str_contains( $body, 'first_name' ) && str_contains( $body, 'last_name' );
		$html      = (string) preg_replace_callback(
			'/\[(usermeta|courseinfo|quizinfo|groupinfo)\b([^\]]*)\]/i',
			static function ( array $m ) use ( &$lost, $first ): string {
				$atts  = shortcode_parse_atts( trim( $m[2] ) );
				$atts  = is_array( $atts ) ? $atts : array();
				$field = strtolower( (string) ( $atts['field'] ?? ( $atts['show'] ?? '' ) ) );
				switch ( strtolower( $m[1] ) ) {
					case 'usermeta':
						if ( in_array( $field, array( 'display_name', 'user_nicename', 'nickname', 'first_name', '' ), true ) ) {
							return '{{learner_name}}';
						}
						if ( 'last_name' === $field ) {
							return $first ? '' : '{{learner_name}}';
						}
						break;
					case 'courseinfo':
						if ( 'course_title' === $field || '' === $field ) {
							return '{{course_title}}';
						}
						if ( 'completed_on' === $field ) {
							return '{{completed_on}}';
						}
						break;
				}
				++$lost;
				return '';
			},
			$body
		);
		$converted = ( new ContentPipeline( new \RoosterLMS\Import\Lms\Content\Rules\LearnDashRules() ) )->convert( $html );
		foreach ( $converted['report'] as $key => $n ) {
			$lost += str_starts_with( (string) $key, 'iframe' ) || str_starts_with( (string) $key, 'kses_' ) ? 0 : (int) $n;
		}
		return array(
			'html'   => $converted['html'],
			'lost'   => $lost,
			'report' => $converted['report'],
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$conv = self::convert( (string) $data['content'] );
		if ( $conv['lost'] > 0 ) {
			$this->finding( $c, 'certificate_shortcode', ImportObject::POST, (int) $key, array( 'count' => $conv['lost'] ) );
		}
		$this->sanitised( $c, (int) $key, $conv['report'] );
		if ( has_blocks( (string) $data['content'] ) && str_contains( (string) $data['content'], 'wp:learndash/' ) ) {
			$this->finding( $c, 'certificate_builder_layout', ImportObject::POST, (int) $key );
		}
		$bg    = (int) $data['background'] > 0 ? (string) wp_get_attachment_image_url( (int) $data['background'], 'full' ) : '';
		$w     = $data['portrait'] ? 600 : 900;
		$h     = $data['portrait'] ? 900 : 600;
		$style = 'position:relative;width:' . $w . 'px;min-height:' . $h . 'px;margin:0 auto;padding:48px;box-sizing:border-box;background-color:#fff;'
			. ( '' !== $bg ? 'background-image:url(' . esc_url_raw( $bg ) . ');background-size:100% 100%;background-repeat:no-repeat;' : '' );
		$html  = '<div class="rooster-lms-certificate-layout" style="' . esc_attr( $style ) . '">' . $conv['html'] . '</div>';
		$args  = array(
			'post_type'    => PostTypes::CERTIFICATE_TPL,
			'post_status'  => 'publish',
			'post_title'   => (string) $data['title'],
			'post_content' => $html,
		);
		$post  = null !== $entry && false !== get_post_status( $entry->object_id ) ? $entry->object_id : 0;
		if ( $post > 0 ) {
			wp_update_post( wp_slash( $args + array( 'ID' => $post ) ) );
		} else {
			$post = (int) wp_insert_post( wp_slash( $args ), false, false );
		}
		if ( $post <= 0 ) {
			$this->finding( $c, 'certificate_not_created', ImportObject::POST, (int) $key );
			return null;
		}
		Services::cert_templates()->ensure( $post );
		return new LmsWrite( ImportObject::CERT_TEMPLATE, $post );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$site  = $this->site( $c );
		$map   = $site->course_map( $c->options );
		$homes = array();
		foreach ( $site->course_groups( $c->options ) as $group ) {
			$homes[] = $group->home;
		}
		$meta     = RawReader::post_meta( $homes, array( '_ld_certificate' ) );
		$settings = $site->course_settings( $homes );
		$sum      = 0;
		foreach ( $homes as $home ) {
			$cert = RawReader::int( $meta[ $home ]['_ld_certificate'] ?? ( $settings[ $home ]['certificate'] ?? 0 ) );
			$cert = $cert > 0 ? $cert : RawReader::int( $settings[ $home ]['certificate'] ?? 0 );
			if ( $cert <= 0 || ! isset( $map[ $home ] ) ) {
				continue;
			}
			$course   = (int) $map[ $home ];
			$template = self::entry( $c, 'cert', (string) $cert );
			if ( null === $template ) {
				$this->finding( $c, 'certificate_missing', ImportObject::COURSE, $course, array( 'post' => $cert ) );
				continue;
			}
			$row     = Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d', Db::table( 'courses' ), $course );
			$current = null === $row || null === $row['certificate_tpl_id'] ? null : (int) $row['certificate_tpl_id'];
			if ( $current === $template->object_id ) {
				continue;
			}
			$prior = self::entry( $c, 'certassign', (string) $course );
			self::put( $c, 'certassign', (string) $course, ImportObject::CERT_ASSIGN, $course, (string) $template->object_id, LedgerMode::ADOPTED, null !== $prior ? null : array( 'certificate_tpl_id' => $current ) );
			Db::query( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), $template->object_id, $course );
			Services::course_repo()->forget( array( $course ) );
			++$sum;
		}
		$this->totals( $c, array( 'courses_assigned' => $sum ) );
		return null;
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::CERT_ASSIGN,
				'certassign',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$done = array();
					foreach ( $entries as $e ) {
						$prev = is_array( $e->prev ) ? ( $e->prev['certificate_tpl_id'] ?? null ) : null;
						Db::query( null === $prev ? SqlPart::of( 'UPDATE %i SET certificate_tpl_id = NULL WHERE id = %d', Db::table( 'courses' ), $e->object_id ) : SqlPart::of( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), (int) $prev, $e->object_id ) );
						$done[] = $e->object_id;
					}
					Services::course_repo()->forget( $done );
					return $done;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::CERT_TEMPLATE,
				'cert',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$done = array();
					foreach ( $entries as $e ) {
						if ( PostTypes::CERTIFICATE_TPL === get_post_type( $e->object_id ) ) {
							wp_delete_post( $e->object_id, true );
						}
						$done[] = $e->object_id;
					}
					return $done;
				},
				50
			),
		);
	}
}
