<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\RecordingKind;
use RoosterLMS\Live\RecordingStore;
use RoosterLMS\Live\Session;
use RoosterLMS\Materials\Material;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LessonView {

	public static function attributes( array $attributes ): array {
		return array(
			'lessonPost'    => max( 0, (int) ( $attributes['lessonPost'] ?? 0 ) ),
			'showMaterials' => ! isset( $attributes['showMaterials'] ) || (bool) $attributes['showMaterials'],
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a       = self::attributes( $attributes );
		$item_id = Context::item_id( $a['lessonPost'] > 0 ? array( 'lessonPost' => $a['lessonPost'] ) : array(), $block );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		if ( null === $item ) {
			return '';
		}
		$ctx = LessonContext::for_unit( $item->unit_id, $item->course_id );
		if ( null === $ctx || null === $ctx->session ) {
			return '';
		}
		$user = get_current_user_id();
		if ( $user > 0 ) {
			Interactivity::no_page_cache();
		}
		$trainer = false;
		foreach ( $ctx->sessions as $session ) {
			$trainer = $trainer || LiveData::can_edit( $session, $user );
		}
		$join    = LiveData::can_join( $ctx->session, $user );
		$on_page = 0 === $a['lessonPost'] && (int) get_queried_object_id() > 0;
		$invite = ! $trainer && ! $join && $user > 0 ? \RoosterLMS\Invitations\LessonInvite::card( $ctx->course_id, $ctx->unit_id, $user ) : '';
		if ( ! $trainer && ! $join && '' === $invite && ( ! $on_page || $ctx->session->orgs_only || $user <= 0 ) ) {
			return '';
		}
		return self::html( $ctx, $user, $trainer, $join, $a['showMaterials'], $block, $invite );
	}

	public static function html( LessonContext $ctx, int $user, bool $trainer, bool $join, bool $materials, ?\WP_Block $block = null, string $invite = '' ): string {
		LiveMarkup::enqueue();
		$s     = $ctx->session;
		$o     = $ctx->occurrence;
		$phase = $ctx->phase;
		$now   = PhaseService::now();
		$title = LiveData::titles( array( $s ) )[ $s->id ];
		$state = LiveMarkup::state( $s, $o, $now );
		$data  = LiveMarkup::data( $s, $o, $state, $now );
		$views = $trainer || $join;

		$head  = '<p class="rooster-lms-live-lesson__eyebrow">' . Ui::badge( self::phase_label( $phase ), self::phase_variant( $phase ) . ' sm' ) . ' ' . Ui::badge( self::delivery_label( $s->delivery ), 'secondary sm' ) . '</p>';
		$head .= '<h2 class="rooster-lms-live__title rooster-lms-live-lesson__title">' . esc_html( $title ) . '</h2>';
		$head .= LiveMarkup::when_line( $s, $o );
		$head .= '<p class="rooster-lms-live__sub"><span class="rooster-lms-live__duration">' . esc_html( LiveMarkup::duration( $s->duration_min ) ) . '</span><span class="rooster-lms-live__local" data-rl-live-local></span></p>';
		$head .= self::venue_line( $s, $ctx->course_id );
		if ( in_array( $phase, array( Phase::SCHEDULED, Phase::LIVE ), true ) && null !== $o ) {
			$head .= '<p class="rooster-lms-live__status" data-rl-live-status>' . esc_html( LiveMarkup::state_text( $state, $o->start()->getTimestamp() - $now->getTimestamp() ) ) . '</p>';
		}
		$head .= self::notice();
		$head .= '<div class="rooster-lms-live__actions rooster-lms-live-lesson__actions">' . self::learner_actions( $s, $o, $phase, $state, $join && $views, $title, $ctx->course_id ) . ( $trainer ? self::trainer_actions( $ctx, $now ) : '' ) . '</div>';
		$head .= '<span class="screen-reader-text" aria-live="polite" data-rl-live-say></span>';

		$html  = '<section class="rooster-lms-card rooster-lms-live rooster-lms-live-lesson__head"' . Ui::attrs( $data ) . '><div class="rooster-lms-card__body">' . $head . '</div></section>';
		$html .= $invite;
		$html .= self::dates( $ctx, $user, $now );
		$html .= self::checkin_banner( $s, $user, $join );
		if ( $views ) {
			$html .= self::stream( $s, $phase, $join || $trainer, $title );
			$html .= self::recording( $ctx, $trainer );
			if ( $materials ) {
				$html .= self::materials( $ctx, $user, $trainer );
			}
			if ( $trainer ) {
				$html .= self::trainer_panels( $ctx );
				$html .= (string) apply_filters( 'rooster_lms_live_trainer_panels', '', $ctx );
			}
		}
		$config = array(
			'rest'       => esc_url_raw( rest_url( 'rooster-lms/v1/' ) ),
			'nonce'      => $user > 0 ? wp_create_nonce( 'wp_rest' ) : '',
			'occurrence' => null === $o ? 0 : $o->id,
			'session'    => $s->id,
			'unit'       => $ctx->unit_id,
			'phase'      => $phase->slug(),
			'trainer'    => $trainer,
			'token'      => null === $o || ! $views ? '' : Tokens::view( $user, $o->id, $trainer ? Tokens::TRAINER : Tokens::LEARNER ),
			'now'        => $now->getTimestamp() * 1000,
			'startAt'    => null === $o ? 0 : ( $o->start()->getTimestamp() - 60 * max( PhaseService::START_BEFORE_MIN, $s->join_before_min ) ) * 1000,
			'openAt'     => null === $o ? 0 : ( $o->start()->getTimestamp() - 60 * max( 0, $s->join_before_min ) ) * 1000,
			'endAt'      => null === $o ? 0 : $o->end()->getTimestamp() * 1000,
			'chunk'      => self::chunk_size(),
			'maxBytes'   => ProtectedFiles::max_recording(),
			'i18n'       => self::strings(),
		);
		return '<div ' . Markup::wrapper(
			'live-lesson',
			$block,
			array(
				'data-rl-lesson' => (string) wp_json_encode( $config ),
				'data-phase'     => $phase->slug(),
			)
		) . '>' . $html . '</div>';
	}

	private static function dates( LessonContext $ctx, int $user, \DateTimeImmutable $now ): string {
		if ( count( $ctx->sessions ) < 2 ) {
			return '';
		}
		$next   = LiveData::next_occurrences( $ctx->sessions );
		$titles = LiveData::titles( $ctx->sessions );
		$rows   = '';
		foreach ( $ctx->sessions as $session ) {
			$rows .= LiveMarkup::row( $session, $next[ $session->id ] ?? null, $titles[ $session->id ], '', LiveData::can_join( $session, $user ), $now );
		}
		return '<section class="rooster-lms-card rooster-lms-live-lesson__dates"><div class="rooster-lms-card__body"><h3 class="rooster-lms-live-lesson__h">' . esc_html__( 'All dates', 'rooster-lms' ) . '</h3>'
			. LiveMarkup::list( $rows, 'list', '' ) . '</div></section>';
	}

	private static function learner_actions( Session $s, ?Occurrence $o, Phase $phase, string $state, bool $join, string $title = '', int $course_id = 0 ): string {
		if ( null === $o || ! in_array( $phase, array( Phase::SCHEDULED, Phase::LIVE ), true ) || ! $s->is_active() ) {
			return '';
		}
		$html = '';
		if ( $join && self::has_meeting( $s ) ) {
			$url   = LiveData::join_url( $s, $o->id );
			$html .= Ui::button(
				__( 'Join', 'rooster-lms' ),
				'primary',
				array(
					'href'              => $url,
					'data-href'         => $url,
					'data-rl-live-join' => '',
					'disabled'          => 'upcoming' === $state,
					'rel'               => 'nofollow',
				)
			) . ' ';
		}
		if ( $join ) {
			$place = self::place( $s, $course_id );
			$html .= \RoosterLMS\Events\CalendarLinks::menu(
				array(
					'title'    => $title,
					'start'    => $o->start(),
					'end'      => $o->end(),
					'page'     => Links::session( $s ),
					'location' => null !== $place ? $place['where'] : ( Delivery::IN_PERSON === $s->delivery ? '' : __( 'Online', 'rooster-lms' ) ),
					'zone'     => $s->timezone,
					'ics'      => LiveData::ics_url( $s ),
				),
				'',
				true
			) . ' ';
		}
		return $html;
	}

	private static function trainer_actions( LessonContext $ctx, \DateTimeImmutable $now ): string {
		$s     = $ctx->session;
		$o     = $ctx->occurrence;
		$phase = $ctx->phase;
		$html  = '';
		if ( null !== $o && $s->is_active() && in_array( $phase, array( Phase::SCHEDULED, Phase::LIVE ), true ) ) {
			if ( Phase::LIVE !== $o->phase ) {
				$window = $o->start()->modify( '-' . max( PhaseService::START_BEFORE_MIN, $s->join_before_min ) . ' minutes' );
				$html  .= Ui::button(
					__( 'Start', 'rooster-lms' ),
					'primary',
					array(
						'data-rl-lesson-action' => 'start',
						'data-enable-at'        => (string) ( $window->getTimestamp() * 1000 ),
						'disabled'              => $now < $window,
					)
				) . ' ';
			}
			if ( self::has_meeting( $s ) || ProviderKey::STREAM === $s->provider ) {
				$html .= Ui::button(
					ProviderKey::STREAM === $s->provider ? __( 'Open the studio', 'rooster-lms' ) : __( 'Open as host', 'rooster-lms' ),
					'outline',
					array(
						'href'   => Links::host( $s ),
						'target' => '_blank',
						'rel'    => 'noopener nofollow',
					)
				) . ' ';
			}
			if ( ProviderKey::STREAM !== $s->provider && '' !== $s->studio_url_sealed ) {
				$html .= Ui::button(
					__( 'Open the studio', 'rooster-lms' ),
					'outline',
					array(
						'href'   => Links::host( $s, true ),
						'target' => '_blank',
						'rel'    => 'noopener nofollow',
					)
				) . ' ';
			}
			if ( Phase::LIVE === $phase ) {
				$html .= Ui::button(
					__( 'End lesson', 'rooster-lms' ),
					'destructive',
					array( 'data-rl-lesson-action' => 'end' )
				) . ' ';
			}
		}
		return $html;
	}

	private static function trainer_panels( LessonContext $ctx ): string {
		$s     = $ctx->session;
		$o     = $ctx->occurrence;
		$html  = '';
		$parts = '';
		if ( null !== $o ) {
			$parts .= '<div class="rooster-lms-live-lesson__row">' . Ui::button(
				__( 'Show check-in QR', 'rooster-lms' ),
				'secondary',
				array(
					'data-rl-lesson-action' => 'qr',
					'size'                  => 'sm',
				)
			) . ' ' . Ui::button(
				__( 'Attendance', 'rooster-lms' ),
				'outline',
				array(
					'href' => AttendancePage::url( $o->id ),
					'size' => 'sm',
				)
			) . '</div><div class="rooster-lms-live-lesson__qr" data-rl-lesson-qr hidden></div>';
		}
		if ( null !== $o && Phase::SCHEDULED !== $ctx->phase ) {
			$parts .= self::recording_form( $o );
		}
		if ( Placement::LESSON === $s->placement ) {
			$tell   = \RoosterLMS\Earlier\EarlierService::may_tell( $ctx->course_id, get_current_user_id() );
			$parts .= self::next_form( $s, $o, $tell );
			if ( $tell && null !== $o && in_array( $ctx->phase, array( Phase::SCHEDULED, Phase::LIVE ), true ) ) {
				$parts .= \RoosterLMS\Earlier\TellForm::html( $ctx->course_id, $ctx->unit_id, false );
			}
			$parts .= \RoosterLMS\Invitations\Panel::html( $ctx->course_id, $ctx->unit_id, false );
		}
		if ( '' !== $parts ) {
			$html = '<section class="rooster-lms-card rooster-lms-live-lesson__panel" data-rl-lesson-trainer><div class="rooster-lms-card__body"><h3 class="rooster-lms-live-lesson__h">' . esc_html__( 'For the trainer', 'rooster-lms' ) . '</h3>' . $parts . '<p class="rooster-lms-live-lesson__msg" data-rl-lesson-msg role="status"></p></div></section>';
		}
		return $html;
	}

	private static function recording_form( Occurrence $o ): string {
		$accept = '.' . implode( ',.', array_keys( RecordingStore::TYPES ) );
		$html   = '<form class="rooster-lms-live-lesson__form" data-rl-lesson-form="recording"><fieldset><legend>' . esc_html( RecordingKind::NONE === $o->recording_kind ? __( 'Attach recording', 'rooster-lms' ) : __( 'Replace the recording', 'rooster-lms' ) ) . '</legend>'
			. '<label>' . esc_html__( 'Video or audio file', 'rooster-lms' ) . ' <input type="file" name="file" accept="' . esc_attr( $accept ) . '"></label>'
			. '<label>' . esc_html__( 'Or paste a link', 'rooster-lms' ) . ' <input type="url" name="url" placeholder="https://" inputmode="url"></label>'
			. '<progress max="100" value="0" hidden data-rl-lesson-progress></progress>'
			. Ui::button(
				__( 'Attach recording', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'size' => 'sm',
				)
			);
		if ( RecordingKind::NONE !== $o->recording_kind ) {
			$html .= ' ' . Ui::button(
				__( 'Remove the recording', 'rooster-lms' ),
				'outline',
				array(
					'data-rl-lesson-action' => 'detach',
					'size'                  => 'sm',
				)
			);
		}
		return $html . '</fieldset></form>';
	}

	private static function next_form( Session $s, ?Occurrence $o, bool $tell = false ): string {
		$next = NextLesson::suggest( $s, $o );
		return '<form class="rooster-lms-live-lesson__form" data-rl-lesson-form="next"><fieldset><legend>' . esc_html__( 'Add next lesson', 'rooster-lms' ) . '</legend>'
			. '<label>' . esc_html__( 'Date and time', 'rooster-lms' ) . ' <input type="datetime-local" name="starts_local" required value="' . esc_attr( str_replace( ' ', 'T', substr( $next, 0, 16 ) ) ) . '"></label>'
			/* translators: %s: IANA time zone, e.g. Europe/Athens. */
			. '<span class="rooster-lms-live-lesson__hint">' . esc_html( sprintf( __( 'Time zone: %s', 'rooster-lms' ), $s->timezone ) ) . '</span>'
			. '<label class="rooster-lms-live-lesson__check"><input type="checkbox" name="copy_materials" value="1" checked> ' . esc_html__( 'Copy the materials shared before the lesson', 'rooster-lms' ) . '</label>'
			. ( $tell ? '<span class="rooster-lms-live-lesson__hint">' . esc_html__( 'The new lesson opens where you can tell the learners of the earlier lessons about it.', 'rooster-lms' ) . '</span>' : '' )
			. Ui::button(
				__( 'Add next lesson', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'size' => 'sm',
				)
			) . '</fieldset></form>';
	}

	private static function stream( Session $s, Phase $phase, bool $allowed, string $title ): string {
		if ( ! $allowed || '' === $s->stream_url_sealed || ! $s->is_active() ) {
			return '';
		}
		if ( Phase::LIVE !== $phase ) {
			return Phase::SCHEDULED === $phase ? '<section class="rooster-lms-card rooster-lms-live-lesson__stream is-waiting" data-status="upcoming"><div class="rooster-lms-card__body"><p>' . esc_html__( 'The live stream appears here when the lesson starts.', 'rooster-lms' ) . '</p></div></section>' : '';
		}
		$frame = Embed::iframe( Crypto::open( $s->stream_url_sealed ), $title );
		return '' === $frame ? '' : '<section class="rooster-lms-live-lesson__stream">' . $frame . '</section>';
	}

	private static function recording( LessonContext $ctx, bool $trainer ): string {
		$html = '';
		$o    = $ctx->occurrence;
		if ( null !== $o && RecordingKind::NONE !== $o->recording_kind && ( $trainer || Phase::RECORDED === $ctx->phase ) ) {
			$html .= self::recording_item( $o, __( 'Recording', 'rooster-lms' ) );
		} elseif ( null !== $o && Phase::ENDED === $ctx->phase ) {
			$html .= '<section class="rooster-lms-card rooster-lms-live-lesson__recording"><div class="rooster-lms-card__body"><p>' . esc_html__( 'This lesson has ended. Its recording will appear here when it is ready.', 'rooster-lms' ) . '</p></div></section>';
		}
		if ( null !== $ctx->earlier && RecordingKind::NONE !== $ctx->earlier->recording_kind ) {
			$html .= self::recording_item( $ctx->earlier, __( 'Recording of the previous meeting', 'rooster-lms' ) );
		}
		return $html;
	}

	private static function recording_item( Occurrence $o, string $heading ): string {
		$body = '';
		if ( RecordingKind::FILE === $o->recording_kind ) {
			$src  = Links::recording( $o->id );
			$body = str_starts_with( $o->recording_mime, 'audio/' )
				? '<audio controls preload="metadata" src="' . esc_url( $src ) . '"></audio>'
				: '<video controls preload="metadata" playsinline controlslist="nodownload" src="' . esc_url( $src ) . '"></video>';
		} else {
			$body = Ui::button(
				__( 'Watch the recording', 'rooster-lms' ),
				'primary',
				array(
					'href'   => Links::recording( $o->id ),
					'target' => '_blank',
					'rel'    => 'noopener nofollow',
				)
			);
		}
		return '<section class="rooster-lms-card rooster-lms-live-lesson__recording" data-rl-lesson-recording><div class="rooster-lms-card__body"><h3 class="rooster-lms-live-lesson__h">' . esc_html( $heading ) . '</h3>' . $body . '</div></section>';
	}

	private static function materials( LessonContext $ctx, int $user, bool $trainer ): string {
		$service = Services::materials();
		$list    = $trainer ? $service->for_unit( $ctx->unit_id ) : self::released( $service->for_viewer( $ctx->unit_id, $user ), $ctx->phase );
		$titles  = $service->titles( $list, Switcher::current() );
		$items   = '';
		foreach ( $list as $m ) {
			$items .= self::material_item( $m, $titles[ $m->id ] ?? $m->title, $trainer );
		}
		$html  = '<section class="rooster-lms-card rooster-lms-live-lesson__materials"><div class="rooster-lms-card__body"><h3 class="rooster-lms-live-lesson__h">' . esc_html__( 'Materials', 'rooster-lms' ) . '</h3>';
		$html .= '<ul class="rooster-lms-live-lesson__list" data-rl-lesson-materials>' . $items . '</ul>';
		$html .= '<p class="rooster-lms-live-lesson__empty" data-rl-lesson-empty' . ( '' === $items ? '' : ' hidden' ) . '>' . esc_html__( 'No materials yet.', 'rooster-lms' ) . '</p>';
		if ( $trainer ) {
			$default = match ( $ctx->phase ) {
				Phase::SCHEDULED => MaterialRelease::BEFORE,
				Phase::LIVE => MaterialRelease::DURING,
				default => MaterialRelease::AFTER,
			};
			$options = '';
			foreach ( MaterialRelease::cases() as $release ) {
				$options .= '<option value="' . esc_attr( $release->slug() ) . '"' . selected( $release->value, $default->value, false ) . '>' . esc_html( self::release_label( $release ) ) . '</option>';
			}
			$html .= '<form class="rooster-lms-live-lesson__form" data-rl-lesson-form="material"><fieldset><legend>' . esc_html__( 'Add material', 'rooster-lms' ) . '</legend>'
				. '<label>' . esc_html__( 'File', 'rooster-lms' ) . ' <input type="file" name="file"></label>'
				. '<label>' . esc_html__( 'Or a link', 'rooster-lms' ) . ' <input type="url" name="url" placeholder="https://" inputmode="url"></label>'
				. '<label>' . esc_html__( 'Title', 'rooster-lms' ) . ' <input type="text" name="title" maxlength="190"></label>'
				. '<label>' . esc_html__( 'Shown', 'rooster-lms' ) . ' <select name="release">' . $options . '</select></label>'
				. Ui::button(
					__( 'Add material', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'size' => 'sm',
					)
				) . '</fieldset></form><p class="rooster-lms-live-lesson__msg" data-rl-lesson-msg role="status"></p>';
		}
		return $html . '</div></section>';
	}

	public static function material_item( Material $m, string $title, bool $trainer ): string {
		$html = '<li class="rooster-lms-live-lesson__item" data-id="' . esc_attr( (string) $m->id ) . '"><a href="' . esc_url( Links::material( $m ) ) . '"' . ( $m->is_file() ? '' : ' target="_blank" rel="noopener nofollow"' ) . '>' . esc_html( $title ) . '</a>';
		if ( $trainer ) {
			$html .= ' ' . Ui::badge( self::release_label( $m->release ), 'secondary sm' ) . ' <button type="button" class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm" data-rl-lesson-remove="' . esc_attr( (string) $m->id ) . '">' . esc_html__( 'Remove', 'rooster-lms' ) . '</button>';
		}
		return $html . '</li>';
	}

	private static function checkin_banner( Session $s, int $user, bool $join ): string {
		$token = Links::token_arg( Links::CHECKIN );
		if ( '' === $token ) {
			return '';
		}
		if ( $user <= 0 ) {
			$here = add_query_arg( Links::CHECKIN, rawurlencode( $token ), Links::session( $s ) );
			return '<section class="rooster-lms-card rooster-lms-live-lesson__checkin"><div class="rooster-lms-card__body">' . Ui::button( __( 'Log in to check in', 'rooster-lms' ), 'primary', array( 'href' => \RoosterLMS\Account\AccountUrls::login_url( $here ) ) )
				. ' ' . Ui::button( __( 'E-mail me a sign-in link', 'rooster-lms' ), 'outline', array( 'href' => \RoosterLMS\Live\MaterialQr\SignInLink::ask_url( 'c.' . $token ) ) ) . '</div></section>';
		}
		if ( ! $join ) {
			return '';
		}
		try {
			$status = Services::attendance()->checkin( $token, $user );
			$said   = match ( $status ) {
				AttendanceStatus::LATE => __( 'You are checked in (late).', 'rooster-lms' ),
				AttendanceStatus::PRESENT => __( 'You are checked in.', 'rooster-lms' ),
				default => __( 'Your attendance at this date is already recorded. Ask the trainer if it needs a change.', 'rooster-lms' ),
			};
			return '<section class="rooster-lms-card rooster-lms-live-lesson__checkin"><div class="rooster-lms-card__body"><p role="status">'
				. esc_html( $said )
				. '</p></div></section>';
		} catch ( \RoosterLMS\Domain\DomainError $e ) {
			unset( $e );
		}
		return '<section class="rooster-lms-card rooster-lms-live-lesson__checkin"><div class="rooster-lms-card__body"><p>' . esc_html__( 'You scanned the check-in code of this lesson.', 'rooster-lms' ) . '</p>'
			. Ui::button(
				__( 'Check in', 'rooster-lms' ),
				'primary',
				array(
					'data-rl-lesson-action' => 'checkin',
					'data-token'            => $token,
				)
			) . '<p class="rooster-lms-live-lesson__msg" data-rl-lesson-msg role="status"></p></div></section>';
	}

	private static function venue_line( Session $s, int $course_id ): string {
		$place = self::place( $s, $course_id );
		if ( null === $place ) {
			return '';
		}
		$map = '' !== $place['map'] ? ' <a href="' . esc_url( $place['map'] ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Map', 'rooster-lms' ) . '</a>' : '';
		return '<p class="rooster-lms-live-lesson__venue">' . esc_html( $place['where'] ) . $map . '</p>';
	}

	private static function place( Session $s, int $course_id ): ?array {
		$venue_id = $s->venue_id;
		if ( $venue_id <= 0 && Delivery::ONLINE !== $s->delivery ) {
			$venue_id = (int) ( Services::course_repo()->get( $course_id )?->venue_id ?? 0 );
		}
		$venue = $venue_id > 0 ? Services::venue_repo()->get( $venue_id ) : null;
		if ( null === $venue ) {
			return null;
		}
		$name = (string) ( Services::venue_repo()->names( array( $venue->id ), Switcher::current() )[ $venue->id ]['name'] ?? $venue->name );
		return array(
			'where' => implode( ', ', array_filter( array( $name, $venue->address, $venue->city ) ) ),
			'map'   => (string) $venue->map_url,
		);
	}

	private static function notice(): string {
		$key  = \RoosterLMS\Blocks\Request::key( JoinRoute::NOTICE_VAR );
		$text = match ( $key ) {
			'not_open' => __( 'The lesson is not open yet. Join a few minutes before it starts.', 'rooster-lms' ),
			'ended' => __( 'This lesson has ended.', 'rooster-lms' ),
			'cancelled' => __( 'This lesson was cancelled.', 'rooster-lms' ),
			'no_link' => __( 'There is no link to join this lesson.', 'rooster-lms' ),
			'expired' => __( 'That link has expired. Use the button below.', 'rooster-lms' ),
			'forbidden' => __( 'That link belongs to another account.', 'rooster-lms' ),
			default => '',
		};
		return '' === $text ? '' : Ui::notice( $text, 'info' );
	}

	private static function released( array $materials, Phase $phase ): array {
		return array_values( array_filter( $materials, static fn( Material $m ): bool => \RoosterLMS\Materials\MaterialService::released( $m->release, $phase ) ) );
	}

	private static function has_meeting( Session $s ): bool {
		return ! in_array( $s->provider, array( ProviderKey::IN_PERSON, ProviderKey::STREAM ), true );
	}

	public static function chunk_size(): int {
		return (int) max( 256 * 1024, min( 8 * 1024 * 1024, (int) floor( wp_max_upload_size() * 0.9 ) ) );
	}

	public static function phase_label( Phase $phase ): string {
		return match ( $phase ) {
			Phase::SCHEDULED => __( 'Upcoming', 'rooster-lms' ),
			Phase::LIVE => __( 'Live now', 'rooster-lms' ),
			Phase::ENDED => __( 'Ended', 'rooster-lms' ),
			Phase::RECORDED => __( 'Recording available', 'rooster-lms' ),
		};
	}

	private static function phase_variant( Phase $phase ): string {
		return match ( $phase ) {
			Phase::LIVE => 'destructive',
			Phase::RECORDED => 'success',
			Phase::ENDED => 'secondary',
			default => 'info',
		};
	}

	public static function delivery_label( Delivery $delivery ): string {
		return match ( $delivery ) {
			Delivery::IN_PERSON => __( 'In person', 'rooster-lms' ),
			Delivery::HYBRID => __( 'Hybrid', 'rooster-lms' ),
			default => __( 'Live online', 'rooster-lms' ),
		};
	}

	public static function release_label( MaterialRelease $release ): string {
		return match ( $release ) {
			MaterialRelease::BEFORE => __( 'Before the lesson', 'rooster-lms' ),
			MaterialRelease::DURING => __( 'During the lesson', 'rooster-lms' ),
			MaterialRelease::AFTER => __( 'After the lesson', 'rooster-lms' ),
		};
	}

	private static function strings(): array {
		return array(
			'failed'        => __( 'That did not work. Try again.', 'rooster-lms' ),
			'added'         => __( 'Material added.', 'rooster-lms' ),
			'removed'       => __( 'Material removed.', 'rooster-lms' ),
			'confirmEnd'    => __( 'End the lesson for everyone?', 'rooster-lms' ),
			'confirmRemove' => __( 'Remove this material?', 'rooster-lms' ),
			'confirmDetach' => __( 'Remove the recording from this lesson?', 'rooster-lms' ),
			'endNow'        => __( 'End the lesson', 'rooster-lms' ),
			'keep'          => __( 'Cancel', 'rooster-lms' ),
			/* translators: %s: percentage uploaded. */
			'uploading'     => __( 'Uploading… %s%', 'rooster-lms' ),
			'attached'      => __( 'Recording attached.', 'rooster-lms' ),
			'checkedIn'     => __( 'You are checked in.', 'rooster-lms' ),
			'late'          => __( 'You are checked in (late).', 'rooster-lms' ),
			'nextAdded'     => __( 'The next lesson was added.', 'rooster-lms' ),
			'remove'        => __( 'Remove', 'rooster-lms' ),
			'tooBig'        => __( 'This file is too large.', 'rooster-lms' ),
			'pick'          => __( 'Choose a file or paste a link.', 'rooster-lms' ),
			'qrTitle'       => __( 'Check-in code', 'rooster-lms' ),
			'before'        => self::release_label( MaterialRelease::BEFORE ),
			'during'        => self::release_label( MaterialRelease::DURING ),
			'after'         => self::release_label( MaterialRelease::AFTER ),
		);
	}
}
