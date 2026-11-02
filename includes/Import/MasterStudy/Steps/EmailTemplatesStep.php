<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Messages\LogObject;
use RoosterLMS\Messages\LogState;
use RoosterLMS\Messages\MessageLog;
use RoosterLMS\Messages\Seeder;
use RoosterLMS\Messages\Side;
use RoosterLMS\Messages\Template;
use RoosterLMS\Messages\TemplateRepository;
use RoosterLMS\Messages\TemplateService;

defined( 'ABSPATH' ) || exit;

final class EmailTemplatesStep extends BaseStep {

	public const OPTION = 'stm_lms_email_manager_settings';

	public const RUN_OPTION = 'email_templates_enabled';

	public const EVENTS = array(
		'stm_lms_course_available_for_user'               => array( array( 'course_enrolled', 'learner', '' ) ),
		'stm_lms_course_added_to_user'                    => array( array( 'course_enrolled', 'staff', 'admins' ) ),
		'stm_lms_student_enrollment_in_course_to_author'  => array( array( 'course_enrolled', 'staff', 'trainers' ) ),
		'stm_lms_bulk_enrollment_notification'            => array( array( 'course_enrolled', 'learner', '' ) ),
		'stm_lms_course_completed_for_user'               => array( array( 'course_completed', 'learner', '' ) ),
		'stm_lms_course_completed_for_instructor'         => array( array( 'course_completed', 'staff', 'trainers' ) ),
		'stm_lms_course_quiz_completed_for_user'          => array( array( 'quiz_passed', 'learner', '' ), array( 'quiz_failed', 'learner', '' ) ),
		'stm_lms_course_quiz_completed_for_instructor'    => array( array( 'quiz_passed', 'staff', 'trainers' ), array( 'quiz_failed', 'staff', 'trainers' ) ),
		'stm_lms_student_lesson_completed_for_instructor' => array( array( 'lesson_completed', 'staff', 'trainers' ) ),
		'stm_lms_email_inactivity_students'               => array( array( 'learner_inactive', 'learner', '' ) ),
		'stm_lms_certificates_preview_checked'            => array( array( 'certificate_issued', 'learner', '' ) ),
		'stm_lms_new_group_invite'                        => array( array( 'cohort_joined', 'learner', '' ) ),
	);

	public const BUILTINS = array(
		'stm_lms_student_enrollment_in_course_to_author' => 'staff_enrolled',
		'stm_lms_course_completed_for_instructor'        => 'staff_completed',
		'stm_lms_bulk_enrollment_notification'           => 'enrolled_bulk',
	);

	private const DIGESTS = array( 'staff_enrolled', 'staff_completed', 'enrolled_bulk' );

	public const PLACEHOLDERS = array(
		'user_login'      => 'recipient.name',
		'username'        => 'recipient.name',
		'login'           => 'recipient.name',
		'name'            => 'recipient.name',
		'user_email'      => 'learner.email',
		'student_email'   => 'learner.email',
		'email'           => 'learner.email',
		'mail'            => 'learner.email',
		'blog_name'       => 'site.name',
		'site_url'        => 'site.url',
		'login_url'       => 'site.account_url',
		'course_title'    => 'course.title',
		'course_url'      => 'course.url',
		'lesson_title'    => 'lesson.title',
		'lesson_url'      => 'lesson.url',
		'quiz_name'       => 'lesson.title',
		'quiz_url'        => 'lesson.url',
		'courses_list'    => 'message.details',
		'group_name'      => 'organisation.name',
		'membership_plan' => 'plan.name',
		'plan_name'       => 'plan.name',
	);

	public const STAFF_PLACEHOLDERS = array(
		'user_login'      => 'learner.name',
		'username'        => 'learner.name',
		'login'           => 'learner.name',
		'name'            => 'learner.name',
		'instructor_name' => 'recipient.name',
	);

	private const MARKERS = array(
		'masterstudy_lms_email_sent_'           => array( 'completed', 'course_completed', false ),
		'masterstudy_plugin_course_completion_' => array( 'certificate', 'certificate_issued', true ),
	);

	public function key(): string {
		return 'email_templates';
	}

	private static function settings(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	public static function keeps_on( array $options ): bool {
		return ! array_key_exists( self::RUN_OPTION, $options ) || ! empty( $options[ self::RUN_OPTION ] );
	}

	public static function templates( array $v ): array {
		$out = array();
		foreach ( $v as $key => $value ) {
			if ( ! is_string( $key ) || ! str_ends_with( $key, '_enable' ) ) {
				continue;
			}
			$base         = substr( $key, 0, -7 );
			$out[ $base ] = array(
				'enabled' => Reader::flag( $value ),
				'subject' => is_string( $v[ $base . '_subject' ] ?? null ) ? (string) $v[ $base . '_subject' ] : ( is_string( $v[ $base . '_title' ] ?? null ) ? (string) $v[ $base . '_title' ] : '' ),
				'body'    => is_string( $v[ $base ] ?? null ) ? (string) $v[ $base ] : '',
			);
		}
		ksort( $out );
		return $out;
	}

	public static function translate( string $text, array &$unknown, string $side = 'learner' ): string {
		$text = GreekEntities::decode( wp_unslash( $text ) );
		$map  = 'staff' === $side ? array_merge( self::PLACEHOLDERS, self::STAFF_PLACEHOLDERS ) : self::PLACEHOLDERS;
		return (string) preg_replace_callback(
			'/\{\{\s*([a-z_]+)\s*\}\}|\{([a-z_]+)\}/',
			static function ( array $m ) use ( &$unknown, $map ): string {
				$name = '' !== ( $m[1] ?? '' ) ? $m[1] : (string) ( $m[2] ?? '' );
				if ( isset( $map[ $name ] ) ) {
					return '{{ ' . $map[ $name ] . ' }}';
				}
				$unknown[ $name ] = true;
				return '{{ ' . $name . ' }}';
			},
			$text
		);
	}

	private static function texts( string $subject, string $body, string $side, bool $digest, array &$unknown ): array {
		$subject = trim( wp_strip_all_tags( self::translate( $subject, $unknown, $side ) ) );
		$body    = self::translate( $body, $unknown, $side );
		if ( $digest && ! str_contains( $body, '{{ message.details }}' ) ) {
			$body .= "\n\n{{ message.details }}";
		}
		return array( $subject, wpautop( $body ) );
	}

	public static function wanted( bool $keep_on, ?Site $site = null ): array {
		$rows      = array();
		$unmapped  = array();
		$unknown   = array();
		$off       = array();
		$on        = 0;
		$templates = self::templates( self::settings() );
		$wpml      = null === $site ? array() : self::source_translations( $site, array_keys( array_intersect_key( $templates, self::EVENTS ) ) );
		$default   = null === $site ? '' : $site->default_lang();
		foreach ( $templates as $key => $t ) {
			if ( ! isset( self::EVENTS[ $key ] ) ) {
				$unmapped[ $key ] = $t['enabled'];
				continue;
			}
			$builtin = self::BUILTINS[ $key ] ?? '';
			if ( '' === trim( wp_strip_all_tags( $t['subject'] ) ) || '' === trim( wp_strip_all_tags( $t['body'] ) ) ) {
				$unmapped[ $key ] = $t['enabled'];
				continue;
			}
			$on += $t['enabled'] ? 1 : 0;
			if ( '' !== $builtin && ! $t['enabled'] ) {
				$off[] = $key;
				continue;
			}
			$subject_l = self::languages( $t['subject'], $wpml[ $key . '_subject' ] ?? ( $wpml[ $key . '_title' ] ?? null ), $default );
			$body_l    = self::languages( $t['body'], $wpml[ $key ] ?? null, $default );
			foreach ( self::EVENTS[ $key ] as $target ) {
				$own                    = array();
				list( $subject, $body ) = self::texts( $subject_l[0], $body_l[0], $target[1], in_array( $builtin, self::DIGESTS, true ), $own );
				if ( '' === $subject ) {
					$unmapped[ $key ] = $t['enabled'];
					continue 2;
				}
				$tr = array();
				foreach ( array_unique( array_merge( array_keys( $subject_l[1] ), array_keys( $body_l[1] ) ) ) as $lang ) {
					$pair = self::texts( $subject_l[1][ $lang ] ?? $subject_l[0], $body_l[1][ $lang ] ?? $body_l[0], $target[1], in_array( $builtin, self::DIGESTS, true ), $own );
					if ( '' !== $pair[0] ) {
						$tr[ (string) $lang ] = array(
							'subject' => $pair[0],
							'body'    => $pair[1],
						);
					}
				}
				ksort( $tr );
				$names    = array_keys( $own );
				$unknown += $own;
				sort( $names );
				if ( '' !== $builtin ) {
					$rows[ $key . ':' . $builtin ] = array(
						'kind'         => 'builtin',
						'data'         => array(
							'msg_key' => $builtin,
							'side'    => $target[1],
							'subject' => $subject,
							'body'    => $body,
						),
						'on'           => array() !== $names ? false : ( $keep_on ? true : null ),
						'source_on'    => $t['enabled'],
						'unknown'      => $names,
						'translations' => $tr,
					);
					continue;
				}
				$row = array(
					'msg_key'     => Template::CUSTOM,
					'side'        => $target[1],
					'enabled'     => $keep_on && $t['enabled'] && array() === $names,
					/* translators: 1: MasterStudy's template key, 2: our event key. */
					'custom_name' => sprintf( __( 'MasterStudy: %1$s (%2$s)', 'rooster-lms' ), $key, $target[0] ),
					'subject'     => $subject,
					'body'        => $body,
					'body_format' => 'html',
					'trigger_key' => $target[0],
					'timing'      => 'on_event',
					'scope_type'  => 'site',
				);
				if ( 'staff' === $target[1] ) {
					$row['staff_roles'] = array( '' !== $target[2] ? $target[2] : 'trainers' );
				}
				$rows[ $key . ':' . $target[0] ] = array(
					'kind'         => 'custom',
					'data'         => $row,
					'on'           => (bool) $row['enabled'],
					'source_on'    => $t['enabled'],
					'unknown'      => $names,
					'translations' => $tr,
				);
			}
		}
		return array(
			'rows'        => $rows,
			'unmapped'    => $unmapped,
			'unknown'     => array_keys( $unknown ),
			'on'          => $on,
			'builtin_off' => $off,
		);
	}

	private static function languages( string $stored, ?array $wpml, string $site_lang ): array {
		if ( null === $wpml || '' === $site_lang ) {
			return array( $stored, array() );
		}
		$texts = array( Language::normalize( $wpml['lang'] ) => $stored );
		foreach ( $wpml['translations'] as $lang => $value ) {
			$lang = Language::normalize( (string) $lang );
			if ( '' !== $lang && '' !== trim( (string) $value ) ) {
				$texts[ $lang ] = (string) $value;
			}
		}
		$text = $texts[ $site_lang ] ?? $stored;
		unset( $texts[ $site_lang ], $texts[''] );
		ksort( $texts );
		return array( '' !== trim( $text ) ? $text : $stored, $texts );
	}

	private static function source_translations( Site $site, array $keys ): array {
		if ( array() === $keys || ! $site->has( Schema::ICL_STRINGS ) || ! $site->has( Schema::ICL_STRING_TR ) ) {
			return array();
		}
		$names = array();
		foreach ( $keys as $key ) {
			foreach ( array( $key, $key . '_subject', $key . '_title' ) as $field ) {
				$names[ '[' . self::OPTION . ']' . $field ] = $field;
			}
		}
		$out  = array();
		$rows = Db::rows(

				'SELECT s.name, s.language, t.language AS tr_lang, t.value AS tr_value FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.status = 10
				WHERE s.context = %s AND s.name IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ') ORDER BY s.id, t.id',
				array_merge( array( Schema::table( Schema::ICL_STRINGS ), Schema::table( Schema::ICL_STRING_TR ), 'admin_texts_' . self::OPTION ), array_keys( $names ) )

		);
		foreach ( $rows as $row ) {
			$field = $names[ (string) $row['name'] ] ?? null;
			if ( null === $field ) {
				continue;
			}
			$out[ $field ] ??= array(
				'lang'         => (string) $row['language'],
				'value'        => '',
				'translations' => array(),
			);
			if ( null !== $row['tr_lang'] && null !== $row['tr_value'] && '' !== (string) $row['tr_value'] ) {
				$out[ $field ]['translations'][ (string) $row['tr_lang'] ] = (string) $row['tr_value'];
			}
		}
		return $out;
	}

	private static function markers( int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		$sql = SqlPart::of( 'SELECT option_id, option_name FROM %i WHERE option_id > %d AND ( option_name LIKE %s OR option_name LIKE %s ) ORDER BY option_id LIMIT %d', $wpdb->options, $after, $wpdb->esc_like( 'masterstudy_lms_email_sent_' ) . '%', $wpdb->esc_like( 'masterstudy_plugin_course_completion_' ) . '%', max( 1, $limit ) );
		foreach ( Db::rows( $sql ) as $row ) {
			$out[] = array(
				'id'   => (int) $row['option_id'],
				'name' => (string) $row['option_name'],
			);
		}
		return $out;
	}

	public static function parse_marker( string $name ): ?array {
		foreach ( self::MARKERS as $prefix => $def ) {
			if ( str_starts_with( $name, $prefix ) && 1 === preg_match( '/^(\d+)_(\d+)$/', substr( $name, strlen( $prefix ) ), $m ) ) {
				return array(
					'kind'  => $def[0],
					'event' => $def[1],
					'user'  => (int) ( $def[2] ? $m[1] : $m[2] ),
					'post'  => (int) ( $def[2] ? $m[2] : $m[1] ),
				);
			}
		}
		return null;
	}

	public function count( ImportContext $c ): StepCount {
		$wanted  = self::wanted( self::keeps_on( $c->options ), $this->site );
		$markers = 0;
		$after   = 0;
		do {
			$page = self::markers( $after, 1000 );
			if ( array() === $page ) {
				break;
			}
			$after    = (int) end( $page )['id'];
			$markers += count( $page );
		} while ( true );
		$builtin = count( array_filter( $wanted['rows'], static fn( array $r ): bool => 'builtin' === $r['kind'] ) );
		return new StepCount(
			count( $wanted['rows'] ) + $markers,
			array(
				'templates'          => count( $wanted['rows'] ) - $builtin,
				'builtin'            => $builtin,
				'builtin_source_off' => count( $wanted['builtin_off'] ),
				'source_on'          => $wanted['on'],
				'switched_on'        => count( array_filter( $wanted['rows'], static fn( array $r ): bool => true === $r['on'] ) ),
				'unmapped'           => count( $wanted['unmapped'] ),
				'unmapped_on'        => count( array_filter( $wanted['unmapped'] ) ),
				'unknown_tokens'     => count( $wanted['unknown'] ),
				'placeholders_off'   => count( array_filter( $wanted['rows'], static fn( array $r ): bool => array() !== $r['unknown'] ) ),
				'markers'            => $markers,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		if ( '' === $after ) {
			$this->import_templates( $c );
			return 'm:0';
		}
		$page = self::markers( (int) substr( $after, 2 ), max( 1, $limit ) * 5 );
		if ( array() === $page ) {
			return null;
		}
		$this->import_markers( $c, $page );
		return 'm:' . (int) end( $page )['id'];
	}

	private static function state( bool $enabled, string $subject, string $body ): string {
		return self::checksum( array( $enabled, $subject, $body ) );
	}

	private static function state_of( Template $t ): string {
		return self::state( $t->enabled, $t->subject, $t->body );
	}

	private static function state_wanted( array $w, ?Template $current ): string {
		$on = null === $w['on'] ? (bool) ( $current?->enabled ) : (bool) $w['on'];
		return self::state( $on, TemplateService::clean_text( 'subject', (string) $w['data']['subject'], Template::HTML ), TemplateService::clean_text( 'body', (string) $w['data']['body'], Template::HTML ) );
	}

	private function import_templates( ImportContext $c ): void {
		$wanted  = self::wanted( self::keeps_on( $c->options ), $this->site );
		$entries = $this->entries( 'email_template', array_keys( $wanted['rows'] ) );
		$sum     = array();
		$told    = array();
		foreach ( $wanted['rows'] as $key => $w ) {
			$entry = $entries[ $key ] ?? null;
			try {
				$slot = 'builtin' === $w['kind'] ? $this->builtin( $c, (string) $key, $w, $entry ) : $this->custom( $c, (string) $key, $w, $entry );
			} catch ( DomainError $e ) {
				$this->finding(
					$c,
					'email_template_refused',
					ImportObject::EMAIL_TEMPLATE,
					0,
					array(
						'key'    => $key,
						'reason' => (string) ( $e->data['reason'] ?? $e->error->value ),
					)
				);
				$slot = 'refused';
			}
			$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
			$template     = strtok( (string) $key, ':' );
			if ( array() !== $w['unknown'] && in_array( $slot, array( 'created', 'updated', 'builtin' ), true ) && ! isset( $told[ $template ] ) ) {
				$told[ $template ] = true;
				$this->finding(
					$c,
					'email_placeholder_unmapped',
					ImportObject::EMAIL_TEMPLATE,
					0,
					array(
						'key'   => $template,
						'names' => implode( ',', $w['unknown'] ),
					)
				);
				$sum['placeholders_off'] = ( $sum['placeholders_off'] ?? 0 ) + 1;
			}
		}
		foreach ( $wanted['unmapped'] as $key => $on ) {
			$this->finding(
				$c,
				'email_template_unmapped',
				ImportObject::EMAIL_TEMPLATE,
				0,
				array(
					'key'     => $key,
					'enabled' => $on ? 1 : 0,
				)
			);
		}
		$sum['unmapped']           = count( $wanted['unmapped'] );
		$sum['unmapped_on']        = count( array_filter( $wanted['unmapped'] ) );
		$sum['builtin_source_off'] = count( $wanted['builtin_off'] );
		$this->totals( $c, $sum );
	}

	private function custom( ImportContext $c, string $key, array $w, ?LedgerEntry $entry ): string {
		$service = new TemplateService();
		if ( null === $entry ) {
			$t = $service->create( $w['data'], $c->actor );
			self::write_translations( $t, $w['translations'], false );
			$c->ledger->put( 'email_template', $key, ImportObject::EMAIL_TEMPLATE, $t->id, self::state_of( $t ), LedgerMode::COPIED, null, $c->run->id );
			return 'created';
		}
		$current = TemplateRepository::full( $entry->object_id );
		if ( null === $current ) {
			return 'deleted_since';
		}
		if ( self::state_wanted( $w, $current ) === $entry->checksum ) {
			return 'unchanged';
		}
		if ( self::state_of( $current ) !== $entry->checksum ) {
			$this->finding(
				$c,
				'email_template_kept',
				ImportObject::EMAIL_TEMPLATE,
				$current->id,
				array(
					'key'    => $key,
					'reason' => 'edited',
				)
			);
			return 'kept_edited';
		}
		$t = $service->update( $current->id, $w['data'], $c->actor );
		self::write_translations( $t, $w['translations'], true );
		$c->ledger->put( 'email_template', $key, ImportObject::EMAIL_TEMPLATE, $t->id, self::state_of( $t ), LedgerMode::COPIED, null, $c->run->id );
		return 'updated';
	}

	private function builtin( ImportContext $c, string $key, array $w, ?LedgerEntry $entry ): string {
		$side    = 'staff' === $w['data']['side'] ? Side::STAFF : Side::LEARNER;
		$current = TemplateRepository::default_row( (string) $w['data']['msg_key'], $side );
		if ( null === $current && Seeder::seed() > 0 ) {
			$current = TemplateRepository::default_row( (string) $w['data']['msg_key'], $side );
		}
		$current = null === $current ? null : TemplateRepository::full( $current->id );
		if ( null === $current ) {
			$this->finding(
				$c,
				'email_template_refused',
				ImportObject::EMAIL_TEMPLATE,
				0,
				array(
					'key'    => $key,
					'reason' => 'no_builtin',
				)
			);
			return 'refused';
		}
		$prev = null;
		if ( null !== $entry ) {
			if ( self::state_wanted( $w, $current ) === $entry->checksum ) {
				return 'unchanged';
			}
			if ( self::state_of( $current ) !== $entry->checksum ) {
				$this->finding(
					$c,
					'email_template_kept',
					ImportObject::EMAIL_TEMPLATE,
					$current->id,
					array(
						'key'    => $key,
						'reason' => 'edited',
					)
				);
				return 'kept_edited';
			}
		} else {
			$strings = Services::strings();
			$prev    = array(
				'subject' => $current->subject,
				'body'    => $current->body,
				'format'  => Template::HTML === $current->body_format ? 'html' : 'text',
				'enabled' => $current->enabled,
				'tr'      => array(
					'subject' => $strings->translations_of( TextObject::MESSAGE, $current->id, $current->subject, 'subject' ),
					'html'    => $strings->translations_of( TextObject::MESSAGE, $current->id, $current->body, 'html' ),
				),
			);
		}
		$data = array(
			'subject'     => $w['data']['subject'],
			'body'        => $w['data']['body'],
			'body_format' => 'html',
		);
		if ( null !== $w['on'] ) {
			$data['enabled'] = (bool) $w['on'];
		}
		$t = ( new TemplateService() )->update( $current->id, $data, $c->actor );
		self::write_translations( $t, $w['translations'], true );
		$c->ledger->put( 'email_template', $key, ImportObject::EMAIL_TEMPLATE, $t->id, self::state_of( $t ), LedgerMode::ADOPTED, $prev, $c->run->id );
		return 'builtin';
	}

	private static function write_translations( Template $t, array $tr, bool $fresh ): void {
		$strings = Services::strings();
		if ( $fresh ) {
			$strings->replace( TextObject::MESSAGE, $t->id, $t->subject, 'subject' );
			$strings->replace( TextObject::MESSAGE, $t->id, $t->body, 'html' );
		}
		foreach ( $tr as $lang => $pair ) {
			$strings->import_translation( TextObject::MESSAGE, $t->id, $t->subject, (string) $lang, (string) $pair['subject'], true, 'subject' );
			$strings->import_translation( TextObject::MESSAGE, $t->id, $t->body, (string) $lang, (string) $pair['body'], true, 'html' );
		}
	}

	private function import_markers( ImportContext $c, array $page ): void {
		$parsed = array();
		foreach ( $page as $row ) {
			$m = self::parse_marker( $row['name'] );
			if ( null !== $m ) {
				$parsed[ $m['kind'] . ':' . $m['user'] . ':' . $m['post'] ] = $m;
			}
		}
		$sum = array( 'marker_unparsed' => count( $page ) - count( $parsed ) );
		if ( array() === $parsed ) {
			$this->totals( $c, $sum );
			return;
		}
		$users     = Reader::existing_users( array_column( $parsed, 'user' ) );
		$courses   = Site::objects_of( ObjectType::COURSE, array_column( $parsed, 'post' ) );
		$entries   = $this->entries( 'email_sent', array_keys( $parsed ) );
		$templates = $this->entries( 'email_template', array_map( static fn( array $m ): string => ( 'completed' === $m['kind'] ? 'stm_lms_course_completed_for_user' : 'stm_lms_certificates_preview_checked' ) . ':' . $m['event'], $parsed ) );
		cache_users( array_keys( $users ) );
		$sum = Transaction::run(
			static function () use ( $c, $parsed, $users, $courses, $entries, $templates, $sum ): array {
				$new = array();
				foreach ( $parsed as $key => $m ) {
					if ( isset( $entries[ $key ] ) ) {
						$sum['sent_unchanged'] = ( $sum['sent_unchanged'] ?? 0 ) + 1;
						continue;
					}
					$course = $courses[ $m['post'] ] ?? 0;
					if ( ! isset( $users[ $m['user'] ] ) || $course <= 0 ) {
						$sum['marker_skipped'] = ( $sum['marker_skipped'] ?? 0 ) + 1;
						continue;
					}
					$template     = ( $templates[ ( 'completed' === $m['kind'] ? 'stm_lms_course_completed_for_user' : 'stm_lms_certificates_preview_checked' ) . ':' . $m['event'] ] ?? null )?->object_id ?? 0;
					$user         = get_userdata( $m['user'] );
					$id           = MessageLog::add( $template, Template::CUSTOM, $m['user'], false === $user ? '' : (string) $user->user_email, LogObject::COURSE, $course, LogState::SENT, 'masterstudy' );
					$new[]        = array(
						'source_type' => 'email_sent',
						'source_key'  => $key,
						'object_type' => ImportObject::MESSAGE_LOG->value,
						'object_id'   => $id,
						'checksum'    => self::checksum( array( $template, $course ) ),
						'mode'        => LedgerMode::COPIED->value,
						'prev'        => null,
					);
					$slot         = 'sent_' . $m['kind'];
					$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
				}
				$c->ledger->insert_many( $new, $c->run->id );
				return $sum;
			}
		);
		$this->totals( $c, (array) $sum );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::MESSAGE_LOG,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						if ( array() !== $ids ) {
							Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'message_log' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					},
					500
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::EMAIL_TEMPLATE,
					$cur,
					$deadline,
					function ( array $entries ) use ( $c ): array {
						foreach ( $entries as $entry ) {
							try {
								if ( LedgerMode::ADOPTED === $entry->mode ) {
									$this->restore( $c, $entry );
									continue;
								}
								( new TemplateService() )->delete( $entry->object_id, $c->actor );
							} catch ( DomainError $e ) {
								$this->finding( $c, 'email_template_kept', ImportObject::EMAIL_TEMPLATE, $entry->object_id, array( 'reason' => (string) ( $e->data['reason'] ?? $e->error->value ) ) );
							}
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
			)
		);
	}

	private function restore( ImportContext $c, LedgerEntry $entry ): void {
		$t    = TemplateRepository::full( $entry->object_id );
		$prev = $entry->prev;
		if ( null === $t || null === $prev ) {
			return;
		}
		if ( self::state_of( $t ) !== $entry->checksum ) {
			$this->finding(
				$c,
				'email_template_kept',
				ImportObject::EMAIL_TEMPLATE,
				$t->id,
				array(
					'key'    => $entry->source_key,
					'reason' => 'edited',
				)
			);
			return;
		}
		$t  = ( new TemplateService() )->update(
			$t->id,
			array(
				'subject'     => (string) ( $prev['subject'] ?? $t->subject ),
				'body'        => (string) ( $prev['body'] ?? $t->body ),
				'body_format' => 'text' === ( $prev['format'] ?? 'html' ) ? 'text' : 'html',
				'enabled'     => ! empty( $prev['enabled'] ),
			),
			$c->actor
		);
		$tr = array();
		foreach ( array(
			'subject' => 'subject',
			'html'    => 'body',
		) as $field => $part ) {
			foreach ( (array) ( $prev['tr'][ $field ] ?? array() ) as $lang => $text ) {
				$tr[ (string) $lang ][ $part ] = (string) $text;
			}
		}
		$strings = Services::strings();
		$strings->replace( TextObject::MESSAGE, $t->id, $t->subject, 'subject' );
		$strings->replace( TextObject::MESSAGE, $t->id, $t->body, 'html' );
		foreach ( $tr as $lang => $pair ) {
			if ( isset( $pair['subject'] ) ) {
				$strings->import_translation( TextObject::MESSAGE, $t->id, $t->subject, (string) $lang, $pair['subject'], true, 'subject' );
			}
			if ( isset( $pair['body'] ) ) {
				$strings->import_translation( TextObject::MESSAGE, $t->id, $t->body, (string) $lang, $pair['body'], true, 'html' );
			}
		}
	}
}
