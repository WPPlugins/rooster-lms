<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\H5P\Cron;
use RoosterLMS\H5P\Engine;

defined( 'ABSPATH' ) || exit;

final class H5PCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Lists the installed content types with their usage.
	 *
	 * ## OPTIONS
	 *
	 * [--runnable]
	 * : Only content types an author can create content of (not their dependencies).
	 *
	 * [--search=<text>]
	 * : Title or machine name containing the text.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function libraries( array $args, array $assoc_args ): void {
		unset( $args );
		$this->ready();
		$filter = array();
		if ( isset( $assoc_args['runnable'] ) ) {
			$filter['runnable'] = true;
		}
		if ( isset( $assoc_args['search'] ) ) {
			$filter['search'] = (string) $assoc_args['search'];
		}
		$rows = array();
		foreach ( Engine::libraries( $filter ) as $library ) {
			$rows[] = array(
				'id'         => $library['id'],
				'name'       => $library['name'],
				'title'      => $library['title'],
				'version'    => $library['version'],
				'runnable'   => $library['runnable'] ? 'yes' : 'no',
				'restricted' => $library['restricted'] ? 'yes' : 'no',
				'contents'   => $library['usage']['contents'],
				'libraries'  => $library['usage']['libraries'],
				'source'     => $library['source'],
				'installed'  => $library['installed_at'],
			);
		}
		if ( array() === $rows ) {
			$this->out->line( 'No content types installed.' );
			return;
		}
		$this->out->rows( $rows, array_keys( $rows[0] ), (string) ( $assoc_args['format'] ?? 'table' ) );
	}

	/**
	 * Installs the bundled Rooster set (vendor/h5p/libraries) where missing or older. No Hub consent needed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms h5p install-bundled
	 *
	 * @subcommand install-bundled
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function install_bundled( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$this->ready();
		$result = $this->guard( static fn(): array => Engine::install_bundled( Actor::system() ) );
		foreach ( $result['messages'] as $message ) {
			$this->out->line( wp_strip_all_tags( $message ) );
		}
		$this->out->success( sprintf( '%d installed, %d updated, %d already current, %d folders restored.', $result['installed'], $result['updated'], $result['skipped'], $result['repaired'] ) );
	}

	/**
	 * Installs a .h5p package: its libraries and, unless --only-libraries, its content.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The .h5p file.
	 *
	 * [--only-libraries]
	 * : Install the libraries only.
	 *
	 * [--lang=<code>]
	 * : The content's language (default en).
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function install( array $args, array $assoc_args ): void {
		$this->ready();
		$path = (string) ( $args[0] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			$this->out->error( 'Give the path of a readable .h5p file.' );
		}
		$only   = isset( $assoc_args['only-libraries'] );
		$lang   = (string) ( $assoc_args['lang'] ?? 'en' );
		$result = $this->guard( static fn(): array => Engine::install_from_package( $path, Actor::system(), $only, $lang ) );
		foreach ( $result['messages'] as $message ) {
			$this->out->line( wp_strip_all_tags( $message ) );
		}
		foreach ( $result['renamed'] as $from => $to ) {
			$this->out->line( 'renamed ' . $from . ' -> ' . $to );
		}
		$this->out->success( sprintf( '%d libraries installed, %d updated%s.', $result['installed'], $result['updated'], $result['content_id'] > 0 ? ', content ' . $result['content_id'] : '' ) );
	}

	/**
	 * Installs the quiz set: the seven question types not bundled (Image Choice, Find the Hotspot, Find Multiple
	 * Hotspots, Summary, Dictation, Essay with keywords, Arithmetic Quiz) as one package from rooster.systems, checked
	 * against the fingerprint built into Rooster LMS.
	 *
	 * ## OPTIONS
	 *
	 * [--status]
	 * : Only say which of the set's types are installed.
	 *
	 * [--from=<url>]
	 * : Download the package from this address instead (a mirror); the fingerprint must still match.
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms h5p quiz-set
	 *     wp rooster-lms h5p quiz-set --status
	 *
	 * @subcommand quiz-set
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function quiz_set( array $args, array $assoc_args ): void {
		unset( $args );
		$this->ready();
		if ( isset( $assoc_args['status'] ) ) {
			$this->out->line( self::quiz_set_line( Engine::quiz_set_status() ) );
			return;
		}
		$from   = (string) ( $assoc_args['from'] ?? '' );
		$result = $this->guard( static fn(): array => Engine::install_quiz_set( Actor::system(), $from ) );
		foreach ( $result['messages'] as $message ) {
			$this->out->line( wp_strip_all_tags( (string) $message ) );
		}
		$this->out->success( sprintf( '%d libraries installed, %d updated. %s', $result['installed'], $result['updated'], self::quiz_set_line( $result['status'] ) ) );
	}

	private static function quiz_set_line( array $status ): string {
		$total = count( $status['installed'] ) + count( $status['missing'] );
		return sprintf( 'Quiz set %d: %d of %d types installed%s.', $status['version'], count( $status['installed'] ), $total, array() === $status['missing'] ? '' : ' (missing: ' . implode( ', ', $status['missing'] ) . ')' );
	}

	/**
	 * Deletes a library (refused while contents or other libraries use it).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The library id (see `libraries`).
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function delete( array $args, array $assoc_args ): void {
		$this->ready();
		$id = (int) ( $args[0] ?? 0 );
		if ( $id <= 0 ) {
			$this->out->error( 'Give a library id.' );
		}
		if ( ! isset( $assoc_args['yes'] ) ) {
			$this->out->confirm( 'Delete library ' . $id . ' and its files?' );
		}
		$this->guard(
			static function () use ( $id ): array {
				Engine::delete_library( $id, Actor::system() );
				return array();
			}
		);
		$this->out->success( 'Library ' . $id . ' deleted.' );
	}

	/**
	 * The H5P Hub: status, register, refresh the content-type cache, install or update a type. Consent is the site
	 * setting h5p_hub_enabled (Settings → Integrations → H5P).
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status, types, register, refresh or install.
	 *
	 * [<machine-name>]
	 * : For install: the content type, e.g. H5P.DragText.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function hub( array $args, array $assoc_args ): void {
		$this->ready();
		$action = (string) ( $args[0] ?? 'status' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		switch ( $action ) {
			case 'status':
				$status = Engine::hub_status();
				$this->out->rows(
					array(
						array(
							'enabled'      => $status['enabled'] ? 'yes' : 'no',
							'registered'   => $status['registered'] ? 'yes' : 'no',
							'refreshed_at' => (string) $status['refreshed_at'],
							'types'        => $status['types'],
							'updates'      => $status['updates'],
						),
					),
					array( 'enabled', 'registered', 'refreshed_at', 'types', 'updates' ),
					$format
				);
				return;
			case 'types':
				$rows = array();
				foreach ( Engine::hub_types() as $type ) {
					$rows[] = array(
						'name'         => $type['name'],
						'title'        => $type['title'],
						'version'      => $type['version'],
						'installed'    => $type['installed'],
						'update'       => $type['update'] ? 'yes' : '',
						'needs_engine' => $type['needs_engine'] ? 'yes' : '',
						'core_api'     => $type['core_api'],
					);
				}
				if ( array() === $rows ) {
					$this->out->line( 'The content-type cache is empty: run `hub refresh` after consenting.' );
					return;
				}
				$this->out->rows( $rows, array_keys( $rows[0] ), $format );
				return;
			case 'register':
				$uuid = $this->guard( static fn(): string => Engine::hub_register( Actor::system() ) );
				$this->out->success( 'Registered: ' . $uuid );
				return;
			case 'refresh':
				$types = $this->guard( static fn(): int => Engine::hub_refresh( Actor::system() ) );
				$this->out->success( $types . ' content types cached.' );
				return;
			case 'install':
				$name = (string) ( $args[1] ?? '' );
				if ( '' === $name ) {
					$this->out->error( 'Give the machine name, e.g. H5P.DragText.' );
				}
				$result = $this->guard( static fn(): array => Engine::install_from_hub( $name, Actor::system() ) );
				$this->out->success( sprintf( '%s: %d installed, %d updated (library %d).', $name, $result['installed'], $result['updated'], $result['library_id'] ) );
				return;
		}
		$this->out->error( 'Unknown action: ' . $action );
	}

	/**
	 * Lists interactive contents with their usage.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Title containing the text.
	 *
	 * [--archived]
	 * : Archived contents instead of live ones.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function contents( array $args, array $assoc_args ): void {
		unset( $args );
		$this->ready();
		$filter = array( 'archived' => isset( $assoc_args['archived'] ) );
		if ( isset( $assoc_args['search'] ) ) {
			$filter['search'] = (string) $assoc_args['search'];
		}
		$rows = array();
		foreach ( Engine::contents( $filter, 1, 100 )['rows'] as $content ) {
			$rows[] = array(
				'id'       => $content['id'],
				'title'    => $content['title'],
				'library'  => $content['library']['string'],
				'language' => $content['language'],
				'units'    => $content['usage']['units'],
				'posts'    => $content['usage']['posts'],
				'results'  => $content['usage']['results'],
				'author'   => $content['author']['id'],
				'updated'  => $content['updated_at'],
			);
		}
		if ( array() === $rows ) {
			$this->out->line( 'No interactive contents.' );
			return;
		}
		$this->out->rows( $rows, array_keys( $rows[0] ), (string) ( $assoc_args['format'] ?? 'table' ) );
	}

	/**
	 * Exports a content as a .h5p file.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The content id.
	 *
	 * [--to=<folder>]
	 * : Where to put the file (default: the current folder).
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function export( array $args, array $assoc_args ): void {
		$this->ready();
		$id = (int) ( $args[0] ?? 0 );
		if ( $id <= 0 ) {
			$this->out->error( 'Give a content id.' );
		}
		$path   = $this->guard( static fn(): string => Engine::export( $id ) );
		$target = rtrim( (string) ( $assoc_args['to'] ?? getcwd() ), '/\\' ) . '/' . \RoosterLMS\H5P\Exports::filename( $id );
		if ( ! \RoosterLMS\Core\Files::move( $path, $target ) ) {
			$this->out->error( 'Cannot write ' . $target );
		}
		$this->out->success( 'Exported to ' . $target );
	}

	/**
	 * Imports the official H5P plugin's libraries, contents, user data and results, and rewrites its shortcodes in
	 * lessons. Nothing is deleted from the plugin; running it again imports only what is new.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Count only.
	 *
	 * @subcommand import-plugin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function import_plugin( array $args, array $assoc_args ): void {
		unset( $args );
		$this->ready();
		$dry    = isset( $assoc_args['dry-run'] );
		$result = $this->guard( static fn(): array => Engine::import_from_plugin( Actor::system(), $dry ) );
		foreach ( $result['messages'] as $message ) {
			$this->out->line( wp_strip_all_tags( (string) $message ) );
		}
		$this->out->success( sprintf( '%slibraries %d installed / %d updated; contents %d (%d imported before); user data %d; results %d; lessons rewritten %d.', $dry ? 'DRY RUN: ' : '', $result['libraries']['installed'], $result['libraries']['updated'], $result['contents'], $result['skipped'], $result['user_data'], $result['results'], $result['posts'] ) );
	}

	/**
	 * Deletes, archives or restores a content (deleting is refused while a lesson uses it or results exist).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The content id.
	 *
	 * [--archive]
	 * : Archive instead of deleting.
	 *
	 * [--restore]
	 * : Restore an archived content.
	 *
	 * [--yes]
	 * : Do not ask before deleting.
	 *
	 * @subcommand remove-content
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function remove_content( array $args, array $assoc_args ): void {
		$this->ready();
		$id = (int) ( $args[0] ?? 0 );
		if ( $id <= 0 ) {
			$this->out->error( 'Give a content id.' );
		}
		if ( isset( $assoc_args['archive'] ) || isset( $assoc_args['restore'] ) ) {
			$archive = isset( $assoc_args['archive'] );
			$this->guard(
				static function () use ( $id, $archive ): array {
					Engine::archive_content( $id, Actor::system(), $archive );
					return array();
				}
			);
			$this->out->success( 'Content ' . $id . ( $archive ? ' archived.' : ' restored.' ) );
			return;
		}
		if ( ! isset( $assoc_args['yes'] ) ) {
			$this->out->confirm( 'Delete content ' . $id . ' and its files?' );
		}
		$this->guard(
			static function () use ( $id ): array {
				Engine::delete( $id, Actor::system() );
				return array();
			}
		);
		$this->out->success( 'Content ' . $id . ' deleted.' );
	}

	public function sweep( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$result = Cron::run();
		$this->out->line( 'temporary files removed: ' . $result['temp_files'] );
		$this->out->line( 'hub types cached: ' . ( null === $result['hub'] ? 'skipped' : $result['hub'] ) );
		$this->out->line( 'bundled: ' . ( null === $result['bundled'] ? 'skipped' : wp_json_encode( $result['bundled'] ) ) );
		foreach ( $result['errors'] as $error ) {
			$this->out->warning( $error );
		}
		$this->out->success( 'Sweep done.' );
	}

	private function ready(): void {
		if ( ! Engine::available() ) {
			$this->out->error( 'The Rooster H5P engine is off (' . Engine::status()->value . '): deactivate the H5P plugin or reinstall Rooster LMS.' );
		}
	}

	private function guard( callable $callback ) {
		try {
			return $callback();
		} catch ( DomainError $e ) {
			foreach ( (array) ( $e->data['messages'] ?? array() ) as $message ) {
				$this->out->line( wp_strip_all_tags( (string) $message ) );
			}
			$text = 'h5p_hub' === ( $e->data['provider'] ?? '' ) ? __( 'The H5P Hub could not be reached. Please try again later.', 'rooster-lms' ) : $e->error->message();
			$this->out->error( $e->error->value . ( isset( $e->data['reason'] ) ? ' (' . $e->data['reason'] . ')' : '' ) . ': ' . $text );
		}
	}
}
