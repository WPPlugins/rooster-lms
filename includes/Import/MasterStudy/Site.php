<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\Ledger;

defined( 'ABSPATH' ) || exit;

final class Site {

	private array $tables = array();

	private array $groups = array();

	private ?string $default_lang = null;

	private array $placeholders = array();

	public readonly Ledger $ledger;

	public function __construct() {
		$this->ledger = new Ledger( Schema::SOURCE );
	}

	public function has( string $short ): bool {
		if ( ! array_key_exists( $short, $this->tables ) ) {
			$this->tables[ $short ] = Schema::exists( $short );
		}
		return $this->tables[ $short ];
	}

	public function has_icl(): bool {
		return $this->has( Schema::ICL );
	}

	public function strings( string $kind, array $keys ): array {
		if ( array() === $keys || ! $this->has( Schema::ICL_STRINGS ) || ! $this->has( Schema::ICL_STRING_TR ) ) {
			return array();
		}
		return Reader::wpml_strings( $kind, $keys );
	}

	public function default_lang(): string {
		if ( null !== $this->default_lang ) {
			return $this->default_lang;
		}
		$lang = Language::normalize( Providers::current()->default_language() );
		if ( 'none' === Providers::current()->id() ) {
			$wpml = get_option( Schema::OPT_WPML );
			$code = is_array( $wpml ) && isset( $wpml['default_language'] ) && is_string( $wpml['default_language'] ) ? Language::normalize( $wpml['default_language'] ) : '';
			$lang = '' !== $code ? $code : Language::site_language();
		}
		$this->default_lang = '' !== $lang ? $lang : 'en';
		return $this->default_lang;
	}

	public function hotels(): array {
		if ( ! isset( $this->groups['hotels'] ) ) {
			$groups = Groups::posts( Schema::HOTEL, Schema::HOTEL, $this->default_lang(), $this->has_icl() );
			$status = self::statuses( array_merge( ...array_map( static fn( Group $g ): array => $g->ids(), $groups ) ) );
			$keep   = array();
			foreach ( $groups as $group ) {
				if ( 'trash' !== ( $status[ $group->home ] ?? 'trash' ) ) {
					$keep[] = $group;
				}
			}
			$this->groups['hotels'] = $keep;
		}
		return $this->groups['hotels'];
	}

	public function courses(): array {
		$this->groups['courses'] ??= Groups::posts( Schema::COURSE, PostTypes::COURSE, $this->default_lang(), $this->has_icl() );
		return $this->groups['courses'];
	}

	public function lessons(): array {
		$this->groups['lessons'] ??= Groups::posts( Schema::LESSON, PostTypes::LESSON, $this->default_lang(), $this->has_icl() );
		return $this->groups['lessons'];
	}

	public function quizzes(): array {
		$this->groups['quizzes'] ??= Groups::posts( Schema::QUIZ, PostTypes::QUIZ, $this->default_lang(), $this->has_icl() );
		return $this->groups['quizzes'];
	}

	public function questions(): array {
		$this->groups['questions'] ??= Groups::posts( Schema::QUESTION, Schema::QUESTION, $this->default_lang(), $this->has_icl() );
		return $this->groups['questions'];
	}

	public function terms(): array {
		$this->groups['terms'] ??= Groups::terms( Taxonomies::COURSE_CATEGORY, $this->default_lang(), $this->has_icl() );
		return $this->groups['terms'];
	}

	public static function page( array $groups, string $after, int $limit ): array {
		$after = (int) $after;
		$out   = array();
		foreach ( $groups as $group ) {
			if ( $group->home > $after ) {
				$out[] = $group;
				if ( count( $out ) >= max( 1, $limit ) ) {
					break;
				}
			}
		}
		return $out;
	}

	public function orgs_of( array $hotel_posts ): array {
		$out = array();
		foreach ( $this->ledger->get_many( 'hotel', array_map( 'strval', Reader::ids( $hotel_posts ) ) ) as $key => $entry ) {
			$out[ (int) $key ] = $entry->object_id;
		}
		return $out;
	}

	public function org_ids( array $hotel_posts, bool $predict ): array {
		$out = $this->orgs_of( $hotel_posts );
		if ( $predict ) {
			$homes = $this->hotel_homes();
			foreach ( Reader::ids( $hotel_posts ) as $post ) {
				if ( ! isset( $out[ $post ] ) && isset( $homes[ $post ] ) ) {
					$out[ $post ] = $homes[ $post ];
				}
			}
		}
		return $out;
	}

	public function course_ids( array $post_ids, bool $predict ): array {
		$out = self::objects_of( ObjectType::COURSE, $post_ids );
		if ( $predict ) {
			$homes = array();
			foreach ( $this->courses() as $group ) {
				foreach ( $group->members as $id ) {
					$homes[ $id ] = $group->home;
				}
			}
			foreach ( Reader::ids( $post_ids ) as $post ) {
				if ( ! isset( $out[ $post ] ) && isset( $homes[ $post ] ) ) {
					$out[ $post ] = -$homes[ $post ];
				}
			}
		}
		return $out;
	}

	public static function objects_of( ObjectType $type, array $post_ids ): array {
		$out = array();
		foreach ( array_chunk( Reader::ids( $post_ids ), Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $type->value ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function statuses( array $post_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( Reader::ids( $post_ids ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_status FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
				$out[ (int) $row['ID'] ] = (string) $row['post_status'];
			}
		}
		return $out;
	}

	public function placeholder( int $hotel ): int {
		$this->placeholders[ $hotel ] ??= LmsRm::placeholder( $hotel );
		return $this->placeholders[ $hotel ];
	}

	public function hotel_group( int $post_id ): ?Group {
		foreach ( $this->hotels() as $group ) {
			if ( in_array( $post_id, $group->members, true ) ) {
				return $group;
			}
		}
		return null;
	}

	public function hotel_homes(): array {
		$out = array();
		foreach ( $this->hotels() as $group ) {
			foreach ( $group->members as $id ) {
				$out[ $id ] = $group->home;
			}
		}
		return $out;
	}
}
