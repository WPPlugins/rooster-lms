<?php

namespace RoosterLMS\Import\Amelia\Admin;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Amelia\AmeliaSource;
use RoosterLMS\Import\Amelia\Config;
use RoosterLMS\Import\Amelia\PagesSource;
use RoosterLMS\Import\Amelia\Plan;
use RoosterLMS\Import\Amelia\Tables;
use RoosterLMS\Import\ImportPreview;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AmeliaPage {

	public const SLUG = 'rooster-lms-amelia';

	public const PAGE = 'amelia_import';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_rooster_lms_amelia_save', array( $this, 'save' ) );
		add_action( 'admin_post_rooster_lms_amelia_start', array( $this, 'start' ) );
		add_action( 'admin_post_rooster_lms_amelia_pages', array( $this, 'pages' ) );
		add_action( \RoosterLMS\Admin\ImportPage::NOTICES_HOOK, array( $this, 'notice' ) );
	}

	public function menu(): void {
		$hook = add_submenu_page( '', __( 'Moving from Amelia', 'rooster-lms' ), __( 'Moving from Amelia', 'rooster-lms' ), AdminModule::IMPORT_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
		if ( is_string( $hook ) ) {
			add_action(
				'load-' . $hook,
				static function (): void {
					global $title;
					$title = __( 'Moving from Amelia', 'rooster-lms' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads it for the <title>.
				}
			);
		}
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public function notice(): void {
		if ( AdminModule::IMPORT_SLUG !== Request::page() || ! current_user_can( AdminModule::IMPORT_CAP ) || ! Tables::exists( Tables::EVENTS ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
			return;
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Amelia events were found on this site.', 'rooster-lms' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open the Amelia migration (grouping, options and page shortcodes)', 'rooster-lms' ) . '</a></p></div>';
	}

	public function render(): void {
		AdminPost::require_cap( AdminModule::IMPORT_CAP );
		$config = Config::saved();
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-import rooster-lms-amelia' ) );
		if ( Request::flag( 'saved' ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The choices were saved. The preview below follows them.', 'rooster-lms' ) . '</p></div>';
		}
		if ( ! Tables::ready() ) {
			Card::open( self::PAGE, 'choices' );
			echo wp_kses( Ui::notice( __( 'Amelia\'s tables were not found on this site.', 'rooster-lms' ), 'warning' ), Kses::admin() );
			Card::footer();
			self::intro_note();
			Card::close();
			Page::close();
			return;
		}
		$plan    = Plan::build( $config );
		$preview = $this->preview( AmeliaSource::ID, $config );
		$this->render_choices( $config, $preview );
		$this->render_courses( $plan );
		$this->render_preview( $preview, $plan );
		$this->render_pages( $config );
		Page::close();
	}

	private static function intro_note(): void {
		Card::note( __( 'Amelia\'s events become courses with live lessons, its bookings become access to them, and its customers become learners. Amelia is only read: nothing in it changes. Check the proposal and the counts, back up the database, then start the import. Afterwards, replace the Amelia shortcodes of your pages. Both can be undone on the Import screen.', 'rooster-lms' ) );
	}

	private function preview( string $source, array $config ): ?ImportPreview {
		try {
			return Services::imports()->preview( $source, array( 'amelia' => $config ), AdminPost::actor() );
		} catch ( DomainError $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $e->error->value ) . '</p></div>';
			return null;
		}
	}

	private function render_choices( array $config, ?ImportPreview $preview ): void {
		$users   = null === $preview ? array() : ( $preview->steps['amelia_users']->breakdown ?? array() );
		$matches = (int) ( $users['email_matches'] ?? 0 );
		$check   = static fn( string $name, bool $on, string $label ): string => Ui::check( '<input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . ' />', esc_html( $label ) );
		$text    = static fn( string $name, string $value, string $type = 'text' ): string => '<input type="' . esc_attr( $type ) . '" class="regular-text" id="rooster-lms-amelia-' . esc_attr( sanitize_html_class( $name ) ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" aria-describedby="rooster-lms-amelia-' . esc_attr( sanitize_html_class( $name ) ) . '-help" />';
		$id      = static fn( string $name ): string => 'rooster-lms-amelia-' . sanitize_html_class( $name );
		echo wp_kses( AdminPost::form( 'rooster_lms_amelia_save' ), Kses::admin() );
		Card::open( self::PAGE, 'choices' );
		$rows = array(
			Field::row( __( 'Monthly events', 'rooster-lms' ), $check( 'group_months', (bool) $config['group_months'], __( 'Monthly events with the same title (apart from the month) become one course with a live lesson per month', 'rooster-lms' ) ), '', array( 'id' => $id( 'group_months' ) . '-row', 'layout' => 'check' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact row.
			Field::row( __( 'More month words', 'rooster-lms' ), $text( 'extra_months', (string) $config['extra_months'] ), __( 'Comma separated, for titles that name a month in another way.', 'rooster-lms' ), array( 'for' => $id( 'extra_months' ) ) ),
			Field::row( __( 'Instalments', 'rooster-lms' ), $check( 'instalments', (bool) $config['instalments'], __( 'Events sold in instalments ("1η Δόση", "2η Δόση" … and "Εφ’ άπαξ") become one course with a section per instalment', 'rooster-lms' ) ), '', array( 'id' => $id( 'instalments' ) . '-row', 'layout' => 'check' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact row.
			Field::row(
				__( 'Workshops and seminars', 'rooster-lms' ),
				'<select id="' . esc_attr( $id( 'lesson_mode' ) ) . '" name="lesson_mode">'
					. '<option value="per_period"' . selected( $config['lesson_mode'], 'per_period', false ) . '>' . esc_html__( 'a live lesson per day (period)', 'rooster-lms' ) . '</option>'
					. '<option value="per_event"' . selected( $config['lesson_mode'], 'per_event', false ) . '>' . esc_html__( 'one lesson with a session per day', 'rooster-lms' ) . '</option>'
					. '</select>',
				'',
				array( 'for' => $id( 'lesson_mode' ) )
			),
			Field::row( __( 'Leave out events with these tags', 'rooster-lms' ), $text( 'skip_tags', (string) $config['skip_tags'] ), __( 'Comma separated. The other tags become course categories.', 'rooster-lms' ), array( 'for' => $id( 'skip_tags' ) ) ),
			Field::row( __( 'Leave out events with these statuses', 'rooster-lms' ), $text( 'skip_statuses', (string) $config['skip_statuses'] ), __( 'Comma separated: approved, pending, canceled, rejected.', 'rooster-lms' ), array( 'for' => $id( 'skip_statuses' ) ) ),
			Field::row(
				__( 'Existing accounts', 'rooster-lms' ),
				/* translators: %s: number of customers. */
				$check( 'match_email', (bool) $config['match_email'], sprintf( _n( 'Use the existing account of %s customer whose e-mail address already has one', 'Use the existing accounts of %s customers whose e-mail addresses already have one', $matches, 'rooster-lms' ), Format::number( $matches ) ) ),
				__( 'Without this, those customers and their bookings are left out (their address is taken). Customers without any account get a new one; no e-mail is sent then, and their first message from this site carries a "Claim your account" link.', 'rooster-lms' ),
				array(
					'id'     => $id( 'match_email' ) . '-row',
					'layout' => 'check',
				)
			),
			Field::row( __( 'Time zone of the sessions', 'rooster-lms' ), $text( 'timezone', (string) $config['timezone'] ), __( 'Empty: the live sessions\' default. Amelia stores UTC times; they are shown in this zone.', 'rooster-lms' ), array( 'for' => $id( 'timezone' ) ) ),
			Field::row(
				__( 'Meeting link for days with neither a Zoom meeting nor a place', 'rooster-lms' ),
				'<input type="url" class="regular-text" id="' . esc_attr( $id( 'link' ) ) . '" name="link[url]" value="' . esc_attr( (string) $config['no_meeting_url'] ) . '" aria-describedby="' . esc_attr( $id( 'link' ) ) . '-help" />',
				__( 'Empty: such days are in person, without a venue (set it after the import).', 'rooster-lms' ),
				array(
					'for'    => $id( 'link' ),
					'layout' => 'wide',
				)
			),
			Field::row( __( 'Repeated blocks', 'rooster-lms' ), $check( 'dedupe_blocks', (bool) $config['dedupe_blocks'], __( 'A page that shows the same course several times keeps one block', 'rooster-lms' ) ), '', array( 'id' => $id( 'dedupe_blocks' ) . '-row', 'layout' => 'check' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact row.
		);
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
		foreach ( (array) $config['overrides'] as $event => $choice ) {
			echo '<input type="hidden" name="overrides[' . esc_attr( (string) $event ) . ']" value="' . esc_attr( (string) $choice ) . '" />';
		}
		Card::footer();
		echo wp_kses( Ui::button( __( 'Save the choices', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		self::intro_note();
		Card::close();
		echo '</form>';
	}

	private function render_courses( Plan $plan ): void {
		$kinds   = array(
			'series'      => __( 'Series: a live lesson per event', 'rooster-lms' ),
			'instalments' => __( 'Sold in instalments: a section per instalment', 'rooster-lms' ),
			'single'      => __( 'Course', 'rooster-lms' ),
		);
		$targets = array();
		foreach ( $plan->courses as $key => $course ) {
			$targets[ $key ] = (string) $course['title'];
		}
		$body = '';
		foreach ( $plan->courses as $key => $course ) {
			$first = true;
			foreach ( $course['events'] as $id ) {
				$e     = $plan->events[ $id ];
				$pid   = (int) ( $e['periods'][0] ?? 0 );
				$spec  = $plan->periods[ $pid ]['spec'] ?? null;
				$body .= '<tr><td>' . ( $first ? '<strong>' . esc_html( (string) $course['title'] ) . '</strong><br /><span class="description">' . esc_html( $kinds[ $course['kind'] ] ?? '' ) . '</span>' : '' ) . '</td>'
					. '<td>#' . esc_html( (string) $id ) . ' ' . esc_html( (string) $e['name'] ) . '</td>'
					. '<td>' . esc_html( null === $spec ? '' : substr( (string) $spec['starts_local'], 0, 16 ) ) . '</td>'
					. '<td>' . esc_html( Format::number( count( $e['periods'] ) ) ) . '</td>'
					. '<td>' . $this->choice( $id, (string) ( $plan->config['overrides'][ $id ] ?? 'auto' ), $targets ) . '</td></tr>';
				$first = false;
			}
		}
		foreach ( $plan->skipped as $id => $reason ) {
			$label = array(
				'status'     => __( 'left out: its status', 'rooster-lms' ),
				'tag'        => __( 'left out: its tag', 'rooster-lms' ),
				'no_periods' => __( 'left out: no days', 'rooster-lms' ),
				'override'   => __( 'left out by you', 'rooster-lms' ),
			)[ $reason ] ?? $reason;
			$body .= '<tr><td><span class="description">' . esc_html( $label ) . '</span></td><td>#' . esc_html( (string) $id ) . '</td><td></td><td></td><td>' . ( 'override' === $reason ? $this->choice( $id, 'skip', $targets ) : '' ) . '</td></tr>';
		}
		echo wp_kses( AdminPost::form( 'rooster_lms_amelia_save', 0, array( 'grouping' => 1 ) ), Kses::admin() );
		Card::open( self::PAGE, 'courses' );
		echo wp_kses(
			DataTable::bare(
				array(
					__( 'Course', 'rooster-lms' ),
					__( 'Event', 'rooster-lms' ),
					__( 'First day', 'rooster-lms' ),
					__( 'Days', 'rooster-lms' ),
					__( 'Place in Rooster', 'rooster-lms' ),
				),
				$body,
				'rooster-lms-amelia-courses'
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses( Ui::button( __( 'Save the grouping', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
	}

	private function choice( int $id, string $current, array $targets ): string {
		$html  = '<select name="overrides[' . esc_attr( (string) $id ) . ']" aria-label="' . esc_attr__( 'Place in Rooster', 'rooster-lms' ) . '">';
		$html .= '<option value="auto"' . selected( $current, 'auto', false ) . '>' . esc_html__( 'As proposed', 'rooster-lms' ) . '</option>';
		$html .= '<option value="own"' . selected( $current, 'own', false ) . '>' . esc_html__( 'A course of its own', 'rooster-lms' ) . '</option>';
		$html .= '<option value="skip"' . selected( $current, 'skip', false ) . '>' . esc_html__( 'Leave out', 'rooster-lms' ) . '</option>';
		foreach ( $targets as $key => $title ) {
			/* translators: %s: course title. */
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $current, $key, false ) . '>' . esc_html( sprintf( __( 'Into: %s', 'rooster-lms' ), $title ) ) . '</option>';
		}
		return $html . '</select>';
	}

	private function render_preview( ?ImportPreview $preview, Plan $plan ): void {
		$start = null !== $preview && array() === $preview->blocking;
		if ( $start ) {
			echo wp_kses( AdminPost::form( 'rooster_lms_amelia_start' ), Kses::admin() );
		}
		Card::open( self::PAGE, 'preview' );
		if ( null === $preview ) {
			Card::empty_state( __( 'The preview could not be made: see the message above.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		echo wp_kses( \RoosterLMS\Admin\ImportPage::preview_html( $preview ), Kses::admin() );
		$warnings = array(
			/* translators: %d: Amelia event ID. */
			'no_meeting_no_location' => __( 'Event #%d has neither a Zoom meeting nor a place: its days become in person without a venue (or the meeting link of your choices).', 'rooster-lms' ),
			/* translators: %d: Amelia event ID. */
			'meeting_alias'          => __( 'Event #%d (pay once) has its own Zoom meeting for a class an instalment also has: the instalment\'s meeting is kept, the other one is listed here.', 'rooster-lms' ),
			/* translators: %d: Amelia event ID. */
			'location_ignored'       => __( 'Event #%d has a Zoom meeting and a place: it is imported as online.', 'rooster-lms' ),
			/* translators: %d: Amelia event ID. */
			'duplicate_instalment'   => __( 'Event #%d repeats an instalment number: both share its section.', 'rooster-lms' ),
		);
		if ( array() !== $plan->warnings ) {
			echo '<h3>' . esc_html__( 'To check', 'rooster-lms' ) . '</h3><ul class="ul-disc">';
			foreach ( $plan->warnings as $w ) {
				$text = $warnings[ (string) $w['code'] ] ?? (string) $w['code'] . ' #%d';
				echo '<li>' . esc_html( sprintf( $text, (int) $w['event'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		foreach ( array( 'amelia_bookings' ) as $step ) {
			$rows = $preview->steps[ $step ]->details ?? array();
			if ( array() !== $rows ) {
				echo '<h3>' . esc_html__( 'Left out (orphans)', 'rooster-lms' ) . '</h3><ul class="ul-disc">';
				foreach ( $rows as $row ) {
					echo '<li>' . esc_html( (string) $row['code'] . ' ' . wp_json_encode( array_diff_key( $row, array( 'code' => 1 ) ) ) ) . '</li>';
				}
				echo '</ul>';
			}
		}
		if ( ! $start ) {
			echo wp_kses( Ui::notice( __( 'The import cannot start yet:', 'rooster-lms' ) . ' ' . implode( ', ', array_column( $preview->blocking, 'check' ) ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		Card::footer();
		echo wp_kses( Ui::button( __( 'Start the import', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
	}

	private function render_pages( array $config ): void {
		$preview = $this->preview( PagesSource::ID, $config );
		$start   = null !== $preview && array() === $preview->blocking;
		if ( $start ) {
			echo wp_kses( AdminPost::form( 'rooster_lms_amelia_pages' ), Kses::admin() );
		}
		Card::open( self::PAGE, 'pages' );
		if ( null !== $preview ) {
			$rows = $preview->steps['amelia_shortcodes']->details ?? array();
			if ( array() === $rows ) {
				Card::empty_state( __( 'No page or template holds an Amelia events shortcode.', 'rooster-lms' ) );
			} else {
				$body = '';
				foreach ( $rows as $row ) {
					$post  = (int) $row['post'];
					$body .= '<tr><td>#' . esc_html( (string) $post ) . ' ' . esc_html( get_the_title( $post ) ) . ' <span class="description">(' . esc_html( (string) $row['type'] ) . ')</span></td><td>' . esc_html( (string) $row['blocks'] ) . '</td><td>' . esc_html( (string) $row['replaced'] ) . '</td><td>' . esc_html( (string) $row['removed'] ) . '</td><td>' . esc_html( (string) $row['kept'] ) . '</td></tr>';
				}
				echo wp_kses(
					DataTable::bare(
						array(
							__( 'Page or template', 'rooster-lms' ),
							__( 'Blocks', 'rooster-lms' ),
							__( 'Replaced', 'rooster-lms' ),
							__( 'Removed (repeats)', 'rooster-lms' ),
							__( 'Kept (event not imported)', 'rooster-lms' ),
						),
						$body,
						'rooster-lms-amelia-pages'
					),
					Kses::admin()
				);
			}
		}
		Card::footer();
		if ( $start ) {
			echo wp_kses( Ui::button( __( 'Replace the shortcodes', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		} elseif ( null !== $preview ) {
			Card::note( __( 'Import the events first.', 'rooster-lms' ) );
		}
		Card::note( __( 'After the import: every [ameliaevents event=…] block (also the ones tagDiv Composer stores encoded) becomes Rooster\'s "next lesson of the series" block of the course the event became, so pages stop needing a new event number every month.', 'rooster-lms' ) );
		Card::close();
		if ( $start ) {
			echo '</form>';
		}
	}

	public function save(): void {
		AdminPost::verify( 'rooster_lms_amelia_save', AdminModule::IMPORT_CAP );
		$config = Config::saved();
		if ( Request::posted_flag( 'grouping' ) ) {
			$config['overrides'] = Request::posted_array( 'overrides' );
		} else {
			foreach ( array( 'group_months', 'instalments', 'match_email', 'dedupe_blocks' ) as $flag ) {
				$config[ $flag ] = Request::posted_flag( $flag );
			}
			foreach ( array( 'extra_months', 'skip_tags', 'skip_statuses', 'timezone' ) as $field ) {
				$config[ $field ] = Request::posted_text( $field, 500 );
			}
			$config['lesson_mode']    = Request::posted_key( 'lesson_mode' );
			$link                     = Request::posted_fields( 'link' );
			$config['no_meeting_url'] = is_string( $link['url'] ?? null ) ? trim( $link['url'] ) : '';
			$config['overrides']      = Request::posted_array( 'overrides' );
		}
		Config::save( $config );
		Plan::forget();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array( 'saved' => 1 ) ) ) );
		exit;
	}

	public function start(): void {
		AdminPost::verify( 'rooster_lms_amelia_start', AdminModule::IMPORT_CAP );
		$this->launch( AmeliaSource::ID );
	}

	public function pages(): void {
		AdminPost::verify( 'rooster_lms_amelia_pages', AdminModule::IMPORT_CAP );
		$this->launch( PagesSource::ID );
	}

	private function launch( string $source ): void {
		$run    = 0;
		$config = Config::saved();
		$result = AdminPost::attempt(
			static function () use ( $source, $config, &$run ): string {
				$run = Services::imports()->start( $source, array( 'amelia' => $config ), AdminPost::actor() )->id;
				Services::runs()->enqueue( $run );
				return 'import_started';
			}
		);
		AdminPost::redirect( $run > 0 ? AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $run ) ) : self::url(), $result[0] );
	}
}
