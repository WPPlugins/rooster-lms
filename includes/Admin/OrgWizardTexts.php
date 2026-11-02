<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class OrgWizardTexts {

	public static function finding( string $code, int $count ): string {
		$count = max( 1, $count );
		$n     = Format::number( $count );
		return match ( $code ) {
			/* translators: %s: a number. */
			'category_linked'         => sprintf( _n( '%s chosen category already has an organisation: that organisation is used.', '%s chosen categories already have an organisation: those organisations are used.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'name_exists'             => sprintf( _n( '%s organisation with the same name already exists: it is used, not created again.', '%s organisations with the same names already exist: they are used, not created again.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'member_elsewhere'        => sprintf( _n( '%s person belongs to an organisation outside this run that does not allow several organisations: not added.', '%s people belong to an organisation outside this run that does not allow several organisations: not added.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'structure_needs_mapping' => sprintf( _n( '%s organisation is skipped: its units do not fit the template. Set it up on its Structure tab.', '%s organisations are skipped: their units do not fit the template. Set them up on their Structure tab.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'units_kept'              => sprintf( _n( '%s unit without a matching level in the template is kept under the nearest level.', '%s units without a matching level in the template are kept under the nearest level.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'no_courses'              => sprintf( _n( '%s chosen category has no published courses yet.', '%s chosen categories have no published courses yet.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'logo_kept'               => sprintf( _n( '%s organisation already has a logo: it is kept.', '%s organisations already have a logo: it is kept.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'template_kept'           => sprintf( _n( '%s organisation keeps the structure template the run applied.', '%s organisations keep the structure template the run applied.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'member_refused'          => sprintf( _n( '%s person could not be added (no free seat, a protected account or an organisation that is not active).', '%s people could not be added (no free seat, a protected account or an organisation that is not active).', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'link_failed'             => sprintf( _n( '%s category could not be linked to its organisation: new courses in it do not join the catalogue by themselves.', '%s categories could not be linked to their organisations: new courses in them do not join the catalogues by themselves.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'catalogue_failed'        => sprintf( _n( 'The courses of %s category could not be added to the catalogue.', 'The courses of %s categories could not be added to the catalogues.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'create_failed'           => sprintf( _n( '%s organisation could not be created.', '%s organisations could not be created.', $count, 'rooster-lms' ), $n ),
			/* translators: %s: a number. */
			'multi_org_kept'          => sprintf( _n( '%s organisation still allows several organisations per person: it changed after the run.', '%s organisations still allow several organisations per person: they changed after the run.', $count, 'rooster-lms' ), $n ),
			default                   => sanitize_key( $code ) . ': ' . $n,
		};
	}

	public static function tone( string $code ): string {
		return in_array( $code, array( 'member_elsewhere', 'structure_needs_mapping', 'no_courses', 'member_refused', 'link_failed', 'catalogue_failed', 'create_failed', 'multi_org_kept' ), true ) ? 'warning' : 'info';
	}

	public static function refusal( string $reason ): string {
		return match ( $reason ) {
			'changed'           => __( 'It changed after the run, so it is left as it is.', 'rooster-lms' ),
			'has_members_since' => __( 'Members joined it after the run, so it is left as it is.', 'rooster-lms' ),
			'deleted'           => __( 'It was deleted after the run.', 'rooster-lms' ),
			default             => sanitize_key( $reason ),
		};
	}

	public static function action_badge( string $action ): string {
		return match ( $action ) {
			'create' => \RoosterLMS\UI\Ui::badge( __( 'Create', 'rooster-lms' ), 'success sm' ),
			'link'   => \RoosterLMS\UI\Ui::badge( __( 'Use existing', 'rooster-lms' ), 'info sm' ),
			'apply'  => \RoosterLMS\UI\Ui::badge( __( 'Apply template', 'rooster-lms' ), 'warning sm' ),
			default  => \RoosterLMS\UI\Ui::badge( sanitize_key( $action ), 'secondary sm' ),
		};
	}

	public static function error( string $key ): string {
		$text = match ( $key ) {
			'template'      => __( 'Choose the kind of organisations first.', 'rooster-lms' ),
			'path'          => __( 'Choose where the organisations come from.', 'rooster-lms' ),
			'empty'         => __( 'Choose at least one organisation, category or name.', 'rooster-lms' ),
			'category'      => __( 'A chosen course category is not a top-level category with published courses any more. Choose again.', 'rooster-lms' ),
			'org'           => __( 'A chosen organisation is not there any more. Choose again.', 'rooster-lms' ),
			'names'         => __( 'Type at least one name, one per line.', 'rooster-lms' ),
			'names_expired' => __( 'The names you typed are no longer held. Type them again.', 'rooster-lms' ),
			'not_finished'  => __( 'The run has not finished yet, so it cannot be undone.', 'rooster-lms' ),
			'undone'        => __( 'This run was already undone.', 'rooster-lms' ),
			'nothing'       => __( 'There is nothing left to undo: every organisation changed after the run.', 'rooster-lms' ),
			'busy'          => __( 'Another run of the wizard is still going. Wait until it ends, then start again.', 'rooster-lms' ),
			default         => '',
		};
		if ( '' !== $text ) {
			return $text;
		}
		$error = ErrorCode::tryFrom( $key );
		return null !== $error ? $error->message() : ErrorCode::INVALID->message();
	}

	public static function error_key( DomainError $e ): string {
		$reason = is_string( $e->data['reason'] ?? null ) ? sanitize_key( (string) $e->data['reason'] ) : '';
		return ErrorCode::INVALID === $e->error && '' !== $reason ? $reason : $e->error->value;
	}
}
