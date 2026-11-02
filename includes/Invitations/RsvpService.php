<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\I18n\Names;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\ProtectedAccounts;
use RoosterLMS\Orgs\VerifiedEmail;
use RoosterLMS\Registration\Front\Fields;
use RoosterLMS\Registration\Front\Mails;

defined( 'ABSPATH' ) || exit;

final class RsvpService {

	public const FALLBACK_DAYS = 90;

	public static function close_hours(): int {
		return max( 0, (int) \RoosterLMS\Core\Settings::get( 'inv_close_hours' ) );
	}

	private static function after_end( string $end ): string {
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( $end . ' UTC' ) + self::close_hours() * HOUR_IN_SECONDS );
	}

	public static function closes_at( Invitation $inv ): string {
		if ( '' !== $inv->rsvp_until ) {
			return $inv->rsvp_until;
		}
		$end = self::lesson_end( $inv->occurrence_id );
		return '' === $end ? '' : self::after_end( $end );
	}

	public static function closes_at_row( array $row ): string {
		$until = (string) ( $row['rsvp_until'] ?? '' );
		if ( '' !== $until ) {
			return $until;
		}
		$end = (string) ( $row['ends_at'] ?? '' );
		if ( '' !== $end ) {
			return self::after_end( $end );
		}
		return (string) ( $row['token_expires_at'] ?? '' );
	}

	public static function token_expiry( Invitation $inv ): string {
		$at = self::closes_at( $inv );
		return '' !== $at ? $at : gmdate( 'Y-m-d H:i:s', Clock::timestamp() + self::FALLBACK_DAYS * DAY_IN_SECONDS );
	}

	public static function resolve( string $token ): ?array {
		if ( ! Tokens::well_formed( $token ) ) {
			return null;
		}
		$hash = Tokens::hash( $token );
		$row = Db::row(

				'SELECT /* outside-tx */ i.id AS invitee_id, i.invitation_id, i.user_id, i.email_hash, i.email, i.first_name, i.lang AS invitee_lang, i.state AS invitee_state, i.token_hash, i.token_expires_at, i.answer, i.answered_at, v.kind, v.course_id, v.unit_id, v.occurrence_id, v.rsvp, v.rsvp_until, v.yes_action, v.places, v.state, v.attachment_ids, v.target_cohort_id, c.name AS cohort_name, c.org_id AS cohort_org, o.starts_at, o.ends_at, s.timezone, i.created_at AS invitee_created_at, s.delivery AS session_delivery FROM %i i JOIN %i v ON v.id = i.invitation_id LEFT JOIN %i c ON c.id = v.target_cohort_id LEFT JOIN %i o ON o.id = v.occurrence_id LEFT JOIN %i s ON s.id = o.session_id WHERE i.token_hash = %s LIMIT 1',
				Db::table( 'invitees' ),
				Db::table( 'invitations' ),
				Db::table( 'cohorts' ),
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				$hash

		);
		if ( null === $row || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	public static function open( array $ctx ): bool {
		$closes = self::closes_at_row( $ctx );
		return InvitationKind::RSVP->value === (int) $ctx['kind']
			&& InvitationState::CANCELLED->value !== (int) $ctx['state']
			&& 0 !== (int) $ctx['rsvp']
			&& null !== ( $ctx['token_hash'] ?? null )
			&& '' !== $closes
			&& $closes >= Clock::now();
	}

	public static function answer_by_token( string $token, string $secret, RsvpAnswer $answer ): array {
		$ctx = self::resolve( $token );
		if ( null === $ctx || ! self::open( $ctx ) || ! Tokens::secret_ok( (string) $ctx['token_hash'], $secret ) ) {
			return array(
				'state'   => 'invalid',
				'answer'  => RsvpAnswer::NONE,
				'outcome' => '',
				'ctx'     => null,
			);
		}
		$out        = self::write( $ctx, $answer, AnswerSource::LINK, Actor::system() );
		$out['ctx'] = $ctx;
		return $out;
	}

	public static function set_answer( int $invitee_id, RsvpAnswer $answer, Actor $actor ): array {
		$ctx = Db::row(

				'SELECT /* outside-tx */ i.id AS invitee_id, i.invitation_id, i.user_id, i.email_hash, i.email, i.first_name, i.lang AS invitee_lang, i.state AS invitee_state, i.token_hash, i.token_expires_at, i.answer, i.answered_at, v.kind, v.course_id, v.unit_id, v.occurrence_id, v.rsvp, v.rsvp_until, v.yes_action, v.places, v.state, v.target_cohort_id, o.ends_at FROM %i i JOIN %i v ON v.id = i.invitation_id LEFT JOIN %i o ON o.id = v.occurrence_id WHERE i.id = %d',
				Db::table( 'invitees' ),
				Db::table( 'invitations' ),
				Db::table( 'live_occurrences' ),
				$invitee_id

		);
		if ( null === $ctx ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$own = $actor->user_id > 0 && (int) $ctx['user_id'] === $actor->user_id && ! $actor->is_trusted();
		if ( $own ) {
			if ( ! self::open( $ctx ) || InviteeState::SENT->value !== (int) $ctx['invitee_state'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'closed' ) );
			}
			$source = AnswerSource::ACCOUNT;
		} else {
			$inv = InvitationRepository::get( (int) $ctx['invitation_id'] ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
			InvitationService::authorize( $inv, $actor );
			if ( InvitationKind::RSVP->value !== (int) $ctx['kind'] || 0 === (int) $ctx['rsvp'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
			}
			$source = AnswerSource::ADMIN;
		}
		$out = self::write( $ctx, $answer, $source, $actor );
		if ( 'not_offered' === $out['state'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'answer' ) );
		}
		if ( 'full' === $out['state'] ) {
			DomainError::raise( ErrorCode::FULL, array( 'reason' => 'places' ) );
		}
		return $out;
	}

	private static function write( array $ctx, RsvpAnswer $answer, AnswerSource $source, Actor $actor ): array {
		$current = RsvpAnswer::tryFrom( (int) $ctx['answer'] ) ?? RsvpAnswer::NONE;
		if ( RsvpAnswer::NONE === $answer || 0 === ( (int) $ctx['rsvp'] & $answer->bit() ) ) {
			return array(
				'state'   => 'not_offered',
				'answer'  => $current,
				'outcome' => '',
			);
		}
		if ( $answer === $current ) {
			return array(
				'state'   => 'done',
				'answer'  => $current,
				'outcome' => RsvpAnswer::YES === $answer ? self::pending_outcome( $ctx ) : '',
			);
		}
		$places = (int) $ctx['places'];
		$take   = static function () use ( $ctx, $answer, $current, $source, $actor, $places ): string {
		if ( RsvpAnswer::YES === $answer && $places > 0 ) {
				$row = Db::row( 'SELECT v.places, COUNT(y.id) AS yes FROM %i v LEFT JOIN %i y ON y.invitation_id = v.id AND y.answer = %d WHERE v.id = %d GROUP BY v.id, v.places FOR UPDATE', Db::table( 'invitations' ), Db::table( 'invitees' ), RsvpAnswer::YES->value, (int) $ctx['invitation_id'] );
				if ( null === $row || (int) $row['yes'] >= (int) $row['places'] ) {
					return 'full';
				}
			}
			$changed = Db::query( 'UPDATE %i SET answer_changes = answer_changes + IF( answer = 0, 0, 1 ), answer = %d, answered_at = %s, answer_src = %d WHERE id = %d AND answer = %d', Db::table( 'invitees' ), $answer->value, Clock::now(), $source->value, (int) $ctx['invitee_id'], $current->value );
			if ( $changed <= 0 ) {
				return 'raced';
			}
			( new EventWriter() )->record( new Event( Verb::RSVP_ANSWERED, $actor, (int) $ctx['user_id'], (int) $ctx['course_id'], (int) $ctx['unit_id'], 0, 0, (float) $answer->value, (int) $ctx['invitee_id'] ) );
			return 'taken';
		};
		$taken  = RsvpAnswer::YES === $answer && $places > 0 ? Transaction::run( $take ) : $take();
		if ( 'full' === $taken ) {
			return array(
				'state'   => 'full',
				'answer'  => $current,
				'outcome' => '',
			);
		}
		if ( 'raced' === $taken ) {
			return array(
				'state'   => 'done',
				'answer'  => $current,
				'outcome' => '',
			);
		}
		$outcome = '';
		if ( RsvpAnswer::YES === $answer ) {
			$outcome = self::yes_action( $ctx, $source, $actor );
		}
		self::announce( $ctx, $answer, $source );
		if ( AnswerSource::LINK === $source && RsvpAnswer::NONE === $current && 0 === (int) $ctx['user_id'] ) {
			\RoosterLMS\Core\Leads::invitation( (int) $ctx['invitee_id'], (string) $ctx['email'] );
		}
		return array(
			'state'   => 'done',
			'answer'  => $answer,
			'outcome' => $outcome,
		);
	}

	private static function announce( array $ctx, RsvpAnswer $answer, AnswerSource $source ): void {
		$invitee_id    = (int) $ctx['invitee_id'];
		$invitation_id = (int) $ctx['invitation_id'];
		$user_id       = (int) $ctx['user_id'];
		$slug          = $answer->slug();
		$from          = strtolower( $source->name );
		do_action( 'rooster_lms_rsvp_answered', $invitee_id, $invitation_id, $slug, $from, $user_id );
		if ( RsvpAnswer::MAYBE !== $answer ) {
			Events::fire(
				RsvpAnswer::YES === $answer ? 'rsvp_yes' : 'rsvp_no',
				array(
					'user_id'       => $user_id,
					'email_hash'    => (string) $ctx['email_hash'],
					'lang'          => (string) ( $ctx['invitee_lang'] ?? '' ),
					'course_id'     => (int) $ctx['course_id'],
					'unit_id'       => (int) $ctx['unit_id'],
					'occurrence_id' => (int) $ctx['occurrence_id'],
					'invitation_id' => $invitation_id,
					'invitee_id'    => $invitee_id,
					'answer'        => $slug,
					'source'        => $from,
				)
			);
		}
	}

	private static function yes_action( array $ctx, AnswerSource $source, Actor $actor ): string {
		$action  = YesAction::tryFrom( (int) $ctx['yes_action'] ) ?? YesAction::NONE;
		$user_id = (int) $ctx['user_id'];
		if ( YesAction::NONE === $action ) {
			return '';
		}
		if ( $user_id <= 0 ) {
			return 'register';
		}
		if ( YesAction::JOIN_COHORT === $action ) {
			return self::join_cohort( $user_id, (int) ( $ctx['target_cohort_id'] ?? 0 ), (int) $ctx['invitee_id'], (int) $ctx['invitation_id'], AnswerSource::ADMIN === $source ? $actor : null );
		}
		return YesAction::ENROL === $action ? self::enrol( $user_id, (int) $ctx['course_id'] ) : '';
	}

	public static function join_cohort( int $user_id, int $cohort_id, int $invitee_id = 0, int $invitation_id = 0, ?Actor $staff = null ): string {
		$refused = null === $staff ? '' : 'not_allowed';
		Services::cohort_repo()->forget();
		$cohort = Services::cohort_repo()->get( $cohort_id );
		if ( null === $cohort || ! $cohort->is_active() || $user_id <= 0 ) {
			return $refused;
		}
		if ( ProtectedAccounts::is_protected( $user_id ) ) {
			return $refused;
		}
		if ( ! self::author_manages( $invitation_id, $cohort->org_id ) ) {
			return null === $staff ? '' : 'author';
		}
		try {
			$joined = (bool) Transaction::run( static fn(): bool => self::join_locked( $user_id, $cohort, $staff ) );
		} catch ( DomainError $e ) {
			$reason = (string) ( $e->data['reason'] ?? '' );
			if ( ErrorCode::FULL === $e->error || 'seats' === $reason || 'unit_seats' === $reason ) {
				return 'full_course';
			}
			return null !== $staff && in_array( $e->error, array( ErrorCode::NOT_A_MEMBER, ErrorCode::MEMBER_ELSEWHERE ), true ) ? 'not_member' : $refused;
		}
		Services::cohort_repo()->forget();
		if ( ! $joined ) {
			return 'member';
		}
		if ( $cohort->is_programme() ) {
			do_action( 'rooster_lms_rsvp_join_cohort', $invitee_id, $cohort->id, $user_id, $invitation_id );
		}
		return 'joined';
	}

	private static function join_locked( int $user_id, Cohort $cohort, ?Actor $staff ): bool {
		$actor   = $staff ?? Actor::system();
		$learner = MemberRole::LEARNER->value;
		Services::people()->lock( $user_id );
		$roles = null;
		foreach ( Db::rows( 'SELECT org_id, roles FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY org_id FOR UPDATE', Db::table( 'org_members' ), $user_id ) as $row ) {
			if ( (int) $row['org_id'] === $cohort->org_id ) {
				$roles = (int) $row['roles'];
			}
		}
		if ( null === $roles ) {
			if ( null !== $staff ) {
				DomainError::raise( ErrorCode::NOT_A_MEMBER );
			}
			Services::members()->add( $cohort->org_id, $user_id, $learner, $actor );
		} elseif ( 0 === ( $roles & $learner ) ) {
			Services::members()->set_roles( $cohort->org_id, $user_id, $roles | $learner, $actor );
		}
		if ( $cohort->is_programme() ) {
			return Services::cohorts()->join( $cohort->id, array( $user_id ), $actor )->learners > 0;
		}
		$granted = null !== Db::value( 'SELECT id FROM %i WHERE org_id = %d AND user_id = %d AND course_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $cohort->org_id, $user_id, $cohort->course_id );
		if ( ! $granted ) {
			Db::value( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $cohort->org_id );
			Services::capacity()->assert_place_locked( $cohort->course_id, $user_id );
			Services::grants()->grant( $cohort->org_id, $user_id, $cohort->course_id, GrantSource::MANUAL, $actor );
		}
		return Services::cohorts()->assign( $cohort->org_id, $cohort->id, array( $user_id ), $actor )->learners > 0;
	}

	private static function author_manages( int $invitation_id, int $org_id ): bool {
		$inv = $invitation_id > 0 ? InvitationRepository::get( $invitation_id ) : null;
		if ( null === $inv || $inv->created_by <= 0 ) {
			return true;
		}
		return OrgScope::for_user( $inv->created_by )->can_manage( $org_id );
	}

	public static function staff_note( string $outcome ): string {
		return match ( $outcome ) {
			'joined' => __( 'They are now a member of the cohort.', 'rooster-lms' ),
			'member' => __( 'They were a member of the cohort already.', 'rooster-lms' ),
			'full_course' => __( 'Not added to the cohort: there is no place left in the course or the organisation.', 'rooster-lms' ),
			'not_member' => __( 'Not added to the cohort: they are not a member of the cohort\'s organisation. Their own "yes" adds them, or add them to the organisation first.', 'rooster-lms' ),
			'author' => __( 'Not added to the cohort: the person who wrote this invitation no longer manages the cohort\'s organisation.', 'rooster-lms' ),
			'not_allowed' => __( 'Not added to the cohort: you may not change this person\'s membership, or the cohort is closed.', 'rooster-lms' ),
			default => '',
		};
	}

	private static function pending_outcome( array $ctx ): string {
		$action = YesAction::tryFrom( (int) $ctx['yes_action'] ) ?? YesAction::NONE;
		return YesAction::NONE !== $action && (int) $ctx['user_id'] <= 0 ? 'register' : '';
	}

	public static function enrol( int $user_id, int $course_id ): string {
		if ( array() !== Services::grant_repo()->active_for( $user_id, $course_id ) ) {
			return '';
		}
		$free = self::is_free( $course_id );
		try {
			if ( ! $free && 0 === Services::capacity()->remaining( $course_id ) ) {
				return 'full_course';
			}
			Services::grants()->grant( 0, $user_id, $course_id, $free ? GrantSource::SELF : GrantSource::MANUAL, Actor::system() );
			return 'enrolled';
		} catch ( DomainError $e ) {
			return ErrorCode::FULL === $e->error ? 'full_course' : '';
		}
	}

	public static function is_free( int $course_id ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || EnrolPolicy::OPEN !== $course->enrol_policy ) {
			return false;
		}
		foreach ( Services::offers()->for_target( OfferTarget::COURSE, $course_id ) as $offer ) {
			if ( OfferState::ACTIVE === $offer->state ) {
				return false;
			}
		}
		return true;
	}

	public static function register_guest( string $token, string $secret, array $consents ): string {
		$ctx = self::resolve( $token );
		if ( null === $ctx || ! self::open( $ctx ) || ! Tokens::secret_ok( (string) $ctx['token_hash'], $secret ) || (int) $ctx['user_id'] > 0
			|| RsvpAnswer::YES->value !== (int) $ctx['answer'] || YesAction::NONE->value === (int) $ctx['yes_action'] || '' === (string) $ctx['email'] ) {
			return 'invalid';
		}
		$email = (string) $ctx['email'];
		if ( false !== email_exists( $email ) ) {
			return 'exists';
		}
		$form  = Services::registration_forms()->default_form();
		$given = array();
		foreach ( array( 'privacy', 'terms', 'offers' ) as $key ) {
			$rule = (array) ( $form->consents[ $key ] ?? array() );
			if ( empty( $rule['shown'] ) ) {
				continue;
			}
			$given[ $key ] = ! empty( $consents[ $key ] );
			if ( ! empty( $rule['required'] ) && ! $given[ $key ] ) {
				return 'consent';
			}
		}
		$lang    = (string) $ctx['invitee_lang'];
		$lang    = '' !== $lang ? $lang : Names::default_language();
		$payload = array(
			'first_name'    => (string) $ctx['first_name'],
			'last_name'     => self::guest_last_name( (int) $ctx['invitee_id'] ),
			'password_hash' => '',
			'phone'         => '',
			'organisation'  => '',
			'job_role'      => '',
			'consents'      => $given,
			'consented_at'  => Clock::now(),
			'privacy_page'  => true === ( $given['privacy'] ?? null ) ? Fields::privacy_page_id() : 0,
			'terms_page'    => true === ( $given['terms'] ?? null ) ? Fields::terms_page_id() : 0,
			'lang'          => $lang,
			'variant'       => '',
			'extras'        => array( 'invitation_id' => (int) $ctx['invitation_id'] ),
		);
		$pending = Services::registration_pending()->create( $email, $payload, $form );
		Mails::confirm( $email, $pending, (string) $ctx['first_name'], $lang );
		return 'link_sent';
	}

	public static function allow_confirm( $allowed, $email = '', $extras = array() ) {
		$invitation = is_array( $extras ) ? (int) ( $extras['invitation_id'] ?? 0 ) : 0;
		if ( true === $allowed || $invitation <= 0 || '' === (string) $email ) {
			return $allowed;
		}
		$inv = InvitationRepository::get( $invitation );
		if ( null === $inv || $inv->is_cancelled() || YesAction::NONE === $inv->yes_action ) {
			return $allowed;
		}
		$yes = Db::value( 'SELECT /* outside-tx */ 1 FROM %i WHERE invitation_id = %d AND email_hash = %s AND user_id = 0 AND answer = %d', Db::table( 'invitees' ), $inv->id, Tokens::email_hash( (string) $email ), RsvpAnswer::YES->value );
		return null !== $yes ? true : $allowed;
	}

	public static function on_registered( $user_id, $form_id = 0, $flow_id = 0, $data = array() ): void {
		unset( $form_id, $flow_id );
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		global $wpdb;
		$hash = Tokens::email_hash( (string) $user->user_email );
		$rows = Db::rows( 'SELECT /* outside-tx */ i.id, i.invitation_id, i.answer, i.state AS invitee_state, i.email, v.course_id, v.yes_action, v.state, v.kind, v.target_cohort_id FROM %i i JOIN %i v ON v.id = i.invitation_id WHERE i.email_hash = %s AND i.user_id = 0', Db::table( 'invitees' ), Db::table( 'invitations' ), $hash );
		if ( array() === $rows ) {
			return;
		}
		foreach ( $rows as $row ) {
			if ( InviteeState::SUPPRESSED->value === (int) $row['invitee_state'] && \RoosterLMS\Consent\OffersConsent::YES !== Services::consent()->of( (int) $user->ID )['offers'] ) {
				Services::people()->sync( (int) $user->ID );
				Services::consent()->set_offers( (int) $user->ID, false, \RoosterLMS\Consent\ConsentSource::UNSUBSCRIBE, Actor::system() );
				break;
			}
		}
		$verified = ( is_array( $data ) && true === ( $data['verified'] ?? null ) ) || VerifiedEmail::is_verified( (int) $user->ID );
		$rows     = array_values( array_filter( $rows, static fn( array $r ): bool => '' !== (string) $r['email'] ) );
		if ( ! $verified || array() === $rows ) {
			return;
		}
		$ids = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$listed = SqlPart::of( 'source IN (%d, %d)', InviteeSource::CSV->value, InviteeSource::EXTERNAL->value );
		Db::query( SqlPart::of( 'UPDATE %i SET user_id = %d, ', Db::table( 'invitees' ), (int) $user->ID )->add( 'email = IF( ' )->add( $listed )->add( ", email, '' ), first_name = IF( " )->add( $listed )->add( ", first_name, '' ), last_name = IF( " )->add( $listed )->add( ", last_name, '' )" )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ) );
		if ( array() !== array_filter( $rows, static fn( array $r ): bool => InvitationKind::INTEREST->value === (int) $r['kind'] ) && \RoosterLMS\Consent\OffersConsent::NOT_ASKED === Services::consent()->of( (int) $user->ID )['offers'] ) {
			Services::people()->sync( (int) $user->ID );
			Services::consent()->set_offers( (int) $user->ID, true, \RoosterLMS\Consent\ConsentSource::EVENTS, Actor::system() );
		}
		foreach ( $rows as $row ) {
			if ( RsvpAnswer::YES->value === (int) $row['answer'] && YesAction::ENROL->value === (int) $row['yes_action'] && InvitationState::CANCELLED->value !== (int) $row['state'] ) {
				self::enrol( (int) $user->ID, (int) $row['course_id'] );
			}
			if ( RsvpAnswer::YES->value === (int) $row['answer'] && YesAction::JOIN_COHORT->value === (int) $row['yes_action'] && InvitationState::CANCELLED->value !== (int) $row['state'] ) {
				self::join_cohort( (int) $user->ID, (int) $row['target_cohort_id'], (int) $row['id'], (int) $row['invitation_id'] );
			}
		}
	}

	public static function stop_guest( string $token ): bool {
		if ( ! Tokens::well_formed( $token ) ) {
			return false;
		}
		$hash = Tokens::hash( $token );
		$row  = Db::row( 'SELECT /* outside-tx */ id, user_id, token_hash FROM %i WHERE token_hash = %s LIMIT 1', Db::table( 'invitees' ), $hash );
		if ( null === $row || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return false;
		}
		if ( (int) $row['user_id'] > 0 ) {
			Services::consent()->set_offers( (int) $row['user_id'], false, \RoosterLMS\Consent\ConsentSource::UNSUBSCRIBE, Actor::system() );
			return true;
		}
		Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'invitees' ), InviteeState::SUPPRESSED->value, (int) $row['id'] );
		return true;
	}

	public static function stopped( string $token ): bool {
		$row = Tokens::well_formed( $token ) ? Db::row( 'SELECT /* outside-tx */ user_id, state, email_hash FROM %i WHERE token_hash = %s LIMIT 1', Db::table( 'invitees' ), Tokens::hash( $token ) ) : null;
		if ( null === $row ) {
			return false;
		}
		if ( (int) $row['user_id'] > 0 ) {
			return \RoosterLMS\Consent\OffersConsent::NO === Services::consent()->of( (int) $row['user_id'] )['offers'];
		}
		return InviteeState::SUPPRESSED->value === (int) $row['state'];
	}

	private static function lesson_end( int $occurrence_id ): string {
		if ( $occurrence_id <= 0 ) {
			return '';
		}
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		return null === $o ? '' : $o->ends_at;
	}

	private static function guest_last_name( int $invitee_id ): string {
		return (string) Db::value( 'SELECT /* outside-tx */ last_name FROM %i WHERE id = %d', Db::table( 'invitees' ), $invitee_id );
	}
}
