<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Orgs\Registration\FieldSet;

defined( 'ABSPATH' ) || exit;

final class OrgSettings {

	public const REGF_SCHEMA = 32;

	private const FOOTER_MAX = 2000;

	public function __construct(
		public readonly ?array $legacy_required = null,
		public readonly string $display_name = '',
		public readonly string $email_footer = '',
		public readonly string $sender_name = '',
		public readonly ?bool $catalogue_listing = null,
		public readonly bool $instructor_reports = false,
		public readonly ?array $levels = null,
		public readonly bool $unit_catalogues = false,
		public readonly bool $multi_unit = false,
		public readonly bool $multi_org = false,
		public readonly ?array $types = null,
		public readonly int $types_next = 0,
		public readonly ?array $unit_word = null,
		public readonly ?array $cohort_word = null,
		public readonly string $template = '',
		public readonly string $template_source = '',
		public readonly string $ui_template = '',
		public readonly bool $unit_looks = false,
		public readonly ?array $manager_word = null,
		public readonly int $parent_unit = 0,
		public readonly bool $notify_above_root = false,
		public readonly ?array $portal_tabs = null,
		public readonly ?array $source_categories = null,
		public readonly ?array $registration = null,
		public readonly int $types_epoch = 0,
		public readonly string $kind = '',
		public readonly ?array $top_word = null,
		public readonly ?array $lesson_buttons = null
	) {}

	public function top_word( bool $plural = false ): ?string {
		return null === $this->top_word ? null : (string) $this->top_word[ $plural ? 'plural' : 'singular' ];
	}

	public const SOURCE_CATEGORIES_MAX = 50;

	public const LOOK_KEY = '/^[a-z0-9-]{1,64}$/';

	private ?array $types_memo = null;

	public function types(): array {
		if ( null !== $this->types_memo ) {
			return $this->types_memo;
		}
		$out = array();
		if ( $this->type_mode() ) {
			foreach ( (array) $this->types as $raw ) {
				$type = UnitType::from_array( $raw );
				if ( null !== $type ) {
					$out[] = $type;
				}
			}
		} else {
			$max = $this->max_depth();
			foreach ( $this->levels() as $level ) {
				if ( $level->depth >= 1 ) {
					$out[] = UnitType::from_level( $level, $max );
				}
			}
		}
		$this->types_memo = $out;
		return $out;
	}

	public function type( int $id ): ?UnitType {
		foreach ( $this->types() as $type ) {
			if ( $type->id === $id ) {
				return $type;
			}
		}
		return null;
	}

	public function type_mode(): bool {
		return null !== $this->types;
	}

	public function type_texts(): array {
		$out = array();
		if ( $this->type_mode() ) {
			foreach ( $this->types() as $type ) {
				$out[ 'type_' . $type->id . '_singular' ] = $type->singular;
				$out[ 'type_' . $type->id . '_plural' ]   = $type->plural;
			}
		}
		if ( $this->type_mode() ) {
			foreach ( $this->types() as $type ) {
				if ( $type->has_manager_title() ) {
					$out[ 'type_' . $type->id . '_manager_singular' ] = $type->manager_singular;
					$out[ 'type_' . $type->id . '_manager_plural' ]   = $type->manager_plural;
				}
			}
		}
		foreach ( array(
			'unit_word'    => $this->unit_word,
			'cohort_word'  => $this->cohort_word,
			'manager_word' => $this->manager_word,
			'top_word'     => $this->top_word,
		) as $name => $word ) {
			if ( null !== $word ) {
				$out[ $name . '_singular' ] = (string) $word['singular'];
				$out[ $name . '_plural' ]   = (string) $word['plural'];
			}
		}
		return $out;
	}

	public function kind_texts(): array {
		return '' === $this->kind ? array() : array( OrgKind::FIELD => $this->kind );
	}

	public function unit_word( bool $plural = false ): ?string {
		return null === $this->unit_word ? null : (string) $this->unit_word[ $plural ? 'plural' : 'singular' ];
	}

	public function manager_word( bool $plural = false ): ?string {
		return null === $this->manager_word ? null : (string) $this->manager_word[ $plural ? 'plural' : 'singular' ];
	}

	public function cohort_word( bool $plural = false ): ?string {
		return null === $this->cohort_word ? null : (string) $this->cohort_word[ $plural ? 'plural' : 'singular' ];
	}

	public function levels(): array {
		if ( $this->type_mode() ) {
			return array( Level::defaults()[0] );
		}
		return null === $this->levels ? Level::defaults() : array_values( $this->levels );
	}

	public function level( int $depth ): ?Level {
		return $this->levels()[ $depth ] ?? null;
	}

	public function max_depth(): int {
		if ( $this->type_mode() ) {
			return self::chain_depth( $this->types() );
		}
		return count( $this->levels() ) - 1;
	}

	public function default_levels(): bool {
		return null === $this->levels && ! $this->type_mode();
	}

	private static function chain_depth( array $types ): int {
		$by_id = array();
		$level = array();
		foreach ( $types as $type ) {
			$by_id[ $type->id ] = $type;
			if ( $type->top ) {
				$level[ $type->id ] = true;
			}
		}
		$best = 0;
		for ( $depth = 1; $depth <= OrgUnitService::MAX_DEPTH && array() !== $level; $depth++ ) {
			$best = $depth;
			$next = array();
			foreach ( array_keys( $level ) as $id ) {
				foreach ( $by_id[ $id ]->children as $child ) {
					if ( isset( $by_id[ $child ] ) ) {
						$next[ $child ] = true;
					}
				}
			}
			$level = $next;
		}
		return $best;
	}

	public function level_texts(): array {
		$out = array();
		foreach ( null === $this->levels ? array() : $this->levels as $level ) {
			if ( $level->default_labels ) {
				continue;
			}
			$out[ 'level_' . $level->depth . '_singular' ] = $level->label_singular;
			$out[ 'level_' . $level->depth . '_plural' ]   = $level->label_plural;
		}
		return $out;
	}

	public function default_labels_at( int $depth ): bool {
		return $this->level( $depth )?->default_labels ?? false;
	}

	public static function from_json( ?string $json ): self {
		$data = null === $json || '' === $json ? null : json_decode( $json, true );
		return is_array( $data ) ? self::from_array( $data, new self() ) : new self();
	}

	public function to_json(): string {
		return (string) wp_json_encode( $this->to_array() );
	}

	public function to_array(): array {
		$out = array();
		if ( null !== $this->legacy_required && ! self::regf_ready() ) {
			$out['required_fields'] = array_values( $this->legacy_required );
		}
		$out += array(
			'display_name'       => $this->display_name,
			'email_footer'       => $this->email_footer,
			'sender_name'        => $this->sender_name,
			'catalogue_listing'  => $this->catalogue_listing,
			'instructor_reports' => $this->instructor_reports,
			'levels'             => null === $this->levels ? null : array_map( static fn( Level $l ): array => $l->to_array(), array_values( $this->levels ) ),
			'unit_catalogues'    => $this->unit_catalogues,
		);
		$hc11 = array(
			'multi_unit'        => $this->multi_unit ? true : null,
			'multi_org'         => $this->multi_org ? true : null,
			'types'             => $this->types,
			'types_next'        => $this->types_next > 0 ? $this->types_next : null,
			'unit_word'         => $this->unit_word,
			'cohort_word'       => $this->cohort_word,
			'template'          => '' !== $this->template ? $this->template : null,
			'template_source'   => '' !== $this->template_source ? $this->template_source : null,
			'ui_template'       => '' !== $this->ui_template ? $this->ui_template : null,
			'unit_looks'        => $this->unit_looks ? true : null,
			'manager_word'      => $this->manager_word,
			'parent_unit'       => $this->parent_unit > 0 ? $this->parent_unit : null,
			'notify_above_root' => $this->notify_above_root ? true : null,
			'portal_tabs'       => $this->portal_tabs,
			'source_categories' => $this->source_categories,
			'registration'      => $this->registration_to_store(),
			'types_epoch'       => $this->types_epoch > 0 ? $this->types_epoch : null,
			'kind'              => '' !== $this->kind ? $this->kind : null,
			'top_word'          => $this->top_word,
			'lesson_buttons'    => $this->lesson_buttons,
		);
		foreach ( $hc11 as $key => $value ) {
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	public function with( array $patch ): self {
		return self::from_array( $patch, $this );
	}

	private function registration_to_store(): ?array {
		if ( null !== $this->registration ) {
			return $this->registration;
		}
		if ( null === $this->legacy_required || ! self::regf_ready() || FieldSet::legacy_is_default( $this->legacy_required ) ) {
			return null;
		}
		$set = FieldSet::from_legacy( $this->legacy_required, $this );
		return $set->with( $set->entries, 1 )->to_array();
	}

	public static function regf_ready(): bool {
		return \RoosterLMS\Core\Migrator::installed_version() >= self::REGF_SCHEMA;
	}

	public function registration_set(): FieldSet {
		return FieldSet::for_settings( $this );
	}

	public function reg_texts(): array {
		return null === $this->registration ? array() : FieldSet::for_settings( $this )->texts();
	}

	private static function from_array( array $data, OrgSettings $base ): self {
		$required     = $base->legacy_required;
		$registration = $base->registration;
		if ( array_key_exists( 'required_fields', $data ) && is_array( $data['required_fields'] ) ) {
			$required = array();
			foreach ( $data['required_fields'] as $field ) {
				$field = 'specialty' === $field ? 'job_role' : $field;
				if ( is_string( $field ) && in_array( $field, FieldSet::LEGACY, true ) && ! in_array( $field, $required, true ) ) {
					$required[] = $field;
				}
			}
			$required     = array_values( array_intersect( FieldSet::LEGACY, $required ) );
			$registration = array_key_exists( 'registration', $data ) ? $registration : null;
		}
		if ( array_key_exists( 'registration', $data ) ) {
			$registration = self::registration_of( $data['registration'] );
		}
		$types_epoch = $base->types_epoch;
		if ( array_key_exists( 'types_epoch', $data ) && is_numeric( $data['types_epoch'] ) ) {
			$types_epoch = max( 0, (int) $data['types_epoch'] );
		}
		$listing = $base->catalogue_listing;
		if ( array_key_exists( 'catalogue_listing', $data ) ) {
			$listing = null === $data['catalogue_listing'] ? null : filter_var( $data['catalogue_listing'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		$reports = $base->instructor_reports;
		if ( array_key_exists( 'instructor_reports', $data ) ) {
			$reports = true === filter_var( $data['instructor_reports'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		$levels = $base->levels;
		if ( array_key_exists( 'levels', $data ) ) {
			$levels = null === $data['levels'] ? null : ( Level::parse_list( $data['levels'] ) ?? $base->levels );
			if ( null !== $levels && Level::are_defaults( $levels ) ) {
				$levels = null;
			}
		}
		$unit_catalogues = $base->unit_catalogues;
		if ( array_key_exists( 'unit_catalogues', $data ) ) {
			$unit_catalogues = true === filter_var( $data['unit_catalogues'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		$flag  = static fn( string $key, bool $before ): bool => array_key_exists( $key, $data ) ? true === filter_var( $data[ $key ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) : $before;
		$types = $base->types;
		if ( array_key_exists( 'types', $data ) ) {
			$types = null === $data['types'] ? null : ( self::loose_types( $data['types'] ) ?? $base->types );
		}
		$types_next = $base->types_next;
		if ( array_key_exists( 'types_next', $data ) && is_numeric( $data['types_next'] ) ) {
			$types_next = max( 0, min( UnitType::MAX_ID + 1, (int) $data['types_next'] ) );
		}
		if ( null !== $types ) {
			$levels = null;
			$parsed = UnitTypes::parse_list( $types );
			if ( null !== $parsed ) {
				$types = array_map( static fn( UnitType $t ): array => $t->to_array(), $parsed );
				foreach ( $parsed as $type ) {
					$types_next = max( $types_next, min( UnitType::MAX_ID + 1, $type->id + 1 ) );
				}
			}
		}
		$template = $base->template;
		if ( array_key_exists( 'template', $data ) ) {
			$template = is_string( $data['template'] ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/', $data['template'] ) ? $data['template'] : '';
		}
		$source = array_key_exists( 'template', $data ) ? '' : $base->template_source;
		if ( array_key_exists( 'template_source', $data ) ) {
			$source = is_string( $data['template_source'] ) && 1 === preg_match( '/^[a-z0-9_:-]{1,64}$/', $data['template_source'] ) ? $data['template_source'] : '';
		}
		$source = '' === $template ? '' : $source;
		$kind = array_key_exists( 'kind', $data ) ? OrgKind::clean( $data['kind'] ) : $base->kind;
		if ( '' === $kind && array_key_exists( 'kind_if_empty', $data ) ) {
			$kind = OrgKind::clean( $data['kind_if_empty'] );
		}
		$ui_template = $base->ui_template;
		if ( array_key_exists( 'ui_template', $data ) ) {
			$ui_template = is_string( $data['ui_template'] ) && 1 === preg_match( self::LOOK_KEY, $data['ui_template'] ) ? $data['ui_template'] : '';
		}
		return new self(
			$required,
			array_key_exists( 'display_name', $data ) ? self::line( $data['display_name'], 190 ) : $base->display_name,
			array_key_exists( 'email_footer', $data ) ? self::text( $data['email_footer'] ) : $base->email_footer,
			array_key_exists( 'sender_name', $data ) ? self::line( $data['sender_name'], 100 ) : $base->sender_name,
			$listing,
			$reports,
			$levels,
			$unit_catalogues,
			$flag( 'multi_unit', $base->multi_unit ),
			$flag( 'multi_org', $base->multi_org ),
			$types,
			$types_next,
			array_key_exists( 'unit_word', $data ) ? self::word( $data['unit_word'] ) : $base->unit_word,
			array_key_exists( 'cohort_word', $data ) ? self::word( $data['cohort_word'] ) : $base->cohort_word,
			$template,
			$source,
			$ui_template,
			$flag( 'unit_looks', $base->unit_looks ),
			array_key_exists( 'manager_word', $data ) ? self::manager_word_of( $data['manager_word'] ) : $base->manager_word,
			array_key_exists( 'parent_unit', $data ) && is_numeric( $data['parent_unit'] ) ? max( 0, (int) $data['parent_unit'] ) : $base->parent_unit,
			$flag( 'notify_above_root', $base->notify_above_root ),
			array_key_exists( 'portal_tabs', $data ) ? \RoosterLMS\Blocks\PortalTabs::clean_map( $data['portal_tabs'] ) : $base->portal_tabs,
			array_key_exists( 'source_categories', $data ) ? self::source_categories_of( $data['source_categories'] ) : $base->source_categories,
			$registration,
			$types_epoch,
			$kind,
			array_key_exists( 'top_word', $data ) ? self::word( $data['top_word'] ) : $base->top_word,
			array_key_exists( 'lesson_buttons', $data ) ? \RoosterLMS\Learn\LessonButtons::clean_map( $data['lesson_buttons'] ) : $base->lesson_buttons
		);
	}

	private static function registration_of( $raw ): ?array {
		if ( ! is_array( $raw ) || ! is_array( $raw['fields'] ?? null ) || ! array_is_list( $raw['fields'] ) || count( $raw['fields'] ) > 70 ) {
			return null;
		}
		foreach ( $raw['fields'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				return null;
			}
		}
		return $raw;
	}

	public static function source_categories_of( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( is_numeric( $entry ) ) {
				$entry = array( 'id' => $entry );
			}
			if ( ! is_array( $entry ) || ! is_numeric( $entry['id'] ?? null ) ) {
				continue;
			}
			$id = (int) $entry['id'];
			if ( $id <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'      => $id,
				'subtree' => array_key_exists( 'subtree', $entry ) ? true === filter_var( $entry['subtree'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) : true,
			);
			if ( count( $out ) >= self::SOURCE_CATEGORIES_MAX ) {
				break;
			}
		}
		return array() === $out ? null : $out;
	}

	private static function loose_types( $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > UnitType::MAX_TYPES ) {
			return null;
		}
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				return null;
			}
		}
		return $raw;
	}

	private static function word( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$singular = Level::clean_label( $raw['singular'] ?? null );
		$plural   = Level::clean_label( $raw['plural'] ?? null );
		if ( null === $singular || null === $plural ) {
			return null;
		}
		return array(
			'singular' => $singular,
			'plural'   => $plural,
		);
	}

	private static function manager_word_of( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$pair = UnitTypes::manager_pair( $raw['singular'] ?? null, $raw['plural'] ?? null );
		return null === $pair || '' === $pair[0] ? null : array(
			'singular' => $pair[0],
			'plural'   => $pair[1],
		);
	}

	private static function line( $value, int $max ): string {
		return is_scalar( $value ) ? mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, $max ) : '';
	}

	private static function text( $value ): string {
		return is_scalar( $value ) ? mb_substr( trim( sanitize_textarea_field( (string) $value ) ), 0, self::FOOTER_MAX ) : '';
	}
}
