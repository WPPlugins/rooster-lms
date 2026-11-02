<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

enum Vocabulary: string {
	case GROUP_TYPE = 'group_type';
	case ROLE       = 'role';
	case TAG        = 'tag';

	public const SLUG_MAX = 60;

	public function table(): string {
		return match ( $this ) {
			self::GROUP_TYPE => 'person_group_types',
			self::ROLE => 'person_roles',
			self::TAG => 'person_tags',
		};
	}

	public function text_object(): TextObject {
		return match ( $this ) {
			self::GROUP_TYPE => TextObject::PERSON_GROUP_TYPE,
			self::ROLE => TextObject::PERSON_ROLE,
			self::TAG => TextObject::PERSON_TAG,
		};
	}

	public function uses_kind(): string {
		return match ( $this ) {
			self::GROUP_TYPE => Uses::PERSON_GROUP_TYPE,
			self::ROLE => Uses::PERSON_ROLE,
			self::TAG => Uses::PERSON_TAG,
		};
	}

	public function route(): string {
		return match ( $this ) {
			self::GROUP_TYPE => 'person-group-types',
			self::ROLE => 'person-roles',
			self::TAG => 'person-tags',
		};
	}

	public static function from_route( string $route ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->route() === $route ) {
				return $case;
			}
		}
		return null;
	}

	public function label(): string {
		return match ( $this ) {
			self::GROUP_TYPE => __( 'Committee types', 'rooster-lms' ),
			self::ROLE => __( 'Person roles', 'rooster-lms' ),
			self::TAG => __( 'Specialities', 'rooster-lms' ),
		};
	}

	public function seeds(): array {
		return match ( $this ) {
			self::ROLE => array(
				'chair'       => _x( 'Chair', 'person role', 'rooster-lms' ),
				'vice-chair'  => _x( 'Vice-chair', 'person role', 'rooster-lms' ),
				'secretary'   => _x( 'Secretary', 'person role', 'rooster-lms' ),
				'coordinator' => _x( 'Coordinator', 'person role', 'rooster-lms' ),
				'member'      => _x( 'Member', 'person role', 'rooster-lms' ),
				'lecturer'    => _x( 'Lecturer', 'person role', 'rooster-lms' ),
				'advisor'     => _x( 'Advisor', 'person role', 'rooster-lms' ),
			),
			self::GROUP_TYPE => array(
				'scientific-committee' => _x( 'Scientific committee', 'committee type', 'rooster-lms' ),
				'organising-committee' => _x( 'Organising committee', 'committee type', 'rooster-lms' ),
				'board'                => _x( 'Board', 'committee type', 'rooster-lms' ),
				'faculty'              => _x( 'Faculty', 'committee type', 'rooster-lms' ),
			),
			self::TAG => array(),
		};
	}

	public static function seed(): int {
		global $wpdb;
		$new      = array();
		$inserted = (int) \RoosterLMS\I18n\Switcher::with(
			\RoosterLMS\I18n\Names::default_language(),
			static function () use ( $wpdb, &$new ): int {
				$count = 0;
				foreach ( self::cases() as $vocabulary ) {
					$position = 0;
					foreach ( $vocabulary->seeds() as $slug => $name ) {
						++$position;
						$done = Db::query( 'INSERT IGNORE INTO %i (slug, name, position, state) VALUES (%s, %s, %d, %d)', Db::table( $vocabulary->table() ), $slug, $name, $position, VocabState::ACTIVE->value );
						if ( $done > 0 ) {
							++$count;
							$id = Db::insert_id();
							Services::strings()->register( $vocabulary->text_object(), $id, $name );
							$new[] = array( $vocabulary, (string) $slug, $id, $name );
						}
					}
				}
				return $count;
			}
		);
		if ( array() === $new ) {
			return $inserted;
		}
		foreach ( \RoosterLMS\I18n\Names::other_languages() as $lang ) {
			$names = \RoosterLMS\I18n\Switcher::with(
				$lang,
				static function (): array {
					$out = array();
					foreach ( self::cases() as $vocabulary ) {
						$out[ $vocabulary->value ] = $vocabulary->seeds();
					}
					return $out;
				}
			);
			foreach ( $new as [ $vocabulary, $slug, $id, $name ] ) {
				$translated = (string) ( $names[ $vocabulary->value ][ $slug ] ?? '' );
				if ( '' !== $translated && $translated !== $name ) {
					Services::strings()->import_translation( $vocabulary->text_object(), $id, $name, $lang, $translated, false );
				}
			}
		}
		return $inserted;
	}
}
