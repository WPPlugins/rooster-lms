<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Persons\PersonService;
use RoosterLMS\Persons\SocialKind;
use RoosterLMS\Persons\TextPosts;

defined( 'ABSPATH' ) || exit;

final class InstructorProfilesStep extends LpStep {

	private const KEYS = array( 'first_name', 'last_name', 'description', '_lp_extra_info', '_lp_profile_picture', '_requested_become_teacher' );

	private const SOCIAL = array(
		'facebook'  => SocialKind::FACEBOOK,
		'twitter'   => SocialKind::X,
		'x'         => SocialKind::X,
		'linkedin'  => SocialKind::LINKEDIN,
		'instagram' => SocialKind::INSTAGRAM,
		'youtube'   => SocialKind::YOUTUBE,
		'website'   => SocialKind::WEBSITE,
	);

	public function key(): string {
		return 'instructor_profiles';
	}

	protected function source_type(): string {
		return 'profile';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PERSON;
	}

	private function instructors( ImportContext $c ): array {
		global $wpdb;
		$posts = array();
		foreach ( Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) ) as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		$users = array();
		foreach ( Reader::posts( $posts ) as $post ) {
			$users[] = (int) $post['author'];
		}
		foreach ( Reader::meta_all( $posts, array( '_lp_co_teacher' ) ) as $meta ) {
			$users = array_merge( $users, Reader::id_list( $meta['_lp_co_teacher'] ?? array() ) );
		}
		foreach ( Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities', '%' . $wpdb->esc_like( '"lp_teacher"' ) . '%' ) as $row ) {
			$caps = RawReader::value( (string) $row['meta_value'] );
			if ( is_array( $caps ) && ! empty( $caps['lp_teacher'] ) ) {
				$users[] = (int) $row['user_id'];
			}
		}
		$users = array_keys( RawReader::existing_users( RawReader::ids( $users ) ) );
		sort( $users );
		return $users;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$from  = self::after_id( $after );
		$users = array_slice( array_values( array_filter( $this->instructors( $c ), static fn( int $u ): bool => $u > $from ) ), 0, $limit );
		$meta  = RawReader::user_meta( $users, self::KEYS );
		$out   = array();
		foreach ( $users as $user ) {
			$out[ $user ] = self::profile( $user, $meta[ $user ] ?? array() );
		}
		return $out;
	}

	public static function profile( int $user, array $meta ): array {
		$text   = static fn( string $key ): string => trim( html_entity_decode( wp_strip_all_tags( RawReader::str( $meta[ $key ] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$given  = $text( 'first_name' );
		$family = $text( 'last_name' );
		if ( '' === $given && '' === $family ) {
			$account                = get_userdata( $user );
			list( $given, $family ) = PersonService::split_name( false === $account ? '' : (string) $account->display_name );
		}
		if ( '' === $family ) {
			list( $given, $family ) = array( '', '' !== $given ? $given : 'User ' . $user );
		}
		$data     = array(
			'given_name'  => mb_substr( $given, 0, PersonService::NAME_MAX ),
			'family_name' => mb_substr( $family, 0, PersonService::NAME_MAX ),
			'user_id'     => $user,
			'state'       => 'published',
		);
		$findings = array();
		$bio      = $text( 'description' );
		if ( '' !== $bio ) {
			$data['summary'] = mb_substr( $bio, 0, TextPosts::SUMMARY_MAX );
			if ( mb_strlen( $bio ) > TextPosts::SUMMARY_MAX ) {
				$data['cv'] = TextPosts::clean_cv( wpautop( esc_html( $bio ) ) );
			}
		}
		$picture = RawReader::str( $meta['_lp_profile_picture'] ?? '' );
		if ( '' !== $picture ) {
			$uploads = wp_upload_dir( null, false );
			$url     = 1 === preg_match( '#^https?://#i', $picture ) ? $picture : trailingslashit( (string) $uploads['baseurl'] ) . ltrim( $picture, '/' );
			$photo   = (int) attachment_url_to_postid( $url );
			if ( $photo > 0 && wp_attachment_is_image( $photo ) ) {
				$data['photo_id'] = $photo;
			} else {
				$findings[] = 'profile_photo_not_in_library';
			}
		}
		$links = array();
		$extra = $meta['_lp_extra_info'] ?? array();
		foreach ( is_array( $extra ) ? $extra : array() as $network => $value ) {
			$kind = self::SOCIAL[ strtolower( (string) $network ) ] ?? null;
			$url  = esc_url_raw( RawReader::str( $value ), array( 'http', 'https' ) );
			if ( null === $kind || '' === $url ) {
				if ( '' !== RawReader::str( $value ) ) {
					$findings[] = 'profile_link_unusable';
				}
				continue;
			}
			$links[] = array(
				'kind' => $kind->value,
				'url'  => $url,
			);
		}
		if ( array() !== $links ) {
			$data['links'] = SocialKind::normalize( $links );
		}
		if ( Reader::yes( $meta['_requested_become_teacher'] ?? '' ) ) {
			$findings[] = 'teacher_request_not_imported';
		}
		return array(
			'data'     => $data,
			'findings' => $findings,
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$user   = (int) $key;
		$person = null !== $entry ? Services::person_repo()->get( $entry->object_id ) : null;
		if ( null === $entry && array() !== Services::person_repo()->for_users( array( $user ) ) ) {
			$this->totals( $c, array( 'existing' => 1 ) );
			return null;
		}
		if ( null === $person ) {
			$person = Services::persons()->create( (array) $data['data'], $c->actor );
		} else {
			$patch = (array) $data['data'];
			unset( $patch['user_id'], $patch['state'] );
			$person = Services::persons()->update( $person->id, $patch, $c->actor );
		}
		foreach ( (array) $data['findings'] as $finding ) {
			$this->finding( $c, (string) $finding, ImportObject::PERSON, $person->id, array( 'user' => $user ) );
		}
		return new LmsWrite( ImportObject::PERSON, $person->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::person_repo()->get( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$done = array();
		foreach ( $entries as $entry ) {
			if ( null !== Services::person_repo()->get( $entry->object_id ) ) {
				Services::persons()->delete( $entry->object_id, $c->actor );
			}
			$done[] = $entry->object_id;
		}
		return $done;
	}
}
