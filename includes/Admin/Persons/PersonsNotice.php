<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class PersonsNotice {

	public const ARG = 'rl_pe_notice';

	public const COUNT = 'rl_pe_n';

	private const SUCCESS = array( 'person_saved', 'person_created', 'group_saved', 'group_created', 'vocab_saved', 'vocab_created', 'vocab_ordered', 'group_ordered', 'persons_published', 'persons_drafted', 'persons_linked', 'persons_tagged', 'tile_saved' );

	private const WARNING = array( 'nothing', 'partly', 'members_created' );

	public static function of_error( DomainError $e ): string {
		$reason = is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '';
		if ( ErrorCode::INVALID === $e->error && '' !== $reason && null !== self::text( 'invalid_' . $reason ) ) {
			return 'invalid_' . $reason;
		}
		return $e->error->value;
	}

	public static function url( string $url, string $key, int $count = 0 ): string {
		$args = array( self::ARG => $key );
		if ( $count > 0 ) {
			$args[ self::COUNT ] = $count;
		}
		return add_query_arg( $args, remove_query_arg( array( self::ARG, self::COUNT, Notices::ARG ), $url ) );
	}

	public static function current(): string {
		$key = Request::key( self::ARG );
		if ( '' === $key ) {
			$free = Request::notice();
			return '' === $free ? '' : Notices::html( $free, Request::notice_counts() );
		}
		return self::html( $key, Request::int( self::COUNT ) );
	}

	public static function html( string $key, int $count = 0 ): string {
		$text = self::text( $key, $count );
		if ( null === $text ) {
			$code = ErrorCode::tryFrom( $key );
			$text = null === $code ? null : $code->message();
		}
		if ( null === $text ) {
			return '';
		}
		$type = in_array( $key, self::SUCCESS, true ) ? 'success' : ( in_array( $key, self::WARNING, true ) ? 'warning' : 'error' );
		return Notices::message_html( $type, $text );
	}

	public static function text( string $key, int $count = 0 ): ?string {
		$n = max( 0, $count );
		return match ( $key ) {
			'person_saved' => __( 'Person saved.', 'rooster-lms' ),
			'person_created' => __( 'Person added.', 'rooster-lms' ),
			'group_saved' => _x( 'Committee saved.', 'persons', 'rooster-lms' ),
			'group_created' => _x( 'Committee added.', 'persons', 'rooster-lms' ),
			'group_ordered' => __( 'Order saved.', 'rooster-lms' ),
			'vocab_saved' => __( 'Saved.', 'rooster-lms' ),
			'vocab_created' => __( 'Added.', 'rooster-lms' ),
			'vocab_ordered' => __( 'Order saved.', 'rooster-lms' ),
			'tile_saved' => __( 'Persons saved.', 'rooster-lms' ),
			'nothing' => __( 'Nothing changed.', 'rooster-lms' ),
			/* translators: %s: number of persons. */
			'persons_published' => sprintf( _n( '%s person published.', '%s persons published.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of persons. */
			'persons_drafted' => sprintf( _n( '%s person made a draft.', '%s persons made drafts.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of persons. */
			'persons_linked' => sprintf( _n( '%s person added to the committee.', '%s persons added to the committee.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of persons. */
			'persons_tagged' => sprintf( _n( 'Speciality added to %s person.', 'Speciality added to %s persons.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of persons. */
			'members_created' => sprintf( _n( 'Committee saved. %s new person was added as a draft: complete the profile and publish it.', 'Committee saved. %s new persons were added as drafts: complete their profiles and publish them.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of items not changed. */
			'partly' => sprintf( _n( 'Done, except for %s item you may not change.', 'Done, except for %s items you may not change.', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			'conflict', ErrorCode::CONFLICT->value => __( 'Someone else changed this since you opened it. Reload to see their changes, then make yours again.', 'rooster-lms' ),
			'invalid_family_name' => __( 'The person needs a family name.', 'rooster-lms' ),
			'invalid_given_name' => __( 'The given name is too long.', 'rooster-lms' ),
			'invalid_email' => __( 'The contact e-mail address is not valid.', 'rooster-lms' ),
			'invalid_user_linked' => __( 'That account already has another person\'s profile.', 'rooster-lms' ),
			'invalid_user_id' => __( 'No such account.', 'rooster-lms' ),
			'invalid_photo_id' => __( 'The photo is not an image of the media library.', 'rooster-lms' ),
			'invalid_links' => __( 'A link is not a web address.', 'rooster-lms' ),
			'invalid_files' => __( 'A file needs a title and a media file or a web address.', 'rooster-lms' ),
			'invalid_consent_at' => __( 'The consent date is not a valid date.', 'rooster-lms' ),
			'invalid_org_id' => __( 'Choose an organisation you manage.', 'rooster-lms' ),
			'invalid_name' => __( 'The name is missing or too long.', 'rooster-lms' ),
			'invalid_owner' => _x( 'Choose who owns the committee.', 'persons', 'rooster-lms' ),
			'invalid_type_id' => _x( 'That committee type does not exist.', 'persons', 'rooster-lms' ),
			'invalid_page_id' => __( 'Choose a published page.', 'rooster-lms' ),
			'invalid_rows' => __( 'One of the rows is not complete: check its dates (until must not be before from).', 'rooster-lms' ),
			'invalid_overlap' => __( 'The same person has the same role there twice in overlapping periods.', 'rooster-lms' ),
			'invalid_person' => __( 'One of the persons cannot be added here.', 'rooster-lms' ),
			'invalid_committee' => _x( 'That committee is archived: restore it before adding members.', 'persons', 'rooster-lms' ),
			'invalid_target' => __( 'Choose what to link the person to.', 'rooster-lms' ),
			'invalid_pending' => __( 'This part of Persons is not available yet.', 'rooster-lms' ),
			default => null,
		};
	}
}
