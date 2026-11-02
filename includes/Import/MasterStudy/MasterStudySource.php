<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Core\Schema as CoreSchema;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\MasterStudy\Steps\AccountPageStep;
use RoosterLMS\Import\MasterStudy\Steps\AudiencesStep;
use RoosterLMS\Import\MasterStudy\Steps\CertificateCodesStep;
use RoosterLMS\Import\MasterStudy\Steps\CertificateTemplatesStep;
use RoosterLMS\Import\MasterStudy\Steps\CatalogueStep;
use RoosterLMS\Import\MasterStudy\Steps\CategoriesStep;
use RoosterLMS\Import\MasterStudy\Steps\CoursesStep;
use RoosterLMS\Import\MasterStudy\Steps\EmailHistoryStep;
use RoosterLMS\Import\MasterStudy\Steps\FinaliseStep;
use RoosterLMS\Import\MasterStudy\Steps\GrantsStep;
use RoosterLMS\Import\MasterStudy\Steps\JobRolesStep;
use RoosterLMS\Import\MasterStudy\Steps\LessonsStep;
use RoosterLMS\Import\MasterStudy\Steps\LiveSessionsStep;
use RoosterLMS\Import\MasterStudy\Steps\MembersStep;
use RoosterLMS\Import\MasterStudy\Steps\OrgsStep;
use RoosterLMS\Import\MasterStudy\Steps\PackagesStep;
use RoosterLMS\Import\MasterStudy\Steps\PrerequisitesStep;
use RoosterLMS\Import\MasterStudy\Steps\ProgressStep;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep;
use RoosterLMS\Import\MasterStudy\Steps\ScormRuntimeStep;
use RoosterLMS\Import\MasterStudy\Steps\SettingsStep;
use RoosterLMS\Import\MasterStudy\Steps\TemplatesStep;
use RoosterLMS\Import\Source;
use RoosterLMS\Import\Step;

defined( 'ABSPATH' ) || exit;

final class MasterStudySource implements Source {

	public const STEPS_FILTER = 'rooster_lms_masterstudy_import_steps';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_import_sources', array( self::class, 'add' ) );
		ThemeRequirement::register();
	}

	public static function add( $sources ): array {
		$sources   = is_array( $sources ) ? $sources : array();
		$sources[] = new self();
		return $sources;
	}

	public function id(): string {
		return Schema::SOURCE;
	}

	public function label(): string {
		return __( 'MasterStudy LMS with LMS Registration Manager', 'rooster-lms' );
	}

	public function detect(): Detection {
		global $wpdb;
		$site       = new Site();
		$components = array();
		$signals    = array();
		foreach ( Schema::PLUGIN_FILES as $component => $file ) {
			$version = \RoosterLMS\Core\PluginFiles::version( $file );
			if ( '' !== $version ) {
				$components[ $component ] = $version;
			}
		}
		foreach ( array(
			'lms_rm'   => Schema::OPT_LMS_RM_DB,
			'enroller' => Schema::OPT_ENROLLER,
		) as $component => $option ) {
			$value = get_option( $option, '' );
			if ( ! isset( $components[ $component ] ) && is_scalar( $value ) && '' !== (string) $value ) {
				$components[ $component ] = (string) $value;
			}
			$signals[ 'option:' . $option ] = is_scalar( $value ) && '' !== (string) $value;
		}
		$signals[ 'option:' . Schema::OPT_MS_SETTINGS ] = is_array( get_option( Schema::OPT_MS_SETTINGS, null ) );
		$wpml                                    = get_option( Schema::OPT_WPML, null );
		$signals[ 'option:' . Schema::OPT_WPML ] = is_array( $wpml );
		if ( ! isset( $components['wpml'] ) && is_array( $wpml ) && $site->has_icl() ) {
			$components['wpml'] = '';
		}
		foreach ( Schema::DETECT_TABLES as $table ) {
			$signals[ 'table:' . $table ] = $site->has( $table ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i', Schema::table( $table ) ) : -1;
		}
		$posts                         = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit')", $wpdb->posts, Schema::COURSE );
		$signals['posts:stm-courses']  = $posts;
		$signals['ledger:masterstudy'] = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s', Db::table( 'import_map' ), Schema::SOURCE );
		$found                         = $posts > 0 || ( $signals[ 'table:' . Schema::USER_COURSES ] ?? -1 ) > 0 || $signals['ledger:masterstudy'] > 0 || (bool) $signals[ 'option:' . Schema::OPT_LMS_RM_DB ];
		return new Detection( $found, $components, $signals );
	}

	public function steps(): array {
		$site  = new Site();
		$steps = array(
			new JobRolesStep( $site ),
			new AudiencesStep( $site ),
			new OrgsStep( $site ),
			new CategoriesStep( $site ),
			new Steps\LevelsStep( $site ),
			new Steps\BadgesStep( $site ),
			new Steps\GradeScalesStep( $site ),
			new CoursesStep( $site ),
			new Steps\CourseContentStep( $site ),
			new Steps\UdemyStep( $site ),
			new PrerequisitesStep( $site ),
			new LessonsStep( $site ),
			new Steps\LessonMediaStep( $site ),
			new LiveSessionsStep( $site ),
			new PackagesStep( $site ),
			new CatalogueStep( $site ),
			new MembersStep( $site ),
			new Steps\InstructorProfilesStep( $site ),
			new TemplatesStep( $site ),
			new GrantsStep( $site ),
			new ScormRuntimeStep( $site ),
			new QuizzesStep( $site ),
			new Steps\QuestionBankStep( $site ),
			new Steps\AssignmentsStep( $site ),
			new ProgressStep( $site ),
			new Steps\FaqStep( $site ),
			new Steps\DiscussionsStep( $site ),
			new Steps\ReviewsStep( $site ),
			new Steps\WaitlistStep( $site ),
			new Steps\WishlistStep( $site ),
			new Steps\MessagesStep( $site ),
			new Steps\PointsStep( $site ),
			new CertificateCodesStep( $site ),
			new CertificateTemplatesStep( $site ),
			new EmailHistoryStep( $site ),
			new Steps\EmailTemplatesStep( $site ),
			new SettingsStep( $site ),
			new AccountPageStep( $site ),
			new ElementorStep( $site ),
			new Steps\PagesStep( $site ),
			new FinaliseStep( $site ),
		);
		$extra = apply_filters( 'rooster_lms_masterstudy_import_steps', array(), $site );
		$keys  = array_flip( array_map( static fn( Step $s ): string => $s->key(), $steps ) );
		foreach ( is_array( $extra ) ? $extra : array() as $step ) {
			if ( $step instanceof Step && ! isset( $keys[ $step->key() ] ) ) {
				$keys[ $step->key() ] = true;
				$steps[]              = $step;
			}
		}
		return $steps;
	}

	public function preflight( ImportContext $c ): array {
		$out = array();
		if ( Migrator::installed_version() < CoreSchema::VERSION || array() !== CoreSchema::missing_tables() ) {
			$out[] = array(
				'check'     => 'schema_outdated',
				'object_id' => Migrator::installed_version(),
			);
		}
		if ( empty( $c->options['allow_active_source'] ) ) {
			foreach ( array_keys( self::active_source_plugins() ) as $index ) {
				$out[] = array(
					'check'     => 'source_active',
					'object_id' => $index + 1,
				);
			}
		}
		foreach ( OrgsStep::taken_ids( new Site() ) as $id ) {
			$out[] = array(
				'check'     => 'org_id_taken',
				'object_id' => $id,
			);
		}
		return $out;
	}

	public static function active_source_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( Schema::PLUGIN_FOLDERS as $folder ) {
			foreach ( $active as $plugin ) {
				if ( is_string( $plugin ) && str_starts_with( $plugin, $folder . '/' ) ) {
					$out[] = $folder;
					break;
				}
			}
		}
		return $out;
	}
}
