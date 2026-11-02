<?php

namespace RoosterLMS\Import\ERoom\Admin;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Import\ERoom\Config;
use RoosterLMS\Import\ERoom\Credentials;
use RoosterLMS\Import\ERoom\ERoomSource;
use RoosterLMS\Import\ERoom\PagesSource;
use RoosterLMS\Import\ImportPreview;
use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Live\Providers\ProviderAdmin;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ERoomPage {

	public const SLUG = 'rooster-lms-eroom';

	public const PAGE = 'eroom_import';

	private const GROUPS_SHOWN = 5;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_rooster_lms_eroom_save', array( $this, 'save' ) );
		add_action( 'admin_post_rooster_lms_eroom_start', array( $this, 'start' ) );
		add_action( 'admin_post_rooster_lms_eroom_pages', array( $this, 'pages' ) );
		add_action( \RoosterLMS\Admin\ImportPage::NOTICES_HOOK, array( $this, 'notice' ) );
	}

	public function menu(): void {
		$hook = add_submenu_page( '', __( 'Moving from eRoom', 'rooster-lms' ), __( 'Moving from eRoom', 'rooster-lms' ), AdminModule::IMPORT_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
		if ( is_string( $hook ) ) {
			add_action(
				'load-' . $hook,
				static function (): void {
					global $title;
					$title = __( 'Moving from eRoom', 'rooster-lms' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads it for the <title>.
				}
			);
		}
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public function notice(): void {
		if ( AdminModule::IMPORT_SLUG !== Request::page() || ! current_user_can( AdminModule::IMPORT_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
			return;
		}
		$detect = ( new ERoomSource() )->detect();
		if ( ! $detect->found ) {
			return;
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'eRoom meetings were found on this site.', 'rooster-lms' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open the eRoom migration (where each meeting goes, Zoom credentials, page shortcodes)', 'rooster-lms' ) . '</a></p>';
		if ( null !== Services::imports()->completed( ERoomSource::ID ) ) {
			echo '<p>' . esc_html( self::deactivate_sentence( ERoomSource::remaining() ) ) . '</p>';
		}
		echo '</div>';
	}

	public static function deactivate_sentence( array $left ): string {
		$parts = array();
		if ( $left['eroom_sessions'] > 0 ) {
			/* translators: %s: number of sessions. */
			$parts[] = sprintf( _n( '%s session still uses eRoom (not imported)', '%s sessions still use eRoom (not imported)', $left['eroom_sessions'], 'rooster-lms' ), Format::number( $left['eroom_sessions'] ) );
		}
		if ( $left['not_imported'] > 0 ) {
			/* translators: %s: number of meetings. */
			$parts[] = sprintf( _n( '%s eRoom meeting has no Rooster session', '%s eRoom meetings have no Rooster session', $left['not_imported'], 'rooster-lms' ), Format::number( $left['not_imported'] ) );
		}
		if ( $left['pages'] > 0 ) {
			/* translators: %s: number of pages. */
			$parts[] = sprintf( _n( '%s page still uses eRoom shortcodes or widgets (the shortcodes keep working through Rooster; replace them below for good)', '%s pages still use eRoom shortcodes or widgets (the shortcodes keep working through Rooster; replace them below for good)', $left['pages'], 'rooster-lms' ), Format::number( $left['pages'] ) );
		}
		if ( array() === $parts ) {
			return __( 'eRoom can be deactivated: everything it held is in Rooster now.', 'rooster-lms' );
		}
		/* translators: %s: a list of what remains. */
		return sprintf( __( 'eRoom can be deactivated. What remains: %s.', 'rooster-lms' ), wp_sprintf( '%l', $parts ) );
	}

	public function render(): void {
		AdminPost::require_cap( AdminModule::IMPORT_CAP );
		$config = Config::saved();
		$board = Ui::chrome() && method_exists( '\Rooster\Admin\Board', 'start' );
		Page::open(
			self::PAGE,
			array(
				'class' => 'rooster-lms-import rooster-lms-eroom',
				'board' => false,
			)
		);
		if ( Request::flag( 'saved' ) ) {
			echo wp_kses( Ui::notice( __( 'The choices were saved. The preview below follows them.', 'rooster-lms' ), 'success' ), Kses::admin() );
		}
		if ( null !== Services::imports()->completed( ERoomSource::ID ) ) {
			echo wp_kses( Ui::notice( self::deactivate_sentence( ERoomSource::remaining() ), 'info' ), Kses::admin() );
		}
		if ( $board ) {
			\Rooster\Admin\Board::start( 'rooster-lms/eroom-import' );
		}
		$this->render_credentials();
		$preview = $this->preview( ERoomSource::ID, $config );
		$this->render_choices( $config, $preview );
		$this->render_preview( $preview );
		$this->render_pages( $config );
		if ( $board ) {
			\Rooster\Admin\Board::end();
		}
		Page::close();
	}

	private function render_credentials(): void {
		$offered = Credentials::offered();
		$copy    = $offered && current_user_can( ProviderAdmin::CAPABILITY ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's settings capability.
		Card::open( self::PAGE, 'credentials', array( 'host' => $copy ) );
		if ( ! $offered ) {
			Card::empty_state( __( 'Nothing to copy: Rooster has Zoom credentials of its own, or eRoom has none. The imported Zoom sessions keep their meetings either way.', 'rooster-lms' ) );
		} elseif ( $copy ) {
			ProviderAdmin::eroom_copy_form();
		} else {
			echo wp_kses( Ui::notice( __( 'eRoom\'s Zoom credentials can be copied to Rooster by a user who manages Rooster\'s settings (Live sessions → Settings).', 'rooster-lms' ), 'info' ), Kses::admin() );
		}
		Card::footer();
		Card::note( __( 'eRoom\'s meetings and webinars become Rooster live sessions that keep their existing Zoom, Google Meet or Microsoft Teams meetings: nothing is created, changed or deleted at Zoom, Google or Microsoft, and eRoom\'s own data stays as it is. Sessions eRoom already shows in Rooster are converted in place. Back up the database, check the preview, then start; both steps can be undone on the Import screen.', 'rooster-lms' ) );
		Card::close();
	}

	private function preview( string $source, array $config ): ?ImportPreview {
		try {
			return Services::imports()->preview( $source, array( 'eroom' => $config ), AdminPost::actor() );
		} catch ( DomainError $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $e->error->value ) . '</p></div>';
			return null;
		}
	}

	private function render_choices( array $config, ?ImportPreview $preview ): void {
		$groups = '';
		for ( $n = 1; $n <= self::GROUPS_SHOWN; $n++ ) {
			$groups .= Field::row(
				/* translators: %d: group number. */
				sprintf( __( 'Group %d title', 'rooster-lms' ), $n ),
				'<input type="text" class="regular-text" id="rooster-lms-eroom-group-' . esc_attr( (string) $n ) . '" name="groups[' . esc_attr( (string) $n ) . ']" value="' . esc_attr( (string) ( $config['groups'][ $n ] ?? '' ) ) . '" />',
				1 === $n ? __( 'Courses for groups of meetings (each group becomes one course with a live lesson per meeting).', 'rooster-lms' ) : '',
				array( 'for' => 'rooster-lms-eroom-group-' . $n )
			);
		}
		Card::open( self::PAGE, 'choices' );
		echo wp_kses( self::form_open( 'rooster_lms_eroom_save' ), Kses::admin() );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row(
						__( 'A meeting that is not a lesson of a course yet becomes', 'rooster-lms' ),
						'<select id="rooster-lms-eroom-place" name="place" aria-describedby="rooster-lms-eroom-place-help">'
							. '<option value="standalone"' . selected( $config['place'], 'standalone', false ) . '>' . esc_html__( 'a session of its own (Live sessions)', 'rooster-lms' ) . '</option>'
							. '<option value="own"' . selected( $config['place'], 'own', false ) . '>' . esc_html__( 'a one-lesson live course', 'rooster-lms' ) . '</option>'
							. '</select>',
						__( 'A meeting sold as a WooCommerce product gets a one-lesson live course unless you choose otherwise, so its buyers get access to it.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-eroom-place' )
					),
					Field::row(
						__( 'Elementor widgets', 'rooster-lms' ),
						Ui::check( '<input type="checkbox" name="elementor" value="1"' . checked( (bool) $config['elementor'], true, false ) . ' />', esc_html__( 'When replacing the shortcodes of pages, also replace eRoom\'s Elementor widgets with Rooster\'s', 'rooster-lms' ) ),
						'',
						array(
							'id'     => 'rooster-lms-eroom-elementor-row',
							'layout' => 'check',
						)
					),
					$groups,
				)
			),
			Kses::admin()
		);
		$rows = null === $preview ? array() : ( $preview->steps['eroom_meetings']->details ?? array() );
		if ( array() === $rows ) {
			Card::empty_state( __( 'No eRoom meeting was found.', 'rooster-lms' ) );
		} else {
			$targets = self::targets();
			$body    = '';
			foreach ( $rows as $row ) {
				$post  = (int) $row['post'];
				$body .= '<tr><td>#' . esc_html( (string) $post ) . ' ' . esc_html( get_the_title( $post ) ) . '</td>'
					. '<td>' . esc_html( self::kind_label( (string) $row['type'], (string) $row['service'] ) ) . '</td>'
					. '<td>' . esc_html( '' === (string) $row['start'] ? __( 'No fixed time', 'rooster-lms' ) : substr( (string) $row['start'], 0, 16 ) . ' (' . (string) $row['zone'] . ')' ) . '</td>'
					. '<td>' . esc_html( self::mode_label( (string) $row['mode'], (string) $row['note'] ) ) . '</td>'
					. '<td>' . esc_html( self::state_label( (string) $row['state'] ) ) . '</td><td>'
					. ( 'placed' === $row['place'] ? esc_html__( 'Keeps its lesson', 'rooster-lms' ) : $this->choice( $post, (string) ( $config['places'][ $post ] ?? 'auto' ), $targets ) )
					. '</td></tr>';
			}
			echo wp_kses(
				DataTable::bare(
					array(
						__( 'Meeting', 'rooster-lms' ),
						__( 'Kind', 'rooster-lms' ),
						__( 'Start (UTC)', 'rooster-lms' ),
						__( 'How people join', 'rooster-lms' ),
						__( 'What happens', 'rooster-lms' ),
						__( 'Place in Rooster', 'rooster-lms' ),
					),
					$body,
					'rooster-lms-eroom-meetings'
				),
				Kses::admin()
			);
		}
		echo '</form>';
		Card::footer();
		echo wp_kses( self::submit( __( 'Save the choices', 'rooster-lms' ), 'rooster_lms_eroom_save' ), Kses::admin() );
		Card::close();
	}

	private static function form_open( string $action ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( str_replace( '_', '-', $action ) ) . '">' . AdminPost::fields( $action );
	}

	private static function submit( string $label, string $action ): string {
		return Ui::button(
			$label,
			'primary',
			array(
				'type' => 'submit',
				'form' => str_replace( '_', '-', $action ),
			)
		);
	}

	private static function targets(): array {
		global $wpdb;
		$courses = array();
		foreach ( Db::rows( "SELECT c.id, p.post_title FROM %i c JOIN %i p ON p.ID = c.home_post_id WHERE p.post_status IN ('publish', 'draft', 'private', 'future') ORDER BY p.post_title LIMIT 200", Db::table( 'courses' ), $wpdb->posts ) as $row ) {
			$courses[ (int) $row['id'] ] = (string) $row['post_title'];
		}
		$units = array();
		foreach ( Db::rows( "SELECT u.id, p.post_title FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE u.unit_type = %d AND p.post_status IN ('publish', 'draft', 'private', 'future') ORDER BY p.post_title LIMIT 200", Db::table( 'units' ), $wpdb->posts, UnitType::LIVE->value ) as $row ) {
			$units[ (int) $row['id'] ] = (string) $row['post_title'];
		}
		unset( $courses[0] );
		return array(
			'courses' => $courses,
			'units'   => $units,
		);
	}

	private function choice( int $post, string $current, array $targets ): string {
		$opt   = static fn( string $value, string $label ): string => '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		$html  = '<select name="places[' . esc_attr( (string) $post ) . ']">';
		$html .= $opt( 'auto', __( 'As chosen above', 'rooster-lms' ) );
		$html .= $opt( 'standalone', __( 'A session of its own', 'rooster-lms' ) );
		$html .= $opt( 'own', __( 'A one-lesson live course', 'rooster-lms' ) );
		$html .= $opt( 'skip', __( 'Leave out', 'rooster-lms' ) );
		for ( $n = 1; $n <= self::GROUPS_SHOWN; $n++ ) {
			/* translators: %d: group number. */
			$html .= $opt( 'group:' . $n, sprintf( __( 'Into group %d\'s course', 'rooster-lms' ), $n ) );
		}
		foreach ( $targets['courses'] as $id => $title ) {
			/* translators: %s: course title. */
			$html .= $opt( 'course:' . $id, sprintf( __( 'A new live lesson of: %s', 'rooster-lms' ), $title ) );
		}
		foreach ( $targets['units'] as $id => $title ) {
			/* translators: %s: live lesson title. */
			$html .= $opt( 'unit:' . $id, sprintf( __( 'The live lesson: %s', 'rooster-lms' ), $title ) );
		}
		return $html . '</select>';
	}

	private static function kind_label( string $type, string $service ): string {
		if ( ERoom::WEBINAR === $type ) {
			return __( 'Zoom webinar', 'rooster-lms' );
		}
		return match ( $service ) {
			'gm' => __( 'Google Meet', 'rooster-lms' ),
			'mst' => __( 'Microsoft Teams', 'rooster-lms' ),
			default => ERoom::MS_MEETING === $type ? __( 'Zoom (MasterStudy)', 'rooster-lms' ) : __( 'Zoom', 'rooster-lms' ),
		};
	}

	private static function mode_label( string $mode, string $note ): string {
		return match ( $mode ) {
			'zoom' => __( 'Zoom, the same meeting', 'rooster-lms' ),
			'meet' => __( 'Google Meet, the same event', 'rooster-lms' ),
			'teams' => __( 'Microsoft Teams, the same meeting', 'rooster-lms' ),
			'link' => match ( $note ) {
				'meet_link_only' => __( 'Meeting link (Google Meet: connect a Google account in Rooster LMS Pro to keep the event)', 'rooster-lms' ),
				'teams_link_only' => __( 'Meeting link (Teams: connect a Microsoft account in Rooster LMS Pro to keep the meeting)', 'rooster-lms' ),
				'webinar_link_only' => __( 'Meeting link (Zoom webinars: Rooster LMS Pro)', 'rooster-lms' ),
				default => __( 'Meeting link', 'rooster-lms' ),
			},
			default => __( 'Nothing to join: no meeting ID or link', 'rooster-lms' ),
		};
	}

	private static function state_label( string $state ): string {
		return match ( $state ) {
			'create' => __( 'A new session', 'rooster-lms' ),
			'convert' => __( 'Its session is converted in place', 'rooster-lms' ),
			'refresh' => __( 'Brought up to date', 'rooster-lms' ),
			'unchanged' => __( 'Already imported', 'rooster-lms' ),
			'already' => __( 'Already a Rooster live lesson', 'rooster-lms' ),
			'skip' => __( 'Left out', 'rooster-lms' ),
			'trashed' => __( 'Its session is in the bin', 'rooster-lms' ),
			default => __( 'Not imported', 'rooster-lms' ),
		};
	}

	private function render_preview( ?ImportPreview $preview ): void {
		$start = null !== $preview && array() === $preview->blocking;
		Card::open( self::PAGE, 'preview' );
		if ( $start ) {
			echo wp_kses( self::form_open( 'rooster_lms_eroom_start' ) . '</form>', Kses::admin() );
		}
		if ( null === $preview ) {
			Card::empty_state( __( 'The preview could not be made: see the message above.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		echo wp_kses( \RoosterLMS\Admin\ImportPage::preview_html( $preview ), Kses::admin() );
		if ( ! $start ) {
			echo wp_kses( Ui::notice( __( 'The import cannot start yet:', 'rooster-lms' ) . ' ' . implode( ', ', array_column( $preview->blocking, 'check' ) ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		Card::footer();
		echo wp_kses( self::submit( __( 'Start the import', 'rooster-lms' ), 'rooster_lms_eroom_start' ), Kses::admin() );
		Card::close();
	}

	private function render_pages( array $config ): void {
		$preview = $this->preview( PagesSource::ID, $config );
		$rows    = null === $preview ? array() : ( $preview->steps['eroom_content']->details ?? array() );
		$start   = null !== $preview && array() === $preview->blocking && array() !== $rows;
		Card::open( self::PAGE, 'pages' );
		if ( $start ) {
			echo wp_kses( self::form_open( 'rooster_lms_eroom_pages' ) . '</form>', Kses::admin() );
		}
		if ( null !== $preview ) {
			if ( array() === $rows ) {
				Card::empty_state( __( 'No page uses eRoom shortcodes or widgets.', 'rooster-lms' ) );
			} else {
				$body = '';
				foreach ( $rows as $row ) {
					$post  = (int) $row['post'];
					$body .= '<tr><td>#' . esc_html( (string) $post ) . ' ' . esc_html( get_the_title( $post ) ) . ' <span class="description">(' . esc_html( (string) $row['type'] . ', ' . (string) $row['status'] ) . ')</span></td><td>' . esc_html( (string) $row['replaced'] ) . '</td><td>' . esc_html( (string) $row['widgets'] ) . '</td><td>' . esc_html( (string) $row['kept'] ) . '</td><td>' . esc_html( (string) $row['wpbakery'] ) . '</td></tr>';
				}
				echo wp_kses(
					DataTable::bare(
						array(
							__( 'Page', 'rooster-lms' ),
							__( 'Replaced', 'rooster-lms' ),
							__( 'Elementor widgets', 'rooster-lms' ),
							__( 'Kept (meeting not imported)', 'rooster-lms' ),
							__( 'WPBakery elements', 'rooster-lms' ),
						),
						$body,
						'rooster-lms-eroom-pages'
					),
					Kses::admin()
				);
			}
		}
		Card::footer();
		if ( $start ) {
			echo wp_kses( self::submit( __( 'Replace them in the pages', 'rooster-lms' ), 'rooster_lms_eroom_pages' ), Kses::admin() );
		} elseif ( null !== $preview && array() !== $preview->blocking ) {
			Card::note( __( 'Import the meetings first.', 'rooster-lms' ) );
		}
		Card::note( __( 'Once eRoom is deactivated, Rooster answers eRoom\'s shortcodes itself with its own live session blocks. You can also replace them in the pages for good (and eRoom\'s Elementor widgets with Rooster\'s); this can be undone exactly. WPBakery elements are listed only.', 'rooster-lms' ) );
		Card::close();
	}

	public function save(): void {
		AdminPost::verify( 'rooster_lms_eroom_save', AdminModule::IMPORT_CAP );
		$config              = Config::saved();
		$config['place']     = Request::posted_key( 'place' );
		$config['elementor'] = Request::posted_flag( 'elementor' );
		$config['groups']    = Request::posted_array( 'groups' );
		$places              = Request::posted_array( 'places' );
		$config['places']    = array_replace( (array) $config['places'], $places );
		Config::save( $config );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array( 'saved' => 1 ) ) ) );
		exit;
	}

	public function start(): void {
		AdminPost::verify( 'rooster_lms_eroom_start', AdminModule::IMPORT_CAP );
		$this->launch( ERoomSource::ID );
	}

	public function pages(): void {
		AdminPost::verify( 'rooster_lms_eroom_pages', AdminModule::IMPORT_CAP );
		$this->launch( PagesSource::ID );
	}

	private function launch( string $source ): void {
		$run    = 0;
		$config = Config::saved();
		$result = AdminPost::attempt(
			static function () use ( $source, $config, &$run ): string {
				$run = Services::imports()->start( $source, array( 'eroom' => $config ), AdminPost::actor() )->id;
				Services::runs()->enqueue( $run );
				return 'import_started';
			}
		);
		AdminPost::redirect( $run > 0 ? AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $run ) ) : self::url(), $result[0] );
	}
}
