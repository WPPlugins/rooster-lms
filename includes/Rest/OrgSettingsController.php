<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgBranding;
use RoosterLMS\Orgs\OrgKind;
use RoosterLMS\Orgs\OrgSignatures;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\UI\Looks;

defined( 'ABSPATH' ) || exit;

final class OrgSettingsController extends Controller {

	public const LOGO_MAX_BYTES = 1048576;

	public const SIGNATURE_MAX_BYTES = 2097152;

	public const LOGO_MIMES = array(
		'png'      => 'image/png',
		'jpg|jpeg' => 'image/jpeg',
		'webp'     => 'image/webp',
	);

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_update' ),
					'args'                => array(
						'org'               => $org,
						'registration'      => self::registration_schema(),
						'display_name'      => Args::schema(
							array(
								'description' => __( 'Name shown in e-mails and the portal (empty = the organisation\'s name).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 190,
							)
						),
						'catalogue_listing' => Args::schema(
							array(
								'description' => __( 'Members list the whole catalogue (null = the site setting).', 'rooster-lms' ),
								'type'        => array( 'boolean', 'null' ),
							)
						),
						'email_footer'      => Args::schema(
							array(
								'description' => __( 'Footer of branded e-mails (plain text).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 2000,
							)
						),
						'sender_name'       => Args::schema(
							array(
								'description' => __( 'From name of branded e-mails (empty = the site\'s).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 190,
							)
						),
						'kind'              => Args::schema(
							array(
								'description' => __( 'The organisation\'s type in your own words, for example NGO or Academy (empty = none).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => OrgKind::MAX,
							)
						),
						'ui_template'       => Args::schema(
							array(
								'description' => __( 'The organisation\'s look (the key of a registered look; empty = the site\'s look).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([a-z0-9-]{1,64})?$',
							)
						),
						'branding'          => self::branding_schema(),
						'details'           => self::details_schema(),
						'brand_lang'        => self::brand_lang_schema(),
						'names'             => Args::names(),
						'lang'              => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/logo',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'logo' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'        => $org,
						'brand_lang' => self::brand_lang_schema(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/signatures/(?P<slot>[12])/image',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'signature_image' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'  => $org,
						'slot' => self::slot_schema(),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/signatures',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'signatures' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'        => $org,
						'signatures' => self::signatures_schema(),
						'brand_lang' => self::brand_lang_schema(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	private static function brand_lang_schema(): array {
		return array_merge(
			Args::lang(),
			array( 'description' => __( 'Language of the e-mail texts and logo given (empty or the site\'s default language: the stored values; another language: its own values, empty ones fall back to the default language\'s).', 'rooster-lms' ) )
		);
	}

	private static function brand_lang( \WP_REST_Request $request ): string {
		$lang = Language::normalize( self::str( $request, 'brand_lang' ) );
		return OrgBranding::default_language() === $lang ? '' : $lang;
	}

	private static function branding_schema(): array {
		return Args::schema(
			array(
				'description'          => __( 'Logo, colour, e-mail footer and sender name.', 'rooster-lms' ),
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'logo_id'     => array(
						'type'    => array( 'integer', 'null' ),
						'minimum' => 0,
					),
					'color'       => array(
						'type'      => 'string',
						'maxLength' => 7,
						'pattern'   => '^(#[0-9a-fA-F]{3}|#[0-9a-fA-F]{6})?$',
					),
					'footer'      => array(
						'type'      => 'string',
						'maxLength' => 2000,
					),
					'sender_name' => array(
						'type'      => 'string',
						'maxLength' => 190,
					),
				),
			)
		);
	}

	private static function details_schema(): array {
		return Args::schema(
			array(
				'description'          => __( 'Seat limit, time zone, e-mail language and portal tabs (site administrators).', 'rooster-lms' ),
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'seat_limit'         => array(
						'type'    => array( 'integer', 'null' ),
						'minimum' => 0,
					),
					'timezone'           => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'lang'               => array(
						'type'      => 'string',
						'maxLength' => 35,
					),
					'instructor_reports' => array(
						'type' => 'boolean',
					),
					'notify_above_root'  => array(
						'type' => 'boolean',
					),
					'portal_tabs'        => array(
						'description'          => __( 'Portal tabs shown (true) or hidden (false) for this organisation, by tab slug; null removes an override.', 'rooster-lms' ),
						'type'                 => 'object',
						'patternProperties'    => array(
							'^[a-z0-9-]{1,40}$' => array(
								'type' => array( 'boolean', 'null' ),
							),
						),
						'additionalProperties' => false,
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_update( \WP_REST_Request $request ) {
		$allowed = $this->can_manage( $request );
		if ( true !== $allowed || ! $request->has_param( 'details' ) ) {
			return $allowed;
		}
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				return self::shape( self::org( self::int( $request, 'org' ) ), self::str( $request, 'lang' ) );
			}
		);
	}

	private static function hidden_root( int $org_id ): bool {
		return ApparentRoot::unit_in( $org_id ) > 0 && ApparentRoot::hides();
	}

	private const ROOT_PARAMS = array( 'branding', 'names', 'ui_template', 'display_name', 'email_footer', 'sender_name', 'kind' );

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$org_id = self::int( $request, 'org' );
				$org    = self::org( $org_id );
				$actor  = self::org_actor();
				if ( self::hidden_root( $org_id ) ) {
					foreach ( self::ROOT_PARAMS as $param ) {
						if ( $request->has_param( $param ) ) {
							DomainError::raise( ErrorCode::FORBIDDEN );
						}
					}
				}
				$group  = static fn( string $name ): ?array => $request->has_param( $name ) && is_array( $request->get_param( $name ) ) ? $request->get_param( $name ) : null;
				$detail = $group( 'details' );
				if ( null !== $detail ) {
					$seats = array_key_exists( 'seat_limit', $detail ) ? ( null === $detail['seat_limit'] ? null : (int) $detail['seat_limit'] ) : $org->seat_limit;
					$org   = Services::orgs()->set_details(
						$org_id,
						$seats,
						array_key_exists( 'timezone', $detail ) ? sanitize_text_field( (string) $detail['timezone'] ) : $org->timezone,
						array_key_exists( 'lang', $detail ) ? sanitize_text_field( (string) $detail['lang'] ) : $org->lang,
						self::site_actor()
					);
				}
				$lang  = self::brand_lang( $request );
				$texts = array();
				$patch = array();
				$registration = $group( 'registration' );
				if ( null !== $registration ) {
					$org = FieldStore::save( $org, $registration, self::str( $request, 'lang' ), $actor )['org'];
				}
				if ( $request->has_param( 'display_name' ) ) {
					$texts['display_name'] = sanitize_text_field( self::str( $request, 'display_name' ) );
				}
				if ( $request->has_param( 'catalogue_listing' ) ) {
					$listing                    = $request->get_param( 'catalogue_listing' );
					$patch['catalogue_listing'] = null === $listing ? null : (bool) $listing;
				}
				if ( $request->has_param( 'email_footer' ) ) {
					$texts['email_footer'] = sanitize_textarea_field( self::str( $request, 'email_footer' ) );
				}
				if ( $request->has_param( 'sender_name' ) ) {
					$texts['sender_name'] = sanitize_text_field( self::str( $request, 'sender_name' ) );
				}
				if ( $request->has_param( 'kind' ) ) {
					$texts[ OrgKind::FIELD ] = OrgKind::clean( self::str( $request, 'kind' ) );
				}
				if ( '' === $lang ) {
					$patch = array_merge( $patch, $texts );
					$texts = array();
				}
				if ( $request->has_param( 'ui_template' ) ) {
					$look = self::str( $request, 'ui_template' );
					if ( '' !== $look && ! Looks::exists( $look ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'look' ) );
					}
					$patch['ui_template'] = $look;
				}
				if ( null !== $detail && array_key_exists( 'instructor_reports', $detail ) ) {
					$patch['instructor_reports'] = true === $detail['instructor_reports'];
				}
				if ( null !== $detail && array_key_exists( 'notify_above_root', $detail ) ) {
					$patch['notify_above_root'] = true === $detail['notify_above_root'];
				}
				if ( null !== $detail && is_array( $detail['portal_tabs'] ?? null ) ) {
					$tabs = $org->settings->portal_tabs ?? array();
					foreach ( $detail['portal_tabs'] as $slug => $value ) {
						$slug = \RoosterLMS\Blocks\OrgContext::canonical_tab( (string) $slug );
						if ( null === $value ) {
							unset( $tabs[ $slug ] );
						} else {
							$tabs[ $slug ] = true === $value;
						}
					}
					$patch['portal_tabs'] = $tabs;
				}
				if ( array() !== $patch ) {
					$org = Services::orgs()->update_settings( $org_id, $patch, $actor );
				}
				$branding = $group( 'branding' );
				if ( null !== $branding && '' !== $lang ) {
					foreach ( array(
						'footer'      => 'email_footer',
						'sender_name' => 'sender_name',
					) as $key => $field ) {
						if ( array_key_exists( $key, $branding ) ) {
							$texts[ $field ] = 'footer' === $key ? sanitize_textarea_field( (string) $branding[ $key ] ) : sanitize_text_field( (string) $branding[ $key ] );
						}
					}
					if ( array_key_exists( 'logo_id', $branding ) ) {
						$texts['logo_id'] = null === $branding['logo_id'] ? 0 : max( 0, (int) $branding['logo_id'] );
					}
					$branding = array_intersect_key( $branding, array( 'color' => true ) );
				}
				if ( null !== $branding && array() !== $branding ) {
					$logo = $org->logo_id;
					if ( array_key_exists( 'logo_id', $branding ) ) {
						$logo = null === $branding['logo_id'] || (int) $branding['logo_id'] <= 0 ? null : (int) $branding['logo_id'];
					}
					$org = Services::orgs()->set_branding(
						$org_id,
						$logo,
						array_key_exists( 'color', $branding ) ? (string) $branding['color'] : $org->brand_color,
						array_key_exists( 'footer', $branding ) ? sanitize_textarea_field( (string) $branding['footer'] ) : $org->settings->email_footer,
						array_key_exists( 'sender_name', $branding ) ? sanitize_text_field( (string) $branding['sender_name'] ) : $org->settings->sender_name,
						$actor
					);
				}
				$by_lang = '' === $lang || array() === $texts ? array() : array( $lang => $texts );
				foreach ( self::names( $request ) as $code => $name ) {
					if ( OrgBranding::default_language() !== $code ) {
						$by_lang[ $code ]['name'] = $name;
					} elseif ( '' !== trim( $name ) && $name !== $org->name ) {
						$org = Services::orgs()->update( $org_id, $name, $org->slug, $actor );
					}
				}
				foreach ( $by_lang as $code => $values ) {
					$org = Services::orgs()->set_translations( $org_id, (string) $code, $values, $actor );
				}
				return self::shape( '' === $lang && array() === $by_lang ? $org : self::org( $org_id ), self::str( $request, 'lang' ) );
			}
		);
	}

	public function logo( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org_id = self::int( $request, 'org' );
				$org    = self::org( $org_id );
				if ( self::hidden_root( $org_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$file = self::upload( $request, 'file', self::LOGO_MAX_BYTES, array( 'png', 'jpg', 'jpeg', 'webp' ) );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				$check = wp_check_filetype_and_ext( $file['path'], $file['name'], self::LOGO_MIMES );
				if ( empty( $check['type'] ) || ! in_array( $check['type'], self::LOGO_MIMES, true ) ) {
					return Errors::file_rejected( 'type' );
				}
				$name = is_string( $check['proper_filename'] ?? null ) && '' !== $check['proper_filename'] ? $check['proper_filename'] : $file['name'];
				if ( ! function_exists( 'wp_handle_sideload' ) ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
				}
				if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
				}
				if ( ! function_exists( 'media_handle_sideload' ) ) {
					require_once ABSPATH . 'wp-admin/includes/media.php';
				}
				$attachment_id = media_handle_sideload(
					array(
						'name'     => $name,
						'tmp_name' => $file['path'],
					),
					0,
					/* translators: %s: organisation name. */
					sprintf( __( 'Logo of %s', 'rooster-lms' ), $org->name )
				);
				if ( is_wp_error( $attachment_id ) ) {
					return Errors::file_rejected( 'upload' );
				}
				$lang = self::brand_lang( $request );
				try {
					$org = '' === $lang
						? Services::orgs()->set_branding( $org_id, (int) $attachment_id, $org->brand_color, $org->settings->email_footer, $org->settings->sender_name, self::org_actor() )
						: Services::orgs()->set_translations( $org_id, $lang, array( 'logo_id' => (int) $attachment_id ), self::org_actor() );
				} catch ( \Throwable $e ) {
					wp_delete_attachment( (int) $attachment_id, true );
					throw $e;
				}
				return new \WP_REST_Response( self::shape( $org ), 201 );
			}
		);
	}

	private static function slot_schema(): array {
		return Args::schema(
			array(
				'description' => __( 'Signature slot (1 or 2).', 'rooster-lms' ),
				'type'        => 'integer',
				'enum'        => OrgSignatures::SLOTS,
				'required'    => true,
			)
		);
	}

	private static function signatures_schema(): array {
		$slot = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'name'  => array(
					'type'      => 'string',
					'maxLength' => OrgSignatures::MAX_LENGTH,
				),
				'role'  => array(
					'type'      => 'string',
					'maxLength' => OrgSignatures::MAX_LENGTH,
				),
				'image' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
		);
		return Args::schema(
			array(
				'description'          => __( 'The certificate signatures by slot (1, 2): name, role and image (0 removes it).', 'rooster-lms' ),
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'1' => $slot,
					'2' => $slot,
				),
				'required'             => true,
			)
		);
	}

	public function signature_image( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org_id = self::int( $request, 'org' );
				$slot   = self::int( $request, 'slot' );
				$org    = self::org( $org_id );
				if ( self::hidden_root( $org_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$file = self::upload( $request, 'file', self::SIGNATURE_MAX_BYTES, array( 'png', 'jpg', 'jpeg', 'webp' ) );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				$check = wp_check_filetype_and_ext( $file['path'], $file['name'], self::LOGO_MIMES );
				if ( empty( $check['type'] ) || ! in_array( $check['type'], self::LOGO_MIMES, true ) ) {
					return Errors::file_rejected( 'type' );
				}
				$name = is_string( $check['proper_filename'] ?? null ) && '' !== $check['proper_filename'] ? $check['proper_filename'] : $file['name'];
				if ( ! function_exists( 'wp_handle_sideload' ) ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
				}
				if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
				}
				if ( ! function_exists( 'media_handle_sideload' ) ) {
					require_once ABSPATH . 'wp-admin/includes/media.php';
				}
				$attachment_id = media_handle_sideload(
					array(
						'name'     => $name,
						'tmp_name' => $file['path'],
					),
					0,
					/* translators: 1: 1 or 2, 2: organisation name. */
					sprintf( __( 'Signature %1$d of %2$s', 'rooster-lms' ), $slot, $org->name )
				);
				if ( is_wp_error( $attachment_id ) ) {
					return Errors::file_rejected( 'upload' );
				}
				$stored = OrgSignatures::stored( $org_id )[ $slot ];
				try {
					OrgSignatures::set( $org_id, $slot, (int) $attachment_id, $stored['name'], $stored['role'], self::org_actor() );
				} catch ( \Throwable $e ) {
					wp_delete_attachment( (int) $attachment_id, true );
					throw $e;
				}
				return new \WP_REST_Response( self::signatures_shape( $org_id ), 201 );
			}
		);
	}

	public function signatures( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$org_id = self::int( $request, 'org' );
				$org    = self::org( $org_id );
				if ( self::hidden_root( $org_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$lang  = self::brand_lang( $request );
				$given = (array) $request->get_param( 'signatures' );
				$actor = self::org_actor();
				\RoosterLMS\Data\Transaction::run(
					static function () use ( $org, $given, $lang, $actor ): void {
						$stored = OrgSignatures::stored( $org->id );
						foreach ( OrgSignatures::SLOTS as $slot ) {
							$values = $given[ (string) $slot ] ?? $given[ $slot ] ?? null;
							if ( ! is_array( $values ) ) {
								continue;
							}
							$row   = $stored[ $slot ];
							$image = array_key_exists( 'image', $values ) ? max( 0, (int) $values['image'] ) : $row['image'];
							if ( '' === $lang ) {
								OrgSignatures::set( $org->id, $slot, $image, (string) ( $values['name'] ?? $row['name'] ), (string) ( $values['role'] ?? $row['role'] ), $actor );
								continue;
							}
							$shown = OrgBranding::signature_texts( $org, $slot, $lang );
							OrgSignatures::set_in( $org->id, $slot, $lang, $image, (string) ( $values['name'] ?? $shown['name'] ), (string) ( $values['role'] ?? $shown['role'] ), $actor );
						}
					}
				);
				return self::signatures_shape( $org_id );
			}
		);
	}

	private static function signatures_shape( int $org_id ): array {
		OrgSignatures::forget( $org_id );
		$out = array();
		foreach ( OrgSignatures::stored( $org_id ) as $slot => $row ) {
			$out[] = array(
				'slot'  => $slot,
				'image' => $row['image'],
				'url'   => $row['image'] > 0 ? (string) wp_get_attachment_image_url( $row['image'], 'medium' ) : '',
				'name'  => $row['name'],
				'role'  => $row['role'],
			);
		}
		return array( 'signatures' => $out );
	}

	private static function org( int $org_id ): Org {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $org;
	}

	private static function registration_schema(): array {
		$text = static fn( int $max ): array => array(
			'type'      => 'string',
			'maxLength' => $max,
		);
		return Args::schema(
			array(
				'description'          => __( 'The registration fields (the list you see, in order) and the revision you read.', 'rooster-lms' ),
				'type'                 => 'object',
				'properties'           => array(
					'rev'    => array(
						'type'     => 'integer',
						'minimum'  => 0,
						'required' => true,
					),
					'place'  => array(
						'type' => 'string',
						'enum' => array( 'optional', 'required' ),
					),
					'fields' => array(
						'type'     => 'array',
						'maxItems' => 100,
						'required' => true,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'core'    => array(
									'type' => 'string',
									'enum' => array( 'first_name', 'last_name', 'email', 'job_role', 'also_at' ),
								),
								'type'    => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => 65535,
								),
								'depth'   => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => 64,
								),
								'above'   => array( 'type' => 'boolean' ),
								'id'      => array(
									'type'    => 'integer',
									'minimum' => 0,
									'maximum' => 65535,
								),
								'key'     => $text( 64 ),
								'label'   => $text( 200 ),
								'help'    => $text( 400 ),
								'kind'    => array(
									'type' => 'string',
									'enum' => array( 'text', 'number', 'date', 'select', 'yesno' ),
								),
								'mode'    => array(
									'type' => 'string',
									'enum' => array( 'off', 'optional', 'required' ),
								),
								'unique'  => array( 'type' => 'boolean' ),
								'max'     => array( 'type' => array( 'integer', 'string' ) ),
								'min'     => array( 'type' => 'string' ),
								'ordered' => array( 'type' => 'boolean' ),
								'opts'    => array(
									'type'     => 'array',
									'maxItems' => 60,
									'items'    => array(
										'type'                 => 'object',
										'properties'           => array(
											'id'      => array(
												'type'    => 'integer',
												'minimum' => 0,
												'maximum' => 65535,
											),
											'key'     => $text( 64 ),
											'label'   => $text( 200 ),
											'retired' => array( 'type' => 'boolean' ),
										),
										'additionalProperties' => false,
									),
								),
							),
							'additionalProperties' => false,
						),
					),
				),
				'additionalProperties' => false,
			)
		);
	}

	private static function shape( Org $org, string $lang = '' ): array {
		$settings     = array_diff_key( $org->settings->to_array(), array( 'registration' => true ) );
		$registration = FieldStore::view( $org, $lang, FieldSet::hidden_root( $org->id ) );
		if ( self::hidden_root( $org->id ) ) {
			return array(
				'org_id'       => $org->id,
				'settings'     => array_diff_key( $settings, array_flip( array( 'display_name', 'email_footer', 'sender_name', OrgKind::FIELD ) ) ),
				'registration' => $registration,
				'details'   => array(
					'seat_limit' => $org->seat_limit,
					'timezone'   => $org->timezone,
					'lang'       => $org->lang,
				),
				'languages' => array(
					'default' => OrgBranding::default_language(),
					'all'     => Args::languages(),
				),
			);
		}
		return array(
			'org_id'       => $org->id,
			'settings'     => $settings,
			'registration' => $registration,
			'branding'     => array(
				'logo_id'     => $org->logo_id,
				'logo'        => Presenter::image( $org->logo_id ),
				'color'       => $org->brand_color,
				'footer'      => $org->settings->email_footer,
				'sender_name' => $org->settings->sender_name,
			),
			'details'      => array(
				'seat_limit' => $org->seat_limit,
				'timezone'   => $org->timezone,
				'lang'       => $org->lang,
			),
			'languages'    => array(
				'default' => OrgBranding::default_language(),
				'all'     => Args::languages(),
			),
			'translations' => self::translations( $org ),
		);
	}

	private static function translations( Org $org ): array {
		$out      = array();
		$defaults = array( 'name' => $org->name ) + OrgBranding::default_texts( $org ) + $org->settings->kind_texts();
		foreach ( \RoosterLMS\I18n\Names::other_languages() as $lang ) {
			foreach ( Services::strings()->translate_fields( TextObject::ORG, $org->id, $defaults, $lang ) as $field => $text ) {
				if ( '' !== $text && $text !== $defaults[ $field ] ) {
					$out[ $lang ][ $field ] = $text;
				}
			}
		}
		foreach ( Services::strings()->all_fields( TextObject::ORG, $org->id ) as $lang => $values ) {
			if ( isset( $values['logo_id'] ) && (int) $values['logo_id'] > 0 ) {
				$out[ $lang ]['logo_id'] = (int) $values['logo_id'];
			}
		}
		return $out;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}
}
