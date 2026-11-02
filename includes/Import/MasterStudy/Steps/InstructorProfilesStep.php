<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Persons\PersonService;
use RoosterLMS\Persons\SocialKind;
use RoosterLMS\Persons\TextPosts;

defined( 'ABSPATH' ) || exit;

final class InstructorProfilesStep extends BaseStep {

	private const KEYS = array( 'first_name', 'last_name', 'description', 'position', 'stm_lms_user_avatar', 'facebook', 'twitter', 'instagram', 'linkedin' );

	private const SOCIAL = array(
		'facebook'  => array( SocialKind::FACEBOOK, 'https://www.facebook.com/' ),
		'twitter'   => array( SocialKind::X, 'https://x.com/' ),
		'instagram' => array( SocialKind::INSTAGRAM, 'https://www.instagram.com/' ),
		'linkedin'  => array( SocialKind::LINKEDIN, 'https://www.linkedin.com/in/' ),
	);

	public function key(): string {
		return 'instructor_profiles';
	}

	private static function users( int $after, int $limit ): array {
		$out = array();
		foreach ( self::instructors() as $user ) {
			if ( $user > $after ) {
				$out[] = $user;
				if ( count( $out ) >= max( 1, $limit ) ) {
					break;
				}
			}
		}
		return $out;
	}

	public static function instructors(): array {
		global $wpdb;
		$course = SqlPart::of( "p.post_status NOT IN ('auto-draft', 'trash') AND ( p.post_type = %s OR ( p.post_type = %s AND EXISTS ( SELECT 1 FROM %i a WHERE a.source_lms = %s AND a.source_type = 'post' AND a.object_type = %d AND a.object_id = p.ID ) ) )", Schema::COURSE, \RoosterLMS\Content\PostTypes::COURSE, Db::table( 'import_map' ), Schema::SOURCE, ImportObject::POST->value );
		$ids    = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT p.post_author FROM %i p WHERE p.post_author > 0 AND ', $wpdb->posts )->add( $course ) ) );
		foreach ( Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities', '%' . $wpdb->esc_like( '"stm_lms_instructor"' ) . '%' ) as $row ) {
			$caps = maybe_unserialize( (string) $row['meta_value'] );
			if ( is_array( $caps ) && ! empty( $caps['stm_lms_instructor'] ) ) {
				$ids[] = (int) $row['user_id'];
			}
		}
		foreach ( Db::col( SqlPart::of( 'SELECT m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key IN (%s, %s) AND ', $wpdb->postmeta, $wpdb->posts, Schema::COURSE_CO_TEACHERS, Schema::COURSE_CO_TEACHER )->add( $course ) ) as $value ) {
			$value = maybe_unserialize( (string) $value );
			foreach ( is_array( $value ) ? $value : array( $value ) as $user ) {
				$ids[] = Reader::int( $user );
			}
		}
		$ids = array_keys( Reader::existing_users( Reader::ids( $ids ) ) );
		sort( $ids );
		return $ids;
	}

	public static function profile( int $user, array $meta, bool $public ): array {
		$findings = array();
		$text     = static fn( string $key ): string => trim( html_entity_decode( GreekEntities::decode( wp_strip_all_tags( Reader::str( $meta[ $key ] ?? '' ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$given    = $text( 'first_name' );
		$family   = $text( 'last_name' );
		if ( '' === $given && '' === $family ) {
			$account                = get_userdata( $user );
			list( $given, $family ) = PersonService::split_name( false === $account ? '' : (string) $account->display_name );
		}
		if ( '' === $family ) {
			list( $given, $family ) = array( '', '' !== $given ? $given : 'User ' . $user );
		}
		$data = array(
			'given_name'  => mb_substr( $given, 0, PersonService::NAME_MAX ),
			'family_name' => mb_substr( $family, 0, PersonService::NAME_MAX ),
			'headline'    => mb_substr( $text( 'position' ), 0, PersonService::HEADLINE_MAX ),
			'user_id'     => $user,
			'state'       => $public ? 'published' : 'draft',
		);
		$bio = $text( 'description' );
		if ( '' !== $bio ) {
			$data['summary'] = mb_substr( $bio, 0, TextPosts::SUMMARY_MAX );
			if ( mb_strlen( $bio ) > TextPosts::SUMMARY_MAX ) {
				$data['cv'] = TextPosts::clean_cv( wpautop( esc_html( $bio ) ) );
			}
		}
		$avatar = Reader::str( $meta['stm_lms_user_avatar'] ?? '' );
		if ( '' !== $avatar ) {
			$photo = attachment_url_to_postid( $avatar );
			if ( $photo > 0 && wp_attachment_is_image( $photo ) ) {
				$data['photo_id'] = $photo;
			} else {
				$findings[] = 'profile_photo_not_in_library';
			}
		}
		$links = array();
		foreach ( self::SOCIAL as $key => $social ) {
			$value = Reader::str( $meta[ $key ] ?? '' );
			if ( '' === $value ) {
				continue;
			}
			if ( 1 !== preg_match( '#^https?://#i', $value ) ) {
				$handle = ltrim( $value, '@ ' );
				$value  = 1 === preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $handle ) ? $social[1] . $handle : '';
			}
			$url = '' === $value ? '' : esc_url_raw( $value, array( 'http', 'https' ) );
			if ( '' === $url ) {
				$findings[] = 'profile_link_unusable';
				continue;
			}
			$links[] = array(
				'kind' => $social[0]->value,
				'url'  => $url,
			);
		}
		if ( array() !== $links ) {
			$data['links'] = SocialKind::normalize( $links );
		}
		return array(
			'data'     => $data,
			'findings' => $findings,
		);
	}

	private static function public_profiles(): bool {
		$ms = get_option( Schema::OPT_MS_SETTINGS, array() );
		return ! is_array( $ms ) || ! array_key_exists( 'instructor_public_profile', $ms ) || Reader::flag( $ms['instructor_public_profile'] );
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$total    = 0;
		$existing = 0;
		$after    = 0;
		do {
			$users = self::users( $after, 500 );
			if ( array() === $users ) {
				break;
			}
			$after     = (int) end( $users );
			$total    += count( $users );
			$existing += count( Services::person_repo()->for_users( $users ) );
		} while ( true );
		return new StepCount(
			$total,
			array(
				'existing' => $existing,
				'public'   => self::public_profiles() ? 1 : 0,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$users = self::users( (int) $after, max( 1, $limit ) );
		if ( array() === $users ) {
			return null;
		}
		$meta    = Reader::user_meta( $users, self::KEYS );
		$entries = $this->entries( 'profile', $users );
		$persons = Services::person_repo()->for_users( $users );
		$public  = self::public_profiles();
		$sum     = array();
		$last    = null;
		foreach ( $users as $user ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last  = $user;
			$entry = $entries[ (string) $user ] ?? null;
			if ( null !== $entry && 0 === $entry->object_id ) {
				$sum['deleted_since'] = ( $sum['deleted_since'] ?? 0 ) + 1;
				continue;
			}
			$profile = self::profile( $user, $meta[ $user ] ?? array(), $public );
			$check   = self::checksum( $profile['data'] );
			if ( null === $entry && isset( $persons[ $user ] ) ) {
				$sum['existing'] = ( $sum['existing'] ?? 0 ) + 1;
				continue;
			}
			if ( null !== $entry && $entry->checksum === $check ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			try {
				if ( null === $entry ) {
					$person = Services::persons()->create( $profile['data'], $c->actor );
					$slot   = 'created';
				} else {
					$patch = $profile['data'];
					unset( $patch['user_id'], $patch['state'] );
					$person = Services::persons()->update( $entry->object_id, $patch, $c->actor );
					$slot   = 'updated';
				}
			} catch ( DomainError $e ) {
				$this->finding( $c, 'profile_refused', ImportObject::PERSON, $user, array( 'reason' => (string) ( $e->data['reason'] ?? $e->error->value ) ) );
				$sum['refused'] = ( $sum['refused'] ?? 0 ) + 1;
				continue;
			}
			$c->ledger->put( 'profile', (string) $user, ImportObject::PERSON, $person->id, $check, LedgerMode::COPIED, null, $c->run->id );
			foreach ( $profile['findings'] as $finding ) {
				$this->finding( $c, $finding, ImportObject::PERSON, $person->id, array( 'user' => $user ) );
				$sum[ $finding ] = ( $sum[ $finding ] ?? 0 ) + 1;
			}
			$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$run = $c->run->id;
		$out = $this->walk(
			$c,
			ImportObject::PERSON,
			$cursor,
			$deadline,
			static function ( array $entries ) use ( $c ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					if ( 'profile' !== $entry->source_type ) {
						continue;
					}
					if ( null !== Services::person_repo()->get( $entry->object_id ) ) {
						Services::persons()->delete( $entry->object_id, $c->actor );
					}
					$done[] = $entry->object_id;
				}
				$done[] = 0;
				return $done;
			}
		);
		if ( null === $out ) {
			$c->ledger->forget( $run, ImportObject::PERSON, array( 0 ) );
		}
		return $out;
	}
}
