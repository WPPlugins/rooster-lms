<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Invitations\Audiences;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationService;
use RoosterLMS\Invitations\InvitationTexts;
use RoosterLMS\Invitations\InviteesTable;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\Invitations\RsvpService;
use RoosterLMS\Invitations\YesAction;
use RoosterLMS\Spreadsheet\CsvReader;
use RoosterLMS\Spreadsheet\CsvWriter;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

class InvitationsController extends Controller {

	public const ROUTES = array(
		'/invitations'                             => array( 'GET', 'POST' ),
		'/invitations/(?P<id>\d+)'                 => array( 'PATCH' ),
		'/invitations/(?P<id>\d+)/preview'         => array( 'POST' ),
		'/invitations/(?P<id>\d+)/send'            => array( 'POST' ),
		'/invitations/(?P<id>\d+)/answer'          => array( 'POST' ),
		'/invitations/(?P<id>\d+)/invitees'        => array( 'GET' ),
		'/invitations/(?P<id>\d+)/invitees/import' => array( 'POST' ),
	);

	public const CSV_MAX_BYTES = 2097152;

	public function register_routes(): void {
		$id     = array( 'id' => Args::id( __( 'Invitation ID.', 'rooster-lms' ) ) );
		$lang   = array( 'lang' => Args::lang() );
		$fields = array(
			'occurrence_id'    => Args::optional_id( __( 'The live lesson occurrence (0 = the lesson\'s next one).', 'rooster-lms' ) ),
			'template_id'      => Args::optional_id( __( 'A message template of the notification centre (0 = the default wording or the own text).', 'rooster-lms' ) ),
			'subject'          => self::text( __( 'Own subject (empty = the default wording).', 'rooster-lms' ), 190 ),
			'body'             => self::text( __( 'Own text (empty = the default wording).', 'rooster-lms' ), 5000 ),
			'rsvp'             => Args::schema(
				array(
					'description' => __( 'The answers offered (missing = the site\'s default of new invitations).', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => array( 'yes', 'no', 'maybe' ),
					),
					'maxItems'    => 3,
				)
			),
			'rsvp_until'       => self::text( __( 'Answers close at (UTC, Y-m-d H:i); empty = the lesson\'s end plus the site\'s close window (Live sessions → Settings).', 'rooster-lms' ), 19 ),
			'yes_action'       => Args::schema(
				array(
					'description' => __( 'What a yes does: none, register the guest, enrol (free courses, or by an administrator), join_cohort (the target cohort); missing = the site\'s default of new invitations.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => array( 'none', 'register', 'enrol', 'join_cohort' ),
				)
			),
			'places'           => Args::integer( __( 'Most yes answers (0 = the lesson\'s places).', 'rooster-lms' ), 0, InvitationService::MAX_PLACES, 0 ),
			'attachment_ids'   => Args::schema(
				array(
					'description' => __( 'Media-library attachments (the programme).', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'maxItems'    => InvitationService::MAX_ATTACHMENTS,
					'default'     => array(),
				)
			),
			'target_cohort_id' => Args::optional_id( __( 'The cohort a yes joins (yes_action join_cohort); its organisation\'s managers only. With it the course may be 0.', 'rooster-lms' ) ),
		);
		$this->route(
			'/invitations',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'course_editor' ),
					'args'                => array(
						'course'           => Args::optional_id( __( 'Course ID (0 with target_cohort_id: the invitations to join that cohort).', 'rooster-lms' ) ),
						'unit'             => Args::optional_id( __( 'The lesson\'s unit (0 = every invitation of the course).', 'rooster-lms' ) ),
						'target_cohort_id' => Args::optional_id( __( 'With course 0: the invitations whose yes joins this cohort.', 'rooster-lms' ) ),
						'include'          => Args::optional_id( __( 'An invitation of the same target listed even when it is not among the 50 newest (the view of one invitation in the Invitations tab).', 'rooster-lms' ) ),
					) + $lang,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'course_editor' ),
					'args'                => array(
						'course' => Args::optional_id( __( 'Course ID (0 = an invitation to join the target cohort, without a course).', 'rooster-lms' ) ),
						'unit'   => Args::optional_id( __( 'The lesson\'s unit (0 = the course).', 'rooster-lms' ) ),
					) + $fields + $lang,
				),
			)
		);
		$patch = array();
		foreach ( $fields as $name => $arg ) {
			unset( $arg['default'] );
			$arg['required'] = false;
			$patch[ $name ]  = $arg + array( 'default' => null );
		}
		$this->route(
			'/invitations/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'invitation_editor' ),
					'args'                => $id + $patch + array(
						'state' => Args::choice( array( '', 'cancelled', 'draft' ), '', __( 'cancelled: stop the invitation (nothing more is sent, the links stop working); draft: a scheduled send is dropped.', 'rooster-lms' ) ),
					) + $lang,
				),
			)
		);
		$this->route(
			'/invitations/(?P<id>\d+)/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'invitation_editor' ),
					'args'                => $id + $lang,
				),
			)
		);
		$this->route(
			'/invitations/(?P<id>\d+)/send',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send' ),
					'permission_callback' => array( $this, 'invitation_editor' ),
					'args'                => $id + array(
						'scheduled_at' => self::text( __( 'Send later (UTC, Y-m-d H:i; Rooster LMS Pro). Empty = now.', 'rooster-lms' ), 19 ),
					) + $lang,
				),
			)
		);
		$this->route(
			'/invitations/(?P<id>\d+)/answer',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'answer' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => $id + array(
						'invitee' => Args::id( __( 'Invitee ID.', 'rooster-lms' ) ),
						'answer'  => Args::choice( array( 'yes', 'no', 'maybe' ), 'yes', __( 'The answer.', 'rooster-lms' ) ),
					) + $lang,
				),
			)
		);
		$this->route(
			'/invitations/(?P<id>\d+)/invitees',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'invitees' ),
					'permission_callback' => array( $this, 'invitation_editor' ),
					'args'                => $id + array(
						'format'   => Args::choice( array( 'json', 'csv', 'table' ), 'json', __( 'json: one page; csv: every row as a download; table: the data table\'s HTML.', 'rooster-lms' ) ),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 50 ),
						'answer'   => Args::choice( array( '', 'yes', 'no', 'maybe', 'none' ), '', __( 'Only this answer.', 'rooster-lms' ) ),
						'kit'      => Args::schema(
							array(
								'description' => __( 'The page that asks is under the Rooster admin chrome: the head and the pager in the kit markup.', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => false,
							)
						),
					) + $lang,
				),
			)
		);
		$this->route(
			'/invitations/(?P<id>\d+)/invitees/import',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'invitation_editor' ),
					'args'                => $id + array(
						'source'            => self::text( __( 'earlier, organisation, newsletter, csv, or an add-on\'s audience.', 'rooster-lms' ), 40, true ),
						'org_id'            => Args::optional_id( __( 'Organisation (source organisation).', 'rooster-lms' ) ),
						'list_id'           => Args::optional_id( __( 'Newsletter or add-on list (source newsletter).', 'rooster-lms' ) ),
						'cohort_id'         => Args::optional_id( __( 'Cohort (source cohort: its members).', 'rooster-lms' ) ),
						'unit_id'           => Args::optional_id( __( 'Unit of an organisation\'s structure (source unit: the members of it and below it).', 'rooster-lms' ) ),
						'csv'               => Args::schema(
							array(
								'description' => __( 'The CSV text (e-mail, first name, last name, language), when no file is uploaded.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => self::CSV_MAX_BYTES,
								'default'     => '',
							)
						),
						'consent_confirmed' => Args::boolean( __( 'For a CSV list: the people on it agreed to get invitations.', 'rooster-lms' ), false ),
						'dry_run'           => Args::boolean( __( 'Count and check only.', 'rooster-lms' ), true ),
					) + $lang,
				),
			)
		);
	}

	private static function text( string $description, int $max, bool $required = false ): array {
		$arg = Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
			)
		);
		if ( $required ) {
			$arg['required'] = true;
		} else {
			$arg['default'] = '';
		}
		return $arg;
	}

	public function course_editor( \WP_REST_Request $request ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$cohort = (int) $request->get_param( 'target_cohort_id' );
		if ( (int) $request->get_param( 'course' ) <= 0 && $cohort > 0 ) {
			if ( null === \RoosterLMS\Domain\Services::cohort_repo()->get( $cohort ) ) {
				return Errors::not_found();
			}
			return InvitationService::may_manage( 0, $user, $cohort ) ? true : Errors::forbidden();
		}
		$course = \RoosterLMS\Domain\Services::course_repo()->get( (int) $request->get_param( 'course' ) );
		if ( null === $course ) {
			return Errors::not_found();
		}
		return current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function invitation_editor( \WP_REST_Request $request ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( str_ends_with( (string) $request->get_route(), '/invitees' ) ) {
			$report = InvitationRepository::for_report( (int) $request->get_param( 'id' ) );
			if ( null !== $report && $report['invitation']->target_cohort_id > 0 ) {
				return InvitationService::may_manage_invitation( $report['invitation'], $user ) ? true : Errors::not_found();
			}
			return null !== $report && InvitationKind::INTEREST !== $report['invitation']->kind && $report['home_post_id'] > 0 && current_user_can( 'edit_post', $report['home_post_id'] ) ? true : Errors::not_found();
		}
		$inv = InvitationRepository::get( (int) $request->get_param( 'id' ) );
		return null !== $inv && InvitationKind::INTEREST !== $inv->kind && InvitationService::may_manage_invitation( $inv, $user ) ? true : Errors::not_found();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$actor  = Actor::admin( self::user() );
				$course = self::int( $request, 'course' );
				$list   = array();
				$found  = $course > 0 ? InvitationRepository::for_target( $course, self::int( $request, 'unit' ) ) : InvitationRepository::for_cohort( self::int( $request, 'target_cohort_id' ) );
				$include = self::int( $request, 'include' );
				if ( $include > 0 && ! in_array( $include, array_map( static fn( $inv ): int => $inv->id, $found ), true ) ) {
					$extra = InvitationRepository::get( $include );
					$unit  = self::int( $request, 'unit' );
					$same  = null !== $extra && InvitationKind::INTEREST !== $extra->kind && ( $course > 0
						? $extra->course_id === $course && ( $unit <= 0 || $extra->unit_id === $unit )
						: self::int( $request, 'target_cohort_id' ) === $extra->target_cohort_id && $extra->target_cohort_id > 0 );
					if ( $same ) {
						$found[] = $extra;
					}
				}
				$targets = \RoosterLMS\Domain\Services::cohort_repo()->get_many( array_map( static fn( $inv ): int => $inv->target_cohort_id, $found ) );
				foreach ( $found as $inv ) {
					if ( $course <= 0 && ! $inv->is_cohort_only() ) {
						continue;
					}
					if ( $inv->target_cohort_id > 0 && ! $inv->is_cohort_only() && ! InvitationService::may_manage_invitation( $inv, self::user() ) ) {
						continue;
					}
					$counts = InvitationRepository::counts( $inv );
					$list[] = $inv->to_array() + array(
						'title'              => InvitationKind::RSVP === $inv->kind ? \RoosterLMS\Invitations\InvitationMail::subject( $inv, $lang ) : '',
						'target_cohort_name' => isset( $targets[ $inv->target_cohort_id ] ) ? $targets[ $inv->target_cohort_id ]->name : '',
						'counts'             => $counts,
						'funnel'             => InvitationService::funnel_of( $inv, $counts ),
						'audiences'          => InvitationKind::RSVP === $inv->kind && ! $inv->is_cancelled() ? Audiences::available( $inv, $actor ) : array(),
					);
				}
				$new = InvitationService::defaults( $course, $actor );
				return self::no_store(
					array(
						'invitations'  => $list,
						'new'          => array(
							'rsvp'       => array_map( static fn( RsvpAnswer $a ): string => $a->slug(), RsvpAnswer::offered( (int) $new['rsvp'] ) ),
							'yes_action' => match ( YesAction::tryFrom( (int) $new['yes_action'] ) ) {
								YesAction::REGISTER => 'register',
								YesAction::ENROL => 'enrol',
								default => 'none',
							},
						),
						'defaults'     => InvitationTexts::defaults( $lang ),
						'placeholders' => InvitationTexts::PLACEHOLDERS,
						'free'         => $course > 0 && RsvpService::is_free( $course ),
						'may_grant'    => Audiences::site_admin( $actor ),
						'cohorts'      => Audiences::cohort_options( $actor ),
					)
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$inv = InvitationService::create( self::int( $request, 'course' ), self::int( $request, 'unit' ), array_filter( self::fields( $request ), static fn( $value ): bool => null !== $value ), Actor::admin( self::user() ) );
				return self::no_store( $inv->to_array(), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$actor = Actor::admin( self::user() );
				$id    = self::int( $request, 'id' );
				if ( 'cancelled' === $request->get_param( 'state' ) ) {
					return self::no_store( InvitationService::cancel( $id, $actor )->to_array() );
				}
				if ( 'draft' === $request->get_param( 'state' ) ) {
					return self::no_store( InvitationService::unschedule( $id, $actor )->to_array() );
				}
				$data = array();
				foreach ( self::fields( $request ) as $name => $value ) {
					if ( null !== $request->get_param( $name ) ) {
						$data[ $name ] = $value;
					}
				}
				return self::no_store( InvitationService::update( $id, $data, $actor )->to_array() );
			}
		);
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$preview = InvitationService::preview( self::int( $request, 'id' ), Actor::admin( self::user() ) );
				return self::no_store(
					$preview + array(
						'message' => sprintf(
							/* translators: %s: number of people. */
							_n( '%s person will get this invitation now.', '%s people will get this invitation now.', $preview['to_send'], 'rooster-lms' ),
							number_format_i18n( $preview['to_send'] )
						),
					)
				);
			}
		);
	}

	public function send( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				return self::no_store( InvitationService::send( self::int( $request, 'id' ), Actor::admin( self::user() ), self::str( $request, 'scheduled_at' ) ), 202 );
			}
		);
	}

	public function answer( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$row = InvitationRepository::invitee( self::int( $request, 'invitee' ) );
				if ( null === $row || self::int( $request, 'id' ) !== (int) $row['invitation_id'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$user  = self::user();
				$actor = (int) $row['user_id'] === $user ? Actor::learner( $user ) : Actor::admin( $user );
				if ( (int) $row['user_id'] !== $user ) {
					$inv = InvitationRepository::get( (int) $row['invitation_id'] );
					if ( null === $inv || ! InvitationService::may_manage_invitation( $inv, $user ) ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
				}
				$answer = RsvpAnswer::from_slug( self::str( $request, 'answer' ) ) ?? RsvpAnswer::YES;
				$out    = RsvpService::set_answer( (int) $row['id'], $answer, $actor );
				/* translators: %s: the answer (Yes, No, Maybe). */
				$message = sprintf( __( 'Your answer: %s', 'rooster-lms' ), $out['answer']->label() );
				if ( (int) $row['user_id'] !== $user ) {
					/* translators: %s: the answer (Yes, No, Maybe). */
					$message = trim( sprintf( __( 'Answer recorded: %s.', 'rooster-lms' ), $out['answer']->label() ) . ' ' . RsvpService::staff_note( $out['outcome'] ) );
				}
				return self::no_store(
					array(
						'answer'  => $out['answer']->slug(),
						'outcome' => $out['outcome'],
						'message' => $message,
					)
				);
			}
		);
	}

	public function invitees( \WP_REST_Request $request ) {
		$id     = self::int( $request, 'id' );
		$table  = ( new InviteesTable() )->with_context( array( 'invitation' => $id ) );
		$format = (string) $request->get_param( 'format' );
		if ( 'table' === $format ) {
			$was = \RoosterLMS\UI\Ui::admin_fragment( (bool) $request->get_param( 'kit' ) );
			try {
				return $this->run(
					$request,
					static fn(): \WP_REST_Response => self::no_store( array( 'html' => DataTable::render( $table, TableQuery::from_state( $table, array(), $table->context() ) ) ) )
				);
			} finally {
				\RoosterLMS\UI\Ui::admin_fragment( $was );
			}
		}
		if ( 'csv' === $format ) {
			return \RoosterLMS\I18n\Switcher::with(
				self::lang( $request ),
				fn() => $this->deliver(
					static function ( $out ) use ( $id ): void {
						$stream = null === $out ? fopen( 'php://output', 'wb' ) : $out; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download stream.
						if ( null === $out ) {
							nocache_headers();
							header( 'Content-Type: text/csv; charset=utf-8' );
							header( 'Content-Disposition: attachment; filename="invitation-' . $id . '.csv"' );
							header( 'X-Content-Type-Options: nosniff' );
						}
						$csv   = new CsvWriter( $stream, self::csv_headers() );
						$after = 0;
						do {
							$rows = InviteesTable::export_rows( $id, $after, 500 );
							$full = count( $rows ) >= 500;
							foreach ( $rows as $row ) {
								$csv->add_row( array_values( InviteesTable::cells( $row ) ) );
								$after = (int) $row['id'];
							}
						} while ( $full );
					}
				),
				'user' !== $request->get_param( '_locale' )
			);
		}
		return $this->run(
			$request,
			static function () use ( $request, $table ): \WP_REST_Response {
				$per  = max( 1, min( 100, self::int( $request, 'per_page' ) ) );
				$page = max( 1, self::int( $request, 'page' ) );
				$q    = TableQuery::from_state(
					$table,
					array(
						'page'     => $page,
						'per_page' => $per,
						'filters'  => array( 'answer' => self::str( $request, 'answer' ) ),
					),
					$table->context()
				);
				$report = InvitationRepository::for_report( self::int( $request, 'id' ) );
				$filter = self::str( $request, 'answer' );
				$answer = 'none' === $filter ? RsvpAnswer::NONE : RsvpAnswer::from_slug( $filter );
				if ( null !== $report ) {
					$q = $q->with( array( 'known_total' => null === $answer ? $report['total'] : (int) ( $report['answers'][ $answer->value ] ?? 0 ) ) );
				}
				$result = $table->page( $q );
				$items  = array();
				foreach ( $result->rows as $row ) {
					$row     = (array) $row;
					$items[] = array( 'id' => (int) $row['id'] ) + InviteesTable::cells( $row ) + array( 'answer_slug' => ( RsvpAnswer::tryFrom( (int) $row['answer'] ) ?? RsvpAnswer::NONE )->slug() );
				}
				$response = self::paged( array( 'invitees' => $items ), (int) $result->total, $per );
				$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
				return $response;
			}
		);
	}

	public function import( \WP_REST_Request $request ) {
		$source = sanitize_key( self::str( $request, 'source' ) );
		$args   = array(
			'org_id'            => self::int( $request, 'org_id' ),
			'list_id'           => self::int( $request, 'list_id' ),
			'cohort_id'         => self::int( $request, 'cohort_id' ),
			'unit_id'           => self::int( $request, 'unit_id' ),
			'consent_confirmed' => true === $request->get_param( 'consent_confirmed' ),
		);
		if ( 'csv' === $source ) {
			$path  = '';
			$files = $request->get_file_params();
			if ( is_array( $files ) && isset( $files['file'] ) ) {
				$upload = self::upload( $request, 'file', self::CSV_MAX_BYTES, array( 'csv', 'txt' ) );
				if ( $upload instanceof \WP_Error ) {
					return $upload;
				}
				$path = $upload['path'];
			}
			$temp = '';
			if ( '' === $path ) {
				$text = (string) $request->get_param( 'csv' );
				if ( '' === trim( $text ) ) {
					return Errors::domain( new DomainError( ErrorCode::INVALID, array( 'reason' => 'csv' ) ) );
				}
				$temp = wp_tempnam( 'rooster-lms-invitees' );
				\RoosterLMS\Core\Files::put( $temp, $text );
				$path = $temp;
			}
			try {
				$args['rows'] = Audiences::csv_rows( CsvReader::open( $path, Audiences::CSV_MAX_ROWS + 1 )->rows() );
			} catch ( DomainError $e ) {
				return Errors::domain( $e );
			} finally {
				if ( '' !== $temp ) {
					wp_delete_file( $temp );
				}
			}
		}
		return $this->run(
			$request,
			static function () use ( $request, $source, $args ): \WP_REST_Response {
				$out = InvitationService::add_recipients( self::int( $request, 'id' ), $source, $args, Actor::admin( self::user() ), true === $request->get_param( 'dry_run' ) );
				return self::no_store( $out );
			}
		);
	}

	public static function csv_headers(): array {
		return array( __( 'Person', 'rooster-lms' ), __( 'E-mail', 'rooster-lms' ), __( 'Added from', 'rooster-lms' ), __( 'Sent', 'rooster-lms' ), __( 'Answer', 'rooster-lms' ), __( 'Answered', 'rooster-lms' ), __( 'Answered through', 'rooster-lms' ), __( 'Outcome', 'rooster-lms' ) );
	}

	private static function fields( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( InvitationService::FIELDS as $name ) {
			$out[ $name ] = $request->get_param( $name );
		}
		return $out;
	}
}
