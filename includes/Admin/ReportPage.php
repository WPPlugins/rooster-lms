<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\ReportPage as ReportResult;
use RoosterLMS\Admin\Tables\OrgProgressTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ReportPage {

	public const ACTIONS = array(
		'rooster_lms_start_cycle' => 'start_cycle',
	);

	public const PER_PAGE = 50;

	public const ORG_LIMIT = 100;

	public const PAGE = 'org_progress';

	public function render(): void {
		if ( ! current_user_can( AdminModule::REPORT_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to view organisation reports.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-report' ) );

		$scope = OrgScope::for_user( get_current_user_id() );
		$orgs  = Services::org_repo()->page( $scope, new OrgListQuery( '', null, 1, self::ORG_LIMIT, '', \RoosterLMS\I18n\Names::display_language() ) )['rows'];
		$org   = $this->chosen_org( $orgs, Request::org() );
		if ( null === $org ) {
			Card::open( self::PAGE, 'progress' );
			Card::empty_state(
				__( 'There are no organisations yet.', 'rooster-lms' ),
				'',
				current_user_can( AdminModule::ORGS_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
					? Ui::button(
						__( 'Add new organisation', 'rooster-lms' ),
						'primary',
						array(
							'href' => AdminModule::page_url( AdminModule::ORGS_SLUG, array( 'action' => 'new' ) ),
							'size' => 'sm',
						)
					)
					: ''
			);
			Card::close();
			Page::close();
			return;
		}

		Card::open( self::PAGE, 'organisation' );
		$this->org_picker( $orgs, $org );
		Card::close();
		$table = new OrgProgressTable( $org->id );
		$error = '';
		try {
			$html = DataTable::render( $table );
		} catch ( DomainError $e ) {
			$html  = '';
			$error = Notices::html( $e->error->value );
		} catch ( DbError $e ) {
			$html  = '';
			$error = Notices::html( ErrorCode::DB->value );
		}
		$result = '' === $error ? $table->result() : null;
		$large  = null !== $result && $result->course_sorts_only && 'name' !== Request::orderby();
		if ( null !== $result ) {
			Card::open( self::PAGE, 'totals' );
			$this->counts( $result );
			Card::close();
		}
		Card::open( self::PAGE, 'progress', array( 'flush' => '' === $error && ! $large ) );
		if ( '' !== $error ) {
			echo wp_kses( $error, Kses::admin() );
		} else {
			if ( $large ) {
				echo wp_kses( Ui::notice( __( 'This organisation is large: choose a course to sort by status, progress or date. The list is sorted by name.', 'rooster-lms' ), 'info' ), Kses::admin() );
			}
			echo wp_kses( $html, Kses::admin() );
		}
		Card::close();
		Page::close();
	}

	public function start_cycle(): void {
		$user   = AdminPost::verify( 'rooster_lms_start_cycle', AdminModule::ORGS_CAP );
		$course = Request::posted_int( 'course' );
		$org    = Request::posted_int( 'org' );
		$result = AdminPost::attempt(
			static function () use ( $user, $course ): array {
				return array( 'cycle_started', array( Services::progress()->start_new_cycle( $user, $course, AdminPost::actor() ) ) );
			}
		);
		AdminPost::redirect(
			AdminModule::page_url(
				AdminModule::REPORT_SLUG,
				array(
					'org'    => $org,
					'course' => $course,
				)
			),
			$result[0],
			$result[1]
		);
	}

	private function chosen_org( array $orgs, int $requested ): ?Org {
		if ( $requested > 0 ) {
			foreach ( $orgs as $org ) {
				if ( $org->id === $requested ) {
					return $org;
				}
			}
			$org = Services::org_repo()->get( $requested );
			if ( null !== $org ) {
				return $org;
			}
		}
		return $orgs[0] ?? null;
	}

	private function org_picker( array $orgs, Org $org ): void {
		if ( Ui::kit_markup() ) {
			$this->org_picker_kit( $orgs, $org );
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-report-filters is-picker rooster-lms-form-row">';
		echo '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '" />';
		echo '<input type="hidden" name="page" value="' . esc_attr( AdminModule::REPORT_SLUG ) . '" />';

		$listed = false;
		$names  = Services::org_repo()->names( array_merge( array_map( static fn( Org $o ): int => $o->id, $orgs ), array( $org->id ) ), \RoosterLMS\I18n\Names::display_language() );
		echo '<label for="rooster-lms-report-org">' . esc_html__( 'Organisation', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-report-org" name="org" class="rooster-lms-select">';
		foreach ( $orgs as $option ) {
			$listed = $listed || $option->id === $org->id;
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $option->id, selected( $option->id, $org->id, false ), esc_html( $names[ $option->id ] ?? $option->name ) );
		}
		if ( ! $listed ) {
			printf( '<option value="%1$d" selected="selected">%2$s</option>', (int) $org->id, esc_html( $names[ $org->id ] ?? $org->name ) );
		}
		echo '</select> ';
		echo wp_kses( Ui::button( _x( 'Open', 'action', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ), Kses::admin() );
		echo '</form>';
	}

	private function org_picker_kit( array $orgs, Org $org ): void {
		$names   = Services::org_repo()->names( array_merge( array_map( static fn( Org $o ): int => $o->id, $orgs ), array( $org->id ) ), \RoosterLMS\I18n\Names::display_language() );
		$options = array();
		foreach ( $orgs as $option ) {
			$options[ (string) $option->id ] = (string) ( $names[ $option->id ] ?? $option->name );
		}
		if ( ! isset( $options[ (string) $org->id ] ) ) {
			$options[ (string) $org->id ] = (string) ( $names[ $org->id ] ?? $org->name );
		}
		$html = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-admin-filters">'
			. '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '" /><input type="hidden" name="page" value="' . esc_attr( AdminModule::REPORT_SLUG ) . '" />'
			. \Rooster\Admin\Ui::filter( __( 'Organisation', 'rooster-lms' ), \Rooster\Admin\Ui::select( 'org', $options, (string) $org->id, array( 'id' => 'rooster-lms-report-org' ) ), 'rooster-lms-report-org' )
			. '<div class="rooster-admin-filters__actions">' . \Rooster\Admin\Ui::button( _x( 'Open', 'action', 'rooster-lms' ), array( 'variant' => 'secondary', 'type' => 'submit' ) ) . '</div></form>';
		echo wp_kses( $html, Kses::admin() );
	}

	private function counts( ReportResult $result ): void {
		$counts = array(
			'assigned'    => array( __( 'Assigned', 'rooster-lms' ), $result->counts->assigned ),
			'not_started' => array( ProgressStatus::NOT_STARTED->label(), $result->counts->not_started ),
			'in_progress' => array( ProgressStatus::IN_PROGRESS->label(), $result->counts->in_progress ),
			'completed'   => array( ProgressStatus::COMPLETED->label(), $result->counts->completed ),
		);
		if ( Ui::kit_markup() ) {
			$html = '';
			foreach ( $counts as $key => $count ) {
				$html .= \Rooster\Admin\Ui::stat( (string) $count[0], number_format_i18n( $count[1] ), array( 'attrs' => array( 'data-count' => (string) $key ) ) );
			}
			echo wp_kses( '<div class="rooster-admin-stats">' . $html . '</div>', Kses::admin() );
			return;
		}
		echo '<ul class="rooster-lms-counts rooster-lms-stats">';
		foreach ( $counts as $key => $count ) {
			printf(
				'<li data-count="%1$s" class="rooster-lms-stat"><span class="rooster-lms-count-label rooster-lms-stat__label">%2$s</span> <strong class="rooster-lms-count-value rooster-lms-stat__value">%3$s</strong></li>',
				esc_attr( $key ),
				esc_html( $count[0] ),
				esc_html( number_format_i18n( $count[1] ) )
			);
		}
		echo '</ul>';
	}
}
