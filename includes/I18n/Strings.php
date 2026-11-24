<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Strings {

	public const PLUGIN_STRINGS = array(
		2  => array( 'name', 'Rooster LMS: organisations', 'org' ),
		3  => array( 'name', 'Rooster LMS: locations', 'location' ),
		4  => array( 'name', 'Rooster LMS: job roles', 'job-role' ),
		5  => array( 'name', 'Rooster LMS: audiences', 'audience' ),
		6  => array( 'name', 'Rooster LMS: access templates', 'access-template' ),
		7  => array( 'title', 'Rooster LMS: live sessions', 'live-session' ),
		1  => array( 'title', 'Rooster LMS: course sections', 'section' ),
		8  => array( 'name', 'Rooster LMS: venues', 'venue' ),
		9  => array( 'title', 'Rooster LMS: lesson materials', 'material' ),
		10 => array( 'name', 'Rooster LMS: registration forms', 'registration-form' ),
		11 => array( 'title', 'Rooster LMS: e-mails to earlier learners', 'announcement' ),
		12 => array( 'subject', 'Rooster LMS: notifications', 'message' ),
		13 => array( 'title', 'Rooster LMS: invitations', 'invitation' ),
		14 => array( 'badge', 'Rooster LMS: plans', 'plan' ),
		15 => array( 'name', 'Rooster LMS: periods', 'period' ),
		16 => array( 'name', 'Rooster LMS: study programmes', 'programme' ),
		17 => array( 'name', 'Rooster LMS: stages', 'stage' ),
		18 => array( 'name', 'Rooster LMS: subjects', 'subject' ),
		19 => array( 'family_name', 'Rooster LMS: persons', 'person' ),
		20 => array( 'name', 'Rooster LMS: committees', 'committee' ),
		21 => array( 'name', 'Rooster LMS: person roles', 'person-role' ),
		22 => array( 'name', 'Rooster LMS: specialities', 'speciality' ),
		23 => array( 'title', 'Rooster LMS: person files', 'person-file' ),
		24 => array( 'label', 'Rooster LMS: person links', 'person-link' ),
		25 => array( 'name', 'Rooster LMS: committee types', 'committee-type' ),
		26 => array( 'question', 'Rooster LMS: FAQs', 'faq' ),
		27 => array( 'name', 'Rooster LMS: FAQ groups', 'faq-group' ),
		28 => array( 'about', 'Rooster LMS: course details', 'course' ),
		29 => array( 'text', 'Rooster LMS: course points', 'course-point' ),
		30 => array( 'label', 'Rooster LMS: course levels', 'level' ),
		31 => array( 'label', 'Rooster LMS: course badges', 'badge' ),
		32 => array( 'title', 'Rooster LMS: course files', 'course-file' ),
		33 => array( 'name', 'Rooster LMS: grade scales', 'grade-scale' ),
		34 => array( 'label', 'Rooster LMS: grades', 'grade' ),
		35 => array( 'name', 'Rooster LMS: skills', 'skill' ),
		36 => array( 'name', 'Rooster LMS: appointment types', 'appointment-type' ),
	);

	public const PLUGIN_FIELDS = array(
		2  => array( 'name', 'display_name', 'sender_name', 'email_footer', 'level_0_singular', 'level_0_plural', 'level_1_singular', 'level_1_plural', 'level_2_singular', 'level_2_plural', 'level_3_singular', 'level_3_plural', 'level_4_singular', 'level_4_plural', 'level_5_singular', 'level_5_plural', 'level_6_singular', 'level_6_plural', 'unit_word_singular', 'unit_word_plural', 'cohort_word_singular', 'cohort_word_plural', 'top_word_singular', 'top_word_plural', 'manager_word_singular', 'manager_word_plural', 'kind', 'signature_1_name', 'signature_1_role', 'signature_2_name', 'signature_2_role' ),
		3  => array( 'name', 'address' ),
		8  => array( 'name', 'address' ),
		11 => array( 'title', 'body' ),
		12 => array( 'subject', 'html', 'name' ),
		13 => array( 'title', 'body' ),
		19 => array( 'family_name', 'given_name', 'honorific', 'headline' ),
		20 => array( 'name', 'html' ),
		26 => array( 'question', 'answer' ),
		28 => array( 'about', 'notice', 'coming_soon', 'certificate_info', 'access_devices', 'duration_label', 'video_duration_label', 'external_button', 'subtitle' ),
		36 => array( 'name', 'description' ),
	);

	public const MIGRATED_OPTION = 'rooster_lms_strings_migrated';

	private const MAX_LENGTH = 190;

	private const TEXT_FIELDS = array(
		'email_footer' => 2000,
		'body'         => 5000,
		'description'  => 5000,
	);

	private const LONG_FIELDS = array(
		'address'  => 255,
		'subject'  => 255,
		'headline' => 255,
		'question' => 500,
		'text'     => 500,
		'subtitle' => 255,
	);

	private const HTML_FIELDS = array(
		'html'             => 20000,
		'answer'           => 20000,
		'about'            => 20000,
		'notice'           => 20000,
		'coming_soon'      => 20000,
		'certificate_info' => 20000,
		'access_devices'   => 20000,
	);

	private array $memo = array();

	public function get_many( TextObject $type, array $ids, string $field, string $lang ): array {
		$ids  = CourseRepository::ids( $ids );
		$lang = Language::normalize( $lang );
		if ( array() === $ids || '' === $lang ) {
			return array();
		}
		$prefix = $type->value . ':' . $field . ':' . $lang . ':';
		$miss   = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $prefix . $id, $this->memo ) ) {
				$miss[]                      = $id;
				$this->memo[ $prefix . $id ] = null;
			}
		}
		if ( array() !== $miss ) {
			$rows = Db::rows(

					'SELECT object_id, value FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND field = %s AND lang = %s',
					array_merge( array( Db::table( 'translations' ), $type->value ), $miss, array( $field, $lang ) )

			);
			foreach ( $rows as $row ) {
				$this->memo[ $prefix . (int) $row['object_id'] ] = (string) $row['value'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->memo[ $prefix . $id ] ) {
				$out[ $id ] = (string) $this->memo[ $prefix . $id ];
			}
		}
		return $out;
	}

	public function get_fields( TextObject $type, int $id, array $fields, string $lang ): array {
		$lang = Language::normalize( $lang );
		if ( $id <= 0 || '' === $lang || array() === $fields ) {
			return array();
		}
		$key  = static fn( string $field ): string => $type->value . ':' . $field . ':' . $lang . ':' . $id;
		$miss = array();
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $key( $field ), $this->memo ) ) {
				$miss[]                       = $field;
				$this->memo[ $key( $field ) ] = null;
			}
		}
		if ( array() !== $miss ) {
			$rows = Db::rows(

					'SELECT field, value FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s AND field IN (' . implode( ',', array_fill( 0, count( $miss ), '%s' ) ) . ')',
					array_merge( array( Db::table( 'translations' ), $type->value, $id, $lang ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->memo[ $key( (string) $row['field'] ) ] = (string) $row['value'];
			}
		}
		$out = array();
		foreach ( $fields as $field ) {
			if ( null !== $this->memo[ $key( $field ) ] ) {
				$out[ $field ] = (string) $this->memo[ $key( $field ) ];
			}
		}
		return $out;
	}

	public function all_fields( TextObject $type, int $id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT lang, field, value FROM %i WHERE object_type = %d AND object_id = %d ORDER BY lang, field', Db::table( 'translations' ), $type->value, $id ) as $row ) {
			$out[ (string) $row['lang'] ][ (string) $row['field'] ] = (string) $row['value'];
		}
		return $out;
	}

	public function all_languages( TextObject $type, int $id, string $field ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT lang, value FROM %i WHERE object_type = %d AND object_id = %d AND field = %s ORDER BY lang', Db::table( 'translations' ), $type->value, $id, $field ) as $row ) {
			$out[ (string) $row['lang'] ] = (string) $row['value'];
		}
		return $out;
	}

	public function set( TextObject $type, int $id, string $field, string $lang, string $value, Actor $actor ): void {
		$lang  = Language::normalize( $lang );
		$field = sanitize_key( $field );
		if ( $id <= 0 || '' === $lang || '' === $field || strlen( $field ) > 32 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$this->authorize( $type, $id, $actor );
		$value = isset( self::TEXT_FIELDS[ $field ] )
			? mb_substr( trim( sanitize_textarea_field( $value ) ), 0, self::TEXT_FIELDS[ $field ] )
			: mb_substr( trim( sanitize_text_field( $value ) ), 0, self::MAX_LENGTH );
		Transaction::run(
			static function () use ( $type, $id, $field, $lang, $value ): void {
			if ( '' === $value ) {
					Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d AND field = %s AND lang = %s', Db::table( 'translations' ), $type->value, $id, $field, $lang );
					return;
				}
				Db::query(

						'INSERT INTO %i (object_type, object_id, field, lang, value) VALUES (%d, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE value = VALUES(value)',
						Db::table( 'translations' ),
						$type->value,
						$id,
						$field,
						$lang,
						$value

				);
			}
		);
		$this->forget();
	}

	public function delete_objects( TextObject $type, array $ids ): void {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return;
		}
		$this->unregister( $type, $ids );
		Db::query(

				'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'translations' ), $type->value ), $ids )

		);
		$this->forget();
	}

	public function forget(): void {
		$this->memo = array();
	}

	public static function via_plugin( TextObject $type, string $field ): bool {
		return in_array( $field, self::fields_of( $type ), true ) || self::type_field( $type, $field );
	}

	public static function type_field( TextObject $type, string $field ): bool {
		if ( TextObject::ORG !== $type ) {
			return false;
		}
		if ( 1 === preg_match( '/^type_([1-9][0-9]{0,4})_(singular|plural|manager_singular|manager_plural)$/', $field, $m ) ) {
			return (int) $m[1] <= 65535;
		}
		return 1 === preg_match( '/^regf_([1-9][0-9]{0,4})_(label|help|o([1-9][0-9]{0,4}))$/', $field, $m ) && (int) $m[1] <= 65535 && ( ! isset( $m[3] ) || (int) $m[3] <= 65535 );
	}

	public static function fields_of( TextObject $type ): array {
		if ( ! isset( self::PLUGIN_STRINGS[ $type->value ] ) ) {
			return array();
		}
		return array_values( array_unique( array_merge( array( self::PLUGIN_STRINGS[ $type->value ][0] ), self::PLUGIN_FIELDS[ $type->value ] ?? array() ) ) );
	}

	public static function group( TextObject $type ): string {
		return self::PLUGIN_STRINGS[ $type->value ][1] ?? 'Rooster LMS';
	}

	public static function string_name( TextObject $type, int $id, string $field = '' ): string {
		$def = self::PLUGIN_STRINGS[ $type->value ] ?? array( 'name', '', 'object-' . $type->value );
		return $def[2] . '-' . $id . '-' . ( '' !== $field ? $field : $def[0] );
	}

	public static function string_name_sql( TextObject $type, string $id_column, string $field = '' ): string {
		$def = self::PLUGIN_STRINGS[ $type->value ] ?? array( 'name', '', 'object-' . $type->value );
		return "CONCAT('" . esc_sql( $def[2] ) . "-', " . $id_column . ", '-" . esc_sql( '' !== $field ? $field : $def[0] ) . "')";
	}

	public function register( TextObject $type, int $id, string $value, string $field = '', string $previous = '' ): void {
		$provider = Providers::current();
		$field    = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		if ( $id <= 0 || ! self::via_plugin( $type, $field ) || ! $provider->supports_strings() || '' === trim( $value ) ) {
			return;
		}
		$group = self::group( $type );
		$name  = self::string_name( $type, $id, $field );
		$keep  = array();
		if ( '' !== trim( $previous ) && $previous !== $value ) {
			foreach ( Names::other_languages() as $lang ) {
				$text = (string) ( $provider->translate_strings( $group, array( $name => $previous ), $lang )[ $name ] ?? '' );
				if ( '' !== $text ) {
					$keep[ $lang ] = $text;
				}
			}
		}
		$provider->register_string( $group, $name, $value );
		foreach ( $keep as $lang => $text ) {
			$provider->import_string_translation( $group, $name, $value, $lang, $text, true );
		}
		$this->forget_type( $type );
	}

	public function replace( TextObject $type, int $id, string $value, string $field = '' ): void {
		$provider = Providers::current();
		$field    = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		if ( $id <= 0 || ! self::via_plugin( $type, $field ) || ! $provider->supports_strings() || '' === trim( $value ) ) {
			return;
		}
		$provider->delete_string( self::group( $type ), self::string_name( $type, $id, $field ) );
		$this->register( $type, $id, $value, $field );
	}

	public function unregister_fields( TextObject $type, int $id, array $fields ): void {
		$provider = Providers::current();
		if ( $id <= 0 || ! $provider->supports_strings() ) {
			return;
		}
		foreach ( $fields as $field ) {
			if ( self::via_plugin( $type, (string) $field ) ) {
				$provider->delete_string( self::group( $type ), self::string_name( $type, $id, (string) $field ) );
			}
		}
		$this->forget_type( $type );
	}

	public static function writes_stored( string $lang ): bool {
		$lang = Names::match( $lang );
		return '' === $lang || Names::default_language() === $lang || ! Providers::current()->supports_strings() || count( Names::languages() ) < 2;
	}

	public static function edit_language( string $lang ): string {
		return self::writes_stored( $lang ) ? Names::default_language() : Names::match( $lang );
	}

	public function edit_value( TextObject $type, int $id, string $base, string $lang, string $field = '' ): string {
		if ( self::writes_stored( $lang ) ) {
			return $base;
		}
		return $this->translate_many( $type, array( $id => $base ), self::edit_language( $lang ), $field )[ $id ] ?? $base;
	}

	public function save_translation( TextObject $type, int $id, string $base, string $lang, string $text, Actor $actor, string $field = '', bool $force = false ): bool {
		$field = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		if ( $id <= 0 || self::writes_stored( $lang ) || ! self::via_plugin( $type, $field ) || '' === trim( $base ) ) {
			return false;
		}
		$this->authorize( $type, $id, $actor );
		$lang     = self::edit_language( $lang );
		$text     = self::clean( $text, $field );
		$provider = Providers::current();
		$name     = self::string_name( $type, $id, $field );
		if ( ! $force && trim( $base ) === $text && '' === ( $this->lookup( $type, array( $id => array( $field => $base ) ), $lang )[ $id ][ $field ] ?? '' ) ) {
			return false;
		}
		if ( '' === $text ) {
			$provider->delete_string_translation( self::group( $type ), $name, $base, $lang );
			$done = true;
		} else {
			$done = $provider->import_string_translation( self::group( $type ), $name, $base, $lang, $text, true );
		}
		$this->forget_type( $type );
		return $done;
	}

	public function created_in( TextObject $type, int $id, string $text, string $lang, Actor $actor, string $field = '' ): void {
		if ( '' !== trim( $text ) && ! self::writes_stored( $lang ) ) {
			$this->save_translation( $type, $id, $text, $lang, $text, $actor, $field, true );
		}
	}

	private static function clean( string $text, string $field ): string {
		if ( isset( self::HTML_FIELDS[ $field ] ) ) {
			return mb_substr( trim( wp_kses_post( $text ) ), 0, self::HTML_FIELDS[ $field ] );
		}
		if ( isset( self::TEXT_FIELDS[ $field ] ) ) {
			return mb_substr( trim( sanitize_textarea_field( $text ) ), 0, self::TEXT_FIELDS[ $field ] );
		}
		return mb_substr( trim( sanitize_text_field( $text ) ), 0, self::LONG_FIELDS[ $field ] ?? self::MAX_LENGTH );
	}

	public function translate_many( TextObject $type, array $defaults, string $lang, string $field = '' ): array {
		$field = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		$found = $this->lookup( $type, array_map( static fn( $text ): array => array( $field => (string) $text ), $defaults ), $lang );
		$out   = array();
		foreach ( $defaults as $id => $default ) {
			$text       = $found[ $id ][ $field ] ?? '';
			$out[ $id ] = '' !== $text ? $text : (string) $default;
		}
		return $out;
	}

	public function has_translations( TextObject $type, array $defaults, string $lang, string $field = '' ): array {
		$field = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		$found = $this->lookup( $type, array_map( static fn( $text ): array => array( $field => (string) $text ), $defaults ), $lang );
		$out   = array();
		foreach ( array_keys( $defaults ) as $id ) {
			$out[ $id ] = '' !== ( $found[ $id ][ $field ] ?? '' );
		}
		return $out;
	}

	public function translate_fields( TextObject $type, int $id, array $defaults, string $lang ): array {
		$found = $this->lookup( $type, array( $id => $defaults ), $lang );
		$out   = array();
		foreach ( $defaults as $field => $default ) {
			$text          = $found[ $id ][ $field ] ?? '';
			$out[ $field ] = '' !== $text ? $text : (string) $default;
		}
		return $out;
	}

	public function get_many_fields( TextObject $type, array $defaults, string $lang ): array {
		$found = $this->lookup( $type, $defaults, $lang );
		$out   = array();
		foreach ( $defaults as $id => $fields ) {
			foreach ( $fields as $field => $default ) {
				$text                 = $found[ $id ][ $field ] ?? '';
				$out[ $id ][ $field ] = '' !== $text ? $text : (string) $default;
			}
		}
		return $out;
	}

	public function prime_many( array $sets, string $lang ): void {
		$lang     = Names::match( $lang );
		$provider = Providers::current();
		if ( array() === $sets || '' === $lang || Names::default_language() === $lang || ! $provider->supports_strings() ) {
			return;
		}
		$miss = array();
		foreach ( $sets as $set ) {
			$type = $set[0] ?? null;
			if ( ! $type instanceof TextObject || ! isset( self::PLUGIN_STRINGS[ $type->value ] ) ) {
				continue;
			}
			foreach ( (array) ( $set[1] ?? array() ) as $id => $fields ) {
				foreach ( (array) $fields as $field => $default ) {
					$field = '' !== (string) $field ? (string) $field : (string) ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
					$key   = 'p:' . $type->value . ':' . $lang . ':' . $id . ':' . $field;
					if ( array_key_exists( $key, $this->memo ) ) {
						continue;
					}
					if ( '' === trim( (string) $default ) || ! self::via_plugin( $type, $field ) ) {
						$this->memo[ $key ] = '';
						continue;
					}
					$miss[ self::group( $type ) ][ self::string_name( $type, (int) $id, $field ) ] = array( $key, (string) $default );
				}
			}
		}
		if ( array() === $miss ) {
			return;
		}
		$strings = array();
		foreach ( $miss as $group => $names ) {
			$strings[ $group ] = array_map( static fn( array $m ): string => $m[1], $names );
		}
		if ( method_exists( $provider, 'translate_strings_many' ) ) {
			$found = (array) $provider->translate_strings_many( $strings, $lang );
		} else {
			$found = array();
			foreach ( $strings as $group => $names ) {
				$found[ $group ] = $provider->translate_strings( (string) $group, $names, $lang );
			}
		}
		foreach ( $miss as $group => $names ) {
			foreach ( $names as $name => $m ) {
				$this->memo[ $m[0] ] = (string) ( $found[ $group ][ $name ] ?? '' );
			}
		}
	}

	public function translations_of( TextObject $type, int $id, string $base, string $field = '' ): array {
		$out = array();
		foreach ( Names::other_languages() as $lang ) {
			$text = $this->translate_many( $type, array( $id => $base ), $lang, $field )[ $id ] ?? $base;
			if ( '' !== $text && $text !== $base ) {
				$out[ $lang ] = $text;
			}
		}
		return $out;
	}

	public function import_translation( TextObject $type, int $id, string $base, string $lang, string $text, bool $overwrite = false, string $field = '' ): bool {
		$lang     = Language::normalize( $lang );
		$field    = '' !== $field ? $field : ( self::PLUGIN_STRINGS[ $type->value ][0] ?? '' );
		$text     = self::clean( $text, $field );
		$provider = Providers::current();
		if ( $id <= 0 || '' === $lang || '' === $text || $text === $base || '' === trim( $base ) || Names::default_language() === $lang || ! self::via_plugin( $type, $field ) || ! $provider->supports_strings() ) {
			return false;
		}
		$done = $provider->import_string_translation( self::group( $type ), self::string_name( $type, $id, $field ), $base, $lang, $text, $overwrite );
		$this->forget_type( $type );
		return $done;
	}

	public function unregister( TextObject $type, array $ids ): void {
		$provider = Providers::current();
		if ( array() === self::fields_of( $type ) || ! $provider->supports_strings() ) {
			return;
		}
		foreach ( CourseRepository::ids( $ids ) as $id ) {
			foreach ( self::fields_of( $type ) as $field ) {
				$provider->delete_string( self::group( $type ), self::string_name( $type, $id, $field ) );
			}
		}
		$this->forget_type( $type );
	}

	public static function all_defaults(): array {
		$tables = array(
			TextObject::JOB_ROLE->value          => array( 'job_roles', 'name' ),
			TextObject::AUDIENCE->value          => array( 'audiences', 'name' ),
			TextObject::TEMPLATE->value          => array( 'access_templates', 'name' ),
			TextObject::SECTION->value           => array( 'sections', 'title' ),
			TextObject::MATERIAL->value          => array( 'unit_materials', 'title' ),
			TextObject::REGISTRATION_FORM->value => array( 'registration_forms', 'name' ),
		);
		$out    = array();
		foreach ( $tables as $type => $def ) {
			$out[ $type ] = array();
			foreach ( Db::rows( 'SELECT id, %i AS v FROM %i', $def[1], Db::table( $def[0] ) ) as $row ) {
				$out[ $type ][ (int) $row['id'] ] = array( $def[1] => (string) $row['v'] );
			}
		}
		foreach ( array(
			TextObject::PERSON_ROLE->value       => 'person_roles',
			TextObject::PERSON_TAG->value        => 'person_tags',
			TextObject::PERSON_GROUP_TYPE->value => 'person_group_types',
		) as $type => $table ) {
			$out[ $type ] = array();
			foreach ( Db::rows( 'SELECT id, name FROM %i', Db::table( $table ) ) as $row ) {
				$out[ $type ][ (int) $row['id'] ] = array( 'name' => (string) $row['name'] );
			}
		}
		$out[ TextObject::PERSON->value ] = array();
		foreach ( Db::rows( 'SELECT id, family_name, given_name, honorific, headline FROM %i', Db::table( 'persons' ) ) as $row ) {
			$out[ TextObject::PERSON->value ][ (int) $row['id'] ] = array(
				'family_name' => (string) $row['family_name'],
				'given_name'  => (string) $row['given_name'],
				'honorific'   => (string) $row['honorific'],
				'headline'    => (string) $row['headline'],
			);
		}
		$out[ TextObject::PERSON_GROUP->value ] = array();
		foreach ( Db::rows( 'SELECT id, name, html FROM %i', Db::table( 'person_groups' ) ) as $row ) {
			$out[ TextObject::PERSON_GROUP->value ][ (int) $row['id'] ] = array(
				'name' => (string) $row['name'],
				'html' => (string) ( $row['html'] ?? '' ),
			);
		}
		$out[ TextObject::PERSON_FILE->value ] = array();
		foreach ( Db::rows( 'SELECT id, title FROM %i', Db::table( 'person_files' ) ) as $row ) {
			$out[ TextObject::PERSON_FILE->value ][ (int) $row['id'] ] = array( 'title' => (string) $row['title'] );
		}
		$out[ TextObject::PERSON_LINK->value ] = array();
		foreach ( Db::rows( "SELECT id, label FROM %i WHERE label <> ''", Db::table( 'person_links' ) ) as $row ) {
			$out[ TextObject::PERSON_LINK->value ][ (int) $row['id'] ] = array( 'label' => (string) $row['label'] );
		}
		$out[ TextObject::LOCATION->value ] = array();
		foreach ( Db::rows( 'SELECT id, name, address FROM %i WHERE depth > 0', Db::table( 'org_units' ) ) as $row ) {
			$out[ TextObject::LOCATION->value ][ (int) $row['id'] ] = array(
				'name'    => (string) $row['name'],
				'address' => (string) $row['address'],
			);
		}
		$out[ TextObject::VENUE->value ] = array();
		foreach ( Db::rows( 'SELECT id, name, address FROM %i', Db::table( 'venues' ) ) as $row ) {
			$out[ TextObject::VENUE->value ][ (int) $row['id'] ] = array(
				'name'    => (string) $row['name'],
				'address' => (string) $row['address'],
			);
		}
		$out[ TextObject::ORG->value ] = array();
		$signatures = \RoosterLMS\Orgs\OrgSignatures::all_default_texts();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE status <> %d', Db::table( 'orgs' ), \RoosterLMS\Orgs\OrgStatus::DELETED->value ) as $row ) {
			$org                                       = \RoosterLMS\Orgs\Org::from_row( $row );
			$out[ TextObject::ORG->value ][ $org->id ] = array( 'name' => $org->name ) + \RoosterLMS\Orgs\OrgBranding::default_texts( $org ) + $org->settings->level_texts() + $org->settings->type_texts() + $org->settings->reg_texts() + $org->settings->kind_texts() + ( $signatures[ $org->id ] ?? array() );
		}
		$out[ TextObject::LIVE_SESSION->value ] = array();
		foreach ( Db::rows( 'SELECT object_id, value FROM %i WHERE object_type = %d AND field = %s AND lang = %s', Db::table( 'translations' ), TextObject::LIVE_SESSION->value, 'title', Names::default_language() ) as $row ) {
			$out[ TextObject::LIVE_SESSION->value ][ (int) $row['object_id'] ] = array( 'title' => (string) $row['value'] );
		}
		$out[ TextObject::PLAN->value ] = array();
		foreach ( Db::rows( 'SELECT id, settings FROM %i', Db::table( 'plans' ) ) as $row ) {
			$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );
			$badge    = is_array( $settings ) && is_string( $settings['badge_text'] ?? null ) ? trim( $settings['badge_text'] ) : '';
			if ( '' !== $badge ) {
				$out[ TextObject::PLAN->value ][ (int) $row['id'] ] = array( 'badge' => $badge );
			}
		}
		foreach ( array(
			TextObject::FAQ_GROUP->value    => array( 'faq_groups', 'name' ),
			TextObject::COURSE_POINT->value => array( 'course_points', 'text' ),
			TextObject::LEVEL->value        => array( 'course_levels', 'label' ),
			TextObject::BADGE->value        => array( 'course_badges', 'label' ),
			TextObject::COURSE_FILE->value  => array( 'course_files', 'title' ),
			TextObject::GRADE_SCALE->value  => array( 'grade_scales', 'name' ),
			TextObject::GRADE_BAND->value   => array( 'grade_bands', 'label' ),
			TextObject::SKILL->value        => array( 'skills', 'name' ),
		) as $type => $def ) {
			$out[ $type ] = array();
			foreach ( Db::rows( "SELECT id, %i AS v FROM %i WHERE %i <> ''", $def[1], Db::table( $def[0] ), $def[1] ) as $row ) {
				$out[ $type ][ (int) $row['id'] ] = array( $def[1] => (string) $row['v'] );
			}
		}
		$out[ TextObject::FAQ->value ] = array();
		foreach ( Db::rows( 'SELECT id, question, answer FROM %i', Db::table( 'faqs' ) ) as $row ) {
			$out[ TextObject::FAQ->value ][ (int) $row['id'] ] = array(
				'question' => (string) $row['question'],
				'answer'   => (string) $row['answer'],
			);
		}
		$out[ TextObject::COURSE->value ] = array();
		foreach ( Db::rows( "SELECT id, duration_label, video_duration_label FROM %i WHERE duration_label <> '' OR video_duration_label <> ''", Db::table( 'courses' ) ) as $row ) {
			$out[ TextObject::COURSE->value ][ (int) $row['id'] ] = array_filter(
				array(
					'duration_label'       => (string) $row['duration_label'],
					'video_duration_label' => (string) $row['video_duration_label'],
				),
				'strlen'
			);
		}
		$kinds = array(
			1 => 'about',
			2 => 'notice',
			3 => 'coming_soon',
			4 => 'certificate_info',
			5 => 'access_devices',
			6 => 'subtitle',
		);
		foreach ( Db::rows( "SELECT course_id, kind, html FROM %i WHERE html <> ''", Db::table( 'course_texts' ) ) as $row ) {
			if ( isset( $kinds[ (int) $row['kind'] ] ) ) {
				$out[ TextObject::COURSE->value ][ (int) $row['course_id'] ][ $kinds[ (int) $row['kind'] ] ] = (string) $row['html'];
			}
		}
		foreach ( Db::rows( "SELECT course_id, button_label FROM %i WHERE button_label <> ''", Db::table( 'external_courses' ) ) as $row ) {
			$out[ TextObject::COURSE->value ][ (int) $row['course_id'] ]['external_button'] = (string) $row['button_label'];
		}
		try {
			$out[ TextObject::MESSAGE->value ] = \RoosterLMS\Messages\Seeder::strings();
		} catch ( \RoosterLMS\Data\DbError $e ) {
			unset( $e );
		}
		$more = apply_filters( 'rooster_lms_translatable_texts', $out );
		return is_array( $more ) ? $more : $out;
	}

	public function register_all(): void {
		foreach ( self::all_defaults() as $type => $objects ) {
			$object = TextObject::from( $type );
			foreach ( $objects as $id => $fields ) {
				foreach ( $fields as $field => $value ) {
					$this->register( $object, $id, $value, $field );
				}
			}
		}
	}

	public function migrate_to_plugin(): array {
		$counts   = array(
			'registered' => 0,
			'imported'   => 0,
			'skipped'    => 0,
		);
		$provider = Providers::current();
		if ( ! $provider->supports_strings() ) {
			return $counts;
		}
		$default = Names::default_language();
		foreach ( self::all_defaults() as $type => $objects ) {
			$object = TextObject::from( $type );
			foreach ( $objects as $id => $fields ) {
				foreach ( $fields as $field => $value ) {
					if ( '' !== trim( $value ) ) {
						$this->register( $object, $id, $value, $field );
						++$counts['registered'];
					}
				}
			}
			$fields = self::fields_of( $object );
			$rows   = Db::rows(

					'SELECT object_id, field, lang, value FROM %i WHERE object_type = %d AND field IN (' . implode( ',', array_fill( 0, count( $fields ), '%s' ) ) . ')',
					array_merge( array( Db::table( 'translations' ), $type ), $fields )

			);
			foreach ( $rows as $row ) {
				$id    = (int) $row['object_id'];
				$field = (string) $row['field'];
				$lang  = Language::normalize( (string) $row['lang'] );
				$value = trim( (string) $row['value'] );
				$base  = trim( (string) ( $objects[ $id ][ $field ] ?? '' ) );
				if ( $lang === $default ) {
					continue;
				}
				if ( '' === $value || '' === $base || $value === $base ) {
					++$counts['skipped'];
					continue;
				}
				if ( $provider->import_string_translation( self::group( $object ), self::string_name( $object, $id, $field ), $base, $lang, $value ) ) {
					++$counts['imported'];
				} else {
					++$counts['skipped'];
				}
			}
		}
		$this->forget();
		update_option( self::MIGRATED_OPTION, $provider->id(), false );
		return $counts;
	}

	public static function maybe_migrate(): void {
		$provider = Providers::current();
		if ( ! $provider->supports_strings() || get_option( self::MIGRATED_OPTION, '' ) === $provider->id() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_transient( 'rooster_lms_strings_migrating' ) ) {
			return;
		}
		set_transient( 'rooster_lms_strings_migrating', 1, 300 );
		try {
			Services::strings()->migrate_to_plugin();
		} finally {
			delete_transient( 'rooster_lms_strings_migrating' );
		}
	}

	private function lookup( TextObject $type, array $defaults, string $lang ): array {
		$lang     = Names::match( $lang );
		$provider = Providers::current();
		if ( array() === $defaults || '' === $lang || ! isset( self::PLUGIN_STRINGS[ $type->value ] ) || Names::default_language() === $lang || ! $provider->supports_strings() ) {
			return array();
		}
		$miss = array();
		foreach ( $defaults as $id => $fields ) {
			foreach ( $fields as $field => $default ) {
				$key = 'p:' . $type->value . ':' . $lang . ':' . $id . ':' . $field;
				if ( ! array_key_exists( $key, $this->memo ) ) {
					if ( '' === trim( (string) $default ) || ! self::via_plugin( $type, (string) $field ) ) {
						$this->memo[ $key ] = '';
					} else {
						$miss[ self::string_name( $type, (int) $id, (string) $field ) ] = array( $key, (string) $default );
					}
				}
			}
		}
		if ( array() !== $miss ) {
			$found = $provider->translate_strings( self::group( $type ), array_map( static fn( array $m ): string => $m[1], $miss ), $lang );
			foreach ( $miss as $name => $m ) {
				$this->memo[ $m[0] ] = (string) ( $found[ $name ] ?? '' );
			}
		}
		$out = array();
		foreach ( $defaults as $id => $fields ) {
			foreach ( array_keys( $fields ) as $field ) {
				$out[ $id ][ $field ] = (string) ( $this->memo[ 'p:' . $type->value . ':' . $lang . ':' . $id . ':' . $field ] ?? '' );
			}
		}
		return $out;
	}

	private function forget_type( TextObject $type ): void {
		$prefix = 'p:' . $type->value . ':';
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $prefix ) ) {
				unset( $this->memo[ $key ] );
			}
		}
	}

	private function authorize( TextObject $type, int $id, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( TextObject::JOB_ROLE === $type || TextObject::AUDIENCE === $type ) {
			Authorize::site_admin( $actor );
			return;
		}
		if ( TextObject::ORG === $type ) {
			Authorize::org_write( $actor, $id );
			return;
		}
		if ( TextObject::LOCATION === $type ) {
			$unit = Services::org_unit_repo()->get( $id );
			if ( null === $unit ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			Authorize::unit_write( $actor, $unit->org_id, $unit->id );
			return;
		}
		if ( TextObject::TEMPLATE === $type ) {
			$template = Services::access_rule_repo()->template( $id );
			if ( null === $template ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( 0 === $template->org_id ) {
				Authorize::site_admin( $actor );
			} else {
				Authorize::org_write( $actor, $template->org_id );
			}
			return;
		}
		if ( TextObject::VENUE === $type || TextObject::REGISTRATION_FORM === $type ) {
			Authorize::site_admin( $actor );
			return;
		}
		if ( in_array( $type, array( TextObject::PERIOD, TextObject::PROGRAMME, TextObject::STAGE, TextObject::SUBJECT ), true ) ) {
			Authorize::site_admin( $actor );
			return;
		}
		if ( TextObject::MATERIAL === $type ) {
			$unit = Services::materials()->get( $id );
			$post = null === $unit ? 0 : (int) ( Services::unit_repo()->get_many( array( $unit->unit_id ) )[ $unit->unit_id ]->home_post_id ?? 0 );
			if ( $post <= 0 ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			Authorize::edit_post( $actor, $post );
			return;
		}
		if ( TextObject::LIVE_SESSION === $type ) {
			$session = Services::live_session_repo()->get( $id );
			if ( null === $session ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( ! Services::live_visibility()->can_edit( $session, $actor->user_id ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			return;
		}
		if ( TextObject::ANNOUNCEMENT === $type ) {
			$notice = \RoosterLMS\Account\AnnouncementRepository::get( $id );
			$target = null === $notice ? null : Services::course_repo()->get( $notice->target_course_id );
			if ( null === $target ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			Authorize::edit_post( $actor, $target->home_post_id );
			return;
		}
		if ( TextObject::PLAN === $type ) {
			\RoosterLMS\Plans\PlanService::authorize( $actor );
			return;
		}
		if ( TextObject::MESSAGE === $type ) {
			\RoosterLMS\Messages\TemplateService::authorize( $actor );
			return;
		}
		if ( in_array( $type, \RoosterLMS\Persons\PersonCaps::TEXT_OBJECTS, true ) ) {
			\RoosterLMS\Persons\PersonCaps::authorize_text( $type, $id, $actor );
			return;
		}
		$course = Services::course_repo()->get( (int) Db::value( 'SELECT course_id FROM %i WHERE id = %d', Db::table( 'sections' ), $id ) );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
	}
}
