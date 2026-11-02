<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

class Privacy {

	public const KEY = 'rooster-lms-persons';

	public const PAGE = 20;

	public static function exporters( $exporters ) {
		if ( is_array( $exporters ) ) {
			$exporters[ self::KEY ] = array(
				'exporter_friendly_name' => __( 'Rooster LMS: public profiles (persons)', 'rooster-lms' ),
				'callback'               => array( self::class, 'export' ),
			);
		}
		return $exporters;
	}

	public static function erasers( $erasers ) {
		if ( is_array( $erasers ) ) {
			$erasers[ self::KEY ] = array(
				'eraser_friendly_name' => __( 'Rooster LMS: public profiles (persons)', 'rooster-lms' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}
		return $erasers;
	}

	public static function export( string $email, int $page = 1 ): array {
		$page = max( 1, $page );
		$ids  = self::person_ids( $email, self::PAGE + 1, ( $page - 1 ) * self::PAGE );
		$done = count( $ids ) <= self::PAGE;
		$ids  = array_slice( $ids, 0, self::PAGE );
		$data = array();
		if ( array() !== $ids ) {
			$repo    = Services::person_repo();
			$persons = $repo->get_many( $ids );
			$tags    = $repo->tags_of( $ids );
			$files   = $repo->files_of( $ids );
			$lang    = Names::default_language();
			foreach ( $persons as $person ) {
				$data[] = array(
					'group_id'          => self::KEY,
					'group_label'       => __( 'Rooster LMS: public profiles (persons)', 'rooster-lms' ),
					'group_description' => __( 'Public profiles of persons shown next to organisations, committees, courses and lessons.', 'rooster-lms' ),
					'item_id'           => self::KEY . '-' . $person->id,
					'data'              => self::items( $person, $tags[ $person->id ] ?? array(), $files[ $person->id ] ?? array(), $lang ),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	public static function erase( string $email, int $page = 1 ): array {
		unset( $page );
		$ids         = self::person_ids( $email, self::PAGE + 1, 0 );
		$done        = count( $ids ) <= self::PAGE;
		$removed     = 0;
		$retained    = 0;
		$attachments = 0;
		$kept        = 0;
		foreach ( array_slice( $ids, 0, self::PAGE ) as $id ) {
			try {
				$gone         = Services::persons()->delete( $id, Actor::system(), true );
				$attachments += $gone['attachments'];
				$kept        += (int) ( $gone['retained'] ?? 0 );
				++$removed;
			} catch ( DomainError $e ) {
				unset( $e );
				++$retained;
			}
		}
		$messages = array();
		if ( $removed > 0 ) {
			/* translators: 1: number of public profiles (persons) removed, 2: number of photos and files removed with them. */
			$messages[] = sprintf( _n( 'Removed %1$s public profile (person) and %2$s of its photos and files.', 'Removed %1$s public profiles (persons) and %2$s of their photos and files.', $removed, 'rooster-lms' ), number_format_i18n( $removed ), number_format_i18n( $attachments ) );
		}
		if ( $retained > 0 ) {
			/* translators: %s: number of public profiles (persons) that could not be removed. */
			$messages[] = sprintf( _n( '%s public profile (person) could not be removed.', '%s public profiles (persons) could not be removed.', $retained, 'rooster-lms' ), number_format_i18n( $retained ) );
		}
		if ( $kept > 0 ) {
			/* translators: %s: number of photos and files of erased public profiles (persons) that were kept. */
			$messages[] = sprintf( _n( '%s photo or file of the profiles was kept: it was not uploaded for the profile or is used elsewhere on the site.', '%s photos and files of the profiles were kept: they were not uploaded for the profiles or are used elsewhere on the site.', $kept, 'rooster-lms' ), number_format_i18n( $kept ) );
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $retained > 0 || $kept > 0,
			'messages'       => $messages,
			'done'           => $done || ( 0 === $removed ),
		);
	}

	public static function on_deleted_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			Services::persons()->forget_user( $user_id );
		}
	}

	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'This site shows public profiles of persons who are not (or not only) learners or instructors: members of committees, lecturers, staff. A profile holds a name, a position, a photo, links, specialities, a CV and files, and may be linked to the person\'s account. Profiles are shown only once published; a profile can be kept out of search engines or have no page of its own.', 'rooster-lms' ) . '</p>'
			. '<p>' . esc_html__( 'A private contact address may be stored with a profile; it is never shown. When the person asks for their data to be exported, the profile is included; when they ask for it to be erased, the profile, its pages and the photos and files nothing else uses are deleted. When the linked account is deleted, the profile stays, without the link.', 'rooster-lms' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Rooster LMS: public profiles', 'rooster-lms' ), wp_kses_post( $text ) );
	}

	private static function person_ids( string $email, int $limit, int $offset ): array {
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		global $wpdb;
		$sql = $user instanceof \WP_User
			? SqlPart::of( 'SELECT id FROM %i WHERE email = %s OR user_id = %d ORDER BY id LIMIT %d OFFSET %d', Db::table( 'persons' ), $email, (int) $user->ID, $limit, $offset )
			: SqlPart::of( 'SELECT id FROM %i WHERE email = %s ORDER BY id LIMIT %d OFFSET %d', Db::table( 'persons' ), $email, $limit, $offset );
		return array_map( 'intval', Db::col( $sql ) );
	}

	private static function items( Person $person, array $tags, array $files, string $lang ): array {
		$item  = static fn( string $name, $value ): array => array(
			'name'  => $name,
			'value' => (string) $value,
		);
		$items = array(
			$item( __( 'Profile ID', 'rooster-lms' ), $person->id ),
			$item( __( 'Given name', 'rooster-lms' ), $person->given_name ),
			$item( __( 'Family name', 'rooster-lms' ), $person->family_name ),
			$item( __( 'Honorific', 'rooster-lms' ), $person->honorific ),
			$item( __( 'Headline', 'rooster-lms' ), $person->headline ),
			$item( __( 'Address of the page', 'rooster-lms' ), Urls::profile( $person->slug, $lang ) ),
			$item( __( 'State', 'rooster-lms' ), $person->state->slug() ),
			$item( __( 'Has a page', 'rooster-lms' ), $person->has_page() ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
			$item( __( 'Hidden from search engines', 'rooster-lms' ), $person->noindex() ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
			$item( __( 'Contact e-mail (private)', 'rooster-lms' ), (string) $person->email ),
			$item( __( 'Consent to be shown', 'rooster-lms' ), (string) $person->consent_at ),
			$item( __( 'Linked account ID', 'rooster-lms' ), (string) $person->user_id ),
			$item( __( 'Created', 'rooster-lms' ), $person->created_at ),
			$item( __( 'Last changed', 'rooster-lms' ), $person->updated_at ),
		);
		if ( null !== $person->photo_id ) {
			$items[] = $item( __( 'Photo', 'rooster-lms' ), (string) wp_get_attachment_url( $person->photo_id ) );
		}
		foreach ( $person->links as $link ) {
			$items[] = $item( SocialKind::tryFrom( (string) $link['kind'] )?->label() ?? (string) $link['kind'], (string) $link['url'] );
		}
		$strings = Services::strings();
		foreach ( array( 'given_name', 'family_name', 'honorific', 'headline' ) as $field ) {
			foreach ( $strings->translations_of( TextObject::PERSON, $person->id, (string) $person->{$field}, $field ) as $other => $text ) {
				/* translators: 1: a field of a profile ("Family name"), 2: a language code. */
				$items[] = $item( sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), self::field_label( $field ), $other ), $text );
			}
		}
		foreach ( Services::person_repo()->post_ids( $person->id ) as $post_lang => $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			/* translators: %s: a language code. */
			$items[] = $item( sprintf( __( 'Summary (%s)', 'rooster-lms' ), $post_lang ), (string) $post->post_excerpt );
			/* translators: %s: a language code. */
			$items[] = $item( sprintf( __( 'CV (%s)', 'rooster-lms' ), $post_lang ), wp_strip_all_tags( (string) $post->post_content ) );
		}
		$names = Services::person_vocabularies()->names( Vocabulary::TAG, $tags, $lang );
		if ( array() !== $names ) {
			$items[] = $item( __( 'Specialities', 'rooster-lms' ), implode( ', ', $names ) );
		}
		foreach ( $files as $file ) {
			$url     = null !== $file->attachment_id ? (string) wp_get_attachment_url( $file->attachment_id ) : $file->url;
			$items[] = $item( '' !== $file->title ? $file->title : __( 'File', 'rooster-lms' ), $url );
		}
		$links   = Services::person_repo()->links_of( $person->id );
		$by_type = array();
		foreach ( $links as $link ) {
			$by_type[ $link->target_type->value ][] = $link->target_id;
		}
		$target_names = array();
		foreach ( $by_type as $value => $ids ) {
			$target_names[ $value ] = Targets::names( PersonTarget::from( (int) $value ), $ids, $lang );
		}
		$roles = Services::person_vocabularies()->names( Vocabulary::ROLE, array_map( static fn( PersonLink $l ): int => $l->role_id, $links ), $lang );
		foreach ( $links as $link ) {
			$parts   = array_filter(
				array(
					$link->target_type->label() . ' #' . $link->target_id . ': ' . ( $target_names[ $link->target_type->value ][ $link->target_id ] ?? '' ),
					'' !== $link->label ? $link->label : ( $roles[ $link->role_id ] ?? '' ),
					trim( (string) $link->starts_on . ' – ' . (string) $link->ends_on, ' –' ),
				)
			);
			$items[] = $item( __( 'Shown with', 'rooster-lms' ), implode( ' · ', $parts ) );
		}
		return $items;
	}

	private static function field_label( string $field ): string {
		return match ( $field ) {
			'given_name' => __( 'Given name', 'rooster-lms' ),
			'family_name' => __( 'Family name', 'rooster-lms' ),
			'honorific' => __( 'Honorific', 'rooster-lms' ),
			default => __( 'Headline', 'rooster-lms' ),
		};
	}
}
