<?php

namespace RoosterLMS\Points;

defined( 'ABSPATH' ) || exit;

enum PointsEvent: int {
	case REGISTERED           = 1;
	case COURSE_ENROLLED      = 2;
	case LESSON_PASSED        = 3;
	case QUIZ_PASSED          = 4;
	case PERFECT_QUIZ         = 5;
	case ASSIGNMENT_PASSED    = 6;
	case COURSE_COMPLETED     = 7;
	case CERTIFICATE_ISSUED   = 8;
	case GROUP_JOINED         = 9;
	case FRIENDSHIP           = 10;
	case AFFILIATE_REGISTERED = 11;
	case AFFILIATE_PURCHASE   = 12;
	case SPENT                = 13;
	case ADJUSTMENT           = 14;
	case ATTENDANCE_CERTIFICATE = 15;

	public static function live(): array {
		return array( self::REGISTERED, self::COURSE_ENROLLED, self::LESSON_PASSED, self::QUIZ_PASSED, self::PERFECT_QUIZ, self::ASSIGNMENT_PASSED, self::COURSE_COMPLETED, self::CERTIFICATE_ISSUED, self::ATTENDANCE_CERTIFICATE, self::GROUP_JOINED );
	}

	public function slug(): string {
		return match ( $this ) {
			self::REGISTERED           => 'registered',
			self::COURSE_ENROLLED      => 'course_enrolled',
			self::LESSON_PASSED        => 'lesson_passed',
			self::QUIZ_PASSED          => 'quiz_passed',
			self::PERFECT_QUIZ         => 'perfect_quiz',
			self::ASSIGNMENT_PASSED    => 'assignment_passed',
			self::COURSE_COMPLETED     => 'course_completed',
			self::CERTIFICATE_ISSUED   => 'certificate_issued',
			self::GROUP_JOINED         => 'group_joined',
			self::FRIENDSHIP           => 'friendship',
			self::AFFILIATE_REGISTERED => 'affiliate_registered',
			self::AFFILIATE_PURCHASE   => 'affiliate_purchase',
			self::SPENT                => 'spent',
			self::ADJUSTMENT           => 'adjustment',
			self::ATTENDANCE_CERTIFICATE => 'attendance_certificate',
		};
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function slugs(): array {
		return array_map( static fn( self $e ): string => $e->slug(), self::cases() );
	}

	public function default_points(): int {
		return match ( $this ) {
			self::REGISTERED, self::COURSE_ENROLLED => 50,
			self::ASSIGNMENT_PASSED, self::COURSE_COMPLETED, self::CERTIFICATE_ISSUED => 25,
			self::QUIZ_PASSED, self::PERFECT_QUIZ => 15,
			self::LESSON_PASSED, self::ATTENDANCE_CERTIFICATE => 10,
			self::GROUP_JOINED => 5,
			default => 0,
		};
	}

	public function ms_key(): string {
		return match ( $this ) {
			self::REGISTERED           => 'user_registered',
			self::COURSE_ENROLLED      => 'course_purchased',
			self::LESSON_PASSED        => 'lesson_passed',
			self::QUIZ_PASSED          => 'quiz_passed',
			self::PERFECT_QUIZ         => 'perfect_quiz',
			self::ASSIGNMENT_PASSED    => 'assignment_passed',
			self::COURSE_COMPLETED     => 'certificate_received',
			self::GROUP_JOINED         => 'group_joined',
			self::FRIENDSHIP           => 'friends_friendship_accepted',
			self::AFFILIATE_REGISTERED => 'user_registered_affiliate',
			self::AFFILIATE_PURCHASE   => 'course_purchased_affiliate',
			self::SPENT                => 'course_bought',
			default                    => '',
		};
	}

	public static function from_ms_key( string $key ): ?self {
		if ( '' === $key ) {
			return null;
		}
		foreach ( self::cases() as $case ) {
			if ( $case->ms_key() === $key ) {
				return $case;
			}
		}
		return null;
	}

	public function object(): PointsObject {
		return match ( $this ) {
			self::REGISTERED, self::AFFILIATE_REGISTERED => PointsObject::USER,
			self::COURSE_ENROLLED, self::COURSE_COMPLETED, self::AFFILIATE_PURCHASE, self::SPENT => PointsObject::COURSE,
			self::LESSON_PASSED, self::QUIZ_PASSED, self::PERFECT_QUIZ, self::ASSIGNMENT_PASSED => PointsObject::UNIT,
			self::CERTIFICATE_ISSUED, self::ATTENDANCE_CERTIFICATE => PointsObject::CERTIFICATE,
			self::GROUP_JOINED => PointsObject::COHORT,
			self::FRIENDSHIP, self::ADJUSTMENT => PointsObject::NONE,
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::REGISTERED           => __( 'Registration', 'rooster-lms' ),
			self::COURSE_ENROLLED      => __( 'Course enrolment', 'rooster-lms' ),
			self::LESSON_PASSED        => __( 'Lesson completed', 'rooster-lms' ),
			self::QUIZ_PASSED          => __( 'Quiz passed', 'rooster-lms' ),
			self::PERFECT_QUIZ         => __( 'Quiz passed with 100%', 'rooster-lms' ),
			self::ASSIGNMENT_PASSED    => __( 'Assignment passed', 'rooster-lms' ),
			self::COURSE_COMPLETED     => __( 'Course completed', 'rooster-lms' ),
			self::CERTIFICATE_ISSUED   => __( 'Course certificate received', 'rooster-lms' ),
			self::GROUP_JOINED         => __( 'Group joined', 'rooster-lms' ),
			self::FRIENDSHIP           => __( 'Friendship accepted', 'rooster-lms' ),
			self::AFFILIATE_REGISTERED => __( 'Registration through your link', 'rooster-lms' ),
			self::AFFILIATE_PURCHASE   => __( 'Purchase through your link', 'rooster-lms' ),
			self::SPENT                => __( 'Points spent on a course', 'rooster-lms' ),
			self::ADJUSTMENT           => __( 'Adjustment', 'rooster-lms' ),
			self::ATTENDANCE_CERTIFICATE => __( 'Certificate of attendance received', 'rooster-lms' ),
		};
	}
}
