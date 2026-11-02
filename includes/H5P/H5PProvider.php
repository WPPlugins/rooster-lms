<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Activities\CompletionRule;
use RoosterLMS\Activities\GradingMethod;
use RoosterLMS\Activities\Provider;
use RoosterLMS\Activities\Results as ActivityResults;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Routing\RouteContext;

defined( 'ABSPATH' ) || exit;

final class H5PProvider implements Provider {

	public const KIND = 'h5p';

	public const BLOCK_MARKUP = '<!-- wp:rooster-lms/h5p /-->';

	public const DEFAULTS = array(
		'content_id'   => 0,
		'completion'   => 'finished',
		'pass_percent' => null,
		'grading'      => 'highest',
		'max_tries'    => 0,
		'resume'       => true,
		'display'      => array(
			'frame'     => false,
			'download'  => false,
			'embed'     => false,
			'copyright' => false,
		),
	);

	public function register(): void {
		add_filter( 'rooster_lms_course_builder_unit_data', array( $this, 'unit_data' ), 10, 5 );
	}

	public function unit_type(): UnitType {
		return UnitType::H5P;
	}

	public function kind(): string {
		return self::KIND;
	}

	public function settings_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'content_id'   => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'completion'   => array(
					'type' => 'string',
					'enum' => array_map( static fn( CompletionRule $r ): string => $r->slug(), CompletionRule::cases() ),
				),
				'pass_percent' => array(
					'type'    => array( 'number', 'null' ),
					'minimum' => 0,
					'maximum' => 100,
				),
				'grading'      => array(
					'type' => 'string',
					'enum' => array_map( static fn( GradingMethod $g ): string => $g->slug(), GradingMethod::cases() ),
				),
				'max_tries'    => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 1000,
				),
				'resume'       => array( 'type' => 'boolean' ),
				'display'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'frame'     => array( 'type' => 'boolean' ),
						'download'  => array( 'type' => 'boolean' ),
						'embed'     => array( 'type' => 'boolean' ),
						'copyright' => array( 'type' => 'boolean' ),
					),
				),
			),
		);
	}

	public function settings( int $unit_id ): array {
		return self::with_defaults( Services::unit_repo()->settings( $unit_id ) );
	}

	public static function with_defaults( array $stored ): array {
		$out            = array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ) );
		$out['display'] = array_merge( self::DEFAULTS['display'], is_array( $stored['display'] ?? null ) ? array_intersect_key( $stored['display'], self::DEFAULTS['display'] ) : array() );
		return $out;
	}

	public static function clean( array $settings ): array {
		if ( array() !== array_diff( array_keys( $settings ), array_keys( self::DEFAULTS ) ) ) {
			self::invalid();
		}
		$out = self::with_defaults( $settings );
		if ( ! is_int( $out['content_id'] ) || $out['content_id'] < 0 ) {
			self::invalid();
		}
		if ( ! is_string( $out['completion'] ) || null === CompletionRule::from_slug( $out['completion'] ) ) {
			self::invalid();
		}
		if ( ! is_string( $out['grading'] ) || null === GradingMethod::from_slug( $out['grading'] ) ) {
			self::invalid();
		}
		if ( null !== $out['pass_percent'] && ( ! is_numeric( $out['pass_percent'] ) || (float) $out['pass_percent'] < 0 || (float) $out['pass_percent'] > 100 ) ) {
			self::invalid();
		}
		if ( ! is_int( $out['max_tries'] ) || $out['max_tries'] < 0 || $out['max_tries'] > 1000 ) {
			self::invalid();
		}
		if ( ! is_bool( $out['resume'] ) ) {
			self::invalid();
		}
		foreach ( $out['display'] as $flag ) {
			if ( ! is_bool( $flag ) ) {
				self::invalid();
			}
		}
		$out['pass_percent'] = null === $out['pass_percent'] ? null : (float) $out['pass_percent'];
		return $out;
	}

	public function render( Unit $unit, int $user_id, string $lang ): string {
		unset( $lang );
		$settings = $this->settings( $unit->id );
		if ( $settings['content_id'] <= 0 ) {
			return '';
		}
		$item_id = RouteContext::unit_id() === $unit->id ? RouteContext::item_id() : 0;
		return Player::markup( (int) $settings['content_id'], self::player_options( $unit, $settings, $user_id, $item_id, 'unit' ) );
	}

	public static function player_options( ?Unit $unit, array $settings, int $user_id, int $item_id, string $mode ): array {
		$post  = false;
		$cycle = 0;
		if ( $user_id > 0 && $item_id > 0 ) {
			$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
			if ( null !== $item && Services::gate()->can_open_item( $user_id, $item_id )->allowed ) {
				$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
				if ( null !== $enrolment ) {
					$post  = true;
					$cycle = (int) $enrolment->cycle;
				}
			}
		}
		return array(
			'unit_id' => null === $unit ? 0 : $unit->id,
			'item_id' => $item_id,
			'cycle'   => $cycle,
			'user_id' => $user_id,
			'mode'    => $mode,
			'post'    => $post,
			'resume'  => (bool) ( $settings['resume'] ?? true ),
			'display' => (array) ( $settings['display'] ?? self::DEFAULTS['display'] ),
		);
	}

	public function picker( int $user_id ): array {
		unset( $user_id );
		$available = Engine::available();
		return array(
			'available' => $available,
			'reason'    => $available ? '' : ( LoaderStatus::FOREIGN_CORE === Engine::status() ? 'plugin_active' : 'missing' ),
			'label'     => __( 'Interactive content', 'rooster-lms' ),
		);
	}

	public function unit_data( $data, $unit = null, $kind = '', $lang = '', $user_id = 0 ) {
		unset( $lang, $user_id );
		if ( self::KIND !== $kind || ! is_array( $data ) || ! is_object( $unit ) || ! isset( $unit->id ) ) {
			return $data;
		}
		$settings      = $this->settings( (int) $unit->id );
		$content       = $settings['content_id'] > 0 ? Results::content( (int) $settings['content_id'] ) : null;
		$form          = is_array( $data['form'] ?? null ) ? $data['form'] : array();
		$form['h5p']   = array(
			'settings' => $settings,
			'content'  => null === $content ? null : array(
				'id'      => $content['id'],
				'title'   => $content['title'],
				'library' => $content['library'],
			),
			'schema'   => $this->settings_schema(),
		);
		$data['form']  = $form;
		$data['rules'] = array(
			'completion' => array_map(
				static fn( CompletionRule $r ): array => array(
					'value' => $r->slug(),
					'label' => $r->label(),
				),
				CompletionRule::cases()
			),
			'grading'    => array_map(
				static fn( GradingMethod $g ): array => array(
					'value' => $g->slug(),
					'label' => $g->label(),
				),
				GradingMethod::cases()
			),
		);
		return $data;
	}

	public static function rules( int $unit_id ): array {
		$settings = Services::unit_repo()->settings( $unit_id );
		return array(
			'rule'      => ActivityResults::completion_rule( $settings ),
			'method'    => ActivityResults::grading_method( $settings ),
			'pass'      => ActivityResults::pass_percent( $settings ),
			'max_tries' => max( 0, (int) ( $settings[ ActivityResults::SETTING_MAX_TRIES ] ?? 0 ) ),
		);
	}

	private static function invalid(): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'settings' ) );
	}
}
