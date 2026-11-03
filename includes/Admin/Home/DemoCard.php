<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Demo\Demo;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class DemoCard {

	public const INSTALL = 'rooster_lms_demo_install';

	public const REMOVE = 'rooster_lms_demo_remove';

	public const ANCHOR = 'rooster-lms-demo';

	private const CAP = 'manage_options';

	public static function register(): void {
		add_action( 'admin_post_' . self::INSTALL, array( self::class, 'install' ) );
		add_action( 'admin_post_' . self::REMOVE, array( self::class, 'remove' ) );
	}

	public static function html(): string {
		if ( ! current_user_can( self::CAP ) ) {
			return '';
		}
		if ( Ui::kit_markup() && function_exists( 'rooster_admin_card' ) ) {
			return self::card();
		}
		$html = '<section class="rooster-lms-trial rooster-lms-demo" id="' . esc_attr( self::ANCHOR ) . '" aria-labelledby="rooster-lms-demo-title" tabindex="-1"><h2 id="rooster-lms-demo-title">' . esc_html__( 'See it in action: the demo course', 'rooster-lms' ) . '</h2>';
		if ( ! Demo::installed() ) {
			$html .= '<p class="rooster-lms-trial__lead">' . esc_html__( 'Add a demo course to try every question type (each as plain form fields and as an interactive H5P version), the H5P games and interactive lessons, a survey and a demo page. Guests can open it too. You can remove it again with one click.', 'rooster-lms' ) . '</p>'
				. AdminPost::form( self::INSTALL ) . self::hub_choice() . '<p class="rooster-lms-trial__actions">' . Ui::button( __( 'Add the demo course', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>';
			return $html . '</section>';
		}
		$record = Demo::record();
		$course = (int) ( $record['course'] ?? 0 );
		$html  .= '<p class="rooster-lms-trial__lead">' . esc_html__( 'The demo course is installed. Open it as a learner would, or look at its quizzes in the Designer.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-trial__actions">' . Ui::button( __( 'Open the demo course', 'rooster-lms' ), 'secondary', array( 'href' => Demo::course_url() ) ) . ' '
			. Ui::button( __( 'Open it in the Designer', 'rooster-lms' ), 'outline', array( 'href' => admin_url( 'admin.php?page=rooster-lms-course&course=' . $course ) ) ) . '</p>'
			. '<details class="rooster-lms-demo__remove"><summary>' . esc_html__( 'Remove the demo course…', 'rooster-lms' ) . '</summary>'
			. '<p>' . esc_html__( 'This deletes the demo course with its lessons, quizzes, learners\' attempts and results, its interactive contents and its picture. Nothing else is touched.', 'rooster-lms' ) . '</p>'
			. AdminPost::form( self::REMOVE ) . '<p>' . Ui::button( __( 'Remove the demo course', 'rooster-lms' ), 'destructive', array( 'type' => 'submit' ) ) . '</p></form></details>';
		return $html . '</section>';
	}

	private static function card(): string {
		$title = __( 'See it in action: the demo course', 'rooster-lms' );
		$form  = static fn( string $action, string $id, string $inner = '' ): string => '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '">' . AdminPost::fields( $action ) . $inner . '</form>';
		$opts  = array(
			'dom_id'      => self::ANCHOR,
			'icon'        => 'graduation-cap',
			'dismissible' => true,
		);
		if ( ! Demo::installed() ) {
			$body = '<p class="rooster-lms-trial__lead">' . esc_html__( 'Add a demo course to try every question type (each as plain form fields and as an interactive H5P version), the H5P games and interactive lessons, a survey and a demo page. Guests can open it too. You can remove it again with one click.', 'rooster-lms' ) . '</p>'
				. $form( self::INSTALL, self::ANCHOR . '-install', self::hub_choice() );
			$add = Ui::button(
				__( 'Add the demo course', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'form' => self::ANCHOR . '-install',
				)
			);
			return rooster_admin_card( '', $title, $body, $opts + array( 'footer' => $add ) );
		}
		$record  = Demo::record();
		$course  = (int) ( $record['course'] ?? 0 );
		$confirm = Ui::confirm( __( 'Remove the demo course?', 'rooster-lms' ) . ' ' . __( 'This deletes the demo course with its lessons, quizzes, learners\' attempts and results, its interactive contents and its picture. Nothing else is touched.', 'rooster-lms' ), __( 'Remove', 'rooster-lms' ), true );
		$body    = '<p class="rooster-lms-trial__lead">' . esc_html__( 'The demo course is installed. Open it as a learner would, or look at its quizzes in the Designer.', 'rooster-lms' ) . '</p>'
			. $form( self::REMOVE, self::ANCHOR . '-remove' ) . $confirm['dialog'];
		$footer  = Ui::button( __( 'Open the demo course', 'rooster-lms' ), 'secondary', array( 'href' => Demo::course_url() ) ) . ' '
			. Ui::button( __( 'Open it in the Designer', 'rooster-lms' ), 'outline', array( 'href' => admin_url( 'admin.php?page=rooster-lms-course&course=' . $course ) ) ) . ' '
			. Ui::button(
				__( 'Remove the demo course', 'rooster-lms' ),
				'destructive',
				array(
					'type' => 'submit',
					'form' => self::ANCHOR . '-remove',
				) + $confirm['attrs']
			);
		return rooster_admin_card( '', $title, $body, $opts + array( 'footer' => $footer ) );
	}

	private static function hub_choice(): string {
		if ( ! \RoosterLMS\H5P\Engine::available() ) {
			return '';
		}
		$label = __( 'Also download the interactive content types that do not come with the plugin from the H5P Hub (h5p.org), such as Interactive Video, Course Presentation and Branching Scenario. This turns the H5P Hub on for this site.', 'rooster-lms' );
		$input = '<input type="checkbox" name="hub" value="1"' . checked( \RoosterLMS\H5P\Libraries::hub_enabled(), true, false ) . '>';
		if ( Ui::kit_markup() ) {
			return Ui::check( $input, esc_html( $label ) );
		}
		return '<p class="rooster-lms-demo__hub"><label>' . $input . ' ' . esc_html( $label ) . '</label></p>';
	}

	public static function install(): void {
		AdminPost::verify( self::INSTALL, self::CAP );
		try {
			$record = Demo::install( AdminPost::actor(), \RoosterLMS\Admin\Request::posted_flag( 'hub' ) );
			$key    = array() === ( $record['skipped'] ?? array() ) ? 'demo_installed' : 'demo_installed_partly';
		} catch ( DomainError $e ) {
			$key = 'installed' === ( $e->data['reason'] ?? '' ) ? 'demo_exists' : 'demo_failed';
		}
		self::back( $key );
	}

	public static function remove(): void {
		AdminPost::verify( self::REMOVE, self::CAP );
		Demo::remove( AdminPost::actor() );
		self::back( 'demo_removed' );
	}

	private static function back( string $key ): void {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( HomePage::url(), $key ) . '#' . self::ANCHOR ) );
		exit;
	}
}
