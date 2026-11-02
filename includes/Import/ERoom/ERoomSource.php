<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Core\Schema as CoreSchema;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ERoom\Steps\MeetingsStep;
use RoosterLMS\Import\ERoom\Steps\ProductsStep;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Source;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class ERoomSource implements Source {

	public const ID = 'eroom';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_import_sources', array( self::class, 'add' ) );
		Tags::register();
		if ( is_admin() ) {
			( new Admin\ERoomPage() )->register();
		}
	}

	public static function add( $sources ): array {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = new self();
		$sources[] = new PagesSource();
		return $sources;
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'eRoom (Zoom meetings and webinars)', 'rooster-lms' );
	}

	public function detect(): Detection {
		$version    = get_option( 'eroom_version', '' );
		$components = is_string( $version ) && '' !== $version ? array( 'eroom' => $version ) : array();
		$signals    = array(
			'meetings'       => count( Inventory::meetings() ),
			'products'       => count( Inventory::products() ),
			'eroom_sessions' => self::eroom_sessions(),
			'ledger:eroom'   => (int) Db::value( "SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type <> 'config'", Db::table( 'import_map' ), self::ID ),
		);
		$found      = $signals['meetings'] > 0 || $signals['eroom_sessions'] > 0 || $signals['ledger:eroom'] > 0;
		return new Detection( $found, $components, $signals );
	}

	public function steps(): array {
		return array( new MeetingsStep(), new ProductsStep() );
	}

	public function preflight( ImportContext $c ): array {
		if ( Migrator::installed_version() < CoreSchema::VERSION || array() !== CoreSchema::missing_tables() ) {
			return array(
				array(
					'check'     => 'schema_outdated',
					'object_id' => Migrator::installed_version(),
				),
			);
		}
		return array();
	}

	public static function eroom_sessions(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE provider = %d AND state <> %d', Db::table( 'live_sessions' ), ProviderKey::EROOM->value, SessionState::TRASHED->value );
	}

	public static function remaining(): array {
		Tags::forget();
		$not = 0;
		foreach ( Inventory::meetings() as $post_id ) {
			$not += Tags::session_of( $post_id ) > 0 ? 0 : 1;
		}
		$pages   = 0;
		$widgets = 0;
		foreach ( Steps\ContentStep::candidates( true ) as $post_id ) {
			++$pages;
			global $wpdb;
			foreach ( Db::col( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $post_id, Steps\ContentStep::ELEMENTOR_META ) as $json ) {
				$widgets += array_sum( Tags::widgets_in( (string) $json ) );
			}
		}
		return array(
			'eroom_sessions' => self::eroom_sessions(),
			'not_imported'   => $not,
			'pages'          => $pages,
			'widgets'        => $widgets,
		);
	}
}
