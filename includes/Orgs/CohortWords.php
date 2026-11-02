<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class CohortWords {

	public static function singular( Org|int $org ): ?string {
		return UnitLabels::cohort_word( $org, false );
	}

	public static function plural( Org|int $org ): ?string {
		return UnitLabels::cohort_word( $org, true );
	}

	public static function kind( Org|int $org, bool $programme ): ?string {
		$word = self::singular( $org );
		if ( null === $word ) {
			return null;
		}
		return $programme
			/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (a programme cohort). */
			? sprintf( _x( '%s (programme)', 'cohort kind', 'rooster-lms' ), $word )
			/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (a course intake). */
			: sprintf( _x( '%s (course)', 'cohort kind', 'rooster-lms' ), $word );
	}

	public static function add( Org|int $org ): ?string {
		$word = self::singular( $org );
		/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (after the colon). */
		return null === $word ? null : sprintf( __( 'Add: %s', 'rooster-lms' ), $word );
	}

	public static function members( Org|int $org ): ?string {
		$word = self::singular( $org );
		/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (in parentheses). */
		return null === $word ? null : sprintf( __( 'Members (%s)', 'rooster-lms' ), $word );
	}

	public static function panel_texts( Org|int $org ): array {
		$word = self::singular( $org );
		if ( null === $word ) {
			return array();
		}
		return array(
			/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (in parentheses). */
			'targetCohort' => sprintf( __( 'Joined on a “yes” (%s)', 'rooster-lms' ), $word ),
			/* translators: 1: the cohort's name (filled in by the page); 2: the organisation's own word for a cohort, e.g. "Intake year", as written (in parentheses). */
			'joinsCohort'  => sprintf( __( 'A “yes” joins %1$s (%2$s).', 'rooster-lms' ), '%s', $word ),
		);
	}

	public static function rsvp( Org|int $org, string $done ): ?string {
		$word = self::singular( $org );
		if ( null === $word ) {
			return null;
		}
		return 'member' === $done
			/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (in parentheses). */
			? sprintf( __( 'Thank you. You are already a member (%s).', 'rooster-lms' ), $word )
			/* translators: %s: the organisation's own word for a cohort, e.g. "Intake year", as written (in parentheses). */
			: sprintf( __( 'Thank you. You are now a member (%s).', 'rooster-lms' ), $word );
	}
}
