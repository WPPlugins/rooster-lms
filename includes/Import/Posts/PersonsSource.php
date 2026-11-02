<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Core\Schema as CoreSchema;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\Findings;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Source;

defined( 'ABSPATH' ) || exit;

final class PersonsSource implements Source {

	public const ID = 'persons_posts';

	public const SUGGESTION = 'person_account_match';

	public static function add( $sources ): array {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = new self();
		return $sources;
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Persons from posts', 'rooster-lms' );
	}

	public function detect(): Detection {
		$choices = Options::saved();
		$signals = array(
			'categories:committee' => count( Options::committees( $choices ) ),
			'categories:owner'     => count( Options::owners( $choices ) ),
			'posts'                => count( Reader::post_ids( array_merge( Options::committees( $choices ), Options::owners( $choices ) ) ) ),
			'ledger:persons_posts' => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type <> %s', Db::table( 'import_map' ), self::ID, Options::TYPE ),
		);
		return new Detection( ( $signals['categories:committee'] > 0 && $signals['posts'] > 0 ) || $signals['ledger:persons_posts'] > 0, array(), $signals );
	}

	public function steps(): array {
		return array( new CommitteesStep(), new PersonsStep() );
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
		$choices = Options::for_context( $c );
		if ( array() === Options::committees( $choices ) && array() === Options::owners( $choices ) ) {
			return array(
				array(
					'check'     => 'persons_no_category',
					'object_id' => 0,
				),
			);
		}
		return array();
	}

	public static function suggestions( int $limit = 500 ): array {
		$run = Services::imports()->completed( self::ID );
		if ( null === $run ) {
			return array();
		}
		$rows  = array();
		$after = 0;
		$full  = false;
		do {
			$page = ( new Findings() )->page( $run->id, $after, 500 );
			$full = count( $page ) >= 500;
			foreach ( $page as $finding ) {
				$after = $finding['id'];
				if ( self::SUGGESTION === $finding['check'] && (int) ( $finding['detail']['user'] ?? 0 ) > 0 ) {
					$rows[] = array(
						'person_id'  => $finding['object_id'],
						'user_id'    => (int) $finding['detail']['user'],
						'finding_id' => $finding['id'],
					);
				}
			}
			$enough = count( $rows ) >= $limit * 2;
		} while ( $full && ! $enough );
		if ( array() === $rows ) {
			return array();
		}
		$persons = Services::person_repo()->get_many( array_column( $rows, 'person_id' ) );
		$linked  = Services::person_repo()->for_users( array_column( $rows, 'user_id' ) );
		$out     = array();
		$users   = array();
		foreach ( $rows as $row ) {
			$person = $persons[ $row['person_id'] ] ?? null;
			if ( null === $person || null !== $person->user_id || isset( $linked[ $row['user_id'] ] ) || isset( $users[ $row['user_id'] ] ) ) {
				continue;
			}
			$users[ $row['user_id'] ] = true;
			$out[]                    = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
