<?php

namespace RoosterLMS\H5P\Admin;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\H5P\Catalogue;
use RoosterLMS\H5P\Engine;
use RoosterLMS\H5P\Framework;
use RoosterLMS\H5P\Libraries;
use RoosterLMS\H5P\Loader;
use RoosterLMS\H5P\LoaderStatus;
use RoosterLMS\H5P\Wcag;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SettingsCards {

	public const SECTION_H5P       = 'rooster_lms_h5p';
	public const SECTION_LIBRARIES = 'rooster_lms_h5p_types';
	public const SECTION_IMPORT    = 'rooster_lms_h5p_import';

	public const TAB = 'integrations';

	public const HUB_REGISTER  = 'rooster_lms_h5p_hub_register';
	public const HUB_REFRESH   = 'rooster_lms_h5p_hub_refresh';
	public const HUB_INSTALL   = 'rooster_lms_h5p_hub_install';
	public const RESTRICT      = 'rooster_lms_h5p_library_restrict';
	public const ALLOW         = 'rooster_lms_h5p_library_allow';
	public const DELETE        = 'rooster_lms_h5p_library_delete';
	public const IMPORT_PLUGIN = 'rooster_lms_h5p_import_plugin';

	public const QUIZ_SET_INSTALL = 'rooster_lms_h5p_quiz_set_install';

	public const ACTIONS = array(
		self::HUB_REGISTER     => 'hub_register',
		self::HUB_REFRESH      => 'hub_refresh',
		self::HUB_INSTALL      => 'hub_install',
		self::RESTRICT         => 'restrict',
		self::ALLOW            => 'allow',
		self::DELETE           => 'delete_library',
		self::IMPORT_PLUGIN    => 'import_plugin',
		self::QUIZ_SET_INSTALL => 'quiz_set_install',
	);

	public const CAP = AdminModule::SETTINGS_CAP;

	public const ANCHORS = array(
		'set'     => 'rooster-lms-h5p-quiz-set',
		'bundled' => 'rooster-lms-h5p-types',
		'hub'     => 'rooster-lms-h5p-hub',
	);

	public static function url(): string {
		return AdminModule::page_url( AdminModule::SETTINGS_SLUG, array( 'tab' => self::TAB ) );
	}

	public static function admin_init(): void {
		$page = AdminModule::SETTINGS_SLUG;
		add_settings_section( self::SECTION_H5P, __( 'Interactive content (H5P)', 'rooster-lms' ), array( self::class, 'engine_intro' ), $page );
		add_settings_field( 'rooster_lms_h5p_quiz_set', __( 'Quiz set', 'rooster-lms' ), array( self::class, 'quiz_set_field' ), $page, self::SECTION_H5P, array( 'key' => 'quiz_set', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_h5p_hub_enabled', __( 'H5P Hub', 'rooster-lms' ), array( self::class, 'hub_field' ), $page, self::SECTION_H5P, array( 'key' => 'hub', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_h5p_usage_stats', __( 'Usage statistics', 'rooster-lms' ), array( self::class, 'usage_field' ), $page, self::SECTION_H5P, array( 'label_for' => self::field_id( 'h5p_usage_stats' ) ) );
		add_settings_section( self::SECTION_LIBRARIES, __( 'Content types', 'rooster-lms' ), array( self::class, 'libraries_table' ), $page );
		add_settings_section( self::SECTION_IMPORT, __( 'Import from the H5P plugin', 'rooster-lms' ), array( self::class, 'import_intro' ), $page );
	}

	public static function help( array $args ): array {
		if ( 'quiz_set' === ( $args['key'] ?? '' ) ) {
			$status = Engine::quiz_set_status();
			$titles = array();
			foreach ( array_merge( $status['installed'], $status['missing'] ) as $name ) {
				$titles[] = Catalogue::title_of( (string) $name );
			}
			return array(
				'help' => sprintf(
					/* translators: %s: the question types of the quiz set, comma-separated. */
					__( 'Seven more question types for the Designer\'s "Interactive (H5P)" menu come as one package from rooster.systems, free and without an account: %s. Nothing but the request is sent; the file is checked against the fingerprint built into Rooster LMS before anything is installed.', 'rooster-lms' ),
					implode( ', ', $titles )
				),
			);
		}
		if ( 'hub' !== ( $args['key'] ?? '' ) ) {
			return array();
		}
		$help = array(
			esc_html__( 'What is sent, and only when an administrator registers, refreshes the list or installs a type: the site\'s Hub id, "Rooster LMS" with its version and the H5P core version and, with usage statistics on, how many contents use each type. Nothing about learners. Content types are downloaded from the same service.', 'rooster-lms' )
				. ' <a href="https://h5p.org/tracking-the-usage-of-h5p" target="_blank" rel="noopener">' . esc_html__( 'What the Hub collects', 'rooster-lms' ) . '</a> · <a href="https://h5p.org/privacy" target="_blank" rel="noopener">' . esc_html__( 'H5P privacy', 'rooster-lms' ) . '</a>',
		);
		if ( Engine::available() && true !== Settings::get( 'h5p_hub_enabled' ) ) {
			$help[] = esc_html__( 'Off: the content types bundled with Rooster LMS are available; others come from .h5p packages.', 'rooster-lms' );
		}
		return array(
			'help' => $help,
			'html' => true,
			'role' => 'essential',
		);
	}

	private static function field_id( string $key ): string {
		return 'rooster-lms-' . str_replace( '_', '-', $key );
	}

	private static function toggle( string $key, string $label ): void {
		$kit = \RoosterLMS\UI\Ui::kit_toggle( Settings::OPTION . '[' . $key . ']', true === Settings::get( $key ), array( 'id' => self::field_id( $key ), 'label' => $label ) );
		if ( null !== $kit ) {
			echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
		} else {
			printf(
				'<input type="hidden" name="%1$s[%2$s]" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%1$s[%2$s]" value="1"%4$s /> <span class="rooster-lms-toggle__label">%5$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( self::field_id( $key ) ),
				checked( true === Settings::get( $key ), true, false ),
				esc_html( $label )
			);
		}
	}

	public static function engine_intro(): void {
		$status = Loader::status();
		if ( LoaderStatus::READY !== $status ) {
			$text = LoaderStatus::FOREIGN_CORE === $status
				? __( 'The H5P plugin is active, so the Rooster H5P engine is off: deactivate the plugin to use the engine (its contents can be imported below).', 'rooster-lms' )
				: __( 'The plugin folder lacks vendor/h5p/core or vendor/h5p/editor: reinstall Rooster LMS.', 'rooster-lms' );
			echo wp_kses( Ui::notice( $text, 'warning' ), Kses::admin() );
			return;
		}
		$types    = count( Engine::libraries( array( 'runnable' => true ) ) );
		$contents = (int) Engine::contents( array(), 1, 1 )['total'];
		echo wp_kses(
			Ui::notice(
				sprintf(
					/* translators: 1: H5P core API version, 2: H5P plugin version the libraries come from, 3: number of content types, 4: number of contents. */
					__( 'The Rooster H5P engine is ready: core API %1$s (the libraries of H5P plugin %2$s). %3$s content types installed, %4$s contents.', 'rooster-lms' ),
					Engine::api_version(),
					Engine::version(),
					Format::number( $types ),
					Format::number( $contents )
				),
				'success'
			),
			Kses::admin()
		);
	}

	public static function quiz_set_field(): void {
		echo '<span class="rooster-lms-anchor" id="' . esc_attr( self::ANCHORS['set'] ) . '"></span>';
		$status = Engine::quiz_set_status();
		$titles = array();
		foreach ( array_merge( $status['installed'], $status['missing'] ) as $name ) {
			$titles[] = Catalogue::title_of( (string) $name );
		}
		if ( ! Engine::available() ) {
			return;
		}
		if ( $status['complete'] ) {
			/* translators: %s: the quiz set's number. */
			echo wp_kses( Ui::notice( sprintf( __( 'Installed: quiz set %s.', 'rooster-lms' ), Format::number( (int) $status['version'] ) ), 'success' ), Kses::admin() );
			return;
		}
		$missing = count( $status['missing'] );
		echo wp_kses(
			Ui::notice(
				sprintf(
					/* translators: 1: number of question types missing, 2: number of question types in the quiz set. */
					_n( '%1$s of the %2$s types is missing.', '%1$s of the %2$s types are missing.', $missing, 'rooster-lms' ),
					Format::number( $missing ),
					Format::number( count( $titles ) )
				),
				'warning'
			),
			Kses::admin()
		);
		echo wp_kses(
			Ui::button(
				__( 'Install the quiz set', 'rooster-lms' ),
				'secondary',
				array(
					'href' => RowActions::url( self::QUIZ_SET_INSTALL, 0 ),
					'size' => 'sm',
				)
			),
			Kses::admin()
		) . ' <span class="rooster-lms-muted">' . esc_html(
			sprintf(
				/* translators: 1: the file's size, 2: the file's address. */
				__( '%1$s from %2$s', 'rooster-lms' ),
				size_format( (int) $status['size'] ),
				(string) $status['url']
			)
		) . '</span>';
	}

	public static function hub_field(): void {
		echo '<span class="rooster-lms-anchor" id="' . esc_attr( self::ANCHORS['hub'] ) . '"></span>';
		self::toggle( 'h5p_hub_enabled', __( 'Connect this site to the H5P Hub (hub-api.h5p.org) to browse, install and update content types', 'rooster-lms' ) );
		if ( ! Engine::available() || true !== Settings::get( 'h5p_hub_enabled' ) ) {
			return;
		}
		$status = Engine::hub_status();
		if ( ! $status['registered'] ) {
			echo wp_kses( Ui::notice( __( 'Not registered yet: register to fetch the list of content types.', 'rooster-lms' ), 'info' ), Kses::admin() );
			echo wp_kses(
				Ui::button(
					__( 'Register with the Hub', 'rooster-lms' ),
					'secondary',
					array(
						'href' => RowActions::url( self::HUB_REGISTER, 0 ),
						'size' => 'sm',
					)
				),
				Kses::admin()
			);
			return;
		}
		$refreshed = null !== $status['refreshed_at'] && '' !== $status['refreshed_at'] ? Format::datetime( (string) $status['refreshed_at'] ) : __( 'never', 'rooster-lms' );
		echo wp_kses(
			Ui::notice(
				sprintf(
					/* translators: 1: number of content types the Hub lists, 2: when the list was last refreshed. */
					__( 'Registered. %1$s content types listed; last refreshed %2$s.', 'rooster-lms' ),
					Format::number( (int) $status['types'] ),
					$refreshed
				),
				'success'
			),
			Kses::admin()
		);
		echo wp_kses(
			Ui::button(
				__( 'Refresh the list', 'rooster-lms' ),
				'secondary',
				array(
					'href' => RowActions::url( self::HUB_REFRESH, 0 ),
					'size' => 'sm',
				)
			),
			Kses::admin()
		);
		$updates = Libraries::updates();
		if ( array() === $updates ) {
			return;
		}
		/* translators: %s: number of content types. */
		echo wp_kses( Ui::notice( sprintf( _n( '%s content type can be updated:', '%s content types can be updated:', count( $updates ), 'rooster-lms' ), Format::number( count( $updates ) ) ), 'info' ), Kses::admin() ) . '<ul class="rooster-lms-h5p-updates">';
		foreach ( $updates as $type ) {
			$name = (string) ( $type['name'] ?? '' );
			echo '<li>' . esc_html( (string) ( $type['title'] ?? $name ) ) . ' <span class="rooster-lms-muted">' . esc_html( (string) ( $type['version'] ?? '' ) ) . '</span> ';
			if ( ! empty( $type['needs_engine'] ) ) {
				echo wp_kses( Ui::badge( __( 'Needs a newer Rooster LMS', 'rooster-lms' ), 'warning sm' ), Kses::admin() );
			} else {
				echo wp_kses(
					Ui::button(
						__( 'Install', 'rooster-lms' ),
						'outline',
						array(
							'href' => RowActions::url( self::HUB_INSTALL, 0, array( 'name' => $name ) ),
							'size' => 'sm',
						)
					),
					Kses::admin()
				);
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	public static function usage_field(): void {
		self::toggle( 'h5p_usage_stats', __( 'Send the number of contents per type with the registration (helps the H5P project; never learner data)', 'rooster-lms' ) );
	}

	public static function libraries_table(): void {
		echo '<span class="rooster-lms-anchor" id="' . esc_attr( self::ANCHORS['bundled'] ) . '"></span>';
		if ( ! Engine::available() ) {
			echo wp_kses( Ui::notice( __( 'Available once the engine is on.', 'rooster-lms' ), 'info' ), Kses::admin() );
			return;
		}
		$rows = Engine::libraries( array( 'runnable' => true ) );
		if ( array() === $rows ) {
			echo wp_kses( Ui::empty_state( __( 'No content types installed', 'rooster-lms' ), __( 'The bundled set installs on activation and daily; install more from the Hub or from .h5p packages.', 'rooster-lms' ) ), Kses::admin() );
			return;
		}
		$newest = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['name'];
			$v   = array( (int) $row['major'], (int) $row['minor'] );
			if ( ! isset( $newest[ $key ] ) || $v > $newest[ $key ] ) {
				$newest[ $key ] = $v;
			}
		}
		$body = '';
		foreach ( $rows as $row ) {
			$body .= self::library_row( $row, array( (int) $row['major'], (int) $row['minor'] ) < $newest[ (string) $row['name'] ] );
		}
		DataTable::display_bare(
			array(
				new Column( 'title', __( 'Content type', 'rooster-lms' ) ),
				new Column( 'version', __( 'Version', 'rooster-lms' ) ),
				new Column( 'contents', __( 'Used by', 'rooster-lms' ), false, 'end' ),
				new Column( 'wcag', __( 'Accessibility', 'rooster-lms' ) ),
				new Column( 'access', __( 'Who may use it', 'rooster-lms' ) ),
				new Column( 'source', __( 'Source', 'rooster-lms' ) ),
			),
			$body,
			'rooster-lms-h5p-libraries-table',
			__( 'Installed content types', 'rooster-lms' )
		);
		echo wp_kses( Ui::guidance( __( 'The supporting libraries the content types depend on are installed with them and are not listed. A restricted type stays usable by administrators and keeps its contents.', 'rooster-lms' ), array( 'question' => __( 'What is listed, and what does restricting do?', 'rooster-lms' ) ) ), Kses::admin() );
	}

	private static function library_row( array $row, bool $has_newer ): string {
		$id       = (int) $row['id'];
		$contents = (int) ( $row['usage']['contents'] ?? 0 );
		$actions  = array(
			$row['restricted']
				? RowActions::action( __( 'Allow for everyone', 'rooster-lms' ), self::ALLOW, $id )
				: RowActions::action( __( 'Restrict to administrators', 'rooster-lms' ), self::RESTRICT, $id ),
		);
		if ( $has_newer && $contents > 0 ) {
			$actions[] = RowActions::link(
				__( 'Upgrade contents', 'rooster-lms' ),
				ContentsPage::url(
					array(
						'view'    => 'upgrade',
						'library' => $id,
					)
				),
				false,
				'upgrade'
			);
		}
		if ( 0 === $contents && 0 === (int) ( $row['usage']['libraries'] ?? 0 ) ) {
			$actions[] = RowActions::delete( self::DELETE, $id, (string) $row['title'] );
		}
		$source = match ( (int) $row['source'] ) {
			Framework::SOURCE_BUNDLED => __( 'Bundled', 'rooster-lms' ),
			Framework::SOURCE_HUB => __( 'H5P Hub', 'rooster-lms' ),
			Framework::SOURCE_SET => __( 'Quiz set', 'rooster-lms' ),
			Framework::SOURCE_IMPORT => __( 'Imported', 'rooster-lms' ),
			default => __( 'Uploaded', 'rooster-lms' ),
		};
		$wcag   = Libraries::wcag( (string) $row['name'] );
		$access = $row['restricted']
			? Ui::badge( __( 'Administrators only', 'rooster-lms' ), 'warning sm' )
			: '<span class="rooster-lms-muted">' . esc_html__( 'Everyone who edits lessons', 'rooster-lms' ) . '</span>';
		return sprintf(
			'<tr data-h5p-library="%1$d"><td><strong>%2$s</strong><br /><span class="rooster-lms-muted">%3$s</span>%4$s</td><td>%5$s%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			$id,
			esc_html( (string) $row['title'] ),
			esc_html( (string) $row['name'] ),
			RowActions::html( $actions ),
			esc_html( (string) $row['version'] ),
			$has_newer ? ' ' . Ui::badge( __( 'Newer version installed', 'rooster-lms' ), 'info sm' ) : '',
			esc_html( Format::number( $contents ) ),
			Ui::badge( Wcag::label( $wcag ), Wcag::variant( $wcag ) . ' sm' ),
			$access,
			esc_html( $source )
		);
	}

	public static function import_intro(): void {
		$status = Loader::status();
		if ( LoaderStatus::FOREIGN_CORE === $status ) {
			echo wp_kses(
				Ui::notice(
					'',
					'warning',
					array( 'html' => esc_html__( 'Deactivate the H5P plugin first: the engine then takes over, and this card imports the plugin\'s content types, contents, resume data and results (nothing is deleted from the plugin).', 'rooster-lms' ) . ' <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Manage plugins', 'rooster-lms' ) . '</a>' )
				),
				Kses::admin()
			);
			return;
		}
		if ( LoaderStatus::READY !== $status ) {
			return;
		}
		$packages = '<a href="' . esc_url( ContentsPage::url() ) . '">' . esc_html__( 'Interactive content', 'rooster-lms' ) . '</a>';
		$counts   = Engine::import_counts();
		if ( ! $counts['present'] ) {
			echo wp_kses( Ui::notice( '', 'info', array( 'html' => esc_html__( 'The official H5P plugin\'s tables are not on this site: nothing to bring over. A .h5p package is uploaded as a new content on the Interactive content page.', 'rooster-lms' ) . ' ' . $packages ) ), Kses::admin() );
			return;
		}
		echo wp_kses(
			Ui::notice(
				sprintf(
					/* translators: 1: content types, 2: contents, 3: contents imported already, 4: resume records, 5: results, 6: lesson shortcodes. */
					__( 'The H5P plugin\'s tables hold %1$s content types, %2$s contents (%3$s imported already), %4$s resume records, %5$s results and %6$s lesson shortcodes.', 'rooster-lms' ),
					Format::number( (int) $counts['libraries'] ),
					Format::number( (int) $counts['contents'] ),
					Format::number( (int) $counts['imported'] ),
					Format::number( (int) $counts['user_data'] ),
					Format::number( (int) $counts['results'] ),
					Format::number( (int) $counts['shortcodes'] )
				),
				'info'
			),
			Kses::admin()
		);
		echo wp_kses(
			'<p>' . Ui::button(
				__( 'Import from the H5P plugin', 'rooster-lms' ),
				'primary',
				array(
					'href' => RowActions::url( self::IMPORT_PLUGIN, 0 ),
					'size' => 'sm',
				)
			)
			. ' ' . Ui::button(
				__( 'Count only (dry run)', 'rooster-lms' ),
				'outline',
				array(
					'href' => RowActions::url( self::IMPORT_PLUGIN, 0, array( 'dry' => 1 ) ),
					'size' => 'sm',
				)
			) . '</p>',
			Kses::admin()
		);
		echo wp_kses(
			Ui::guidance(
				'',
				array(
					'question' => __( 'What does the import do?', 'rooster-lms' ),
					'html'     => esc_html__( 'Repeatable: a second run brings over only what is new; nothing is deleted from the plugin. The plugin\'s lesson shortcodes become Rooster blocks. A .h5p package is uploaded on the Interactive content page.', 'rooster-lms' ) . ' ' . $packages,
				)
			),
			Kses::admin()
		);
	}

	public function hub_register(): void {
		AdminPost::verify( self::HUB_REGISTER, self::CAP );
		$result = AdminPost::attempt(
			static function (): string {
				Engine::hub_register( AdminPost::actor() );
				return 'h5p_hub_registered';
			}
		);
		AdminPost::redirect( self::url(), $result[0], $result[1] );
	}

	public function hub_refresh(): void {
		AdminPost::verify( self::HUB_REFRESH, self::CAP );
		$result = AdminPost::attempt(
			static function (): array {
				return array( 'h5p_hub_refreshed', array( Engine::hub_refresh( AdminPost::actor() ) ) );
			}
		);
		AdminPost::redirect( self::url(), $result[0], $result[1] );
	}

	public function hub_install(): void {
		AdminPost::verify( self::HUB_INSTALL, self::CAP );
		$name   = Request::posted_text( 'name', 127 );
		$result = AdminPost::attempt(
			static function () use ( $name ): array {
				$done = Engine::install_from_hub( $name, AdminPost::actor() );
				return array( 'h5p_type_installed', array( (int) $done['installed'], (int) $done['updated'] ) );
			}
		);
		AdminPost::redirect( self::url(), $result[0], $result[1] );
	}

	public function quiz_set_install(): void {
		AdminPost::verify( self::QUIZ_SET_INSTALL, self::CAP );
		$result = AdminPost::attempt(
			static function (): string {
				Engine::install_quiz_set( AdminPost::actor() );
				return 'h5p_quiz_set_installed';
			},
			array(
				'engine'   => 'h5p_quiz_set_failed',
				'download' => 'h5p_quiz_set_failed',
				'checksum' => 'h5p_quiz_set_checksum',
				'package'  => 'h5p_bad_file',
			)
		);
		AdminPost::redirect( self::url(), $result[0], $result[1] );
	}

	public function restrict(): void {
		RowHandlers::row( self::RESTRICT, self::CAP, static fn( int $id ): string => self::set_restricted( $id, true ), self::url() );
	}

	public function allow(): void {
		RowHandlers::row( self::ALLOW, self::CAP, static fn( int $id ): string => self::set_restricted( $id, false ), self::url() );
	}

	private static function set_restricted( int $id, bool $restricted ): string {
		if ( null === Libraries::find( $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $id ) );
		}
		Libraries::set_restricted( $id, $restricted );
		return $restricted ? 'h5p_library_restricted' : 'h5p_library_allowed';
	}

	public function delete_library(): void {
		RowHandlers::delete(
			self::DELETE,
			self::CAP,
			static function ( int $id ): void {
				Engine::delete_library( $id, AdminPost::actor() );
			},
			self::url()
		);
	}

	public function import_plugin(): void {
		AdminPost::verify( self::IMPORT_PLUGIN, self::CAP );
		$dry    = Request::posted_flag( 'dry' );
		$result = AdminPost::attempt(
			static function () use ( $dry ): array {
				$done = Engine::import_from_plugin( AdminPost::actor(), $dry );
				return array( $dry ? 'h5p_import_counted' : 'h5p_imported', array( (int) ( $done['contents'] ?? 0 ), (int) ( $done['results'] ?? 0 ), (int) ( $done['posts'] ?? 0 ) ) );
			}
		);
		AdminPost::redirect( self::url(), $result[0], $result[1] );
	}
}
