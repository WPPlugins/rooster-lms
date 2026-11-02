<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class Levels {

	private static array $labels = array();

	public static function labels( int $org_id, string $lang = '', bool $current_locale = false ): array {
		$key = $org_id . ':' . $lang . ( $current_locale ? ':shown' : '' );
		if ( isset( self::$labels[ $key ] ) ) {
			return self::$labels[ $key ];
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return array();
		}
		$out    = array();
		$texts  = $org->settings->level_texts();
		$found  = '' === $lang || array() === $texts ? $texts : Services::strings()->translate_fields( TextObject::ORG, $org_id, $texts, $lang );
		$plugin = null;
		foreach ( $org->settings->levels() as $level ) {
			if ( $level->default_labels ) {
				$plugin             ??= '' === $lang || $current_locale ? self::default_labels() : self::default_labels_in( $lang );
				$out[ $level->depth ] = $plugin[ $level->depth ] ?? array( $level->label_singular, $level->label_plural );
				continue;
			}
			$out[ $level->depth ] = array(
				(string) ( $found[ 'level_' . $level->depth . '_singular' ] ?? $level->label_singular ),
				(string) ( $found[ 'level_' . $level->depth . '_plural' ] ?? $level->label_plural ),
			);
		}
		self::$labels[ $key ] = $out;
		return $out;
	}

	public static function default_labels(): array {
		return array(
			0 => array( __( 'Organisation', 'rooster-lms' ), __( 'Organisations', 'rooster-lms' ) ),
			1 => array( __( 'Location', 'rooster-lms' ), __( 'Locations', 'rooster-lms' ) ),
		);
	}

	public static function default_labels_in( string $lang ): array {
		$lang = Language::normalize( $lang );
		if ( '' === $lang || Providers::current()->locale( $lang ) === determine_locale() ) {
			return self::default_labels();
		}
		return Switcher::with( $lang, static fn(): array => self::default_labels() );
	}

	public static function normalize( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$sets = null;
		$text = array();
		foreach ( $raw as $i => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['depth'] ) || ! is_numeric( $item['depth'] ) || ! array_key_exists( 'default_labels', $item ) ) {
				continue;
			}
			$marked = filter_var( $item['default_labels'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			$given  = array( (string) ( $item['singular'] ?? ( $item['label_singular'] ?? '' ) ), (string) ( $item['plural'] ?? ( $item['label_plural'] ?? '' ) ) );
			if ( false === $marked ) {
				$text[ (int) $item['depth'] ] = true;
			} elseif ( true === $marked && '' !== trim( $given[0] . $given[1] ) && ! self::default_words( (int) $item['depth'], $given, $sets ) ) {
				unset( $raw[ $i ]['default_labels'] );
				$text[ (int) $item['depth'] ] = true;
			}
		}
		$levels = Level::parse_list( $raw );
		if ( null === $levels ) {
			return null;
		}
		foreach ( $levels as $i => $level ) {
			if ( ! $level->default_labels && ! isset( $text[ $level->depth ] ) && self::default_words( $level->depth, array( $level->label_singular, $level->label_plural ), $sets ) ) {
				$levels[ $i ] = $level->with_default_labels();
			}
		}
		return $levels;
	}

	private static function default_words( int $depth, array $words, ?array &$sets ): bool {
		if ( ! isset( Level::DEFAULT_WORDS[ $depth ] ) ) {
			return false;
		}
		if ( null === $sets ) {
			$sets = array( Level::DEFAULT_WORDS, self::default_labels() );
			foreach ( Names::languages() as $lang ) {
				$sets[] = self::default_labels_in( $lang );
			}
		}
		foreach ( $sets as $set ) {
			if ( isset( $set[ $depth ] ) && self::same_words( $set[ $depth ], $words ) ) {
				return true;
			}
		}
		return false;
	}

	private static function same_words( array $a, array $b ): bool {
		return mb_strtolower( trim( (string) $a[0] ) ) === mb_strtolower( trim( (string) $b[0] ) ) && mb_strtolower( trim( (string) $a[1] ) ) === mb_strtolower( trim( (string) $b[1] ) );
	}

	public static function templates(): array {
		$out = array();
		$all = Templates::all();
		foreach ( self::v1_templates() as $key => $template ) {
			$out[ $key ] = $template + array(
				'version' => 1,
				'kind'    => $all[ $key ]['kind'] ?? 'library',
			);
		}
		$labels = self::default_labels_in( Names::default_language() );
		foreach ( Templates::v2() as $key => $payload ) {
			$chain  = Templates::chain( $payload );
			$levels = array();
			if ( null !== $chain ) {
				$levels[] = array(
					'depth'          => 0,
					'singular'       => $labels[0][0],
					'plural'         => $labels[0][1],
					'icon'           => '',
					'flags'          => Level::ALL,
					'default_labels' => true,
				);
				foreach ( $chain as $i => $level ) {
					$levels[] = array( 'depth' => $i + 1 ) + $level;
				}
			}
			$out[ $key ] = array(
				'label'    => $all[ $key ]['label'] ?? $key,
				'levels'   => $levels,
				'defaults' => false,
				'version'  => 2,
				'kind'     => $all[ $key ]['kind'] ?? 'library',
				'path'     => null === $chain ? '' : implode( ' › ', array_column( $chain, 'singular' ) ),
			);
		}
		return Templates::ordered( Collate::sort( $out, static fn( array $t ): string => (string) ( $t['label'] ?? '' ), Names::display_language() ) );
	}

	public static function v1_templates(): array {
		$labels   = self::default_labels_in( Names::default_language() );
		$org      = array(
			'depth'          => 0,
			'singular'       => $labels[0][0],
			'plural'         => $labels[0][1],
			'icon'           => '',
			'flags'          => Level::ALL,
			'default_labels' => true,
		);
		$location = array(
			'depth'          => 1,
			'singular'       => $labels[1][0],
			'plural'         => $labels[1][1],
			'icon'           => '',
			'flags'          => Level::DEFAULT_FLAGS[1],
			'default_labels' => true,
		);
		$builtin  = array(
			'flat'         => array(
				'label'    => __( 'The organisation only (no units)', 'rooster-lms' ),
				'levels'   => array( $org ),
				'defaults' => false,
			),
			'org_location' => array(
				'label'    => __( 'Organisation and locations', 'rooster-lms' ),
				'levels'   => array( $org, $location ),
				'defaults' => true,
			),
		);
		$filtered = apply_filters( 'rooster_lms_hierarchy_templates', $builtin );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $builtin as $key => $template ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) || ! is_array( $template ) ) {
				continue;
			}
			$levels = Level::parse_list( $template['levels'] ?? null );
			if ( null === $levels ) {
				continue;
			}
			$rows = array();
			foreach ( $levels as $level ) {
				$row = $level->to_array();
				if ( $level->default_labels && isset( $labels[ $level->depth ] ) ) {
					$row['singular'] = $labels[ $level->depth ][0];
					$row['plural']   = $labels[ $level->depth ][1];
				} else {
					$i18n = self::i18n_of( $template['levels'], $level->depth );
					if ( array() !== $i18n ) {
						$row['i18n'] = $i18n;
					}
				}
				$rows[] = $row;
			}
			$out[ $key ] = array(
				'label'    => is_string( $template['label'] ?? null ) && '' !== trim( $template['label'] ) ? sanitize_text_field( $template['label'] ) : $key,
				'levels'   => $rows,
				'defaults' => true === ( $template['defaults'] ?? false ),
			);
		}
		return $out;
	}

	public static function apply( int $org_id, string $template, Actor $actor ): Org {
		if ( 2 === ( Templates::all()[ $template ]['version'] ?? 1 ) ) {
			return Templates::apply( $org_id, $template, $actor, null )['org'];
		}
		return self::apply_v1( $org_id, $template, $actor );
	}

	public static function apply_v1( int $org_id, string $template, Actor $actor ): Org {
		$templates = self::v1_templates();
		if ( ! isset( $templates[ $template ] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		$chosen = $templates[ $template ];
		$patch  = array( 'levels' => $chosen['defaults'] ? null : $chosen['levels'] );
		$kind = OrgKind::of_template( $template )['text'];
		if ( '' !== $kind ) {
			$patch['kind_if_empty'] = $kind;
		}
		$org = Services::orgs()->update_settings( $org_id, $patch, $actor, false );
		if ( ! $chosen['defaults'] ) {
			$rows = $chosen['levels'];
			Transaction::after_commit(
				static function () use ( $org_id, $rows ): void {
					self::write_i18n( $org_id, $rows );
				}
			);
		}
		return $org;
	}

	private static function write_i18n( int $org_id, array $rows ): void {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return;
		}
		$others  = Names::other_languages();
		$strings = Services::strings();
		foreach ( $rows as $row ) {
			$level = $org->settings->level( (int) ( $row['depth'] ?? -1 ) );
			if ( null === $level || $level->default_labels || ! is_array( $row['i18n'] ?? null ) ) {
				continue;
			}
			foreach ( $row['i18n'] as $code => $texts ) {
				$lang = Names::match( (string) $code );
				if ( '' === $lang || ! in_array( $lang, $others, true ) || ! is_array( $texts ) ) {
					continue;
				}
				foreach ( array(
					'singular' => $level->label_singular,
					'plural'   => $level->label_plural,
				) as $form => $base ) {
					$text = Level::clean_label( $texts[ $form ] ?? null );
					if ( null !== $text ) {
						$strings->import_translation( TextObject::ORG, $org_id, $base, $lang, $text, true, 'level_' . $level->depth . '_' . $form );
					}
				}
			}
		}
		self::forget();
	}

	private static function i18n_of( $raw, int $depth ): array {
		$others = Names::other_languages();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['depth'] ) || ! is_numeric( $item['depth'] ) || (int) $item['depth'] !== $depth ) {
				continue;
			}
			$out = array();
			foreach ( is_array( $item['i18n'] ?? null ) ? $item['i18n'] : array() as $code => $texts ) {
				$lang = Names::match( (string) $code );
				if ( '' === $lang || ! in_array( $lang, $others, true ) || ! is_array( $texts ) ) {
					continue;
				}
				$clean = array();
				foreach ( array( 'singular', 'plural' ) as $form ) {
					$text = Level::clean_label( $texts[ $form ] ?? null );
					if ( null !== $text ) {
						$clean[ $form ] = $text;
					}
				}
				if ( array() !== $clean ) {
					$out[ $lang ] = $clean;
				}
			}
			return $out;
		}
		return array();
	}

	public static function assert_levels_fit( int $org_id, OrgSettings $old, OrgSettings $next ): void {
		if ( $old->type_mode() || $next->type_mode() ) {
			return;
		}
		$depths = $old->max_depth() >= 1 && $next->max_depth() >= 1 ? range( 1, min( $old->max_depth(), $next->max_depth() ) ) : array();
		self::assert_fits( $org_id, $next, $depths, 0, 0, $old );
	}

	public static function assert_move_fits( int $org_id, OrgSettings $settings, int $unit_id, int $depth, int $below, int $shift ): void {
		if ( 0 !== $shift && ! $settings->type_mode() ) {
			self::assert_fits( $org_id, $settings, range( $depth, $depth + max( 0, $below ) ), $unit_id, $shift, null );
		}
	}

	private static function assert_fits( int $org_id, OrgSettings $settings, array $depths, int $unit_id, int $shift, ?OrgSettings $old ): void {
		$flags = array(
			'members'  => Level::ALLOWS_MEMBERS,
			'wallet'   => Level::ALLOWS_WALLET,
			'managers' => Level::ALLOWS_MANAGERS,
		);
		foreach ( $flags as $name => $flag ) {
			$check = array();
			foreach ( $depths as $depth ) {
				if ( $depth <= 0 || ( $settings->level( $depth + $shift )?->allows( $flag ) ?? false ) ) {
					continue;
				}
				if ( null !== $old && ! ( $old->level( $depth )?->allows( $flag ) ?? false ) ) {
					continue;
				}
				$check[] = $depth;
			}
			if ( array() === $check ) {
				continue;
			}
			$found = self::held( $org_id, $name, $check, $unit_id, $settings->multi_unit );
			foreach ( $check as $depth ) {
				if ( ( $found[ $depth ] ?? 0 ) > 0 ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'level_flags',
							'depth'  => $depth + $shift,
							'flag'   => $name,
							'count'  => $found[ $depth ],
						)
					);
				}
			}
		}
	}

	private static function held( int $org_id, string $what, array $depths, int $unit_id, bool $extras = false ): array {
		global $wpdb;
		$subtree = $unit_id > 0 ? SqlPart::of( ' AND u.id IN (SELECT rlp.descendant_id FROM %i rlp WHERE rlp.ancestor_id = %d)', Db::table( 'org_unit_paths' ), $unit_id ) : SqlPart::of( '' );
		$units   = Db::table( 'org_units' );
		if ( 'members' === $what ) {
			$sql = SqlPart::of( 'SELECT u.depth AS d, COUNT(*) AS n FROM %i m JOIN %i u ON u.id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND u.state = %d AND u.depth IN (' . implode( ',', array_fill( 0, count( $depths ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $units, $org_id, OrgUnit::ACTIVE ), $depths ) );
		} elseif ( 'wallet' === $what ) {
			$sql = SqlPart::of( 'SELECT u.depth AS d, COUNT(*) AS n FROM %i u WHERE u.org_id = %d AND u.state = %d AND u.seat_limit IS NOT NULL AND u.depth IN (' . implode( ',', array_fill( 0, count( $depths ), '%d' ) ) . ')', array_merge( array( $units, $org_id, OrgUnit::ACTIVE ), $depths ) );
		} else {
			$sql = SqlPart::of( 'SELECT u.depth AS d, ra.starts_on, ra.ends_on, COUNT(*) AS n FROM %i ra JOIN %i u ON u.id = ra.unit_id WHERE ra.org_id = %d AND ra.open_slot = 1 AND u.state = %d AND u.depth IN (' . implode( ',', array_fill( 0, count( $depths ), '%d' ) ) . ')', array_merge( array( Db::table( 'role_assignments' ), $units, $org_id, OrgUnit::ACTIVE ), $depths ) );
			return self::not_ended( Db::rows( $sql->add( $subtree )->add( ' GROUP BY u.depth, ra.starts_on, ra.ends_on' ) ), 'd', InForce::day( $org_id ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( $subtree )->add( ' GROUP BY u.depth' ) ) as $row ) {
			$out[ (int) $row['d'] ] = (int) $row['n'];
		}
		if ( 'members' === $what && $extras ) {
			foreach ( Services::placement_repo()->held_by_level( $org_id, $depths, $unit_id ) as $d => $n ) {
				$out[ $d ] = ( $out[ $d ] ?? 0 ) + $n;
			}
		}
		return $out;
	}

	public static function held_types( int $org_id, string $what, array $type_ids, int $unit_id = 0, bool $extras = false ): array {
		$type_ids = array_values( array_filter( array_map( 'intval', $type_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $type_ids ) {
			return array();
		}
		global $wpdb;
		$subtree = $unit_id > 0 ? SqlPart::of( ' AND u.id IN (SELECT rlp.descendant_id FROM %i rlp WHERE rlp.ancestor_id = %d)', Db::table( 'org_unit_paths' ), $unit_id ) : SqlPart::of( '' );
		$units   = Db::table( 'org_units' );
		if ( 'members' === $what ) {
			$sql = SqlPart::of( 'SELECT u.type_id AS t, COUNT(*) AS n FROM %i m JOIN %i u ON u.id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND u.state = %d AND u.depth > 0 AND u.type_id IN (' . implode( ',', array_fill( 0, count( $type_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $units, $org_id, OrgUnit::ACTIVE ), $type_ids ) );
		} elseif ( 'wallet' === $what ) {
			$sql = SqlPart::of( 'SELECT u.type_id AS t, COUNT(*) AS n FROM %i u WHERE u.org_id = %d AND u.state = %d AND u.depth > 0 AND u.seat_limit IS NOT NULL AND u.type_id IN (' . implode( ',', array_fill( 0, count( $type_ids ), '%d' ) ) . ')', array_merge( array( $units, $org_id, OrgUnit::ACTIVE ), $type_ids ) );
		} else {
			$sql = SqlPart::of( 'SELECT u.type_id AS t, ra.starts_on, ra.ends_on, COUNT(*) AS n FROM %i ra JOIN %i u ON u.id = ra.unit_id WHERE ra.org_id = %d AND ra.open_slot = 1 AND u.state = %d AND u.depth > 0 AND u.type_id IN (' . implode( ',', array_fill( 0, count( $type_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'role_assignments' ), $units, $org_id, OrgUnit::ACTIVE ), $type_ids ) );
			return self::not_ended( Db::rows( $sql->add( $subtree )->add( ' GROUP BY u.type_id, ra.starts_on, ra.ends_on LOCK IN SHARE MODE' ) ), 't', InForce::day( $org_id ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( $subtree )->add( ' GROUP BY u.type_id LOCK IN SHARE MODE' ) ) as $row ) {
			$out[ (int) $row['t'] ] = (int) $row['n'];
		}
		if ( 'members' === $what && $extras ) {
			foreach ( Services::placement_repo()->held_by_type( $org_id, $type_ids, $unit_id ) as $t => $n ) {
				$out[ $t ] = ( $out[ $t ] ?? 0 ) + $n;
			}
		}
		return $out;
	}

	public static function not_ended( array $rows, string $key, string $day ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$starts = isset( $row['starts_on'] ) ? (string) $row['starts_on'] : null;
			$ends   = isset( $row['ends_on'] ) ? (string) $row['ends_on'] : null;
			if ( InForce::ENDED !== InForce::state( $starts, $ends, $day ) ) {
				$out[ (int) $row[ $key ] ] = ( $out[ (int) $row[ $key ] ] ?? 0 ) + (int) $row['n'];
			}
		}
		return $out;
	}

	public static function forget(): void {
		self::$labels = array();
		UnitTypes::forget();
	}
}
