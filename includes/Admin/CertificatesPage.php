<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Admin\Tables\CertificatesTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CertificatesPage {

	public const ACTIONS = array(
		'rooster_lms_certificate_revoke'    => 'revoke',
		'rooster_lms_certificate_restore'   => 'restore',
		'rooster_lms_certificates_backfill' => 'backfill',
		'rooster_lms_certificates_verify_page' => 'verify_page',
	);

	public const PAGE = 'certificates';

	public static function tabs(): array {
		return array(
			'courses' => __( 'Courses', 'rooster-lms' ),
			'events'  => __( 'Live events', 'rooster-lms' ),
		);
	}

	public static function tab(): string {
		return Tabs::current( self::tabs(), array( 'default' => 'courses' ) );
	}

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$tab     = self::tab();
		$course  = 'courses' === $tab ? Request::int( 'course' ) : 0;
		$actions = '';
		if ( current_user_can( 'edit_rooster_certificate_tpls' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the certificate template type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES).
			$actions = Ui::button(
				__( 'Certificate templates', 'rooster-lms' ),
				'outline',
				array(
					'href' => AdminModule::page_url( AdminModule::CERT_TEMPLATES_SLUG, 'events' === $tab ? array( 'tab' => 'events' ) : array() ),
					'size' => 'sm',
				)
			);
		}
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-certificates',
				'actions' => $actions,
			)
		);
		Tabs::strip( self::PAGE, self::tabs(), $tab, array( 'label' => __( 'Issued certificates sections', 'rooster-lms' ) ) );
		if ( 'events' === $tab ) {
			Card::open( self::PAGE, 'events_list', array( 'flush' => true ) );
			DataTable::display( ( new CertificatesTable() )->with_context( array( 'kind' => CertificatesTable::KIND_EVENTS ) ) );
			Card::close();
			Card::open( self::PAGE, 'events_verify' );
			echo wp_kses( self::verify_html(), Kses::admin() );
			Card::close();
			Page::close();
			return;
		}
		$run_id = Request::int( 'run' );
		$run    = $run_id > 0 ? Services::runs()->get( $run_id ) : null;
		if ( $run instanceof Run && str_starts_with( $run->kind, 'certificates:' ) ) {
			Card::open( self::PAGE, 'run', array( 'pin' => false ) );
			echo wp_kses( RunView::html( $run, AdminModule::CERTIFICATES_SLUG, array( 'course' => $course ) ), Kses::admin() );
			Card::close();
		}
		if ( $course > 0 && null !== Services::course_repo()->get( $course ) ) {
			Card::open( self::PAGE, 'backfill', array( 'pin' => false ) );
			echo wp_kses( AdminPost::form( 'rooster_lms_certificates_backfill', $course, array(), 'rooster-lms-inline-form' ), Kses::admin() );
			echo wp_kses(
				Ui::button(
					__( 'Issue missing certificates', 'rooster-lms' ),
					'secondary',
					array(
						'type'                     => 'submit',
						'name'                     => 'submit',
						'data-rooster-lms-confirm' => __( 'Issue a certificate to every learner who completed this course without getting one?', 'rooster-lms' ),
					)
				),
				Kses::admin()
			);
			echo ' <span class="description">' . esc_html__( 'For completions that issued no certificate, for example imported ones. Runs in the background.', 'rooster-lms' ) . '</span></form>';
			Card::close();
		}
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new CertificatesTable() )->with_context( array( 'kind' => CertificatesTable::KIND_COURSES ) ) );
		Card::close();
		Card::open( self::PAGE, 'verify' );
		echo wp_kses( self::verify_html(), Kses::admin() );
		Card::close();
		Page::close();
	}

	public static function verify_html(): string {
		$page_id = (int) Settings::get( 'certificate_verify_page_id' );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		$html    = '';
		if ( $page instanceof \WP_Post && 'page' === $page->post_type && 'publish' === $page->post_status ) {
			$links = '<a href="' . esc_url( (string) get_permalink( $page ) ) . '">' . esc_html__( 'View the page', 'rooster-lms' ) . '</a>';
			if ( current_user_can( 'edit_post', $page->ID ) ) {
				$links .= ' · <a href="' . esc_url( (string) get_edit_post_link( $page->ID, 'raw' ) ) . '">' . esc_html__( 'Edit the page', 'rooster-lms' ) . '</a>';
			}
			/* translators: %s: the title of the verification page. */
			$html .= Ui::notice( '', '', array( 'html' => esc_html( sprintf( __( 'Certificates link to the page «%s», where anyone can check a certificate by its code.', 'rooster-lms' ), get_the_title( $page ) ) ) . ' ' . $links ) );
		} else {
			$action = '';
			if ( self::may_create_verify_page() ) {
				$action = '<p>' . Ui::button(
					__( 'Create the verification page', 'rooster-lms' ),
					'primary',
					array(
						'href' => RowActions::url( 'rooster_lms_certificates_verify_page', 0 ),
						'size' => 'sm',
					)
				) . ' <span class="description">' . esc_html__( 'Publishes a page with the verification form and chooses it in the settings.', 'rooster-lms' ) . '</span></p>';
			}
			$html .= Ui::notice( __( 'There is no verification page yet: certificate codes open the plugin\'s own verification address. A page of your site looks better and can carry your own text.', 'rooster-lms' ), 'info', array( 'detail' => $action ) );
		}
		$settings = '<a href="' . esc_url( AdminModule::page_url( AdminModule::SETTINGS_SLUG ) ) . '">' . esc_html__( 'Settings → Certificates', 'rooster-lms' ) . '</a>';
		$h3       = Ui::kit_markup() ? '<h3 class="rooster-admin-card__subtitle">' : '<h3>';
		$html    .= $h3 . esc_html__( 'Put the verification form on any page', 'rooster-lms' ) . '</h3><ol>'
			. '<li>' . esc_html__( 'Block editor: add the block "Certificate verification" (Rooster LMS).', 'rooster-lms' ) . '</li>'
			. '<li>' . esc_html__( 'Classic editor or another page builder: paste the shortcode', 'rooster-lms' ) . ' <code>[rooster_lms_certificate_verify]</code></li>'
			. '<li>' . esc_html__( 'Elementor: drag the widget "Certificate verification" from the Rooster LMS group.', 'rooster-lms' ) . '</li>'
			/* translators: %s: link to Settings → Certificates. */
			. '<li>' . sprintf( esc_html__( 'Choose that page as the verification page in %s, so every certificate links to it.', 'rooster-lms' ), $settings ) . '</li></ol>'
			. $h3 . esc_html__( 'How learners let others check their certificate', 'rooster-lms' ) . '</h3>'
			. Ui::guidance( __( 'Every certificate shows its code and its verification address (the template\'s {{certificate_code}} and {{verify_url}}). A learner gives the code or the address to whoever needs proof, for example an employer; that person opens the verification page and types the code. No account is needed to verify.', 'rooster-lms' ), array( 'question' => __( 'How does it work?', 'rooster-lms' ) ) )
			/* translators: %s: link to Settings → Certificates. */
			. Ui::guidance( '', array( 'question' => __( 'Where are the details chosen?', 'rooster-lms' ), 'html' => sprintf( esc_html__( 'The details a verification shows (name, course, dates) are chosen in %s.', 'rooster-lms' ), $settings ) ) );
		return $html;
	}

	private static function may_create_verify_page(): bool {
		return current_user_can( AdminModule::SETTINGS_CAP ) && current_user_can( 'publish_pages' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	public function verify_page(): void {
		AdminPost::verify( 'rooster_lms_certificates_verify_page', AdminModule::SETTINGS_CAP );
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$back    = AdminModule::page_url( AdminModule::CERTIFICATES_SLUG );
		$current = get_post( (int) Settings::get( 'certificate_verify_page_id' ) );
		if ( $current instanceof \WP_Post && 'page' === $current->post_type && 'publish' === $current->post_status ) {
			AdminPost::redirect( $back, 'verify_page_exists' );
			return;
		}
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Verify a certificate', 'rooster-lms' ),
				'post_name'    => sanitize_title( _x( 'verify-certificate', 'verification page slug', 'rooster-lms' ) ),
				'post_content' => '<!-- wp:rooster-lms/certificate-verify /-->',
			),
			true
		);
		if ( is_wp_error( $page ) || (int) $page <= 0 ) {
			AdminPost::redirect( $back, \RoosterLMS\Domain\ErrorCode::DB->value );
			return;
		}
		Settings::update( array( 'certificate_verify_page_id' => (int) $page ) );
		AdminPost::redirect( $back, 'verify_page_created' );
	}

	public function revoke(): void {
		$this->set_revoked( 'rooster_lms_certificate_revoke', true );
	}

	public function restore(): void {
		$this->set_revoked( 'rooster_lms_certificate_restore', false );
	}

	private function set_revoked( string $action, bool $revoke ): void {
		$id     = AdminPost::verify( $action, AdminModule::ORGS_CAP );
		$course = Request::posted_int( 'course' );
		$args   = $course > 0 ? array( 'course' => $course ) : array();
		if ( 'events' === Request::posted_key( 'tab' ) ) {
			$args['tab'] = 'events';
		}
		$result = AdminPost::attempt(
			static function () use ( $id, $revoke ): string {
				if ( $revoke ) {
					Services::certificates()->revoke( $id, AdminPost::actor() );
					return 'certificate_revoked';
				}
				Services::certificates()->restore( $id, AdminPost::actor() );
				return 'certificate_restored';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::CERTIFICATES_SLUG, $args ), $result[0] );
	}

	public function backfill(): void {
		$course = AdminPost::verify( 'rooster_lms_certificates_backfill', AdminModule::ORGS_CAP );
		$args   = array( 'course' => $course );
		$result = AdminPost::attempt(
			static function () use ( $course, &$args ): string {
				$run         = Services::certificates()->backfill( $course, AdminPost::actor() );
				$args['run'] = $run->id;
				return 'certificates_backfill_started';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::CERTIFICATES_SLUG, $args ), $result[0] );
	}
}
