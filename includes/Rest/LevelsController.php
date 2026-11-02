<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Builder\Conflict;
use RoosterLMS\Orgs\Builder\PendingScope;
use RoosterLMS\Orgs\Builder\Tree;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\Templates;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitType;
use RoosterLMS\Orgs\UnitTypes;

defined( 'ABSPATH' ) || exit;

final class LevelsController extends Controller {

	public const WORDS = array( 'unit_word', 'cohort_word', 'manager_word' );

	public function register_routes(): void {
		foreach ( array( '/orgs/(?P<org>\d+)/levels', '/orgs/(?P<org>\d+)/structure' ) as $path ) {
			$this->register_path( $path );
		}
	}

	private function register_path( string $path ): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			$path,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'       => $org,
						'lang'      => Args::lang(),
						'templates' => Args::choice( array( '', 'full' ), '', __( '"full": each template also carries its unit types (labels in the request language) and its sample units (sections).', 'rooster-lms' ) ),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_write' ),
					'args'                => array(
						'org'          => $org,
						'levels'       => self::levels_arg(),
						'template'     => Args::schema(
							array(
								'description' => __( 'Key of a structure template to apply (instead of levels).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 64,
								'pattern'     => '^[a-z0-9_-]*$',
								'default'     => '',
							)
						),
						'text_lang'    => array_merge(
							Args::lang(),
							array( 'description' => __( 'Language the labels are written in (empty or the default language: the stored labels; another language: their translations).', 'rooster-lms' ) )
						),
						'lang'         => Args::lang(),
						'multi_unit'   => Args::schema(
							array(
								'description' => __( 'Whether members can be placed at several units of the organisation.', 'rooster-lms' ),
								'type'        => array( 'boolean', 'null' ),
								'default'     => null,
							)
						),
						'multi_org'    => Args::schema(
							array(
								'description' => __( 'Whether members can also belong to other organisations.', 'rooster-lms' ),
								'type'        => array( 'boolean', 'null' ),
								'default'     => null,
							)
						),
						'mode'         => Args::choice( array( '', 'types', 'levels' ), '', __( 'Convert the structure: "types" (use unit types) or "levels" (back to levels; one chain of types only).', 'rooster-lms' ) ),
						'types'        => self::types_arg(),
						'unit_word'    => self::word_arg( __( 'The word of the organisation for a unit: {singular, plural} in text_lang; null clears it.', 'rooster-lms' ) ),
						'cohort_word'  => self::word_arg( __( 'The word of the organisation for a cohort: {singular, plural} in text_lang; null clears it.', 'rooster-lms' ) ),
						'manager_word' => self::word_arg( __( 'The title of the organisation\'s own managers: {singular, plural} in text_lang (e.g. Group director / Group directors); null clears it (the neutral title).', 'rooster-lms' ) ),
						'map'          => Args::schema(
							array(
								'description' => __( 'With a template, for an organisation that has units: {levels|types: {old: new type key}, units: {unit ID: new type key}}.', 'rooster-lms' ),
								'type'        => array( 'object', 'null' ),
								'default'     => null,
							)
						),
						'base_rev'     => Args::schema(
							array(
								'description' => __( 'The revision the change was made on (16 hex characters; empty: no check). A change made on an older revision is refused (409) with the current tree.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([0-9a-f]{16})?$',
								'default'     => '',
							)
						),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		$allowed = $this->can( 'rooster_lms_view_org_reports', self::int( $request, 'org' ) );
		return true === $allowed || ! self::pending_builder( $request ) ? $allowed : true;
	}

	public function can_write( \WP_REST_Request $request ) {
		$allowed = $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
		return true === $allowed || ! self::pending_builder( $request ) ? $allowed : true;
	}

	private static function pending_builder( \WP_REST_Request $request ): bool {
		$org = Services::org_repo()->get( self::int( $request, 'org' ) );
		return null !== $org && OrgStatus::PENDING === $org->status && PendingScope::applies( $org, self::user() );
	}

	private static function as_builder( int $org_id, callable $work ): mixed {
		$org = Services::org_repo()->get( $org_id );
		return null === $org || OrgStatus::PENDING !== $org->status ? $work() : PendingScope::with( $org, self::user(), $work );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn( string $lang ): \WP_REST_Response => self::as_builder(
				self::int( $request, 'org' ),
				static fn(): \WP_REST_Response => self::no_store( self::payload( self::int( $request, 'org' ), $lang, self::full( $request ) ) )
			)
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org   = self::int( $request, 'org' );
				$input = array();
				foreach ( array( 'levels', 'types', 'map' ) as $key ) {
					if ( null !== $request->get_param( $key ) ) {
						$input[ $key ] = $request->get_param( $key );
					}
				}
				foreach ( array( 'template', 'mode', 'text_lang' ) as $key ) {
					if ( '' !== self::str( $request, $key ) ) {
						$input[ $key ] = self::str( $request, $key );
					}
				}
				foreach ( array( 'multi_unit', 'multi_org' ) as $key ) {
					if ( $request->has_param( $key ) && null !== $request->get_param( $key ) ) {
						$input[ $key ] = (bool) $request->get_param( $key );
					}
				}
				foreach ( self::WORDS as $key ) {
					if ( UnitsController::sent( $request, $key ) ) {
						$input[ $key ] = $request->get_param( $key );
					}
				}
				if ( '' !== self::str( $request, 'base_rev' ) ) {
					$input['base_rev'] = self::str( $request, 'base_rev' );
				}
				try {
					return self::as_builder(
						$org,
						static function () use ( $org, $input, $lang ): \WP_REST_Response {
							$saved = self::save_structure( $org, $input, (string) ( $input['text_lang'] ?? '' ), self::org_actor() );
							return self::no_store( self::payload( $org, $lang ) + $saved );
						}
					);
				} catch ( Conflict $e ) {
					return new \WP_Error( $e->error_code, $e->message(), $e->data() );
				}
			}
		);
	}

	public static function save_structure( int $org_id, array $input, string $lang, Actor $actor ): array {
		$base_rev = (string) ( $input['base_rev'] ?? '' );
		unset( $input['base_rev'] );
		if ( array_key_exists( 'manager_word', $input ) && ApparentRoot::unit_in( $org_id ) > 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'apparent_root' ) );
		}
		$given = array_values(
			array_filter(
				array( 'levels', 'template', 'types', 'mode' ),
				static fn( string $key ): bool => isset( $input[ $key ] ) && '' !== $input[ $key ]
			)
		);
		if ( ApparentRoot::unit_in( $org_id ) > 0 && ApparentRoot::hides() && ( in_array( $given[0] ?? '', array( 'template', 'mode' ), true ) || array() !== array_intersect( array( 'multi_unit', 'multi_org' ), array_keys( $input ) ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'apparent_root' ) );
		}
		if ( 'template' === ( $given[0] ?? '' ) && ! self::may_apply( $org_id, (string) $input['template'], $actor ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		$words = array_values( array_intersect( self::WORDS, array_keys( $input ) ) );
		$flags = array_values( array_intersect( array( 'multi_unit', 'multi_org' ), array_keys( $input ) ) );
		$texts = '' !== (string) ( $input['text_lang'] ?? '' );
		if ( count( $given ) > 1
			|| ( isset( $input['map'] ) && 'template' !== ( $given[0] ?? '' ) )
			|| ( $texts && ! in_array( $given[0] ?? '', array( 'levels', 'types' ), true ) && array() === $words )
			|| ( array() === $given && array() === $words && array() === $flags ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'levels' ) );
		}
		foreach ( $words as $name ) {
			$word = $input[ $name ];
			if ( null !== $word && ( null === Level::clean_label( is_array( $word ) ? ( $word['singular'] ?? null ) : null ) || null === Level::clean_label( is_array( $word ) ? ( $word['plural'] ?? null ) : null ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'word' ) );
			}
		}
		$write = static function () use ( $org_id, $input, $given, $words, $flags, $lang, $actor, $base_rev ): array {
			$skipped = array();
			$fields  = array();
			if ( '' !== $base_rev ) {
				$org = Services::orgs()->for_update( $org_id );
				if ( Tree::rev( Tree::rows( $org_id, true ), $org->settings, Tree::looks( $org ), Tree::fingerprint( $org_id, true, \RoosterLMS\Orgs\InForce::day_in( $org->timezone ) ) ) !== $base_rev ) {
					$conflict = new Conflict( Conflict::STRUCTURE, 0, array( 'rev' => $base_rev ), Tree::whole( $org, $actor, $lang, true ) );
					throw $conflict;
				}
			}
			switch ( $given[0] ?? '' ) {
				case 'template':
					$map = is_array( $input['map'] ?? null ) ? $input['map'] : null;
					if ( null === $map && 2 !== ( Templates::all()[ (string) $input['template'] ]['version'] ?? 1 ) ) {
						Levels::apply( $org_id, (string) $input['template'], $actor );
					} else {
						$applied = Templates::apply( $org_id, (string) $input['template'], $actor, $map );
						$skipped = $applied['presets_skipped'];
						$fields = array(
							'fields_skipped'  => $applied['fields_skipped'] ?? array(),
							'fields_adjusted' => $applied['fields_adjusted'] ?? array(),
						);
					}
					break;
				case 'levels':
					self::save( $org_id, is_array( $input['levels'] ) ? $input['levels'] : array(), $lang, $actor );
					break;
				case 'types':
					self::save_types( $org_id, is_array( $input['types'] ) ? $input['types'] : array(), $lang, $actor );
					break;
				case 'mode':
					if ( 'types' === $input['mode'] ) {
						Services::orgs()->convert_to_types( $org_id, $actor );
					} elseif ( 'levels' === $input['mode'] ) {
						Services::orgs()->convert_to_levels( $org_id, $actor );
					} else {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'levels' ) );
					}
					break;
			}
			if ( array() !== $words ) {
				self::save_words( $org_id, array_intersect_key( $input, array_flip( $words ) ), $lang, $actor );
			}
			if ( array() !== $flags ) {
				Services::orgs()->update_settings( $org_id, array_intersect_key( $input, array_flip( $flags ) ), $actor );
			}
			return array(
				'presets_skipped' => $skipped,
				'fields'          => $fields,
			);
		};
		$out = (array) Services::orgs()->tree_write( $org_id, $write );
		Levels::forget();
		Services::strings()->forget();
		return array( 'presets_skipped' => (array) ( $out['presets_skipped'] ?? array() ) ) + (array) ( $out['fields'] ?? array() );
	}

	private static function save_types( int $org_id, array $raw, string $lang, Actor $actor ): void {
		$org  = Services::orgs()->for_update( $org_id );
		$next = max( 1, $org->settings->types_next );
		foreach ( $org->settings->type_mode() ? $org->settings->types() : array() as $type ) {
			$next = max( $next, $type->id + 1 );
		}
		$by_key = array();
		$list   = array();
		foreach ( array_values( $raw ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
			}
			if ( (int) ( $entry['id'] ?? 0 ) <= 0 ) {
				$entry['id'] = $next++;
			}
			if ( is_string( $entry['key'] ?? null ) ) {
				$by_key[ $entry['key'] ] = (int) $entry['id'];
			}
			$list[] = $entry;
		}
		foreach ( $list as $i => $entry ) {
			$children = array();
			foreach ( (array) ( $entry['children'] ?? array() ) as $child ) {
				$children[] = is_numeric( $child ) ? (int) $child : ( $by_key[ (string) $child ] ?? -1 );
			}
			$list[ $i ]['children'] = $children;
			$list[ $i ]['top']      = ! empty( $entry['top'] );
		}
		$list   = UnitTypes::with_keys( $list, $org->settings, Strings::writes_stored( $lang ) );
		$parsed = UnitTypes::parse_list( $list );
		if ( null === $parsed ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		$rows = array_map( static fn( UnitType $t ): array => $t->to_array(), $parsed );
		if ( Strings::writes_stored( $lang ) ) {
			Services::orgs()->update_settings( $org_id, array( 'types' => $rows ), $actor );
			return;
		}
		$typed  = array();
		$titles = array();
		foreach ( $rows as $i => $row ) {
			$had   = $org->settings->type_mode() ? $org->settings->type( (int) $row['id'] ) : null;
			$title = '' !== (string) ( $row['manager_singular'] ?? '' );
			if ( null !== $had ) {
				$typed[ $row['id'] ]    = array( $row['singular'], $row['plural'] );
				$rows[ $i ]['singular'] = $had->singular;
				$rows[ $i ]['plural']   = $had->plural;
				if ( $had->has_manager_title() ) {
					if ( $title ) {
						$titles[ $row['id'] ] = array( (string) $row['manager_singular'], (string) $row['manager_plural'] );
					}
					$rows[ $i ]['manager_singular'] = $had->manager_singular;
					$rows[ $i ]['manager_plural']   = $had->manager_plural;
				} elseif ( $title ) {
					$titles[ $row['id'] ] = null;
				}
			} else {
				$typed[ $row['id'] ] = null;
				if ( $title ) {
					$titles[ $row['id'] ] = null;
				}
			}
		}
		$saved   = Services::orgs()->update_settings( $org_id, array( 'types' => $rows ), $actor );
		$strings = Services::strings();
		foreach ( $saved->settings->types() as $type ) {
			if ( ! array_key_exists( $type->id, $typed ) ) {
				continue;
			}
			foreach ( array(
				'singular' => $type->singular,
				'plural'   => $type->plural,
			) as $form => $text ) {
				$field = 'type_' . $type->id . '_' . $form;
				if ( null === $typed[ $type->id ] ) {
					$strings->created_in( TextObject::ORG, $org_id, $text, $lang, $actor, $field );
					continue;
				}
				$given = 'singular' === $form ? $typed[ $type->id ][0] : $typed[ $type->id ][1];
				if ( $given !== $strings->edit_value( TextObject::ORG, $org_id, $text, $lang, $field ) ) {
					$strings->save_translation( TextObject::ORG, $org_id, $text, $lang, $given, $actor, $field );
				}
			}
			if ( ! array_key_exists( $type->id, $titles ) || ! $type->has_manager_title() ) {
				continue;
			}
			foreach ( array(
				'singular' => $type->manager_singular,
				'plural'   => $type->manager_plural,
			) as $form => $text ) {
				$field = 'type_' . $type->id . '_manager_' . $form;
				if ( null === $titles[ $type->id ] ) {
					$strings->created_in( TextObject::ORG, $org_id, $text, $lang, $actor, $field );
					continue;
				}
				$given = 'singular' === $form ? $titles[ $type->id ][0] : $titles[ $type->id ][1];
				if ( $given !== $strings->edit_value( TextObject::ORG, $org_id, $text, $lang, $field ) ) {
					$strings->save_translation( TextObject::ORG, $org_id, $text, $lang, $given, $actor, $field );
				}
			}
		}
	}

	public static function save_words( int $org_id, array $words, string $lang, Actor $actor ): void {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$patch = array();
		$typed = array();
		foreach ( $words as $name => $word ) {
			if ( null === $word ) {
				$patch[ $name ] = null;
				continue;
			}
			$singular = Level::clean_label( is_array( $word ) ? ( $word['singular'] ?? null ) : null );
			$plural   = Level::clean_label( is_array( $word ) ? ( $word['plural'] ?? null ) : null );
			if ( null === $singular || null === $plural ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'word' ) );
			}
			$had = match ( $name ) {
				'cohort_word' => $org->settings->cohort_word,
				'manager_word' => $org->settings->manager_word,
				default => $org->settings->unit_word,
			};
			if ( Strings::writes_stored( $lang ) || null === $had ) {
				$patch[ $name ] = array(
					'singular' => $singular,
					'plural'   => $plural,
				);
			}
			if ( ! Strings::writes_stored( $lang ) ) {
				$typed[ $name ] = array(
					'singular' => $singular,
					'plural'   => $plural,
					'new'      => null === $had,
				);
			}
		}
		$saved   = array() === $patch ? $org : Services::orgs()->update_settings( $org_id, $patch, $actor );
		$strings = Services::strings();
		foreach ( $typed as $name => $word ) {
			foreach ( array( 'singular', 'plural' ) as $form ) {
				$field = $name . '_' . $form;
				$base  = match ( $name ) {
					'cohort_word' => $saved->settings->cohort_word( 'plural' === $form ),
					'manager_word' => $saved->settings->manager_word( 'plural' === $form ),
					default => $saved->settings->unit_word( 'plural' === $form ),
				};
				if ( null === $base ) {
					continue;
				}
				if ( $word['new'] ) {
					$strings->created_in( TextObject::ORG, $org_id, $base, $lang, $actor, $field );
				} elseif ( $word[ $form ] !== $strings->edit_value( TextObject::ORG, $org_id, $base, $lang, $field ) ) {
					$strings->save_translation( TextObject::ORG, $org_id, $base, $lang, $word[ $form ], $actor, $field );
				}
			}
		}
	}

	public static function save( int $org_id, array $raw, string $lang, Actor $actor ): bool {
		$given = Levels::normalize( $raw );
		if ( null === $given ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'levels' ) );
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$before = $org->settings->to_json();
		if ( Strings::writes_stored( $lang ) ) {
			return Services::orgs()->update_settings( $org_id, array( 'levels' => $given ), $actor )->settings->to_json() !== $before;
		}
		$current = array();
		foreach ( $org->settings->levels() as $level ) {
			$current[ $level->depth ] = $level;
		}
		$typed = array();
		foreach ( (array) Level::parse_list( $raw ) as $level ) {
			$typed[ $level->depth ] = array( $level->label_singular, $level->label_plural );
		}
		$out   = array();
		$keep  = array();
		$fresh = array();
		$seed  = array();
		foreach ( $given as $level ) {
			$depth = $level->depth;
			$had   = $current[ $depth ] ?? null;
			$words = $typed[ $depth ] ?? array( $level->label_singular, $level->label_plural );
			$row   = $level->to_array();
			if ( null === $had ) {
				if ( ! $level->default_labels ) {
					$fresh[ $depth ] = $words;
				}
				$out[] = $row;
				continue;
			}
			if ( $had->default_labels && $level->default_labels ) {
				$out[] = $row;
				continue;
			}
			if ( $had->default_labels ) {
				$plugin          = Levels::default_labels_in( Names::default_language() )[ $depth ] ?? array( $had->label_singular, $had->label_plural );
				$row['singular'] = $plugin[0];
				$row['plural']   = $plugin[1];
				$seed[ $depth ]  = true;
			} else {
				$row['singular'] = $had->label_singular;
				$row['plural']   = $had->label_plural;
			}
			$row['default_labels'] = false;
			$keep[ $depth ]        = $words;
			$out[]                 = $row;
		}
		$saved   = Services::orgs()->update_settings( $org_id, array( 'levels' => $out ), $actor );
		$changed = $saved->settings->to_json() !== $before;
		$strings = Services::strings();
		foreach ( $keep as $depth => $labels ) {
			$level = $saved->settings->level( $depth );
			if ( null === $level || $level->default_labels ) {
				continue;
			}
			foreach ( array(
				'singular' => $level->label_singular,
				'plural'   => $level->label_plural,
			) as $form => $text ) {
				$field = 'level_' . $depth . '_' . $form;
				$typed = 'singular' === $form ? $labels[0] : $labels[1];
				if ( isset( $seed[ $depth ] ) ) {
					foreach ( Names::other_languages() as $other ) {
						if ( Names::match( $other ) !== Names::match( $lang ) ) {
							$words = Levels::default_labels_in( $other )[ $depth ] ?? null;
							if ( null !== $words ) {
								$strings->import_translation( TextObject::ORG, $org_id, $text, $other, 'singular' === $form ? $words[0] : $words[1], false, $field );
							}
						}
					}
				}
				if ( isset( $seed[ $depth ] ) || $typed !== $strings->edit_value( TextObject::ORG, $org_id, $text, $lang, $field ) ) {
					$changed = $strings->save_translation( TextObject::ORG, $org_id, $text, $lang, $typed, $actor, $field, isset( $seed[ $depth ] ) ) || $changed;
				}
			}
		}
		foreach ( $fresh as $depth => $labels ) {
			foreach ( array( 'singular', 'plural' ) as $i => $form ) {
				$strings->created_in( TextObject::ORG, $org_id, $labels[ $i ], $lang, $actor, 'level_' . $depth . '_' . $form );
			}
			$changed = true;
		}
		return $changed;
	}

	public static function payload( int $org_id, string $lang, bool $full = false ): array {
		$rows    = Tree::rows( $org_id );
		$deepest = 0;
		foreach ( $rows as $unit ) {
			if ( OrgUnit::ACTIVE === $unit['state'] ) {
				$deepest = max( $deepest, $unit['depth'] );
			}
		}
		$org       = Services::org_repo()->get( $org_id );
		$allowed   = self::template_keys( $org, Actor::manager( get_current_user_id() ) );
		$templates = array();
		foreach ( Levels::templates() as $key => $template ) {
			if ( null !== $allowed && ! isset( $allowed[ $key ] ) ) {
				continue;
			}
			$templates[] = array(
				'key'      => $key,
				'label'    => $template['label'],
				'levels'   => $template['levels'],
				'defaults' => $template['defaults'],
				'version'  => (int) ( $template['version'] ?? 1 ),
				'kind'     => (string) ( $template['kind'] ?? 'library' ),
				'path'     => (string) ( $template['path'] ?? '' ),
			) + ( $full ? self::gallery( (string) $key, $template, $lang ) : array() );
		}
		$settings = $org?->settings ?? new \RoosterLMS\Orgs\OrgSettings();
		$actor = Actor::manager( get_current_user_id() );
		return array(
			'levels'           => UnitLabels::level_rows( $org_id, $lang ),
			'defaults'         => UnitLabels::defaults( $org_id ),
			'max_depth'        => UnitLabels::depth_count( $org_id ),
			'deepest'          => $deepest,
			'templates'        => $templates,
			'multi_unit'       => $settings->multi_unit,
			'multi_org'        => $settings->multi_org,
			'multi_org_switch' => array(
				'on'  => Services::orgs()->may_switch_multi_org( $org_id, $actor, true ),
				'off' => Services::orgs()->may_switch_multi_org( $org_id, $actor, false ),
			),
			'mode'             => $settings->type_mode() ? 'types' : 'levels',
			'types'            => UnitLabels::type_rows( $org_id, $lang ),
			'types_next'       => $settings->types_next,
			'unit_word'        => self::word_out( $org_id, 'unit_word', $lang ),
			'cohort_word'      => self::word_out( $org_id, 'cohort_word', $lang ),
			'manager_word'     => self::word_out( $org_id, 'manager_word', $lang ),
			'template'         => $settings->template,
			'rev'              => null === $org ? '' : Tree::rev( $rows, $settings, Tree::looks( $org ), Tree::fingerprint( $org_id, false, \RoosterLMS\Orgs\InForce::day_in( $org->timezone ) ) ),
		);
	}

	private static function full( \WP_REST_Request $request ): bool {
		return 'full' === self::str( $request, 'templates' );
	}

	public static function template_keys( ?\RoosterLMS\Orgs\Org $org, Actor $actor ): ?array {
		if ( $actor->is_trusted() || $actor->is_site_admin() || ( $actor->user_id > 0 && \RoosterLMS\Orgs\OrgScope::for_user( $actor->user_id )->is_site_wide() ) ) {
			return null;
		}
		$out = array();
		foreach ( Templates::all() as $key => $template ) {
			if ( in_array( $template['kind'], array( 'builtin', 'library' ), true ) || ! empty( $template['offered'] ) ) {
				$out[ (string) $key ] = true;
			}
		}
		if ( null !== $org && '' !== $org->settings->template ) {
			$out[ $org->settings->template ] = true;
		}
		return $out;
	}

	private static function may_apply( int $org_id, string $key, Actor $actor ): bool {
		$allowed = self::template_keys( Services::org_repo()->get( $org_id ), $actor );
		return null === $allowed || isset( $allowed[ $key ] );
	}

	private static function gallery( string $key, array $template, string $lang ): array {
		$body  = Templates::get( $key );
		$text  = static fn( $texts, string $fallback = '' ): string => Templates::text( $texts, $lang, $fallback );
		$types = array();
		if ( is_array( $body ) && 2 === (int) ( $body['version'] ?? 1 ) ) {
			foreach ( (array) ( $body['types'] ?? array() ) as $type ) {
				if ( ! is_array( $type ) || ! is_string( $type['key'] ?? null ) ) {
					continue;
				}
				$types[] = array(
					'key'      => $type['key'],
					'singular' => $text( $type['singular'] ?? null, $type['key'] ),
					'plural'   => $text( $type['plural'] ?? null, $type['key'] ),
					'icon'     => is_string( $type['icon'] ?? null ) ? $type['icon'] : '',
					'flags'    => (int) ( $type['flags'] ?? Level::ALL ),
					'top'      => ! empty( $type['top'] ),
					'children' => array_values( array_map( 'strval', (array) ( $type['children'] ?? array() ) ) ),
					'manager'  => is_array( $type['manager'] ?? null ) ? array(
						'singular' => $text( $type['manager']['singular'] ?? null ),
						'plural'   => $text( $type['manager']['plural'] ?? null ),
					) : null,
				);
			}
			$walk     = static function ( $sections ) use ( &$walk, $text ): array {
				$out = array();
				foreach ( is_array( $sections ) ? $sections : array() as $section ) {
					if ( ! is_array( $section ) ) {
						continue;
					}
					$one = array(
						'type' => (string) ( $section['type'] ?? '' ),
						'name' => $text( $section['name'] ?? null ),
					);
					if ( ! empty( $section['children'] ) ) {
						$one['children'] = $walk( $section['children'] );
					}
					$out[] = $one;
				}
				return $out;
			};
			$sections = $walk( $body['sections'] ?? array() );
		} else {
			$levels = (array) ( $template['levels'] ?? array() );
			foreach ( $levels as $level ) {
				$depth = (int) ( $level['depth'] ?? 0 );
				if ( $depth < 1 ) {
					continue;
				}
				$types[] = array(
					'key'      => 'level_' . $depth,
					'singular' => (string) ( $level['singular'] ?? '' ),
					'plural'   => (string) ( $level['plural'] ?? '' ),
					'icon'     => (string) ( $level['icon'] ?? '' ),
					'flags'    => (int) ( $level['flags'] ?? Level::ALL ),
					'top'      => 1 === $depth,
					'children' => $depth < count( $levels ) - 1 ? array( 'level_' . ( $depth + 1 ) ) : array(),
				);
			}
			$sections = array();
		}
		return array(
			'description' => is_array( $body ) ? $text( $body['description'] ?? null ) : '',
			'types'       => $types,
			'sections'    => $sections,
			'ui_template' => is_array( $body ) && is_string( $body['ui_template'] ?? null ) ? $body['ui_template'] : '',
			'customised'  => is_array( $body ) && ! empty( $body['customised'] ),
		);
	}

	private static function word_out( int $org_id, string $name, string $lang ): ?array {
		$singular = UnitTypes::word( $org_id, $name, false, $lang );
		return null === $singular ? null : array(
			'singular' => $singular,
			'plural'   => (string) UnitTypes::word( $org_id, $name, true, $lang ),
		);
	}

	private static function types_arg(): array {
		return array(
			'description'       => __( 'The unit types: [{id, key, singular, plural, icon, flags, children, top, manager_singular, manager_plural}] (an entry without an ID is new; children name type IDs or keys; an empty or absent key follows the singular name).', 'rooster-lms' ),
			'type'              => array( 'array', 'null' ),
			'maxItems'          => UnitType::MAX_TYPES,
			'items'             => array(
				'type'       => 'object',
				'properties' => array(
					'id'               => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => UnitType::MAX_ID,
					),
					'key'              => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'singular'         => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'plural'           => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'icon'             => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'flags'            => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => Level::ALL,
					),
					'children'         => array(
						'type'     => 'array',
						'maxItems' => UnitType::MAX_TYPES,
						'items'    => array( 'type' => array( 'integer', 'string' ) ),
					),
					'top'              => array( 'type' => 'boolean' ),
					'manager_singular' => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'manager_plural'   => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
				),
				'required'   => array( 'singular', 'plural' ),
			),
			'default'           => null,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);
	}

	private static function word_arg( string $description ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => array( 'object', 'null' ),
				'properties'  => array(
					'singular' => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'plural'   => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
				),
				'default'     => null,
			)
		);
	}

	private static function levels_arg(): array {
		return array(
			'description'       => __( 'The levels: [{depth, singular, plural, icon, flags}], contiguous from depth 0 (the organisation).', 'rooster-lms' ),
			'type'              => array( 'array', 'null' ),
			'maxItems'          => \RoosterLMS\Orgs\OrgUnitService::MAX_DEPTH + 1,
			'items'             => array(
				'type'       => 'object',
				'properties' => array(
					'depth'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => \RoosterLMS\Orgs\OrgUnitService::MAX_DEPTH,
					),
					'singular' => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'plural'   => array(
						'type'      => 'string',
						'maxLength' => Level::MAX_LABEL,
					),
					'icon'     => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'flags'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => Level::ALL,
					),
				),
				'required'   => array( 'depth', 'singular', 'plural' ),
			),
			'default'           => null,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);
	}
}
