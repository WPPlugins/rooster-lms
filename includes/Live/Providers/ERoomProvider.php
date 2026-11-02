<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Live\ERoom\Linker;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Rrule;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class ERoomProvider implements Provider {

	public const OWNER = 'eroom_owner';

	public const OWNER_ROOSTER = 'rooster';

	public const OWNER_EROOM = 'eroom';

	public const OPTIONS = array(
		'waiting_room'      => true,
		'join_before_host'  => false,
		'mute_upon_entry'   => true,
		'host_video'        => false,
		'participant_video' => false,
		'enforce_login'     => false,
	);

	private const DAYS = array(
		'SU' => 1,
		'MO' => 2,
		'TU' => 3,
		'WE' => 4,
		'TH' => 5,
		'FR' => 6,
		'SA' => 7,
	);

	private static int $writing = 0;

	public function key(): string {
		return ProviderKey::EROOM->slug();
	}

	public function label(): string {
		return __( 'eRoom', 'rooster-lms' );
	}

	public function available(): bool {
		return ERoom::active() && true === apply_filters( 'rooster_lms_live_eroom_new_sessions', false );
	}

	public static function serves_existing(): bool {
		return ERoom::active();
	}

	public function supports( string $feature ): bool {
		return match ( $feature ) {
			self::CREATE, self::WEBINAR => true,
			self::RECURRENCE, self::MEET, self::TEAMS => ERoom::pro(),
			default => false,
		};
	}

	public function save( Session $s, array $input ): ProviderResult {
		if ( isset( $input['eroom'] ) && is_array( $input['eroom'] ) ) {
			$input = array_merge( $input, $input['eroom'] );
		}
		$post_id = $s->eroom_post_id > 0 ? $s->eroom_post_id : (int) ( $input['eroom_post_id'] ?? 0 );
		if ( $post_id > 0 && $post_id !== $s->eroom_post_id ) {
			self::check_free( $post_id, $s->id );
		}
		$ours = $s->eroom_post_id > 0 && self::OWNER_ROOSTER === $s->option( self::OWNER );
		if ( Linker::linking() || ( $post_id > 0 && ! $ours ) ) {
			return self::result_of( $post_id, null, $ours ? self::OWNER_ROOSTER : self::OWNER_EROOM );
		}
		if ( ! ERoom::active() ) {
			DomainError::raise(
				ErrorCode::PROVIDER_FAILED,
				array(
					'provider' => 'eroom',
					'reason'   => 'eroom_inactive',
				)
			);
		}
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( $post_id > 0 && ( ! $post instanceof \WP_Post || ! ERoom::is_type( (string) $post->post_type ) ) ) {
			self::invalid( 'eroom_post_id', 'not_found' );
		}
		if ( null === $s->starts_local ) {
			self::invalid( 'starts_local', 'required' );
		}
		$stored  = $post instanceof \WP_Post ? Reader::read( $post_id ) : null;
		$service = is_string( $input['service'] ?? null ) && '' !== $input['service'] ? $input['service'] : ( $stored->service ?? 'zoom' );
		if ( ! in_array( $service, ERoom::services(), true ) ) {
			self::invalid( 'service', 'eroom_pro' );
		}
		if ( '' !== $s->rrule && ! ERoom::pro() ) {
			self::invalid( 'rrule', 'eroom_pro' );
		}
		$host = is_string( $input['host'] ?? null ) ? sanitize_text_field( $input['host'] ) : ( $stored->host ?? '' );
		if ( 'zoom' === $service && '' === $host ) {
			self::invalid( 'host', 'required' );
		}
		$type = $post instanceof \WP_Post ? (string) $post->post_type : ( 'webinar' === ( $input['type'] ?? '' ) ? ERoom::WEBINAR : ERoom::MEETING );
		$opts = self::options( $input, $stored );
		$meta = self::meta( $s, $service, $host, $opts );
		if ( isset( $input['agenda'] ) && is_string( $input['agenda'] ) ) {
			$meta['stm_agenda'] = wp_strip_all_tags( $input['agenda'] );
		}
		$title   = self::topic( $s, $input, $post );
		$post_id = self::write( $post_id, $type, $title, $meta );
		$result  = self::result_of( $post_id, $opts + array( 'eroom_service' => $service ), self::OWNER_ROOSTER );
		$raw     = get_post_meta( $post_id, ERoom::META_ZOOM_DATA, true );
		if ( 'zoom' === $service && is_array( $raw ) && isset( $raw['code'], $raw['message'] ) && ! isset( $raw['id'] ) ) {
			DomainError::raise(
				ErrorCode::PROVIDER_FAILED,
				array(
					'provider' => 'eroom',
					'reason'   => 'zoom_' . (int) $raw['code'],
					'message'  => mb_substr( sanitize_text_field( (string) $raw['message'] ), 0, 200 ),
				)
			);
		}
		return $result;
	}

	public function delete( Session $s ): void {
		if ( Linker::linking() || $s->eroom_post_id <= 0 || self::OWNER_ROOSTER !== $s->option( self::OWNER ) ) {
			return;
		}
		$post = get_post( $s->eroom_post_id );
		if ( ! $post instanceof \WP_Post || ! ERoom::is_type( (string) $post->post_type ) || 'trash' === $post->post_status ) {
			return;
		}
		++self::$writing;
		try {
			wp_trash_post( $s->eroom_post_id );
		} finally {
			--self::$writing;
		}
	}

	public function join_url( Session $s, int $user_id ): string {
		if ( $s->eroom_post_id > 0 && ERoom::active() && 'publish' === get_post_status( $s->eroom_post_id ) ) {
			$link = get_permalink( $s->eroom_post_id );
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}
		return $s->join_url;
	}

	public function host_url( Session $s ): string {
		if ( $s->eroom_post_id > 0 ) {
			$data = get_post_meta( $s->eroom_post_id, ERoom::META_ZOOM_DATA, true );
			if ( is_array( $data ) && is_string( $data['start_url'] ?? null ) && '' !== $data['start_url'] ) {
				return $data['start_url'];
			}
		}
		return Crypto::open( $s->host_url_sealed );
	}

	public static function writing(): bool {
		return self::$writing > 0;
	}

	public static function meta( Session $s, string $service, string $host, array $options ): array {
		$local = (string) $s->starts_local;
		$time  = substr( $local, 11, 5 );
		$meta  = array(
			ERoom::META_SERVICE => $service,
			'stm_timezone'      => $s->timezone,
			'stm_duration'      => (string) $s->duration_min,
			'stm_host'          => $host,
			'stm_password'      => $s->password,
		);
		foreach ( Reader::OPTION_META as $option => $key ) {
			$meta[ $key ] = ERoom::flag( ! empty( $options[ $option ] ) );
		}
		if ( 'zoom' === $service ) {
			$meta['stm_date'] = ERoom::date_ms( $local );
			$meta['stm_time'] = $time;
		} else {
			$end                    = Schedule::local_of_utc( Schedule::utc_of_local( $local, $s->timezone )->modify( '+' . $s->duration_min . ' minutes' ), $s->timezone );
			$meta['stm_start_date'] = ERoom::date_ms( $local );
			$meta['stm_start_time'] = $time;
			$meta['stm_end_date']   = ERoom::date_ms( $end );
			$meta['stm_end_time']   = substr( $end, 11, 5 );
		}
		return array_merge( $meta, self::recurring_meta( $s ) );
	}

	public static function recurring_meta( Session $s ): array {
		$rule = Rrule::parse( $s->rrule );
		if ( null === $rule || null === $s->starts_local ) {
			return array( 'stm_recurring_enabled' => '' );
		}
		$zoom = ZoomProvider::recurrence( $rule, $s->starts_local );
		$type = (int) $zoom['type'];
		$meta = array(
			'stm_recurring_enabled' => 'on',
			'stm_recurring_type'    => (string) $type,
		);
		if ( 1 === $type ) {
			$meta['stm_recurring_daily_repeat_interval'] = (string) $zoom['repeat_interval'];
		} elseif ( 2 === $type ) {
			$meta['stm_recurring_weekly_repeat_interval'] = (string) $zoom['repeat_interval'];
			$meta['stm_recurring_weekly_days']            = (string) wp_json_encode( explode( ',', (string) $zoom['weekly_days'] ) );
		} else {
			$meta['stm_recurring_monthly_repeat_interval'] = (string) $zoom['repeat_interval'];
			if ( isset( $zoom['monthly_week'] ) ) {
				$meta['stm_recurring_monthly_occurs']   = 'by_weekdays';
				$meta['stm_recurring_monthly_week']     = (string) $zoom['monthly_week'];
				$meta['stm_recurring_monthly_week_day'] = (string) $zoom['monthly_week_day'];
			} else {
				$meta['stm_recurring_monthly_occurs'] = 'by_day';
				$meta['stm_recurring_monthly_day']    = (string) $zoom['monthly_day'];
			}
		}
		if ( null !== $rule->until ) {
			$meta['stm_recurring_end_time_type'] = 'by_date';
			$meta['stm_recurring_end_date_time'] = ERoom::date_ms( Schedule::local_of_utc( $rule->until, $s->timezone ) );
		} else {
			$meta['stm_recurring_end_time_type'] = 'by_occurrences';
			$meta['stm_recurring_end_times']     = (string) $zoom['end_times'];
		}
		return $meta;
	}

	private static function write( int $post_id, string $type, string $title, array $meta ): int {
		$postarr = array(
			'post_type'   => $type,
			'post_title'  => $title,
			'post_status' => 'publish',
		);
		if ( $post_id > 0 ) {
			$postarr['ID'] = $post_id;
		}
		++self::$writing;
		try {
			$id = ERoom::save_meeting( $postarr, $meta );
		} finally {
			--self::$writing;
		}
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			DomainError::raise(
				ErrorCode::PROVIDER_FAILED,
				array(
					'provider' => 'eroom',
					'reason'   => 'post',
				)
			);
		}
		clean_post_cache( (int) $id );
		return (int) $id;
	}

	public static function result_of( int $post_id, ?array $options = null, string $owner = self::OWNER_EROOM ): ProviderResult {
		$meeting = Reader::read( $post_id );
		if ( null === $meeting || ! ( ERoom::is_type( $meeting->post_type ) || ERoom::MS_MEETING === $meeting->post_type ) ) {
			self::invalid( 'eroom_post_id', 'not_found' );
		}
		$options              ??= $meeting->options + array( 'eroom_service' => $meeting->service );
		$options[ self::OWNER ] = $owner;
		return new ProviderResult(
			$meeting->meeting_id,
			LinkProvider::clean_url( $meeting->join_url ),
			$meeting->start_url,
			$meeting->password,
			$post_id,
			$meeting->occurrences,
			$options + array( 'eroom_type' => $meeting->is_webinar() ? 'webinar' : 'meeting' )
		);
	}

	private static function check_free( int $post_id, int $session_id ): void {
		$linked = Services::live_session_repo()->by_eroom_post( $post_id );
		if ( null !== $linked && $linked->id !== $session_id ) {
			self::invalid( 'eroom_post_id', 'taken' );
		}
	}

	private static function options( array $input, $stored ): array {
		$form = ! empty( $input['form'] );
		$out  = array();
		foreach ( self::OPTIONS as $key => $default ) {
			if ( $form || array_key_exists( $key, $input ) ) {
				$out[ $key ] = ! empty( $input[ $key ] );
			} else {
				$out[ $key ] = null !== $stored ? (bool) ( $stored->options[ $key ] ?? $default ) : $default;
			}
		}
		return $out;
	}

	private static function topic( Session $s, array $input, ?\WP_Post $post ): string {
		$title = is_string( $input['topic'] ?? null ) ? trim( wp_strip_all_tags( $input['topic'] ) ) : '';
		if ( '' === $title && $s->id > 0 ) {
			$title = (string) ( Services::live_session_repo()->titles( array( $s ) )[ $s->id ] ?? '' );
		}
		if ( '' === $title && null !== $post ) {
			$title = (string) $post->post_title;
		}
		return '' !== $title ? $title : wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
	}

	private static function invalid( string $field, string $reason ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'field'  => $field,
				'reason' => $reason,
			)
		);
	}
}
