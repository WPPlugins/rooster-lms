<?php

namespace RoosterLMS\External;

use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Core\Settings;
use RoosterLMS\CourseInfo\CourseDetails;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class ExternalCourses {

	public const BUTTON_FIELD = 'external_button';

	public const URL_MAX = 2000;

	public const OUTLINE_MAX = 200;

	private ?ExternalCourseRepository $repo = null;

	public function repo(): ExternalCourseRepository {
		$this->repo ??= new ExternalCourseRepository();
		return $this->repo;
	}

	public function get( int $course_id ): ?ExternalCourse {
		return $this->repo()->get( $course_id );
	}

	public function can_edit( int $course_id, int $user_id ): bool {
		$course = Services::course_repo()->get( $course_id );
		return null !== $course && $user_id > 0 && Users::can( $user_id, 'edit_post', $course->home_post_id );
	}

	public function editable_ids( int $user_id ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return array();
		}
		$staff = Services::course_staff()->course_ids_of( $user_id );
		$sql   = SqlPart::of( 'SELECT e.course_id FROM %i e JOIN %i c ON c.id = e.course_id JOIN %i p ON p.ID = c.home_post_id WHERE p.post_author = %d', Db::table( 'external_courses' ), Db::table( 'courses' ), $wpdb->posts, $user_id );
		$ids   = array_map( 'intval', Db::col( $sql ) );
		if ( array() !== $staff ) {
			$ids = array_merge( $ids, array_map( 'intval', Db::col( SqlPart::of( 'SELECT course_id FROM %i WHERE 1 = 1', Db::table( 'external_courses' ) )->add( SqlPart::and_in( 'course_id', $staff ) ) ) ) );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return array_values( array_filter( $ids, fn( int $id ): bool => $this->can_edit( $id, $user_id ) ) );
	}

	public function save( int $course_id, array $fields, Actor $actor, string $lang = '' ): ExternalCourse {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$old    = $this->get( $course_id );
		$values = self::clean( $fields );
		if ( null === $old && '' === (string) ( $values['url'] ?? '' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'url' ) );
		}
		if ( null !== $old && array_key_exists( 'url', $values ) && '' === $values['url'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'url' ) );
		}
		if ( null === $old && self::has_grants( $course_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'has_learners' ) );
		}
		$label = null;
		if ( array_key_exists( 'button_label', $values ) ) {
			$label = (string) $values['button_label'];
			$base  = null === $old ? '' : $old->button_label;
			if ( ! Strings::writes_stored( $lang ) && '' !== $base ) {
				Services::strings()->save_translation( TextObject::COURSE, $course_id, $base, $lang, $label, Actor::system(), self::BUTTON_FIELD );
				unset( $values['button_label'] );
				$label = null;
			}
		}
		if ( null === $old ) {
			$values += array( 'source' => ExternalOrigin::MANUAL->value );
		}
		$this->write( $course_id, $values );
		if ( null !== $label ) {
			$this->register_label( $course_id, $label, null === $old ? '' : $old->button_label, $lang );
		}
		$row = $this->get( $course_id );
		do_action( 'rooster_lms_external_course_saved', $course_id, null === $old );
		return $row ?? DomainError::raise( ErrorCode::NOT_FOUND );
	}

	public function import( int $course_id, array $fields, ExternalOrigin $origin ): bool {
		if ( null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$old    = $this->get( $course_id );
		$values = self::clean( $fields );
		if ( null === $old && '' === (string) ( $values['url'] ?? '' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'url' ) );
		}
		$values['source'] = $origin->value;
		foreach ( array( 'account_id', 'feed_id' ) as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				$values[ $key ] = (int) $fields[ $key ] > 0 ? (int) $fields[ $key ] : null;
			}
		}
		$new = $this->write( $course_id, $values );
		if ( array_key_exists( 'button_label', $values ) ) {
			$this->register_label( $course_id, (string) $values['button_label'], null === $old ? '' : $old->button_label, '' );
		}
		return $new;
	}

	public function remove( int $course_id, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$repo = $this->repo();
		$gone = (bool) Transaction::run(
			static function () use ( $repo, $course_id ): bool {
			$gone = $repo->delete( $course_id );
				Db::query( 'UPDATE %i SET enrol_policy = %d, updated_at = %s WHERE id = %d AND enrol_policy = %d', Db::table( 'courses' ), EnrolPolicy::GRANTED->value, Transaction::now(), $course_id, EnrolPolicy::EXTERNAL->value );
				return $gone;
			}
		);
		Services::strings()->unregister_fields( TextObject::COURSE, $course_id, array( self::BUTTON_FIELD ) );
		$this->forget_course( $course_id );
		return $gone;
	}

	public function course_deleted( int $course_id ): void {
		if ( $course_id > 0 ) {
			$this->repo()->delete( $course_id );
		}
	}

	public function unimport( int $course_id, EnrolPolicy $policy ): void {
		$repo = $this->repo();
		Transaction::run(
			static function () use ( $repo, $course_id, $policy ): void {
			$repo->delete( $course_id );
				Db::query( 'UPDATE %i SET enrol_policy = %d WHERE id = %d', Db::table( 'courses' ), $policy->value, $course_id );
			}
		);
		Services::strings()->unregister_fields( TextObject::COURSE, $course_id, array( self::BUTTON_FIELD ) );
		$this->forget_course( $course_id );
	}

	public function link( ExternalCourse $row ): string {
		if ( '' !== $row->affiliate_url ) {
			return $row->affiliate_url;
		}
		$template = (string) Settings::get( 'affiliate_link_template' );
		if ( '' !== $template && '' !== $row->url ) {
			$link = strtr(
				$template,
				array(
					'{url_encoded}' => rawurlencode( $row->url ),
					'{url}'         => $row->url,
					'{ref}'         => rawurlencode( $row->ref ),
				)
			);
			$link = self::url( $link );
			if ( '' !== $link ) {
				return $link;
			}
		}
		return $row->url;
	}

	public function click( int $course_id, int $user_id ): ?string {
		$row = $this->get( $course_id );
		if ( null === $row || ExternalState::GONE === $row->state || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed ) {
			return null;
		}
		$link = $this->link( $row );
		if ( '' === $link ) {
			return null;
		}
		$this->repo()->count_click( $course_id );
		return $link;
	}

	public function button( ExternalCourse $row, string $lang ): string {
		if ( '' === $row->button_label ) {
			return $row->provider->default_button();
		}
		$out = Services::strings()->translate_fields( TextObject::COURSE, $row->course_id, array( self::BUTTON_FIELD => $row->button_label ), $lang );
		return (string) ( $out[ self::BUTTON_FIELD ] ?? $row->button_label );
	}

	public function shape( ExternalCourse $row, string $lang, bool $editor ): array {
		$out = array(
			'course_id'         => $row->course_id,
			'provider'          => $row->provider->slug(),
			'provider_name'     => $row->provider->name_shown(),
			'ref'               => $row->ref,
			'go'                => rest_url( 'rooster-lms/v1/external-courses/' . $row->course_id . '/go' ),
			'button'            => $this->button( $row, $lang ),
			'price_minor'       => $row->price_minor,
			'sale_price_minor'  => $row->sale_price_minor,
			'currency'          => $row->currency,
			'rating'            => array(
				'avg'   => $row->rating_avg,
				'count' => $row->rating_count,
				'dist'  => $row->rating_dist,
			),
			'students'          => $row->students,
			'lectures'          => $row->lectures,
			'quizzes'           => $row->quizzes,
			'content_sec'       => $row->content_sec,
			'has_certificate'   => $row->has_certificate,
			'caption_langs'     => $row->caption_langs,
			'instructors_label' => $row->instructors_label,
			'image_url'         => $row->image_url,
			'outline'           => $row->outline,
			'source'            => $row->origin->slug(),
			'state'             => $row->state->slug(),
			'synced_at'         => $row->synced_at,
		);
		if ( $editor ) {
			$out['url']           = $row->url;
			$out['affiliate_url'] = $row->affiliate_url;
			$out['button_label']  = $row->button_label;
			$out['link']          = $this->link( $row );
			$out['clicks']        = $row->clicks;
		}
		return $out;
	}

	public function forget(): void {
		$this->repo()->forget();
	}

	public static function clean( array $fields ): array {
		$out = array();
		foreach ( $fields as $field => $value ) {
			switch ( $field ) {
				case 'provider':
					$case = is_int( $value ) ? ExternalProvider::tryFrom( $value ) : ExternalProvider::from_slug( (string) $value );
					if ( null === $case ) {
						self::invalid( 'provider' );
					}
					$out['provider'] = $case->value;
					break;
				case 'state':
					$case = is_int( $value ) ? ExternalState::tryFrom( $value ) : ExternalState::from_slug( (string) $value );
					if ( null === $case ) {
						self::invalid( 'state' );
					}
					$out['state'] = $case->value;
					break;
				case 'ref':
					$out['ref'] = mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 64 );
					break;
				case 'url':
				case 'affiliate_url':
				case 'image_url':
					$url = self::url( (string) $value );
					if ( '' === $url && '' !== trim( (string) $value ) ) {
						self::invalid( $field );
					}
					$out[ $field ] = 'url' === $field ? $url : ( '' === $url ? null : $url );
					break;
				case 'button_label':
					$out['button_label'] = mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 100 );
					break;
				case 'instructors_label':
					$out['instructors_label'] = mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 255 );
					break;
				case 'currency':
					$code = strtoupper( trim( (string) $value ) );
					if ( '' !== $code && 1 !== preg_match( '/^[A-Z]{3}$/', $code ) ) {
						self::invalid( 'currency' );
					}
					$out['currency'] = $code;
					break;
				case 'price_minor':
				case 'sale_price_minor':
				case 'rating_count':
				case 'students':
				case 'content_sec':
					$out[ $field ] = self::count( $value, 'content_sec' === $field || 'rating_count' === $field || 'students' === $field ? 4294967295 : PHP_INT_MAX, $field );
					break;
				case 'lectures':
				case 'quizzes':
					$out[ $field ] = self::count( $value, 65535, $field );
					break;
				case 'rating_avg':
					if ( null === $value || '' === $value ) {
						$out['rating_avg'] = null;
						break;
					}
					if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value > 5 ) {
						self::invalid( 'rating_avg' );
					}
					$out['rating_avg'] = round( (float) $value, 2 );
					break;
				case 'rating_dist':
					$dist = is_array( $value ) ? array_values( $value ) : array();
					if ( array() !== $dist && ( 5 !== count( $dist ) || array() !== array_filter( $dist, static fn( $n ): bool => ! is_numeric( $n ) || (int) $n < 0 ) ) ) {
						self::invalid( 'rating_dist' );
					}
					$out['rating_dist'] = array() === $dist ? '' : (string) wp_json_encode( array_map( 'intval', $dist ) );
					break;
				case 'has_certificate':
					$out['has_certificate'] = ! empty( $value ) ? 1 : 0;
					break;
				case 'caption_langs':
					$langs = array();
					foreach ( is_array( $value ) ? $value : array() as $code ) {
						$code = Language::normalize( (string) $code );
						if ( '' !== $code && ! in_array( $code, $langs, true ) ) {
							$langs[] = $code;
						}
					}
					$json = (string) wp_json_encode( $langs );
					while ( strlen( $json ) > 255 ) {
						array_pop( $langs );
						$json = (string) wp_json_encode( $langs );
					}
					$out['caption_langs'] = array() === $langs ? '' : $json;
					break;
				case 'outline':
					$outline        = self::clean_outline( is_array( $value ) ? $value : array() );
					$out['outline'] = array() === $outline ? null : (string) wp_json_encode( $outline );
					break;
				case 'synced_at':
					$out['synced_at'] = CourseDetails::utc( $value );
					break;
			}
		}
		return $out;
	}

	public static function clean_outline( array $outline ): array {
		$out = array();
		foreach ( array_slice( array_values( $outline ), 0, self::OUTLINE_MAX ) as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$items = array();
			foreach ( array_slice( array_values( is_array( $section['items'] ?? null ) ? $section['items'] : array() ), 0, self::OUTLINE_MAX ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$title = mb_substr( trim( sanitize_text_field( (string) ( $item['title'] ?? '' ) ) ), 0, 255 );
				if ( '' === $title ) {
					continue;
				}
				$items[] = array(
					'title'        => $title,
					'kind'         => substr( sanitize_key( (string) ( $item['kind'] ?? '' ) ), 0, 20 ),
					'duration_sec' => max( 0, (int) ( $item['duration_sec'] ?? 0 ) ),
				);
			}
			$out[] = array(
				'section' => mb_substr( trim( sanitize_text_field( (string) ( $section['section'] ?? '' ) ) ), 0, 255 ),
				'items'   => $items,
			);
		}
		return $out;
	}

	public static function url( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > self::URL_MAX || 1 !== preg_match( '#^https?://[^\s/?\#]+#i', $value ) ) {
			return '';
		}
		$clean = esc_url_raw( $value, array( 'http', 'https' ) );
		$host  = wp_parse_url( $clean, PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $clean : '';
	}

	private static function has_grants( int $course_id ): bool {
		return null !== Db::value( 'SELECT course_id FROM %i WHERE course_id = %d LIMIT 1', Db::table( 'grants' ), $course_id );
	}

	private function write( int $course_id, array $values ): bool {
		$repo = $this->repo();
		$new  = (bool) Transaction::run(
			static function () use ( $repo, $course_id, $values ): bool {
			$new = $repo->upsert( $course_id, $values );
				Db::query( 'UPDATE %i SET enrol_policy = %d, updated_at = %s WHERE id = %d AND enrol_policy <> %d', Db::table( 'courses' ), EnrolPolicy::EXTERNAL->value, Transaction::now(), $course_id, EnrolPolicy::EXTERNAL->value );
				return $new;
			}
		);
		$this->forget_course( $course_id );
		return $new;
	}

	private function register_label( int $course_id, string $label, string $old, string $lang ): void {
		if ( $label === $old ) {
			return;
		}
		if ( '' === $label ) {
			Services::strings()->unregister_fields( TextObject::COURSE, $course_id, array( self::BUTTON_FIELD ) );
			return;
		}
		Services::strings()->register( TextObject::COURSE, $course_id, $label, self::BUTTON_FIELD, $old );
		Services::strings()->created_in( TextObject::COURSE, $course_id, $label, '' === $old ? $lang : '', Actor::system(), self::BUTTON_FIELD );
	}

	private function forget_course( int $course_id ): void {
		$this->repo()->forget();
		Services::course_repo()->forget( array( $course_id ) );
		Services::gate()->forget();
	}

	private static function count( $value, int $max, string $field ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (int) $value < 0 || (int) $value > $max ) {
			self::invalid( $field );
		}
		return (int) $value;
	}

	private static function invalid( string $field ): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => $field ) );
	}
}
