<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\PlacementService;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldParsers;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\SheetLayout;
use RoosterLMS\Orgs\Registration;
use RoosterLMS\Orgs\RegistrationResult;
use RoosterLMS\Orgs\StaffImport;
use RoosterLMS\Orgs\StaffRow;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitResolver;
use RoosterLMS\Orgs\UnitTypes;
use RoosterLMS\Reports\Export\ExportFormat;
use RoosterLMS\Spreadsheet\XlsxWriter;

defined( 'ABSPATH' ) || exit;

class StaffController extends Controller {

	public const MAX_BYTES = 5242880;

	public const BATCH_INLINE = 50;

	public const BATCH_MAX = 200;

	public const UNITS_MAX = 50;

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/registrations',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register' ),
					'permission_callback' => array( $this, 'can_manage_members' ),
					'args'                => array(
						'org'           => $org,
						'first_name'    => self::text( __( 'First name.', 'rooster-lms' ), 100 ),
						'last_name'     => self::text( __( 'Last name.', 'rooster-lms' ), 100 ),
						'email'         => Args::schema(
							array(
								'description' => __( 'E-mail address.', 'rooster-lms' ),
								'type'        => 'string',
								'format'      => 'email',
								'maxLength'   => 100,
								'required'    => true,
							)
						),
						'job_role_id'   => Args::optional_id( __( 'Job role of the organisation\'s active set (0 = none).', 'rooster-lms' ) ),
						'location_id'   => Args::optional_id( __( 'Unit of the organisation, of any level that allows members (0 = none).', 'rooster-lms' ) ),
						'is_manager'    => Args::boolean( __( 'Also a manager of the organisation.', 'rooster-lms' ), false ),
						'is_instructor' => Args::boolean( __( 'Also an instructor of the organisation.', 'rooster-lms' ), false ),
						'manages'       => self::unit_list( __( 'Units the member manages (unit IDs; added to their role assignments).', 'rooster-lms' ) ),
						'teaches'       => self::unit_list( __( 'Units the member teaches in (unit IDs; added to their role assignments).', 'rooster-lms' ) ),
						'unit_ids'      => self::placement_list(),
						'status'        => Args::choice( array( '', 'active', 'graduated', 'inactive' ), '', __( 'Staff status (empty = not specified).', 'rooster-lms' ) ),
						'active_until'  => Args::schema(
							array(
								'description' => __( 'Last active day (Y-m-d); empty for none.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 10,
								'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
								'default'     => '',
							)
						),
						'on_existing'   => self::on_existing(),
						'lang'          => Args::lang(),
						'fields'        => Args::schema( self::fields_schema() + array( 'default' => array() ) ),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/registrations/batch',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'batch' ),
					'permission_callback' => array( $this, 'can_manage_members' ),
					'args'                => array(
						'org'         => $org,
						'rows'        => Args::schema(
							array(
								'description' => __( 'The rows of the registration grid (more than 50 run in the background).', 'rooster-lms' ),
								'type'        => 'array',
								'minItems'    => 1,
								'maxItems'    => self::BATCH_MAX,
								'required'    => true,
								'items'       => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'properties'           => array(
										'first_name'    => array(
											'type'      => 'string',
											'maxLength' => 100,
										),
										'last_name'     => array(
											'type'      => 'string',
											'maxLength' => 100,
										),
										'email'         => array(
											'type'      => 'string',
											'maxLength' => 100,
										),
										'job_role_id'   => array(
											'type'    => 'integer',
											'minimum' => 0,
										),
										'location_id'   => array(
											'type'    => 'integer',
											'minimum' => 0,
										),
										'is_manager'    => array( 'type' => 'boolean' ),
										'is_instructor' => array( 'type' => 'boolean' ),
										'manages'       => self::unit_items(),
										'teaches'       => self::unit_items(),
										'unit_ids'      => self::placement_items(),
										'status'        => array(
											'type' => 'string',
											'enum' => array( '', 'active', 'graduated', 'inactive' ),
										),
										'active_until'  => array(
											'type'    => 'string',
											'pattern' => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
										),
										'fields'        => self::fields_schema(),
									),
								),
							)
						),
						'on_existing' => self::on_existing(),
						'notify'      => Args::boolean( __( 'E-mail each new account a link to set its password (inline batches of at most 50 rows only).', 'rooster-lms' ), false ),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/staff-imports',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'can_manage_members' ),
					'args'                => array(
						'org'             => $org,
						'mode'            => Args::mode(),
						'on_existing'     => self::on_existing(),
						'preview_hash'    => Args::schema(
							array(
								'description' => __( 'The hash of the preview of the same file (apply).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 64,
								'pattern'     => '^[a-f0-9]*$',
								'default'     => '',
							)
						),
						'lang'            => Args::lang(),
						'confirm_columns' => Args::schema(
							array(
								'description' => __( 'Import although asked fields have no column (apply).', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => false,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/staff-imports/template',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'template' ),
					'permission_callback' => array( $this, 'can_manage_members' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	private static function on_existing(): array {
		return Args::choice( Registration::ON_EXISTING, Registration::OVERWRITE, __( 'What to do when the e-mail address already has an account: skip, overwrite, add or move.', 'rooster-lms' ) );
	}

	private static function existing( \WP_REST_Request $request ): string {
		$value = self::str( $request, 'on_existing' );
		return in_array( $value, Registration::ON_EXISTING, true ) ? $value : Registration::OVERWRITE;
	}

	private static function unit_items(): array {
		return array(
			'type'     => 'array',
			'maxItems' => self::UNITS_MAX,
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	private static function unit_list( string $description ): array {
		return Args::schema( array( 'description' => $description ) + self::unit_items() + array( 'default' => array() ) );
	}

	private static function placement_items(): array {
		return array(
			'type'     => 'array',
			'maxItems' => PlacementService::MAX,
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	private static function placement_list(): array {
		return Args::schema(
			array( 'description' => __( 'Units of the organisation the member is placed at, the first the main one (several only when the organisation allows several units per member; empty = location_id).', 'rooster-lms' ) )
			+ self::placement_items()
			+ array( 'default' => array() )
		);
	}

	private static function placements_of( array $data, bool $multi ): array {
		$location = isset( $data['location_id'] ) && is_numeric( $data['location_id'] ) ? max( 0, (int) $data['location_id'] ) : 0;
		$ids      = array();
		foreach ( is_array( $data['unit_ids'] ?? null ) ? $data['unit_ids'] : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 && ! in_array( (int) $id, $ids, true ) ) {
				$ids[] = (int) $id;
			}
		}
		if ( array() === $ids ) {
			return array(
				'location' => $location,
				'extra'    => array(),
				'problems' => array(),
			);
		}
		$extra = array_slice( $ids, 1, PlacementService::MAX - 1 );
		return array(
			'location' => $ids[0],
			'extra'    => $multi ? $extra : array(),
			'problems' => ! $multi && array() !== $extra ? array( 'several_units' ) : array(),
		);
	}

	private static function several( $value ): bool {
		return is_array( $value ) && count( array_unique( array_filter( array_map( 'intval', array_filter( $value, 'is_numeric' ) ), static fn( int $id ): bool => $id > 0 ) ) ) > 1;
	}

	private static function multi_unit( int $org_id ): bool {
		return (bool) Services::org_repo()->get( $org_id )?->settings->multi_unit;
	}

	private static function unit_ids( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 && ! in_array( (string) (int) $id, $out, true ) ) {
				$out[] = (string) (int) $id;
			}
		}
		return array_slice( $out, 0, self::UNITS_MAX );
	}

	public static function row_from( array $data, string $lang, bool $multi = false ): StaffRow {
		$job_role = isset( $data['job_role_id'] ) && is_numeric( $data['job_role_id'] ) ? max( 0, (int) $data['job_role_id'] ) : 0;
		$units    = self::placements_of( $data, $multi );
		$location = $units['location'];
		$role     = $job_role > 0 ? ( Services::job_role_repo()->get_many( array( $job_role ) )[ $job_role ] ?? null ) : null;
		$status   = isset( $data['status'] ) && is_string( $data['status'] ) ? $data['status'] : '';
		$until    = isset( $data['active_until'] ) && is_string( $data['active_until'] ) ? $data['active_until'] : '';
		$text     = static fn( string $key ): string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? mb_substr( trim( sanitize_text_field( (string) $data[ $key ] ) ), 0, 100 ) : '';
		return new StaffRow(
			0,
			$text( 'first_name' ),
			$text( 'last_name' ),
			$text( 'email' ),
			$job_role > 0 ? ( null === $role ? '#' . $job_role : $role->slug ) : '',
			$location > 0 ? (string) $location : '',
			array_key_exists( 'is_manager', $data ) ? ! empty( $data['is_manager'] ) : null,
			array_key_exists( 'is_instructor', $data ) ? ! empty( $data['is_instructor'] ) : null,
			'' === $status ? null : MemberStatus::from_slug( $status ),
			'' === $until ? null : $until,
			$lang,
			$units['problems'],
			array(),
			self::unit_ids( $data['manages'] ?? array() ),
			self::unit_ids( $data['teaches'] ?? array() ),
			true,
			array(),
			array(),
			$units['extra'],
			self::cells_from( $data['fields'] ?? array() )
		);
	}

	private static function fields_schema(): array {
		return array(
			'description'          => __( 'Values of the organisation\'s registration fields, by field (x{id} or the field\'s key).', 'rooster-lms' ),
			'type'                 => 'object',
			'maxProperties'        => 30,
			'patternProperties'    => array(
				'^(x[1-9][0-9]{0,4}|[a-z0-9_]{1,32})$' => array(
					'type'      => 'string',
					'maxLength' => 190,
				),
			),
			'additionalProperties' => false,
		);
	}

	private static function cells_from( $fields ): array {
		$out = array();
		foreach ( StaffRow::cells_of( $fields ) as $key => $value ) {
			if ( 'path' === $key || 1 === preg_match( '/^[td][0-9]+$/', $key ) ) {
				continue;
			}
			$out[ $key ] = mb_substr( trim( sanitize_text_field( $value ) ), 0, 190 );
		}
		return $out;
	}

	private static function text( string $description, int $max ): array {
		return array(
			'description'       => $description,
			'type'              => 'string',
			'maxLength'         => $max,
			'default'           => '',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( Args::class, 'sanitize_text' ),
		);
	}

	public function can_manage_members( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org_members', self::int( $request, 'org' ) );
	}

	public function register( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org_id = self::int( $request, 'org' );
				$job    = self::int( $request, 'job_role_id' );
				$units  = self::placements_of(
					array(
						'location_id' => self::int( $request, 'location_id' ),
						'unit_ids'    => $request->get_param( 'unit_ids' ),
					),
					self::several( $request->get_param( 'unit_ids' ) ) && self::multi_unit( $org_id )
				);
				$place  = $units['location'];
				$row    = new StaffRow(
					0,
					self::str( $request, 'first_name' ),
					self::str( $request, 'last_name' ),
					self::str( $request, 'email' ),
					self::row_from( array( 'job_role_id' => $job ), $lang )->job_role,
					$place > 0 ? (string) $place : '',
					(bool) $request->get_param( 'is_manager' ),
					(bool) $request->get_param( 'is_instructor' ),
					'' === self::str( $request, 'status' ) ? null : MemberStatus::from_slug( self::str( $request, 'status' ) ),
					'' === self::str( $request, 'active_until' ) ? null : self::str( $request, 'active_until' ),
					$lang,
					$units['problems'],
					array(),
					self::unit_ids( $request->get_param( 'manages' ) ),
					self::unit_ids( $request->get_param( 'teaches' ) ),
					true,
					array(),
					array(),
					$units['extra'],
					self::cells_from( $request->get_param( 'fields' ) )
				);
				$result = Services::registration()->register( $org_id, $row, self::org_actor(), self::existing( $request ) );
				return new \WP_REST_Response(
					array_merge(
						array(
							'outcome'  => $result->outcome,
							'user_id'  => $result->user_id,
							'problems' => array_values( $result->problems ),
						),
						$result->shape()
					),
					'created' === $result->outcome ? 201 : 200
				);
			}
		);
	}

	public function import( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org_id = self::int( $request, 'org' );
				$file   = self::upload( $request, 'file', self::MAX_BYTES, array( 'xlsx', 'csv' ) );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				if ( 'apply' !== self::str( $request, 'mode' ) ) {
					$preview = Services::staff_import()->preview( $org_id, $file['path'], $file['ext'], self::org_actor(), self::existing( $request ) );
					return new \WP_REST_Response(
						array(
							'rows'            => $preview->rows,
							'totals'          => (object) $preview->totals,
							'hash'            => $preview->hash,
							'columns'         => (object) ( $preview->columns + array( 'map' => (object) $preview->mapping ) ),
							'mode'            => $preview->mode,
							'missing'         => $preview->missing,
							'missing_labels'  => StaffImport::labels_of( $org_id, $preview->missing ),
							'confirm_columns' => $preview->confirm,
						),
						200
					);
				}
				if ( '' === self::str( $request, 'preview_hash' ) ) {
					return new \WP_Error(
						'rest_missing_callback_param',
						/* translators: %s: parameter name. */
						sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), 'preview_hash' ),
						array(
							'status' => 400,
							'params' => array( 'preview_hash' ),
						)
					);
				}
				$result = Services::staff_import()->apply( $org_id, $file['path'], $file['ext'], self::str( $request, 'preview_hash' ), self::org_actor(), self::existing( $request ), true === $request->get_param( 'confirm_columns' ) );
				$run_id = (int) ( $result['run_id'] ?? 0 );
				return new \WP_REST_Response(
					array(
						'outcomes' => (object) ( $result['outcomes'] ?? array() ),
						'run_id'   => $run_id,
					),
					$run_id > 0 ? 202 : 200
				);
			}
		);
	}

	public function batch( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org_id   = self::int( $request, 'org' );
				$actor    = self::org_actor();
				$existing = self::existing( $request );
				$rows     = array();
				$seen     = array();
				$dupes    = array();
				$multi = null;
				foreach ( self::values( $request, 'rows' ) as $index => $data ) {
					$data = is_array( $data ) ? $data : array();
					if ( null === $multi && self::several( $data['unit_ids'] ?? null ) ) {
						$multi = self::multi_unit( $org_id );
					}
					$row = self::row_from( $data, $lang, (bool) $multi );
					$key = strtolower( trim( $row->email ) );
					if ( '' !== $key && isset( $seen[ $key ] ) ) {
						$dupes[ $index ] = $row;
						continue;
					}
					$seen[ $key ]   = true;
					$rows[ $index ] = $row;
				}
				$notify = true === $request->get_param( 'notify' );
				if ( $notify && count( $rows ) + count( $dupes ) > self::BATCH_INLINE ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'notify' ) );
				}
				if ( count( $rows ) + count( $dupes ) > self::BATCH_INLINE ) {
					$run_id = Services::staff_import()->queue( $org_id, array_values( $rows ), $actor, $existing, count( $dupes ) );
					return new \WP_REST_Response( array( 'run_id' => $run_id ), 202 );
				}
				$results = Services::registration()->register_rows( $org_id, $rows, $actor, $existing );
				foreach ( $dupes as $index => $row ) {
					$results[ $index ] = RegistrationResult::typed( 'invalid', 0, array( 'duplicate' ), $row );
				}
				$totals = array_fill_keys( RegistrationResult::OUTCOMES, 0 );
				$out    = array();
				foreach ( $results as $index => $result ) {
					++$totals[ $result->outcome ];
					$out[ $index ] = array_merge(
						array(
							'index'    => (int) $index,
							'email'    => ( $rows[ $index ] ?? $dupes[ $index ] )->email,
							'outcome'  => $result->outcome,
							'problems' => array_values( $result->problems ),
							'user_id'  => $result->user_id,
						),
						$result->shape()
					);
				}
				ksort( $out );
				$answer = array(
					'totals' => $totals,
					'rows'   => array_values( $out ),
				);
				if ( $notify ) {
					$answer['notified'] = self::notify_created( $org_id, $results );
				}
				return new \WP_REST_Response( $answer, 200 );
			}
		);
	}

	private static function notify_created( int $org_id, array $results ): int {
		$sent = 0;
		foreach ( $results as $result ) {
			if ( 'created' !== $result->outcome || $result->user_id <= 0 ) {
				continue;
			}
			$user = get_userdata( $result->user_id );
			if ( $user instanceof \WP_User && \RoosterLMS\Registration\Front\Mails::set_password( $user, Services::notifier()->language_of( $result->user_id, $org_id ) ) ) {
				++$sent;
			}
		}
		return $sent;
	}

	public function template( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$org = Services::org_repo()->get( self::int( $request, 'org' ) );
				if ( null === $org ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$book = self::in_language( $lang, static fn(): array => self::sample_book( $org, $lang ) );
				return $this->deliver(
					static function ( $out ) use ( $book ): void {
						$own = null === $out;
						if ( $own ) {
							if ( ! headers_sent() ) {
								nocache_headers();
								header( 'Content-Type: ' . ExportFormat::XLSX->content_type() );
								header( 'Content-Disposition: attachment; filename="staff-template.xlsx"' );
								header( 'X-Content-Type-Options: nosniff' );
							}
							$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the download to the response body.
						}
						self::write_book( $book, $out );
						if ( $own ) {
							fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response stream opened above.
						}
					}
				);
			}
		);
	}

	private static function sample_book( \RoosterLMS\Orgs\Org $org, string $lang ): array {
		$root   = FieldSet::hidden_root( $org->id );
		$layout = SheetLayout::for( $org, $lang, $root );
		$shown  = FieldSet::of( $org, $lang );
		$lists  = self::sample_lists( $org, $layout, $shown, $lang, $root );
		$role   = $lists['job_role'][0] ?? '';
		$until  = StaffStatus::to_dmy( ( (int) gmdate( 'Y', \RoosterLMS\Core\Clock::timestamp() ) + 1 ) . '-12-31' );
		$dates  = array();
		foreach ( $layout->columns as $i => $column ) {
			$def = $column['def'];
			if ( null !== $def && FieldDef::FIELD === $def->entry && 'date' === $def->kind ) {
				$dates[ $i ] = array( '' !== $def->min_date ? $def->min_date : FieldParsers::DATE_MIN, '' !== $def->max_date ? $def->max_date : FieldParsers::DATE_MAX );
			} elseif ( 'active_until' === $column['key'] ) {
				$dates[ $i ] = array( '2000-01-01', '2100-12-31' );
			}
		}
		return array(
			'title'        => __( 'Staff', 'rooster-lms' ),
			'layout'       => $layout,
			'examples'     => self::sample_rows( $org, $layout, $shown, $lang, $role, $until, $root ),
			'instructions' => array(
				'title' => __( 'Instructions', 'rooster-lms' ),
				'rows'  => self::sample_instructions( $org, $layout, $shown, $lang ),
			),
			'lists'        => array(
				'title'   => __( 'Lists', 'rooster-lms' ),
				'columns' => array_filter( $lists, static fn( array $values ): bool => array() !== $values ),
			),
			'dates'        => $dates,
		);
	}

	private static function write_book( array $book, $out ): void {
		$layout = $book['layout'];
		$xlsx   = new XlsxWriter(
			$book['title'],
			$layout->headers(),
			array(
				'header_row'       => 2,
				'freeze'           => 'A3',
				'autofilter_row'   => 2,
				'required'         => $layout->required(),
				'hidden_first_row' => $layout->keys_row(),
			)
		);
		foreach ( $book['examples'] as $row ) {
			$xlsx->add_row( $row );
		}
		$help = $xlsx->add_sheet( $book['instructions']['title'] );
		foreach ( $book['instructions']['rows'] as $row ) {
			$xlsx->add_row_to( $help, $row );
		}
		$names = array();
		if ( array() !== $book['lists']['columns'] ) {
			$sheet = $xlsx->add_sheet( $book['lists']['title'], true );
			$keys  = array_keys( $book['lists']['columns'] );
			$max   = max( array_map( 'count', $book['lists']['columns'] ) );
			for ( $r = 0; $r < $max; $r++ ) {
				$row = array();
				foreach ( $keys as $key ) {
					$row[] = (string) ( $book['lists']['columns'][ $key ][ $r ] ?? '' );
				}
				$xlsx->add_row_to( $sheet, $row );
			}
			foreach ( $keys as $c => $key ) {
				$letter        = XlsxWriter::column_letter( $c );
				$names[ $key ] = 'rl_' . $key;
				$xlsx->define_name( $names[ $key ], $sheet, '$' . $letter . '$1:$' . $letter . '$' . count( $book['lists']['columns'][ $key ] ) );
			}
		}
		$first = 3;
		$last  = StaffImport::MAX_ROWS + 2;
		foreach ( $layout->columns as $i => $column ) {
			$letter = XlsxWriter::column_letter( $i );
			if ( '' !== $column['list'] && isset( $names[ $column['list'] ] ) ) {
				$xlsx->add_validation( $letter . $first . ':' . $letter . $last, $names[ $column['list'] ] );
			}
			if ( isset( $book['dates'][ $i ] ) ) {
				$xlsx->add_date_validation( $letter . $first . ':' . $letter . $last, $book['dates'][ $i ][0], $book['dates'][ $i ][1] );
			}
		}
		$xlsx->write_to( $out );
	}

	private static function sample_lists( \RoosterLMS\Orgs\Org $org, SheetLayout $layout, FieldSet $shown, string $lang, int $root ): array {
		$want = array();
		foreach ( $layout->columns as $column ) {
			if ( '' !== $column['list'] ) {
				$want[ $column['list'] ] = true;
			}
		}
		$out = array();
		foreach ( array_keys( $want ) as $list ) {
			$out[ $list ] = array();
		}
		if ( isset( $want['job_role'] ) ) {
			$roles           = Services::job_role_repo()->for_org( $org->id );
			$ids             = array_map( static fn( $role ): int => (int) $role->id, $roles );
			$names           = array() === $ids ? array() : Services::job_role_repo()->names( $ids, Switcher::current() );
			$out['job_role'] = Collate::texts( array_values( array_unique( array_filter( array_map( 'strval', $names ) ) ) ), $lang );
		}
		$levels = array_filter( array_keys( $want ), static fn( string $name ): bool => 1 === preg_match( '/^[td]\d+$/', $name ) );
		if ( array() !== $levels ) {
			$mine  = OrgScope::for_user( get_current_user_id() )->unit_scope( $org->id, OrgScope::MANAGE_MASK );
			$scope = null === $mine && $root > 0 ? array( $root ) : $mine;
			$units = array();
			foreach ( UnitLabels::units( $org->id, $scope ) as $unit ) {
				$type = UnitTypes::of( $org, $unit );
				$key  = null === $type ? '' : ( $org->settings->type_mode() ? 't' . $type->id : 'd' . $unit->depth );
				if ( isset( $want[ $key ] ) ) {
					$units[ $unit->id ] = $key;
				}
			}
			$names = array() === $units ? array() : Services::org_unit_repo()->names( array_keys( $units ), Strings::writes_stored( $lang ) ? '' : $lang );
			$by    = array();
			foreach ( $units as $id => $key ) {
				$name = trim( (string) ( $names[ $id ] ?? '' ) );
				if ( '' !== $name ) {
					$by[ $key ][ $name ] = true;
				}
			}
			foreach ( $by as $key => $set ) {
				$out[ $key ] = Collate::texts( array_map( 'strval', array_keys( $set ) ), $lang );
			}
		}
		if ( isset( $want['status'] ) ) {
			$out['status'] = array( StaffStatus::label( StaffStatus::ACTIVE ), StaffStatus::label( StaffStatus::GRADUATED ), StaffStatus::label( StaffStatus::INACTIVE ) );
		}
		if ( isset( $want['yesno'] ) ) {
			$out['yesno'] = array( __( 'Yes', 'rooster-lms' ), __( 'No', 'rooster-lms' ) );
		}
		foreach ( $shown->fields() as $def ) {
			if ( 'select' === $def->kind && isset( $want[ $def->sheet_key() ] ) ) {
				$labels                   = array_map( static fn( array $opt ): string => (string) ( $opt['shown'] ?? $opt['label'] ?? '' ), $def->active_options() );
				$labels                   = array_values( array_filter( $labels, static fn( string $l ): bool => '' !== $l ) );
				$out[ $def->sheet_key() ] = $def->ordered ? $labels : Collate::texts( $labels, $lang );
			}
		}
		return $out;
	}

	public static function headers_for( int $org_id, string $lang ): array {
		return self::in_language(
			$lang,
			static function () use ( $org_id, $lang ): array {
				$levels = array();
				$above  = UnitResolver::levels_hidden( $org_id );
				foreach ( UnitLabels::depth_labels( $org_id, $lang ) as $depth => $pair ) {
					if ( $depth > $above ) {
						$levels[] = (string) $pair[0];
					}
				}
				return array_merge(
					array(
						__( 'First name', 'rooster-lms' ),
						__( 'Last name', 'rooster-lms' ),
						__( 'E-mail', 'rooster-lms' ),
						__( 'Job role', 'rooster-lms' ),
					),
					$levels,
					self::multi_unit( $org_id ) ? array( StaffImport::also_at_header() ) : array(),
					array(
						__( 'Manager', 'rooster-lms' ),
						__( 'Instructor', 'rooster-lms' ),
						__( 'Manages', 'rooster-lms' ),
						__( 'Teaches', 'rooster-lms' ),
						__( 'Status', 'rooster-lms' ),
						__( 'Active until', 'rooster-lms' ),
					)
				);
			}
		);
	}

	public static function template_headers(): array {
		return array(
			__( 'First name', 'rooster-lms' ),
			__( 'Last name', 'rooster-lms' ),
			__( 'E-mail', 'rooster-lms' ),
			__( 'Job role', 'rooster-lms' ),
			__( 'Location', 'rooster-lms' ),
			__( 'Manager', 'rooster-lms' ),
			__( 'Instructor', 'rooster-lms' ),
			__( 'Status', 'rooster-lms' ),
			__( 'Active until', 'rooster-lms' ),
		);
	}

	private static function sample_rows( \RoosterLMS\Orgs\Org $org, SheetLayout $layout, FieldSet $shown, string $lang, string $role, string $until, int $root ): array {
		$org_id = $org->id;
		$mine   = OrgScope::for_user( get_current_user_id() )->unit_scope( $org_id, OrgScope::MANAGE_MASK );
		$scope  = null === $mine && $root > 0 ? array( $root ) : $mine;
		$keys   = array();
		foreach ( $layout->columns as $column ) {
			$keys[ $column['key'] ] = true;
		}
		$level_of = static function ( $unit ) use ( $org ): string {
			$type = UnitTypes::of( $org, $unit );
			return null === $type ? '' : ( $org->settings->type_mode() ? 't' . $type->id : 'd' . $unit->depth );
		};
		$first    = null;
		$child    = null;
		foreach ( UnitLabels::units( $org_id, $scope ) as $unit ) {
			if ( null === $first && isset( $keys[ $level_of( $unit ) ] ) ) {
				$first = $unit;
			} elseif ( null !== $first && null === $child && $unit->parent_id === $first->id && isset( $keys[ $level_of( $unit ) ] ) ) {
				$child = $unit;
			}
		}
		$last  = $child ?? $first;
		$chain = array();
		if ( null !== $last ) {
			$top   = (int) Services::org_unit_repo()->root( $org_id )?->id;
			$chain = array_values( array_diff( Services::org_unit_repo()->ancestor_ids( $last->id ), array( $top ) ) );
		}
		$names   = array() === $chain ? array() : Services::org_unit_repo()->names( $chain, $lang );
		$cells   = static function ( array $ids ) use ( $names, $level_of ): array {
			$out = array();
			foreach ( $ids as $id ) {
				$unit = Services::org_unit_repo()->get( (int) $id );
				$key  = null === $unit ? '' : $level_of( $unit );
				if ( '' !== $key && ! isset( $out[ $key ] ) ) {
					$out[ $key ] = (string) ( $names[ $id ] ?? '' );
				}
			}
			return $out;
		};
		$upper   = null === $child ? $chain : array_slice( $chain, 0, -1 );
		$managed = '';
		foreach ( array_reverse( array_values( array_filter( array( $first?->id, $child?->id ) ) ) ) as $id ) {
			$unit = Services::org_unit_repo()->get( $id );
			if ( null !== $unit && UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_MANAGERS ) && ! in_array( $id, (array) $mine, true ) ) {
				$managed = (string) ( Services::org_unit_repo()->path_labels( array( $id ), $lang )[ $id ] ?? '' );
				break;
			}
		}
		$yes    = __( 'Yes', 'rooster-lms' );
		$no     = __( 'No', 'rooster-lms' );
		$active = StaffStatus::label( StaffStatus::ACTIVE );
		$values = array(
			array( 'first_name' => 'Maria', 'last_name' => 'Papadopoulou', 'email' => 'maria@example.com', 'job_role' => $role, 'manager' => $no, 'instructor' => $no, 'status' => $active, 'active_until' => $until ) + $cells( $chain ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one example row per line.
			array( 'first_name' => 'Nikos', 'last_name' => 'Georgiou', 'email' => 'nikos@example.com', 'job_role' => $role, 'manager' => $yes, 'instructor' => $no, 'status' => $active ) + $cells( $upper ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one example row per line.
			array( 'first_name' => 'Eleni', 'last_name' => 'Ioannou', 'email' => 'eleni@example.com', 'manager' => $no, 'instructor' => $no, 'manages' => $managed ) + $cells( $chain ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one example row per line.
		);
		foreach ( $shown->fields() as $def ) {
			if ( $def->asked() && isset( $keys[ $def->sheet_key() ] ) ) {
				$values[0][ $def->sheet_key() ] = self::sample_value( $def, $lang, $yes );
			}
		}
		$out = array();
		foreach ( $values as $row ) {
			$line = array();
			foreach ( $layout->columns as $column ) {
				$line[] = (string) ( $row[ $column['key'] ] ?? '' );
			}
			$out[] = $line;
		}
		return $out;
	}

	private static function sample_value( FieldDef $def, string $lang, string $yes ): string {
		switch ( $def->kind ) {
			case 'number':
				return FieldParsers::decimal_comma( $lang ) ? '12,5' : '12.5';
			case 'date':
				$day = '2000-01-01' >= ( '' !== $def->min_date ? $def->min_date : FieldParsers::DATE_MIN ) && '2000-01-01' <= ( '' !== $def->max_date ? $def->max_date : FieldParsers::DATE_MAX ) ? '2000-01-01' : ( '' !== $def->min_date ? $def->min_date : FieldParsers::DATE_MIN );
				return StaffStatus::to_dmy( $day );
			case 'select':
				$first = $def->active_options()[0] ?? null;
				return null === $first ? '' : (string) ( $first['shown'] ?? $first['label'] ?? '' );
			case 'yesno':
				return $yes;
			default:
				return mb_substr( 'A-1001', 0, max( 1, $def->max ), 'UTF-8' );
		}
	}

	private static function sample_instructions( \RoosterLMS\Orgs\Org $org, SheetLayout $layout, FieldSet $shown, string $lang ): array {
		$required = __( 'Required', 'rooster-lms' );
		$optional = __( 'Optional', 'rooster-lms' );
		$mark     = FieldParsers::decimal_comma( $lang ) ? ',' : '.';
		$rows     = array( array( __( 'Column', 'rooster-lms' ), __( 'Required or optional', 'rooster-lms' ), __( 'What to write', 'rooster-lms' ), __( 'Accepted forms', 'rooster-lms' ) ) );
		foreach ( $layout->columns as $column ) {
			$def  = $column['def'];
			$what = '';
			$form = '';
			switch ( $column['entry'] ) {
				case 'core':
					$what = match ( $def?->core ) {
						'email' => __( 'The person\'s e-mail address (one row per person).', 'rooster-lms' ),
						'job_role' => __( 'One of the organisation\'s job roles (see the list).', 'rooster-lms' ),
						'also_at' => __( 'Further units of the person.', 'rooster-lms' ),
						default => __( 'The person\'s name.', 'rooster-lms' ),
					};
					$form = 'also_at' === $def?->core ? __( 'Unit paths with " / " between levels, several separated by |.', 'rooster-lms' ) : ( 'job_role' === $def?->core ? __( 'The name in any site language, or its key.', 'rooster-lms' ) : '' );
					break;
				case 'level':
					/* translators: %s: a unit type's name ("Department"). */
					$what = sprintf( __( 'The name of the person\'s %s.', 'rooster-lms' ), $column['header'] );
					$form = __( 'The name in any site language; several units of one parent separated by |.', 'rooster-lms' );
					break;
				case 'path':
					$what = __( 'The person\'s unit as a path.', 'rooster-lms' );
					$form = __( 'Names with " / " between levels ("Region / Hotel / Department").', 'rooster-lms' );
					break;
				case 'field':
					$what = '' !== (string) $def?->help ? (string) $def->help : (string) $column['header'];
					$form = self::kind_rule( $def, $mark );
					break;
				default:
					[ $what, $form ] = self::staff_rule( $column['key'] );
			}
			$rows[] = array( $column['header'], $column['required'] ? $required : $optional, $what, $form );
		}
		$rows[] = array();
		$rows[] = array( __( 'Leave row 1 of the Staff sheet hidden and in place: it tells the import which column is which, whatever the headers say.', 'rooster-lms' ) );
		$rows[] = array( __( 'Rows with an example.com address are examples: the import skips them.', 'rooster-lms' ) );
		/* translators: %d: the most data rows of a sheet. */
		$rows[] = array( sprintf( __( 'At most %d people per file.', 'rooster-lms' ), StaffImport::MAX_ROWS ) );
		$rows[] = array( __( 'Dates: day first (31/12/2026), with the month\'s name (31 December 2026), ISO (2026-12-31) or an Excel date. Date fields need four-digit years within the field\'s range; Active until is between 2000 and 2100.', 'rooster-lms' ) );
		/* translators: %s: the decimal mark (a comma or a full stop). */
		$rows[] = array( sprintf( __( 'Numbers: the decimal mark of this sheet is "%s"; when a number has both "." and ",", the last one is the decimal mark.', 'rooster-lms' ), $mark ) );
		$rows[] = array( __( 'Choices and Yes / No: the label in any site language, or the choice\'s key.', 'rooster-lms' ) );
		/* translators: 1: language code, 2: structure template key, 3: revision number. */
		$rows[] = array( sprintf( __( 'Sheet language: %1$s · Template: %2$s · Registration fields revision: %3$d', 'rooster-lms' ), '' !== $lang ? $lang : Switcher::current(), '' !== $org->settings->template ? $org->settings->template : '—', $shown->rev ) );
		return $rows;
	}

	private static function kind_rule( ?FieldDef $def, string $mark ): string {
		if ( null === $def ) {
			return '';
		}
		switch ( $def->kind ) {
			case 'number':
				/* translators: %s: the decimal mark. */
				return sprintf( __( 'A number, at most 4 decimals; decimal mark "%s".', 'rooster-lms' ), $mark );
			case 'date':
				/* translators: 1: earliest date, 2: latest date (DD/MM/YYYY). */
				return sprintf( __( 'A date between %1$s and %2$s, four-digit year.', 'rooster-lms' ), StaffStatus::to_dmy( '' !== $def->min_date ? $def->min_date : FieldParsers::DATE_MIN ), StaffStatus::to_dmy( '' !== $def->max_date ? $def->max_date : FieldParsers::DATE_MAX ) );
			case 'select':
				return __( 'One of the choices (see the list), in any site language, or its key.', 'rooster-lms' );
			case 'yesno':
				return __( 'Yes or No, in any site language.', 'rooster-lms' );
			default:
				/* translators: %d: the most characters. */
				$rule = sprintf( __( 'Text, at most %d characters.', 'rooster-lms' ), $def->max );
				return $def->unique ? $rule . ' ' . __( 'Each person\'s value must be different.', 'rooster-lms' ) : $rule;
		}
	}

	private static function staff_rule( string $key ): array {
		return match ( $key ) {
			'manager' => array( __( 'Whether the person manages the organisation.', 'rooster-lms' ), __( 'Yes or No.', 'rooster-lms' ) ),
			'instructor' => array( __( 'Whether the person teaches in the organisation.', 'rooster-lms' ), __( 'Yes or No.', 'rooster-lms' ) ),
			'manages' => array( __( 'Units the person manages.', 'rooster-lms' ), __( 'Unit paths with " / " between levels, several separated by |.', 'rooster-lms' ) ),
			'teaches' => array( __( 'Units the person teaches in.', 'rooster-lms' ), __( 'Unit paths with " / " between levels, several separated by |.', 'rooster-lms' ) ),
			'status' => array( __( 'The person\'s staff status.', 'rooster-lms' ), __( 'Active, Graduated or Inactive.', 'rooster-lms' ) ),
			'active_until' => array( __( 'The last day the person is active.', 'rooster-lms' ), __( 'A date (see below).', 'rooster-lms' ) ),
			default => array( '', '' ),
		};
	}

	private static function in_language( string $lang, callable $work ): array {
		$lang = Language::normalize( $lang );
		if ( '' === $lang || Names::match( $lang ) === Names::match( Switcher::current() ) ) {
			return $work();
		}
		return Switcher::with( $lang, $work );
	}
}
