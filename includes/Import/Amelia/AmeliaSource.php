<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Core\Schema as CoreSchema;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Amelia\Steps\BookingsStep;
use RoosterLMS\Import\Amelia\Steps\CoursesStep;
use RoosterLMS\Import\Amelia\Steps\TagsStep;
use RoosterLMS\Import\Amelia\Steps\UsersStep;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Source;

defined( 'ABSPATH' ) || exit;

final class AmeliaSource implements Source {

	public const ID = 'amelia';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_import_sources', array( self::class, 'add' ) );
		Claim::register();
		if ( is_admin() ) {
			( new Admin\AmeliaPage() )->register();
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
		return __( 'Amelia (events and bookings)', 'rooster-lms' );
	}

	public function detect(): Detection {
		$components = array();
		$version    = Tables::version();
		if ( '' !== $version ) {
			$components['amelia'] = $version;
		}
		$signals = array();
		foreach ( array( Tables::EVENTS, Tables::PERIODS, Tables::USERS, Tables::BOOKINGS, Tables::PAYMENTS ) as $short ) {
			$signals[ 'table:' . $short ] = Tables::exists( $short ) ? Tables::count( $short ) : -1;
		}
		$signals['ledger:amelia'] = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type <> 'config'", Db::table( 'import_map' ), self::ID );
		$found                    = ( $signals[ 'table:' . Tables::EVENTS ] ?? -1 ) > 0 || $signals['ledger:amelia'] > 0;
		return new Detection( $found, $components, $signals );
	}

	public function steps(): array {
		return array(
			new UsersStep(),
			new TagsStep(),
			new CoursesStep(),
			new BookingsStep(),
		);
	}

	public function preflight( ImportContext $c ): array {
		$out = array();
		if ( Migrator::installed_version() < CoreSchema::VERSION || array() !== CoreSchema::missing_tables() ) {
			$out[] = array(
				'check'     => 'schema_outdated',
				'object_id' => Migrator::installed_version(),
			);
		}
		if ( ! Tables::ready() ) {
			$out[] = array(
				'check'     => 'amelia_tables_missing',
				'object_id' => 0,
			);
		}
		return $out;
	}
}
