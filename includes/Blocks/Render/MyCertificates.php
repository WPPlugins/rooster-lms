<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class MyCertificates {

	public const PER_PAGE = 50;

	public static function attributes( array $attributes ): array {
		unset( $attributes );
		return array();
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $attributes, $content );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'my-certificates', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your certificates.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$after = Request::int( 'rl_after' );
		$rows  = Services::certificate_repo()->for_user( $user_id, $after, self::PER_PAGE + 1 );
		$more  = count( $rows ) > self::PER_PAGE;
		$rows  = array_slice( $rows, 0, self::PER_PAGE );
		if ( array() === $rows ) {
			$none = $after > 0 ? Markup::notice( __( 'No more certificates.', 'rooster-lms' ) ) : \RoosterLMS\UI\Ui::empty_state( __( 'No certificates yet', 'rooster-lms' ), __( 'A course that gives a certificate adds it here when you complete it.', 'rooster-lms' ) );
			return '<div ' . Markup::wrapper( 'my-certificates', $block ) . '>' . $none . '</div>';
		}
		$lang     = Switcher::current();
		$courses  = array_values( array_unique( array_filter( array_map( static fn( Certificate $c ): int => $c->course_id, $rows ) ) ) );
		$titles   = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
		$renderer = Services::certificate_renderer();
		$renderer->prime_sources( $rows );
		$body = '';
		foreach ( $rows as $c ) {
			if ( $c->is_attendance() ) {
				$title   = $renderer->event_title( $c, $lang );
				$session = $renderer->source( $c )['session'];
				$url     = null !== $session && $session->unit_id > 0 ? Links::unit( $session->unit_id, $session->course_id ) : '';
				if ( '' === $url && null !== $session && $session->course_id > 0 && ( $titles[ $session->course_id ]['post_id'] ?? 0 ) > 0 ) {
					$url = Urls::course_url( $session->course_id, $lang );
				}
			} else {
				$title = (string) ( $titles[ $c->course_id ]['title'] ?? '' );
				$url   = ( $titles[ $c->course_id ]['post_id'] ?? 0 ) > 0 ? Urls::course_url( $c->course_id, $lang ) : '';
			}
			$course = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			$badge  = ' <span class="rooster-lms-certificates__kind is-' . esc_attr( $c->kind->slug() ) . '">' . esc_html( $c->kind->label() ) . '</span>';
			$status = $c->status();
			$print  = 'revoked' === $status ? '' : '<a class="rooster-lms-certificates__print" href="' . esc_url( $renderer->print_url( $c ) ) . '">' . esc_html__( 'View and print', 'rooster-lms' ) . '</a>';
			$body  .= '<tr data-certificate="' . esc_attr( (string) $c->id ) . '" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $status ) ) . '" data-kind="' . esc_attr( (string) $c->kind->value ) . '">'
				. '<th scope="row">' . $course . $badge . '</th>'
				. '<td>' . esc_html( Format::date( $c->issued_at ) ) . '</td>'
				. '<td><code class="rooster-lms-certificates__code">' . esc_html( CertificateCode::display( $c->code ) ) . '</code></td>'
				. '<td><span class="rooster-lms-certificates__status is-' . esc_attr( $status ) . '" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $status ) ) . '">' . esc_html( $c->status_label() ) . '</span>'
				. ( null !== $c->expires_at && 'revoked' !== $status ? ' <span class="rooster-lms-certificates__expires">' . esc_html(
					sprintf(
						/* translators: %s: expiry date. */
						'expired' === $status ? __( 'since %s', 'rooster-lms' ) : __( 'until %s', 'rooster-lms' ),
						Format::date( $c->expires_at )
					)
				) . '</span>' : '' ) . '</td>'
				. '<td>' . $print . '</td></tr>';
		}
		$head  = '<thead><tr><th scope="col">' . esc_html__( 'Course or event', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Completed', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Certificate code', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Status', 'rooster-lms' ) . '</th>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'rooster-lms' ) . '</span></th></tr></thead>';
		$pager = '';
		if ( $after > 0 || $more ) {
			$links = array();
			if ( $after > 0 ) {
				$links[] = '<a href="' . esc_url( Request::url( array(), array( 'rl_after' ) ) ) . '">' . esc_html__( 'Newest', 'rooster-lms' ) . '</a>';
			}
			if ( $more ) {
				$last    = $rows[ count( $rows ) - 1 ];
				$links[] = '<a href="' . esc_url( Request::url( array( 'rl_after' => $last->id ) ) ) . '" rel="next">' . esc_html__( 'Older certificates', 'rooster-lms' ) . '</a>';
			}
			\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::PAGER );
			$pager = '<nav class="rooster-lms-pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul><li>' . implode( '</li><li>', $links ) . '</li></ul></nav>';
		}
		return '<div ' . Markup::wrapper( 'my-certificates', $block ) . '>'
			. '<table class="rooster-lms-certificates__table">' . $head . '<tbody>' . $body . '</tbody></table>' . $pager . '</div>';
	}
}
