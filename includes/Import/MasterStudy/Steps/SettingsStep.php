<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\LmsRm;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class SettingsStep extends BaseStep {

	private const NONE = '__rooster_lms_missing__';

	public function key(): string {
		return 'settings';
	}

	private static function base_from_rules( array $rules, string $query_var ): string {
		foreach ( $rules as $pattern => $target ) {
			if ( is_string( $target ) && str_contains( $target, '?' . $query_var . '=$matches[1]' ) && 1 === preg_match( '#^([^()\[\]?*+]+)/\(\[\^/\]\+\)#', (string) $pattern, $m ) ) {
				return trim( $m[1], '/' );
			}
		}
		return '';
	}

	public static function wanted(): array {
		global $wpdb;
		$rules  = get_option( 'rewrite_rules', array() );
		$rules  = is_array( $rules ) ? $rules : array();
		$ms     = get_option( Schema::OPT_MS_SETTINGS, array() );
		$ms     = is_array( $ms ) ? $ms : array();
		$course = self::base_from_rules( $rules, Schema::COURSE );
		if ( '' === $course ) {
			$page   = Reader::int( $ms['courses_page'] ?? 0 );
			$course = $page > 0 ? (string) get_post_field( 'post_name', $page ) : '';
			$course = '' !== $course ? $course : 'courses';
		}
		$category = self::base_from_rules( $rules, Schema::TAXONOMY );
		$category = '' !== $category ? $category : Schema::TAXONOMY;
		$lesson   = self::base_from_rules( $rules, Schema::LESSON );
		$lesson   = '' !== $lesson ? $lesson : Schema::LESSON;
		$portal   = Reader::int( get_option( Schema::OPT_PORTAL_PAGE, 0 ) );
		if ( $portal > 0 && ( 'page' !== get_post_type( $portal ) || 'publish' !== get_post_status( $portal ) ) ) {
			$portal = 0;
		}
		if ( 0 === $portal ) {
			$portal = (int) Db::value( 'SELECT ID FROM %i WHERE post_status = %s AND post_type = %s AND post_content LIKE %s ORDER BY ID LIMIT 1', $wpdb->posts, 'publish', 'page', '%' . $wpdb->esc_like( '[lms_company_portal' ) . '%' );
		}
		$users = array_map(
			'intval',
			Db::col( 'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s ORDER BY user_id', $wpdb->usermeta, Schema::USER_COMPANY )
		);
		$found = array();
		foreach ( array_chunk( $users, Reader::CHUNK ) as $chunk ) {
			foreach ( Reader::roles( $chunk ) as $roles ) {
				foreach ( array_intersect( $roles, Schema::LMS_RM_ROLES ) as $role ) {
					$found[ $role ] = true;
				}
			}
		}
		$extra = (array) Settings::get( 'manageable_roles_extra' );
		foreach ( array_keys( $found ) as $role ) {
			if ( ! ProtectedAccounts::role_is_site_level( $role ) && ! in_array( $role, $extra, true ) ) {
				$extra[] = $role;
			}
		}
		$out = array(
			'lms_portal_alias'       => true,
			'legacy_routes'          => array(
				'course'   => $course,
				'player'   => $course,
				'category' => $category,
				'lesson'   => $lesson,
			),
			'manageable_roles_extra' => array_values( $extra ),
			'learner_role'           => false,
		);
		if ( $portal > 0 ) {
			$out['portal_page_id'] = $portal;
		}
		$account = self::account_page();
		if ( $account > 0 ) {
			$out['account_page_id']          = $account;
			$out['legacy_routes']['account'] = (string) get_post_field( 'post_name', $account );
		}
		$out = array_merge( $out, self::ma_g_wanted( $ms ) );
		if ( LmsRm::feature( Schema::OPT_COURSE_VISIBILITY ) ) {
			$out['learner_own_courses'] = true;
		}
		return $out;
	}

	public static function account_page(): int {
		$ms   = get_option( Schema::OPT_MS_SETTINGS, array() );
		$page = is_array( $ms ) ? Reader::int( $ms['user_url'] ?? 0 ) : 0;
		return $page > 0 && 'page' === get_post_type( $page ) && 'publish' === get_post_status( $page ) ? $page : 0;
	}

	public function count( ImportContext $c ): StepCount {
		$wanted  = self::wanted();
		$current = Settings::all();
		$changes = 0;
		foreach ( $wanted as $key => $value ) {
			$changes += Settings::sanitize( array( $key => $value ) )[ $key ] === $current[ $key ] ? 0 : 1;
		}
		return new StepCount(
			count( $wanted ),
			array(
				'changes'     => $changes,
				'own_courses' => empty( $wanted['learner_own_courses'] ) ? 0 : 1,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$wanted = self::wanted();
		$sum    = self::checksum( $wanted );
		$entry  = $this->entry( 'setting', Settings::OPTION );
		if ( null !== $entry && $entry->checksum === $sum ) {
			$this->totals( $c, array( 'unchanged' => 1 ) );
			return null;
		}
		$raw  = get_option( Settings::OPTION, self::NONE );
		$prev = array(
			'exists' => self::NONE !== $raw,
			'value'  => self::NONE !== $raw ? $raw : null,
		);
		Settings::update( $wanted );
		foreach ( self::ma_g_unmapped( get_option( Schema::OPT_MS_SETTINGS, array() ) ) as $key => $value ) {
			$this->finding( $c, 'setting_not_mapped', ImportObject::SETTING, 1, array( 'key' => $key, 'value' => $value ) );
		}
		Transaction::run(
			static function () use ( $c, $sum, $prev ): void {
				$c->ledger->put( 'setting', Settings::OPTION, ImportObject::SETTING, 1, $sum, LedgerMode::ADOPTED, $prev, $c->run->id );
			}
		);
		$this->totals( $c, array( null === $entry ? 'created' : 'updated' => 1 ) );
		return null;
	}

	private const MA_G_FILTERS = array(
		'category'     => 'category',
		'subcategory'  => 'subcategory',
		'levels'       => 'level',
		'rating'       => 'rating',
		'status'       => 'status',
		'instructor'   => 'instructor',
		'price'        => 'price',
		'availability' => 'availability',
	);

	public const MA_G_UNMAPPED = array( 'certificate_threshold', 'user_name_certificates', 'instructors_certificates', 'course_user_auto_enroll', 'deny_instructor_admin', 'course_allow_new_categories', 'course_allow_new_question_categories', 'course_allow_basic_info', 'course_allow_requirements_info', 'course_allow_intended_audience', 'show_students_to_instructors', 'instructor_can_add_students', 'instructors_reports', 'student_reports', 'course_categories_sort_alpha', 'enable_popular_courses', 'related_option' );

	public static function ma_g_wanted( array $ms ): array {
		$out = array();
		if ( isset( $ms['courses_per_page'] ) && Reader::int( $ms['courses_per_page'] ) > 0 ) {
			$out['catalogue_per_page'] = min( 100, Reader::int( $ms['courses_per_page'] ) );
		}
		if ( array_key_exists( 'enable_courses_filter', $ms ) ) {
			$filters = array();
			if ( Reader::flag( $ms['enable_courses_filter'] ) ) {
				foreach ( self::MA_G_FILTERS as $ms_key => $ours ) {
					if ( Reader::flag( $ms[ 'enable_courses_filter_' . $ms_key ] ?? false ) ) {
						$filters[] = $ours;
					}
				}
			}
			$out['catalogue_filters'] = $filters;
		}
		if ( array_key_exists( 'enable_featured_courses', $ms ) || array_key_exists( 'disable_featured_courses', $ms ) ) {
			$on                        = Reader::flag( $ms['enable_featured_courses'] ?? false ) && ! Reader::flag( $ms['disable_featured_courses'] ?? false );
			$count                     = Reader::int( $ms['number_featured_in_archive'] ?? 0 );
			$count                     = $count > 0 ? $count : Reader::int( $ms['courses_featured_num'] ?? 0 );
			$out['catalogue_featured'] = $on ? min( 50, max( 1, $count ) ) : 0;
		}
		if ( array_key_exists( 'enable_related_courses', $ms ) ) {
			$out['catalogue_related'] = Reader::flag( $ms['enable_related_courses'] );
		}
		if ( array_key_exists( 'masterstudy_limit_active_sessions', $ms ) ) {
			$out['session_limit'] = Reader::flag( $ms['masterstudy_limit_active_sessions'] ) ? min( 20, max( 1, Reader::int( $ms['masterstudy_max_active_sessions'] ?? 2 ) ) ) : 0;
		}
		return $out;
	}

	public static function ma_g_unmapped( $ms ): array {
		$out = array();
		if ( ! is_array( $ms ) ) {
			return $out;
		}
		foreach ( self::MA_G_UNMAPPED as $key ) {
			if ( array_key_exists( $key, $ms ) && is_scalar( $ms[ $key ] ) ) {
				$out[ $key ] = is_numeric( $ms[ $key ] ) ? (int) $ms[ $key ] : ( Reader::flag( $ms[ $key ] ) ? 1 : 0 );
			}
		}
		return $out;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::SETTING,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				foreach ( $entries as $entry ) {
					if ( Settings::OPTION !== $entry->source_key || ! is_array( $entry->prev ) ) {
						continue;
					}
					if ( ! empty( $entry->prev['exists'] ) ) {
						update_option( Settings::OPTION, $entry->prev['value'] );
					} else {
						delete_option( Settings::OPTION );
					}
				}
				return array_map( static fn( $e ): int => $e->object_id, $entries );
			}
		);
	}
}
