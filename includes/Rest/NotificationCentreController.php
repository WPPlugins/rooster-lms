<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Messages\Catalog;
use RoosterLMS\Messages\Context;
use RoosterLMS\Messages\MessageLog;
use RoosterLMS\Messages\Placeholders;
use RoosterLMS\Messages\Renderer;
use RoosterLMS\Messages\Seeder;
use RoosterLMS\Messages\Sender;
use RoosterLMS\Messages\Side;
use RoosterLMS\Messages\StaffRoles;
use RoosterLMS\Messages\Template;
use RoosterLMS\Messages\TemplateRepository;
use RoosterLMS\Messages\TemplateService;

defined( 'ABSPATH' ) || exit;

final class NotificationCentreController extends Controller {

	public const SETTINGS = array( 'msg_track', 'msg_quiet_hours', 'msg_quiet_from', 'msg_quiet_to', 'learner_inactive_days', 'notify_delay_minutes', 'offers_weekly_cap' );

	public function register_routes(): void {
		$fields = self::fields();
		$this->route(
			'/notifications/templates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => $fields + array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/notifications/templates/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'one' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array(
						'id'   => Args::id( __( 'Template ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array( 'id' => Args::id( __( 'Template ID.', 'rooster-lms' ) ) ) + $fields + array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array( 'id' => Args::id( __( 'Template ID.', 'rooster-lms' ) ) ),
				),
			)
		);
		foreach ( array( 'duplicate', 'reset' ) as $action ) {
			$this->route(
				'/notifications/templates/(?P<id>\d+)/' . $action,
				array(
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $action ),
						'permission_callback' => array( $this, 'manager' ),
						'args'                => array( 'id' => Args::id( __( 'Template ID.', 'rooster-lms' ) ) ),
					),
				)
			);
		}
		$this->route(
			'/notifications/templates/(?P<id>\d+)/test',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array(
						'id'    => Args::id( __( 'Template ID.', 'rooster-lms' ) ),
						'email' => array(
							'type'        => 'string',
							'format'      => 'email',
							'maxLength'   => 100,
							'description' => __( 'Where the test goes (default: your own address).', 'rooster-lms' ),
						),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/notifications/templates/(?P<id>\d+)/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array(
						'id'          => Args::id( __( 'Template ID.', 'rooster-lms' ) ),
						'subject'     => $fields['subject'],
						'body'        => $fields['body'],
						'body_format' => $fields['body_format'],
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/notifications/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => array( $this, 'manager' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'manager' ),
					'args'                => array(
						'msg_track'             => array(
							'type'        => 'boolean',
							'description' => __( 'Track opens and clicks.', 'rooster-lms' ),
						),
						'msg_quiet_hours'       => array(
							'type'        => 'boolean',
							'description' => __( 'Hold messages back during quiet hours.', 'rooster-lms' ),
						),
						'msg_quiet_from'        => Args::optional_integer( __( 'Quiet hours start (hour).', 'rooster-lms' ), 0, 23 ),
						'msg_quiet_to'          => Args::optional_integer( __( 'Quiet hours end (hour).', 'rooster-lms' ), 0, 23 ),
						'learner_inactive_days' => Args::optional_integer( __( 'Days without activity before the learner_inactive event (0 = off).', 'rooster-lms' ), 0, 365 ),
						'notify_delay_minutes'  => Args::optional_integer( __( 'Minutes a digest waits after the first change.', 'rooster-lms' ), 1, 1440 ),
						'offers_weekly_cap'     => Args::optional_integer( __( 'Offer e-mails (earlier learners, invitations) per person in 7 days (0 = no limit).', 'rooster-lms' ), 0, 14 ),
					),
				),
			)
		);
	}

	private static function fields(): array {
		$text = static fn( int $max, string $description ): array => array(
			'type'        => 'string',
			'maxLength'   => $max,
			'description' => $description,
		);
		return array(
			'msg_key'      => $text( 64, __( 'A notification key, or "custom".', 'rooster-lms' ) ),
			'side'         => array(
				'type'        => 'string',
				'enum'        => array( 'learner', 'staff' ),
				'description' => __( 'To the learner or to staff.', 'rooster-lms' ),
			),
			'enabled'      => array(
				'type'        => 'boolean',
				'description' => __( 'On or off.', 'rooster-lms' ),
			),
			'custom_name'  => $text( 190, __( 'A custom notification\'s name.', 'rooster-lms' ) ),
			'subject'      => $text( TemplateService::MAX_SUBJECT, __( 'Subject (placeholders allowed).', 'rooster-lms' ) ),
			'body'         => array(
				'type'              => 'string',
				'maxLength'         => TemplateService::MAX_BODY,
				'description'       => __( 'Body (placeholders allowed).', 'rooster-lms' ),
				'sanitize_callback' => array( Args::class, 'raw_string' ),
			),
			'body_format'  => array(
				'type'        => 'string',
				'enum'        => array( 'text', 'html' ),
				'description' => __( 'Text or HTML.', 'rooster-lms' ),
			),
			'trigger_key'  => $text( 64, __( 'The event a custom notification reacts to, or "live_lesson".', 'rooster-lms' ) ),
			'timing'       => array(
				'type'        => 'string',
				'enum'        => array( 'on_event', 'before', 'after', 'at_time' ),
				'description' => __( 'On the event, before, after, or at a time of day.', 'rooster-lms' ),
			),
			'offset_min'   => array(
				'type'        => 'integer',
				'minimum'     => -525600,
				'maximum'     => 525600,
				'description' => __( 'Minutes before or after; for a time of day, days × 1440 (negative: before).', 'rooster-lms' ),
			),
			'at_time'      => array(
				'type'        => 'string',
				'pattern'     => '^(|([01][0-9]|2[0-3]):[0-5][0-9])$',
				'description' => __( 'Time of day (HH:MM).', 'rooster-lms' ),
			),
			'min_lead_min' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'maximum'     => 10080,
				'description' => __( 'Not sent when the lesson is scheduled less than this many minutes ahead.', 'rooster-lms' ),
			),
			'scope_type'   => array(
				'type'        => 'string',
				'enum'        => array( 'site', 'course', 'category', 'lesson' ),
				'description' => __( 'Where it applies.', 'rooster-lms' ),
			),
			'scope_ids'    => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => TemplateService::MAX_SCOPE,
				'description' => __( 'Courses, categories or lessons (units).', 'rooster-lms' ),
			),
			'only_this'    => array(
				'type'        => 'boolean',
				'description' => __( 'Send only this instead of the default within its scope.', 'rooster-lms' ),
			),
			'staff_roles'  => array(
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => array_keys( StaffRoles::bits() ),
				),
				'description' => __( 'Which staff: trainers, managers (of the organisation concerned), unit_managers (of the part concerned and above it), reviewers (of an admissions flow), admins.', 'rooster-lms' ),
			),
		);
	}

	public function manager( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( TemplateService::CAP );
	}

	private static function given( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array_keys( self::fields() ) as $field ) {
			if ( null !== $request->get_param( $field ) ) {
				$out[ $field ] = $request->get_param( $field );
			}
		}
		return $out;
	}

	public function list( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn( string $lang ): \WP_REST_Response => self::no_store( self::payload( $lang ) )
		);
	}

	public static function payload( string $lang ): array {
		$rows = TemplateRepository::full_all();
		if ( self::missing_defaults( $rows ) ) {
			Seeder::seed();
			$rows = TemplateRepository::full_all();
		}
		$counts = MessageLog::counts();
		$out    = array();
		foreach ( $rows as $t ) {
			$out[] = self::shape( $t, $counts[ $t->id ] ?? array() );
		}
		return self::meta( $lang ) + array( 'templates' => $out );
	}

	private static function missing_defaults( array $rows ): bool {
		$have = array();
		foreach ( $rows as $t ) {
			if ( $t->is_default() ) {
				$have[ $t->msg_key . ':' . $t->side->value ] = true;
			}
		}
		foreach ( Catalog::entries() as $key => $entry ) {
			foreach ( (array) $entry['sides'] as $side ) {
				if ( ! isset( $have[ $key . ':' . (int) $side ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function meta( string $lang ): array {
		$keys = array();
		foreach ( Catalog::entries() as $key => $entry ) {
			$keys[ $key ] = array(
				'group'        => $entry['group'],
				'label'        => $entry['label'],
				'staff_label'  => $entry['staff_label'],
				'sides'        => $entry['sides'],
				'description'  => $entry['description'],
				'placeholders' => Placeholders::groups_for( (string) $key ),
				'editable'     => 'earlier_learners' !== $key,
			);
		}
		$languages = array();
		foreach ( Names::languages() as $code ) {
			$languages[] = array(
				'code'    => $code,
				'name'    => Names::native_name( $code ),
				'default' => Names::default_language() === $code,
			);
		}
		return array(
			'groups'       => Catalog::group_labels(),
			'keys'         => $keys,
			'events'       => Catalog::events(),
			'placeholders' => Placeholders::catalogue(),
			'roles'        => StaffRoles::labels(),
			'settings'     => self::settings_data(),
			'languages'    => $languages,
			'lang'         => $lang,
			'translates'   => Services::strings() instanceof Strings && \RoosterLMS\I18n\Providers::current()->supports_strings() && count( $languages ) > 1,
		);
	}

	private static function shape( Template $t, array $counts = array() ): array {
		$entry = Catalog::entry( $t->msg_key );
		return $t->to_array() + array(
			'name'          => '' !== $t->custom_name ? $t->custom_name : Catalog::label( $t->msg_key, $t->side ),
			'group'         => $t->is_custom() ? 'custom' : ( $entry['group'] ?? 'courses' ),
			'timed'         => $t->is_timed(),
			'default_text'  => Renderer::is_default_text( $t ),
			'staff_choices' => Side::STAFF === $t->side ? StaffRoles::choices( $t->msg_key ) : array(),
			'counts'        => array(
				'sent'       => (int) ( $counts[1] ?? 0 ),
				'failed'     => (int) ( $counts[2] ?? 0 ),
				'suppressed' => (int) ( $counts[3] ?? 0 ),
			),
		);
	}

	public function one( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$t = TemplateRepository::full( self::int( $request, 'id' ) );
				if ( null === $t ) {
					return Errors::not_found();
				}
				return self::no_store( self::shape( $t ) + self::texts_in( $t, $lang ) );
			}
		);
	}

	private static function texts_in( Template $t, string $lang ): array {
		$strings = Services::strings();
		$edit    = Strings::edit_language( $lang );
		return array(
			'edit_lang'    => $edit,
			'edit_stored'  => Strings::writes_stored( $lang ),
			'edit_subject' => $strings->edit_value( TextObject::MESSAGE, $t->id, $t->subject, $lang, 'subject' ),
			'edit_body'    => $strings->edit_value( TextObject::MESSAGE, $t->id, $t->body, $lang, 'html' ),
			'edit_name'    => '' === $t->custom_name ? '' : $strings->edit_value( TextObject::MESSAGE, $t->id, $t->custom_name, $lang, 'name' ),
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$data            = self::given( $request );
				$data['msg_key'] = Template::CUSTOM;
				$t               = ( new TemplateService() )->create( $data, Actor::admin( self::user() ) );
				return self::no_store( self::shape( $t ) + self::texts_in( $t, $lang ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$data = self::given( $request );
				unset( $data['msg_key'] );
				$t = ( new TemplateService() )->update( self::int( $request, 'id' ), $data, Actor::admin( self::user() ), (string) $request->get_param( 'lang' ) );
				return self::no_store( self::shape( $t ) + self::texts_in( $t, $lang ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				if ( ! ( new TemplateService() )->delete( self::int( $request, 'id' ), Actor::admin( self::user() ) ) ) {
					return Errors::not_found();
				}
				return self::no_store( array( 'deleted' => true ) );
			}
		);
	}

	public function duplicate( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$t = ( new TemplateService() )->duplicate( self::int( $request, 'id' ), Actor::admin( self::user() ) );
				return self::no_store( self::shape( $t ) + self::texts_in( $t, $lang ), 201 );
			}
		);
	}

	public function reset( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$t = ( new TemplateService() )->reset_text( self::int( $request, 'id' ), Actor::admin( self::user() ) );
				return self::no_store( self::shape( $t ) + self::texts_in( $t, $lang ) );
			}
		);
	}

	public function test( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$t = TemplateRepository::full( self::int( $request, 'id' ) );
				if ( null === $t ) {
					return Errors::not_found();
				}
				$email = sanitize_email( (string) $request->get_param( 'email' ) );
				if ( ! is_email( $email ) ) {
					$email = (string) wp_get_current_user()->user_email;
				}
				$out = Sender::test( $t, $email, $lang, self::user() );
				return self::no_store(
					array(
						'sent'    => $out['sent'],
						'subject' => $out['subject'],
						'message' => $out['sent']
							/* translators: %s: e-mail address. */
							? sprintf( __( 'A test was sent to %s.', 'rooster-lms' ), $email )
							: __( 'The test could not be sent: the site\'s mail did not accept it.', 'rooster-lms' ),
					)
				);
			}
		);
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$t = TemplateRepository::full( self::int( $request, 'id' ) );
				if ( null === $t ) {
					return Errors::not_found();
				}
				$format = 'text' === $request->get_param( 'body_format' ) ? Template::TEXT : ( 'html' === $request->get_param( 'body_format' ) ? Template::HTML : $t->body_format );
				$texts  = null === $request->get_param( 'subject' ) && null === $request->get_param( 'body' ) ? Renderer::texts( $t, $lang ) : array(
					'subject' => TemplateService::clean_text( 'subject', (string) $request->get_param( 'subject' ), $format ),
					'body'    => TemplateService::clean_text( 'body', (string) $request->get_param( 'body' ), $format ),
					'format'  => $format,
				);
				$ctx    = new Context( 0, $lang, 0, 0, 0, 0, 0, 0, 0, 0, Placeholders::samples() );
				$parts  = Renderer::resolve( $texts, $ctx );
				$html   = Services::branded_renderer()->render( 0, $lang, $parts['subject'], $parts['body'] );
				return self::no_store(
					array(
						'subject' => $parts['subject'],
						'html'    => $html,
					)
				);
			}
		);
	}

	private static function settings_data(): array {
		$out = array();
		foreach ( self::SETTINGS as $key ) {
			$out[ $key ] = Settings::get( $key );
		}
		$out['timezone'] = (string) wp_timezone_string();
		return $out;
	}

	public function settings( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		return self::no_store( self::settings_data() );
	}

	public function save_settings( \WP_REST_Request $request ): \WP_REST_Response {
		$values = array();
		foreach ( self::SETTINGS as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		if ( array() !== $values ) {
			Settings::update( $values );
		}
		return self::no_store( self::settings_data() );
	}
}
