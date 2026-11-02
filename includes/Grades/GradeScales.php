<?php

namespace RoosterLMS\Grades;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class GradeScales {

	public const MAX_BANDS = 30;

	public const NAME_MAX = 190;

	public const LABEL_MAX = 60;

	private ?array $all = null;

	private array $courses = array();

	private array $units = array();

	private array $labels = array();

	public function all( bool $archived = false ): array {
		if ( null === $this->all ) {
			$this->all = array();
			if ( self::in_use() ) {
				$bands = array();
				foreach ( Db::rows( 'SELECT id, scale_id, min_percent, label, points, position FROM %i ORDER BY scale_id, min_percent, position, id', Db::table( 'grade_bands' ) ) as $row ) {
					$bands[ (int) $row['scale_id'] ][] = array(
						'id'          => (int) $row['id'],
						'min_percent' => (float) $row['min_percent'],
						'label'       => (string) $row['label'],
						'points'      => null === $row['points'] ? null : (float) $row['points'],
						'position'    => (int) $row['position'],
					);
				}
				foreach ( Db::rows( 'SELECT id, name, state, is_default FROM %i ORDER BY id', Db::table( 'grade_scales' ) ) as $row ) {
					$id               = (int) $row['id'];
					$this->all[ $id ] = new GradeScale( $id, (string) $row['name'], (int) $row['state'], 1 === (int) $row['is_default'], $bands[ $id ] ?? array() );
				}
			}
		}
		return $archived ? $this->all : array_filter( $this->all, static fn( GradeScale $s ): bool => 1 === $s->state );
	}

	public function get( int $id ): ?GradeScale {
		return $id > 0 ? ( $this->all( true )[ $id ] ?? null ) : null;
	}

	public function default_scale(): ?GradeScale {
		foreach ( $this->all() as $scale ) {
			if ( $scale->is_default ) {
				return $scale;
			}
		}
		return null;
	}

	public static function in_use(): bool {
		return true === Settings::get( 'grade_scales_in_use' );
	}

	public function create( string $name, array $bands, bool $is_default, Actor $actor ): GradeScale {
		self::authorize( $actor );
		$name  = self::clean_name( $name );
		$bands = self::clean_bands( $bands );
		if ( ! self::in_use() ) {
			Settings::update( array( 'grade_scales_in_use' => true ) );
		}
		$id = (int) Transaction::run(
			function () use ( $name, $bands, $is_default ): int {
			$now = Transaction::now();
				if ( $is_default ) {
					Db::query( 'UPDATE %i SET is_default = 0 WHERE is_default = 1', Db::table( 'grade_scales' ) );
				}
				Db::query( 'INSERT INTO %i (name, state, is_default, created_at, updated_at) VALUES (%s, 1, %d, %s, %s)', Db::table( 'grade_scales' ), $name, $is_default ? 1 : 0, $now, $now );
				$id = Db::insert_id();
				$this->write_bands( $id, $bands );
				return $id;
			}
		);
		Services::strings()->register( TextObject::GRADE_SCALE, $id, $name );
		$this->register_bands( $id );
		return $this->must( $id );
	}

	public function update( int $id, ?string $name, ?array $bands, ?bool $is_default, ?bool $archived, Actor $actor ): GradeScale {
		self::authorize( $actor );
		$old   = $this->must( $id );
		$name  = null === $name ? null : self::clean_name( $name );
		$bands = null === $bands ? null : self::clean_bands( $bands );
		Transaction::run(
			function () use ( $id, $name, $bands, $is_default, $archived, $old ): void {
			$now = Transaction::now();
				Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grade_scales' ), $id );
				if ( true === $is_default ) {
					Db::query( 'UPDATE %i SET is_default = 0 WHERE is_default = 1 AND id <> %d', Db::table( 'grade_scales' ), $id );
				}
				Db::query(

						'UPDATE %i SET name = %s, is_default = %d, state = %d, updated_at = %s WHERE id = %d',
						Db::table( 'grade_scales' ),
						$name ?? $old->name,
						( $is_default ?? $old->is_default ) ? 1 : 0,
						null === $archived ? $old->state : ( $archived ? 3 : 1 ),
						$now,
						$id

				);
				if ( null !== $bands ) {
					$gone = array_map( static fn( array $b ): int => $b['id'], $old->bands );
					Db::query( 'DELETE FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id );
					if ( array() !== $gone ) {
						Services::strings()->delete_objects( TextObject::GRADE_BAND, $gone );
					}
					$this->write_bands( $id, $bands );
				}
			}
		);
		if ( null !== $name && $name !== $old->name ) {
			Services::strings()->register( TextObject::GRADE_SCALE, $id, $name, '', $old->name );
		}
		if ( null !== $bands ) {
			$this->register_bands( $id );
		}
		$this->all = null;
		return $this->must( $id );
	}

	public function delete( int $id, Actor $actor ): void {
		self::authorize( $actor );
		$scale = $this->must( $id );
		Transaction::run(
			static function () use ( $id, $scale ): void {
				global $wpdb;
				Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grade_scales' ), $id );
				$courses = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE grade_scale_id = %d', Db::table( 'courses' ), $id );
				$quizzes = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_type = 2 AND (settings LIKE %s OR settings LIKE %s)', Db::table( 'units' ), '%' . $wpdb->esc_like( '"grade_scale_id":' . $id . ',' ) . '%', '%' . $wpdb->esc_like( '"grade_scale_id":' . $id . '}' ) . '%' );
				Uses::refuse(
					$scale->name,
					Uses::of(
						'grade_scale',
						$id,
						array(
							/* translators: %s: number of courses. */
							Uses::line( sprintf( _n( 'used by %s course', 'used by %s courses', $courses, 'rooster-lms' ), number_format_i18n( $courses ) ), $courses ),
							/* translators: %s: number of quizzes. */
							Uses::line( sprintf( _n( 'used by %s quiz', 'used by %s quizzes', $quizzes, 'rooster-lms' ), number_format_i18n( $quizzes ) ), $quizzes ),
						)
					)
				);
				$bands = array_map( static fn( array $b ): int => $b['id'], $scale->bands );
				Db::query( 'DELETE FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'grade_scales' ), $id );
				Services::strings()->delete_objects( TextObject::GRADE_SCALE, array( $id ) );
				if ( array() !== $bands ) {
					Services::strings()->delete_objects( TextObject::GRADE_BAND, $bands );
				}
				Uses::deleted( 'grade_scale', $id );
			}
		);
		$this->all = null;
	}

	public function course_scale_id( int $course_id ): int {
		if ( ! isset( $this->courses[ $course_id ] ) ) {
			$this->prime_courses( array( $course_id ) );
		}
		return $this->courses[ $course_id ] ?? 0;
	}

	public function prime_courses( array $course_ids ): void {
		$miss = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ), array_keys( $this->courses ) ) );
		if ( array() === $miss ) {
			return;
		}
		foreach ( $miss as $id ) {
			$this->courses[ $id ] = 0;
		}
		foreach ( Db::rows( 'SELECT id, grade_scale_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'courses' ) ), $miss ) ) as $row ) {
			$this->courses[ (int) $row['id'] ] = (int) ( $row['grade_scale_id'] ?? 0 );
		}
	}

	public function prime( array $unit_ids, array $course_ids ): void {
		if ( ! self::in_use() || array() === $this->all() ) {
			return;
		}
		$this->prime_courses( $course_ids );
		$miss = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $unit_ids ) ) ), array_keys( $this->units ) ) );
		if ( array() === $miss ) {
			return;
		}
		foreach ( $miss as $id ) {
			$this->units[ $id ] = 0;
		}
		foreach ( Db::rows( 'SELECT id, settings FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'units' ) ), $miss ) ) as $row ) {
			$json                            = is_string( $row['settings'] ) ? json_decode( $row['settings'], true ) : null;
			$this->units[ (int) $row['id'] ] = is_array( $json ) ? max( 0, (int) ( $json['grade_scale_id'] ?? 0 ) ) : 0;
		}
	}

	public function set_course_scale( int $course_id, ?int $scale_id, Actor $actor ): void {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$scale_id = null !== $scale_id && $scale_id > 0 ? $scale_id : null;
		if ( null !== $scale_id && null === $this->get( $scale_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'grade_scale' ) );
		}
		global $wpdb;
		Db::query(
			null === $scale_id
				? SqlPart::of( 'UPDATE %i SET grade_scale_id = NULL WHERE id = %d', Db::table( 'courses' ), $course_id )
				: SqlPart::of( 'UPDATE %i SET grade_scale_id = %d WHERE id = %d', Db::table( 'courses' ), $scale_id, $course_id )
		);
		$this->courses[ $course_id ] = (int) $scale_id;
	}

	public function scale_for( int $unit_id, int $course_id ): ?GradeScale {
		if ( ! self::in_use() || array() === $this->all() ) {
			return null;
		}
		if ( isset( $this->units[ $unit_id ] ) ) {
			$own = $this->units[ $unit_id ] > 0 ? $this->units[ $unit_id ] : null;
		} else {
			$own = $unit_id > 0 ? Services::quizzes()->settings( $unit_id )->grade_scale_id : null;
		}
		$id  = $own ?? ( $course_id > 0 ? $this->course_scale_id( $course_id ) : 0 );
		$hit = $this->get( (int) $id );
		return null !== $hit && 1 === $hit->state ? $hit : $this->default_scale();
	}

	public static function letter( ?GradeScale $scale, ?float $percent, string $lang = '' ): string {
		if ( null === $scale || null === $percent ) {
			return '';
		}
		$band = $scale->band_of( $percent );
		if ( null === $band || '' === $band['label'] ) {
			return '';
		}
		$lang = '' !== $lang ? $lang : \RoosterLMS\I18n\Switcher::current();
		if ( '' === $lang || Names::default_language() === $lang ) {
			return $band['label'];
		}
		return Services::grade_scales()->translated( $scale, $band, $lang );
	}

	public function translated( GradeScale $scale, array $band, string $lang ): string {
		$hit = $this->labels[ $lang ][ $band['id'] ] ?? null;
		if ( null === $hit || $hit[0] !== $band['label'] ) {
			$labels = array();
			foreach ( $scale->bands as $b ) {
				if ( '' !== $b['label'] ) {
					$labels[ $b['id'] ] = $b['label'];
				}
			}
			$texts = Services::strings()->translate_many( TextObject::GRADE_BAND, $labels, $lang );
			foreach ( $labels as $id => $label ) {
				$this->labels[ $lang ][ $id ] = array( $label, (string) ( $texts[ $id ] ?? $label ) );
			}
			$hit = $this->labels[ $lang ][ $band['id'] ];
		}
		return $hit[1];
	}

	public function letter_for( int $unit_id, int $course_id, ?float $percent ): string {
		if ( null === $percent || ! self::in_use() ) {
			return '';
		}
		return self::letter( $this->scale_for( $unit_id, $course_id ), $percent );
	}

	public static function with_letter( string $percent, string $letter ): string {
		/* translators: 1: a score in percent, e.g. 80%; 2: its letter grade, e.g. B. */
		return '' === $letter ? $percent : sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $percent, $letter );
	}

	private function write_bands( int $id, array $bands ): void {
		global $wpdb;
		$values = array();
		foreach ( $bands as $i => $b ) {
			$values[] = null === $b['points']
				? SqlPart::of( '(%d, %f, %s, NULL, %d)', $id, $b['min_percent'], $b['label'], $i + 1 )
				: SqlPart::of( '(%d, %f, %s, %f, %d)', $id, $b['min_percent'], $b['label'], $b['points'], $i + 1 );
		}
		if ( array() !== $values ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (scale_id, min_percent, label, points, position) VALUES ', Db::table( 'grade_bands' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		$this->all = null;
	}

	private function register_bands( int $id ): void {
		$this->all = null;
		foreach ( $this->must( $id )->bands as $band ) {
			Services::strings()->register( TextObject::GRADE_BAND, $band['id'], $band['label'] );
		}
	}

	private function must( int $id ): GradeScale {
		$scale = $this->get( $id );
		if ( null === $scale && null !== $this->all ) {
			$this->all = null;
			$scale     = $this->get( $id );
		}
		if ( null === $scale ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $scale;
	}

	private static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function clean_name( string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		return $name;
	}

	public static function clean_bands( array $bands ): array {
		if ( array() === $bands || count( $bands ) > self::MAX_BANDS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'bands' ) );
		}
		$out  = array();
		$seen = array();
		foreach ( $bands as $band ) {
			$band  = is_array( $band ) ? $band : array();
			$min   = $band['min_percent'] ?? null;
			$label = is_string( $band['label'] ?? null ) ? trim( sanitize_text_field( $band['label'] ) ) : '';
			$pts   = $band['points'] ?? null;
			if ( ! is_numeric( $min ) || (float) $min < 0 || (float) $min > 100 || '' === $label || mb_strlen( $label ) > self::LABEL_MAX || ( null !== $pts && '' !== $pts && ( ! is_numeric( $pts ) || (float) $pts < 0 || (float) $pts > 9999 ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'band' ) );
			}
			$key = number_format( (float) $min, 2, '.', '' );
			if ( isset( $seen[ $key ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'band' ) );
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'min_percent' => round( (float) $min, 2 ),
				'label'       => $label,
				'points'      => null === $pts || '' === $pts ? null : round( (float) $pts, 2 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $a['min_percent'] <=> $b['min_percent'] );
		return $out;
	}

	public function forget(): void {
		$this->all     = null;
		$this->courses = array();
		$this->units   = array();
		$this->labels  = array();
	}
}
