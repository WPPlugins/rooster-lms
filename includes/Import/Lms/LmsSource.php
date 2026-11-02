<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Core\Schema as CoreSchema;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Lms\Content\Rules;
use RoosterLMS\Import\Source;
use RoosterLMS\Import\Step;

defined( 'ABSPATH' ) || exit;

abstract class LmsSource implements Source {

	public const DEFAULT_OPTIONS = array(
		'include_trash'       => false,
		'include_drafts'      => true,
		'groups_as'           => 'orgs',
		'topics_layout'       => 'auto',
		'issue_certificates'  => true,
		'import_orders'       => 'archive',
		'allow_active_source' => false,
	);

	public const SKELETON = array( 'categories', 'tags', 'levels', 'grade_scales', 'courses', 'course_content', 'instructor_profiles', 'curriculum', 'lessons', 'quizzes', 'assignments', 'live_sessions', 'prerequisites', 'certificate_templates', 'groups', 'grants', 'progress', 'attempts', 'submissions', 'certificates', 'reviews', 'discussions', 'announcements', 'wishlist', 'points', 'plans', 'orders_archive', 'sales', 'content', 'finalise' );

	public const STEPS_FILTER = 'rooster_lms_lms_import_steps';

	private static ?array $headers = null;

	abstract public function signals(): Signals;

	abstract protected function step_list(): array;

	public function inventory_scope(): array {
		return array(
			'post_types'        => $this->signals()->post_types,
			'postmeta_prefixes' => array(),
			'usermeta_prefixes' => array(),
			'option_prefixes'   => array(),
			'table_prefixes'    => $this->signals()->table_prefixes,
			'taxonomies'        => array(),
			'comment_types'     => array(),
		);
	}

	public function checker_rows(): array {
		return array();
	}

	public function content_rules(): ?Rules {
		return null;
	}

	public static function options( array $options ): array {
		$out = array_merge( self::DEFAULT_OPTIONS, $options );
		foreach ( array( 'include_trash', 'include_drafts', 'issue_certificates', 'allow_active_source' ) as $key ) {
			$out[ $key ] = (bool) filter_var( $out[ $key ], FILTER_VALIDATE_BOOLEAN );
		}
		$out['groups_as']     = in_array( $out['groups_as'], array( 'orgs', 'cohorts' ), true ) ? $out['groups_as'] : 'orgs';
		$out['topics_layout'] = in_array( $out['topics_layout'], array( 'auto', 'sections', 'flat' ), true ) ? $out['topics_layout'] : 'auto';
		$out['import_orders'] = in_array( $out['import_orders'], array( 'archive', 'none' ), true ) ? $out['import_orders'] : 'archive';
		return $out;
	}

	public function detect(): Detection {
		global $wpdb;
		$signals    = $this->signals();
		$components = array();
		$found      = array();
		foreach ( array_merge( $signals->plugins, $signals->addons ) as $component => $name ) {
			$header = self::headers()[ $name ] ?? null;
			if ( null !== $header ) {
				$components[ $component ] = $header['version'];
			}
		}
		foreach ( $signals->version_options as $component => $spec ) {
			if ( ! isset( $components[ $component ] ) ) {
				$version = self::option_value( $spec );
				if ( '' !== $version ) {
					$components[ $component ] = $version;
				}
			}
		}
		foreach ( $signals->options as $option ) {
			$found[ 'option:' . $option ] = null !== RawReader::option( $option );
		}
		$data = false;
		foreach ( array_merge( $signals->tables, $signals->optional_tables ) as $table ) {
			$n                          = RawReader::count( $table );
			$found[ 'table:' . $table ] = $n;
			$data                       = $data || $n > 0;
			if ( $n >= 0 ) {
				$engine = RawReader::engine( $table );
				if ( '' !== $engine && 'innodb' !== strtolower( $engine ) ) {
					$found[ 'engine:' . $table ] = $engine;
				}
			}
		}
		foreach ( $signals->table_probes as $logical => $candidates ) {
			$found[ 'probe:' . $logical ] = RawReader::first_table( $candidates );
		}
		foreach ( $signals->columns as $probe ) {
			[ $table, $column ]        = array_pad( explode( '.', $probe, 2 ), 2, '' );
			$found[ 'column:' . $probe ] = RawReader::has_column( $table, $column );
		}
		foreach ( $signals->post_types as $type ) {
			$n                        = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit')", $wpdb->posts, $type );
			$found[ 'posts:' . $type ] = $n;
			$data                      = $data || $n > 0;
		}
		$ledger                         = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s', Db::table( 'import_map' ), $this->id() );
		$found[ 'ledger:' . $this->id() ] = $ledger;
		$found['site_zone']             = TimeRules::site_zone_name();
		return new Detection( $data || $ledger > 0, $components, $found );
	}

	public function steps(): array {
		$steps = array_merge( array( new SnapshotStep( $this ) ), $this->step_list() );
		$extra = apply_filters( 'rooster_lms_lms_import_steps', array(), $this->id(), $this );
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
		if ( ! self::options( $c->options )['allow_active_source'] ) {
			foreach ( array_keys( $this->active_plugins() ) as $index ) {
				$out[] = array(
					'check'     => 'source_active',
					'object_id' => $index + 1,
				);
			}
		}
		$detection = $this->detect();
		foreach ( $this->signals()->floors as $component => $floor ) {
			$version = $detection->components[ $component ] ?? '';
			if ( '' !== $version && version_compare( $version, $floor, '<' ) ) {
				$out[] = array(
					'check'     => 'source_version',
					'object_id' => 0,
				);
			}
		}
		if ( $detection->found ) {
			foreach ( $this->signals()->tables as $index => $table ) {
				if ( ( $detection->signals[ 'table:' . $table ] ?? -1 ) < 0 ) {
					$out[] = array(
						'check'     => 'source_table_missing',
						'object_id' => $index + 1,
					);
				}
			}
		}
		return $out;
	}

	public function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( $this->signals()->plugins as $name ) {
			$file = self::headers()[ $name ]['file'] ?? '';
			if ( '' !== $file && in_array( $file, $active, true ) ) {
				$out[] = $file;
			}
		}
		return $out;
	}

	public function checker(): Checker {
		return new Checker( $this );
	}

	public static function headers(): array {
		if ( null === self::$headers ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			self::$headers = array();
			foreach ( get_plugins() as $file => $data ) {
				$name                     = (string) ( $data['Name'] ?? '' );
				self::$headers[ $name ] ??= array(
					'file'    => (string) $file,
					'version' => (string) ( $data['Version'] ?? '' ),
				);
			}
		}
		return self::$headers;
	}

	public static function forget_headers(): void {
		self::$headers = null;
	}

	private static function option_value( string $spec ): string {
		[ $option, $key ] = array_pad( explode( '.', $spec, 2 ), 2, '' );
		$value            = RawReader::option( $option );
		if ( '' !== $key ) {
			$value = is_array( $value ) ? ( $value[ $key ] ?? '' ) : '';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
