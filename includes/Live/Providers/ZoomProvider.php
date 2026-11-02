<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Rrule;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class ZoomProvider implements Provider, DeclaresFields, OccurrenceSync {

	public const MAX_PASSWORD = 10;

	public const MAX_END_TIMES = 60;

	public const OPTIONS = array(
		'waiting_room'           => true,
		'join_before_host'       => false,
		'mute_upon_entry'        => true,
		'host_video'             => false,
		'participant_video'      => false,
		'meeting_authentication' => false,
	);

	public const AGENDA_MAX = 2000;

	public const AGENDA_OPTION = 'agenda';

	private const DAYS = array(
		'SU' => 1,
		'MO' => 2,
		'TU' => 3,
		'WE' => 4,
		'TH' => 5,
		'FR' => 6,
		'SA' => 7,
	);

	private array $fresh_host = array();

	public function __construct( private ?ZoomApi $api = null ) {}

	public function key(): string {
		return ProviderKey::ZOOM->slug();
	}

	public function label(): string {
		return __( 'Zoom', 'rooster-lms' );
	}

	public function available(): bool {
		return ZoomCredentials::current()->complete();
	}

	public function supports( string $feature ): bool {
		return self::CREATE === $feature || self::RECURRENCE === $feature;
	}

	public function save( Session $s, array $input ): ProviderResult {
		if ( isset( $input['zoom'] ) && is_array( $input['zoom'] ) ) {
			$input = array_merge( $input, $input['zoom'] );
		}
		$options = $this->options( $s, $input );
		$host    = self::host( $s, $input );
		$options = array_merge(
			$options,
			array(
				'zoom_host'         => $host,
				self::AGENDA_OPTION => self::own_agenda( $s, $input ),
			)
		);
		if ( isset( $input['existing'] ) && is_array( $input['existing'] ) ) {
			return $this->adopt( $s, $input['existing'], $options );
		}
		$body = $this->body( $s, $input, $options );
		$api  = $this->api();
		if ( '' !== $s->provider_ref ) {
			$answer = $api->request( 'PATCH', 'meetings/' . rawurlencode( $s->provider_ref ), $body );
			if ( 204 === $answer['status'] || 200 === $answer['status'] ) {
				return $this->result( $s, $api->call( 'GET', 'meetings/' . rawurlencode( $s->provider_ref ) ), $options );
			}
			if ( ! self::gone( $answer ) ) {
				ZoomApi::fail_answer( $answer );
			}
		}
		return $this->result( $s, $api->call( 'POST', 'users/' . rawurlencode( $host ) . '/meetings', $body ), $options );
	}

	public function delete( Session $s ): void {
		if ( '' === $s->provider_ref || ! $this->available() ) {
			return;
		}
		$answer = $this->api()->request( 'DELETE', 'meetings/' . rawurlencode( $s->provider_ref ) );
		if ( ( $answer['status'] < 200 || $answer['status'] > 299 ) && ! self::gone( $answer ) ) {
			ZoomApi::fail_answer( $answer );
		}
	}

	public function join_url( Session $s, int $user_id ): string {
		return $s->join_url;
	}

	public function host_url( Session $s ): string {
		$stored = Crypto::open( $s->host_url_sealed );
		if ( '' === $s->provider_ref || ! $this->available() ) {
			return $stored;
		}
		if ( ! isset( $this->fresh_host[ $s->provider_ref ] ) ) {
			try {
				$data                                 = $this->api()->call( 'GET', 'meetings/' . rawurlencode( $s->provider_ref ) );
				$this->fresh_host[ $s->provider_ref ] = is_string( $data['start_url'] ?? null ) ? $data['start_url'] : '';
			} catch ( DomainError $e ) {
				$this->fresh_host[ $s->provider_ref ] = '';
			}
		}
		return '' !== $this->fresh_host[ $s->provider_ref ] ? $this->fresh_host[ $s->provider_ref ] : $stored;
	}

	public static function recurrence( Rrule $rule, string $starts_local ): array {
		$start = new \DateTimeImmutable( substr( $starts_local, 0, 10 ), new \DateTimeZone( 'UTC' ) );
		$out   = array(
			'type'            => array(
				Rrule::DAILY   => 1,
				Rrule::WEEKLY  => 2,
				Rrule::MONTHLY => 3,
			)[ $rule->freq ],
			'repeat_interval' => $rule->interval,
		);
		if ( Rrule::WEEKLY === $rule->freq ) {
			$days               = array() !== $rule->weekdays ? $rule->weekdays : array( Rrule::WEEKDAYS[ (int) $start->format( 'N' ) - 1 ] );
			$numbers            = array_map( static fn( string $d ): int => self::DAYS[ $d ], $days );
			$out['weekly_days'] = implode( ',', $numbers );
		} elseif ( Rrule::MONTHLY === $rule->freq ) {
			if ( null !== $rule->month_week ) {
				$out['monthly_week']     = $rule->month_week;
				$out['monthly_week_day'] = self::DAYS[ $rule->weekdays[0] ];
			} else {
				$out['monthly_day'] = $rule->month_day ?? (int) $start->format( 'j' );
			}
		}
		if ( null !== $rule->until ) {
			$out['end_date_time'] = $rule->until->format( 'Y-m-d\TH:i:s\Z' );
		} elseif ( null !== $rule->count ) {
			if ( $rule->count > self::MAX_END_TIMES ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'field'  => 'rrule',
						'reason' => 'zoom_count',
					)
				);
			}
			$out['end_times'] = $rule->count;
		} else {
			$out['end_times'] = self::MAX_END_TIMES;
		}
		return $out;
	}

	private function body( Session $s, array $input, array $options ): array {
		if ( strlen( $s->password ) > self::MAX_PASSWORD || ( '' !== $s->password && ! preg_match( '/^[A-Za-z0-9@_*-]+$/', $s->password ) ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'password',
					'reason' => 'zoom_password',
				)
			);
		}
		$body   = array(
			'topic'    => $this->topic( $s, $input ),
			'type'     => 3,
			'duration' => $s->duration_min,
			'timezone' => $s->timezone,
			'settings' => array(
				'waiting_room'           => (bool) $options['waiting_room'],
				'join_before_host'       => (bool) $options['join_before_host'],
				'mute_upon_entry'        => (bool) $options['mute_upon_entry'],
				'host_video'             => (bool) $options['host_video'],
				'participant_video'      => (bool) $options['participant_video'],
				'meeting_authentication' => (bool) $options['meeting_authentication'],
				'approval_type'          => 2,
			),
		);
		$agenda = (string) ( $options[ self::AGENDA_OPTION ] ?? '' );
		$agenda = '' !== $agenda ? $agenda : self::excerpt( $s );
		if ( '' !== $agenda ) {
			$body['agenda'] = $agenda;
		}
		if ( '' !== $s->password ) {
			$body['password'] = $s->password;
		}
		if ( null !== $s->starts_local ) {
			$body['start_time'] = str_replace( ' ', 'T', substr( $s->starts_local, 0, 16 ) ) . ':00';
			$rule               = Rrule::parse( $s->rrule );
			if ( null === $rule ) {
				$body['type'] = 2;
			} else {
				$body['type']       = 8;
				$body['recurrence'] = self::recurrence( $rule, $s->starts_local );
			}
		}
		return $body;
	}

	private function result( Session $s, array $data, array $options ): ProviderResult {
		$id = isset( $data['id'] ) && is_scalar( $data['id'] ) ? (string) $data['id'] : '';
		if ( '' === $id ) {
			ZoomApi::fail( 'zoom_answer', '' );
		}
		$options[ \RoosterLMS\Live\SessionService::SYNC_ERROR ] = self::read_back( $s, $data );
		$normal   = Reader::normalise( array( 'stm_zoom_data' => $data ), 'UTC' );
		$password = is_string( $data['password'] ?? null ) ? substr( $data['password'], 0, 64 ) : null;
		return new ProviderResult(
			$id,
			LinkProvider::clean_url( is_string( $data['join_url'] ?? null ) ? $data['join_url'] : '' ),
			is_string( $data['start_url'] ?? null ) ? $data['start_url'] : '',
			$password,
			0,
			$normal['occurrences'],
			$options
		);
	}

	public static function read_back( Session $s, array $data ): ?array {
		if ( null === $s->starts_local || null === $s->starts_at || in_array( (int) ( $data['type'] ?? 2 ), array( 3, 6 ), true ) ) {
			return null;
		}
		$now    = \RoosterLMS\Core\Clock::timestamp();
		$length = $s->duration_min * MINUTE_IN_SECONDS;
		$theirs = array();
		if ( '' === $s->rrule ) {
			$start = Reader::zoom_time( $data['start_time'] ?? null );
			if ( null === $start ) {
				return null;
			}
			$theirs[] = $start->getTimestamp();
			$ours     = array( ( new \DateTimeImmutable( $s->starts_at, new \DateTimeZone( 'UTC' ) ) )->getTimestamp() );
		} else {
			foreach ( is_array( $data['occurrences'] ?? null ) ? $data['occurrences'] : array() as $o ) {
				$start = is_array( $o ) && 'deleted' !== ( $o['status'] ?? '' ) ? Reader::zoom_time( $o['start_time'] ?? null ) : null;
				if ( null !== $start && $start->getTimestamp() + $length > $now ) {
					$theirs[] = $start->getTimestamp();
				}
			}
			if ( array() === $theirs ) {
				return null;
			}
			$cancelled = array_map( 'strval', (array) $s->option( \RoosterLMS\Live\SessionService::CANCELLED_STARTS, array() ) );
			$ours      = array();
			foreach ( \RoosterLMS\Live\Schedule::occurrences( $s->starts_local, $s->timezone, $s->duration_min, $s->rrule, new \DateTimeImmutable( '@' . $now ), new \DateTimeImmutable( '@' . ( $now + 10 * YEAR_IN_SECONDS ) ), self::MAX_END_TIMES ) as $o ) {
				if ( ! in_array( $o['start']->format( 'Y-m-d H:i:s' ), $cancelled, true ) ) {
					$ours[] = $o['start']->getTimestamp();
				}
			}
			if ( count( $theirs ) >= self::MAX_END_TIMES ) {
				$last = max( $theirs );
				$ours = array_values( array_filter( $ours, static fn( int $t ): bool => $t <= $last + 12 * HOUR_IN_SECONDS ) );
			}
		}
		sort( $theirs );
		$used  = array();
		$count = 0;
		$first = null;
		foreach ( $ours as $mine ) {
			$best = null;
			foreach ( $theirs as $j => $other ) {
				if ( ! isset( $used[ $j ] ) && ( null === $best || abs( $other - $mine ) < abs( $theirs[ $best ] - $mine ) ) ) {
					$best = $j;
				}
			}
			if ( null === $best || abs( $theirs[ $best ] - $mine ) >= 12 * HOUR_IN_SECONDS ) {
				++$count;
				$first ??= array( 'missing', $mine, null );
				continue;
			}
			if ( abs( $theirs[ $best ] - $mine ) >= MINUTE_IN_SECONDS ) {
				++$count;
				$first ??= array( 'drift', $mine, $theirs[ $best ] );
			}
			$used[ $best ] = true;
		}
		foreach ( $theirs as $j => $other ) {
			if ( ! isset( $used[ $j ] ) ) {
				++$count;
				$first ??= array( 'extra', null, $other );
			}
		}
		if ( null === $first ) {
			return null;
		}
		return array(
			'at'       => \RoosterLMS\Core\Clock::now(),
			'provider' => ProviderKey::ZOOM->slug(),
			'reason'   => $first[0],
			'ours'     => null === $first[1] ? '' : gmdate( 'Y-m-d H:i:s', $first[1] ),
			'theirs'   => null === $first[2] ? '' : gmdate( 'Y-m-d H:i:s', $first[2] ),
			'count'    => $count,
		);
	}

	private function adopt( Session $s, array $existing, array $options ): ProviderResult {
		$id = is_scalar( $existing['id'] ?? null ) ? preg_replace( '/[^0-9]/', '', (string) $existing['id'] ) : '';
		if ( '' === $id ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'provider_ref',
					'reason' => 'required',
				)
			);
		}
		$join = LinkProvider::clean_url( is_string( $existing['join_url'] ?? null ) ? $existing['join_url'] : '' );
		if ( '' === $join ) {
			$join = 'https://zoom.us/j/' . $id;
		}
		$host        = LinkProvider::clean_url( is_string( $existing['start_url'] ?? null ) ? $existing['start_url'] : '' );
		$occurrences = array();
		foreach ( is_array( $existing['occurrences'] ?? null ) ? $existing['occurrences'] : array() as $start => $ref ) {
			if ( is_string( $start ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $start ) && is_scalar( $ref ) && '' !== (string) $ref ) {
				$occurrences[ $start ] = mb_substr( (string) $ref, 0, \RoosterLMS\Live\SessionService::PROVIDER_REF_MAX );
			}
		}
		if ( 'webinar' === ( $existing['kind'] ?? '' ) ) {
			$options['kind'] = 'webinar';
		}
		return new ProviderResult( (string) $id, $join, $host, null, 0, $occurrences, $options );
	}

	private function options( Session $s, array $input ): array {
		$out  = array();
		$form = ! empty( $input['form'] );
		foreach ( self::OPTIONS as $key => $default ) {
			if ( $form || array_key_exists( $key, $input ) ) {
				$out[ $key ] = ! empty( $input[ $key ] );
			} else {
				$out[ $key ] = (bool) $s->option( $key, $default );
			}
		}
		return $out;
	}

	private static function host( Session $s, array $input ): string {
		$host = is_string( $input['host'] ?? null ) ? trim( $input['host'] ) : '';
		if ( '' === $host ) {
			$host = is_string( $s->option( 'zoom_host' ) ) ? (string) $s->option( 'zoom_host' ) : '';
		}
		if ( '' === $host ) {
			return 'me';
		}
		if ( 'me' !== $host && ! is_email( $host ) && ! preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $host ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'host',
					'reason' => 'zoom_host',
				)
			);
		}
		return $host;
	}

	private function topic( Session $s, array $input ): string {
		$topic = is_string( $input['topic'] ?? null ) ? trim( wp_strip_all_tags( $input['topic'] ) ) : '';
		if ( '' === $topic && $s->id > 0 ) {
			$topic = (string) ( Services::live_session_repo()->titles( array( $s ) )[ $s->id ] ?? '' );
		}
		if ( '' === $topic ) {
			$topic = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
		}
		return mb_substr( $topic, 0, 200 );
	}

	public function fields( ?Session $s ): array {
		$ours   = null !== $s && ProviderKey::ZOOM === $s->provider;
		$host   = $ours && is_string( $s->option( 'zoom_host' ) ) ? (string) $s->option( 'zoom_host' ) : '';
		$labels = array(
			'waiting_room'           => __( 'Waiting room', 'rooster-lms' ),
			'join_before_host'       => __( 'Participants may join before the host', 'rooster-lms' ),
			'mute_upon_entry'        => __( 'Mute participants when they join', 'rooster-lms' ),
			'host_video'             => __( 'Host video on when the meeting starts', 'rooster-lms' ),
			'participant_video'      => __( 'Participants\' video on when they join', 'rooster-lms' ),
			'meeting_authentication' => __( 'Only people signed in to Zoom may join', 'rooster-lms' ),
		);
		$fields = array(
			array(
				'key'         => 'host',
				'type'        => 'text',
				'label'       => __( 'Zoom host', 'rooster-lms' ),
				'value'       => 'me' === $host ? '' : $host,
				'placeholder' => __( 'The app\'s own user, or a host\'s e-mail', 'rooster-lms' ),
				'maxlength'   => 190,
			),
		);
		foreach ( self::OPTIONS as $key => $default ) {
			$fields[] = array(
				'key'     => $key,
				'type'    => 'checkbox',
				'label'   => $labels[ $key ],
				'default' => $default,
				'help'    => 'meeting_authentication' === $key ? __( 'Learners without a Zoom account cannot join then.', 'rooster-lms' ) : '',
			);
		}
		$fields[] = array(
			'key'         => self::AGENDA_OPTION,
			'type'        => 'textarea',
			'label'       => __( 'Agenda', 'rooster-lms' ),
			'value'       => $ours && is_string( $s->option( self::AGENDA_OPTION ) ) ? (string) $s->option( self::AGENDA_OPTION ) : '',
			'placeholder' => __( 'Empty: the lesson\'s excerpt', 'rooster-lms' ),
			'help'        => __( 'Shown in the meeting\'s details on Zoom. Leave it empty to use the excerpt of the lesson.', 'rooster-lms' ),
			'maxlength'   => self::AGENDA_MAX,
		);
		return $fields;
	}

	public function cancel_occurrence( Session $s, Occurrence $o ): void {
		if ( '' === $s->provider_ref || '' === $o->provider_ref ) {
			return;
		}
		if ( ! $this->available() ) {
			ZoomApi::fail( 'credentials', '' );
		}
		$answer = $this->api()->request( 'DELETE', 'meetings/' . rawurlencode( $s->provider_ref ), null, array( 'occurrence_id' => $o->provider_ref ) );
		if ( ( $answer['status'] < 200 || $answer['status'] > 299 ) && ! self::gone( $answer ) ) {
			ZoomApi::fail_answer( $answer );
		}
	}

	public function move_occurrence( Session $s, Occurrence $o, string $old_starts_at ): void {
		unset( $s, $o, $old_starts_at );
	}

	private static function own_agenda( Session $s, array $input ): string {
		if ( array_key_exists( self::AGENDA_OPTION, $input ) ) {
			$text = is_string( $input[ self::AGENDA_OPTION ] ) ? $input[ self::AGENDA_OPTION ] : '';
		} else {
			$text = is_string( $s->option( self::AGENDA_OPTION ) ) ? (string) $s->option( self::AGENDA_OPTION ) : '';
		}
		return mb_substr( trim( sanitize_textarea_field( $text ) ), 0, self::AGENDA_MAX );
	}

	public static function excerpt( Session $s ): string {
		if ( $s->unit_id <= 0 ) {
			return '';
		}
		$unit = Services::unit_repo()->get_many( array( $s->unit_id ) )[ $s->unit_id ] ?? null;
		$post = null !== $unit && null !== $unit->home_post_id ? get_post( $unit->home_post_id ) : null;
		if ( ! $post instanceof \WP_Post || '' === trim( (string) $post->post_excerpt ) ) {
			return '';
		}
		return mb_substr( trim( wp_strip_all_tags( (string) $post->post_excerpt ) ), 0, self::AGENDA_MAX );
	}

	private static function gone( array $answer ): bool {
		return 404 === $answer['status'] || 3001 === (int) ( $answer['body']['code'] ?? 0 );
	}

	private function api(): ZoomApi {
		$this->api ??= new ZoomApi( ZoomCredentials::current() );
		return $this->api;
	}
}
