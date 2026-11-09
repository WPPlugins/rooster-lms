<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\CohortMembersTable;
use RoosterLMS\Admin\Tables\CohortProgrammeMembersTable;
use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class OrgAssessments {

	public const TAB = 'assessments';

	public const ACTIONS = array(
		'rooster_lms_org_policy_save'          => 'save_policy',
		'rooster_lms_org_policy_clear'         => 'clear_policy',
		'rooster_lms_cohort_save'              => 'save_cohort',
		'rooster_lms_cohort_archive'           => 'archive_cohort',
		'rooster_lms_cohort_members'           => 'cohort_members',
		'rooster_lms_cohort_programme_members' => 'programme_members',
		'rooster_lms_accommodation_save'       => 'save_accommodation',
		'rooster_lms_cohort_restore'           => 'restore_cohort',
		'rooster_lms_cohort_delete'            => 'delete_cohort',
		'rooster_lms_cohorts_bulk'             => 'cohorts_bulk',
	);

	public const VIEW_ARG = 'cohort_status';

	private const FIELDS = PolicyValues::ORG_FIELDS;

	public function render( Org $org ): void {
		$item   = Request::int( 'item' );
		$cohort = Request::int( 'cohort' );
		if ( $item > 0 ) {
			$this->render_item( $org, $item, $cohort );
		} elseif ( $cohort > 0 ) {
			$this->render_cohort( $org, $cohort );
		} else {
			$this->render_main( $org );
		}
	}

	private function render_main( Org $org ): void {
		$tz = PolicyForm::org_zone( $org );

		$catalogue = self::catalogue( $org->id );
		$cohorts   = Services::cohort_repo()->for_org( $org->id, 0, true, 0, 0, null, 0 );
		$courses   = array_values( array_unique( array_merge( $catalogue['courses'], array_map( static fn( Cohort $c ): int => $c->course_id, $cohorts ) ) ) );
		$titles    = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		$ids       = array_map( static fn( array $r ): int => (int) $r['item_id'], $catalogue['placements'] );
		if ( array() !== $ids ) {
			Services::policy_repo()->prime_org( $ids, $org->id );
			$row = Services::policy_repo()->rows( $ids[0], $org->id, 0 )[ PolicyLevel::ORG_ALL->value ] ?? null;
			$own = null === $row ? new PolicyValues() : $row['values'];
		} else {
			$own = PolicyForm::own( 0, $org->id, 0 )['values'];
		}

		Card::open( OrgsPage::PAGE, 'all_quizzes' );
		echo wp_kses( self::form_with_id( AdminPost::form( 'rooster_lms_org_policy_save', $org->id, array(), 'rooster-lms-org-policy rooster-lms-org-all' ), 'rooster-lms-org-all-form' ), Kses::admin() );
		echo wp_kses( PolicyForm::fields_html( 'policy', 'rooster-lms-org-all', self::FIELDS, $own, PolicyForm::base( null, $org->id, 0, PolicyLevel::ORG_ALL ), $tz, null, false, PolicyLevel::ORG_ALL ), Kses::admin() );
		echo '</form>';
		OrgsPage::footer_submit( __( 'Save for all our quizzes', 'rooster-lms' ), 'rooster-lms-org-all-form' );
		Card::note( __( 'The quizzes of this organisation\'s catalogue inherit the site\'s exam rules. Change a rule for all the organisation\'s quizzes, for one quiz, or for one cohort; the pass mark, the questions and the delivery stay the site\'s.', 'rooster-lms' ) );
		Card::close();

		$this->render_placements( $org, $tz, $catalogue['placements'], $titles );

		$this->render_cohorts( $org, $tz, $cohorts, $catalogue['courses'], $titles );

		$this->render_accommodations( $org );
	}

	private function render_placements( Org $org, \DateTimeZone $tz, array $rows, array $course ): void {
		Card::open( OrgsPage::PAGE, 'placements', array( 'flush' => array() !== $rows ) );
		if ( array() === $rows ) {
			Card::empty_state( __( 'No quizzes in this organisation\'s catalogue.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$units  = array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows );
		$quiz   = Services::posts()->titles( ObjectType::UNIT, $units, \RoosterLMS\I18n\Names::display_language() );
		$sealed = self::sealed_by_item( $org->id, $units );
		$out    = array();
		foreach ( $rows as $row ) {
			$item_id = (int) $row['item_id'];
			$eff     = Services::policy_resolver()->for_scope( $item_id, $org->id, 0 );
			$title   = (string) ( $quiz[ (int) $row['unit_id'] ]['title'] ?? '' );
			$ctitle  = (string) ( $course[ (int) $row['course_id'] ]['title'] ?? '' );
			$cell    = static function ( string $field, $value ) use ( $eff, $tz ): string {
				$level = $eff->sources[ $field ] ?? PolicyLevel::BUILT_IN;
				return esc_html( PolicyForm::value_text( $field, $value, $tz ) ) . ' ' . PolicyForm::source_badge( $level instanceof PolicyLevel ? $level : PolicyLevel::BUILT_IN, in_array( $field, $eff->locks, true ) );
			};
			$held    = $sealed[ $item_id ] ?? null;
			$url     = self::url(
				$org,
				array( 'item' => $item_id )
			);
			$html    = sprintf(
				'<tr data-item="%1$d"><td><a href="%2$s">%3$s</a><br /><span class="rooster-lms-muted">%4$s</span></td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td><a class="' . ( \RoosterLMS\UI\Ui::kit_markup() ? 'rooster-admin-button rooster-admin-button--sm' : 'rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm' ) . '" href="%2$s">%11$s</a></td></tr>',
				$item_id,
				esc_url( $url ),
				esc_html( $title ),
				esc_html( $ctitle ),
				$cell( 'window', $eff->window ),
				$cell( 'disclosure', $eff->disclosure ),
				$cell( 'sealed_progress', $eff->sealed_progress ),
				$cell( 'timed', $eff->timed ) . '<br />' . $cell( 'time_factor', $eff->time_factor ),
				$cell( 'max_attempts', $eff->max_attempts ?? 0 ),
				null === $held ? '—' : esc_html(
					sprintf(
						/* translators: 1: number of attempts, 2: date and time of the next release. */
						__( '%1$s (next %2$s)', 'rooster-lms' ),
						number_format_i18n( $held['count'] ),
						QuizScreens::when( $held['next'] )
					)
				),
				esc_html__( 'Change for our organisation', 'rooster-lms' )
			);
			$out[] = ScreenTable::row_of(
				$html,
				array(
					'quiz'     => $title,
					'withheld' => null === $held ? 0 : $held['count'],
				),
				$title . ' ' . $ctitle
			);
		}
		DataTable::display(
			new ScreenTable(
				'admin.org-assessments',
				array(
					new Column( 'quiz', __( 'Quiz', 'rooster-lms' ), true, 'start', false, width: 'md' ),
					new Column( 'window', __( 'Exam window', 'rooster-lms' ), width: 'md' ),
					new Column( 'disclosure', __( 'Results', 'rooster-lms' ), width: 'md' ),
					new Column( 'sealed_progress', __( 'While not published', 'rooster-lms' ), width: 'md' ),
					new Column( 'timing', __( 'Timing', 'rooster-lms' ), width: 'sm' ),
					new Column( 'attempts', __( 'Attempts', 'rooster-lms' ), width: 'sm' ),
					new Column( 'withheld', __( 'Not released', 'rooster-lms' ), true, 'end', width: 'sm' ),
					new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true, width: 'min' ),
				),
				$out,
				array(
					'class'   => 'rooster-lms-org-assessments-table',
					'caption' => __( 'Quizzes of the catalogue', 'rooster-lms' ),
					'cap'     => AdminModule::ORGS_CAP,
					'search'  => __( 'Search quizzes', 'rooster-lms' ),
					'base'    => self::url( $org ),
					'paged'   => true,
				)
			)
		);
		Card::close();
	}

	private function render_item( Org $org, int $item_id, int $cohort_id ): void {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		$in   = null !== $item && ( Services::catalogue_repo()->contains( $org->id, array( $item->course_id ) )[ $item->course_id ] ?? false );
		$back = self::back_action( $org );
		if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type || ! $in ) {
			Card::open(
				OrgsPage::PAGE,
				'quiz_rules',
				array(
					'actions' => $back,
					'pin'     => false,
				)
			);
			echo wp_kses( Notices::message_html( 'error', __( 'That quiz is not in this organisation\'s catalogue.', 'rooster-lms' ) ), Kses::admin() );
			Card::close();
			return;
		}
		$cohorts = Services::cohort_repo()->for_org( $org->id, $item->course_id );
		$cohort  = null;
		foreach ( $cohorts as $c ) {
			if ( $c->id === $cohort_id ) {
				$cohort = $c;
			}
		}
		$cohort_id = null === $cohort ? 0 : $cohort->id;
		$tz        = PolicyForm::org_zone( $org );
		$titles    = Services::posts()->titles( ObjectType::UNIT, array( $unit->id ), \RoosterLMS\I18n\Names::display_language() );
		$ctitles   = Services::posts()->titles( ObjectType::COURSE, array( $item->course_id ), Switcher::current() );
		Card::open(
			OrgsPage::PAGE,
			'quiz_rules',
			array(
				'title'   => (string) ( $titles[ $unit->id ]['title'] ?? '' ),
				'meta'    => '<span class="rooster-lms-muted">' . esc_html( (string) ( $ctitles[ $item->course_id ]['title'] ?? '' ) ) . '</span>',
				'actions' => $back,
				'pin'     => false,
			)
		);
		if ( array() !== $cohorts ) {
			$links = array( 0 === $cohort_id ? '<strong>' . esc_html__( 'The whole organisation', 'rooster-lms' ) . '</strong>' : '<a href="' . esc_url( self::url( $org, array( 'item' => $item_id ) ) ) . '">' . esc_html__( 'The whole organisation', 'rooster-lms' ) . '</a>' );
			foreach ( $cohorts as $c ) {
				$links[] = $c->id === $cohort_id ? '<strong>' . esc_html( $c->name ) . '</strong>' : '<a href="' . esc_url(
					self::url(
						$org,
						array(
							'item'   => $item_id,
							'cohort' => $c->id,
						)
					)
				) . '">' . esc_html( $c->name ) . '</a>';
			}
			echo wp_kses( '<p class="rooster-lms-cohort-switch">' . esc_html__( 'Change the rules for:', 'rooster-lms' ) . ' ' . implode( ' | ', $links ) . '</p>', Kses::admin() );
		}
		$level = 0 === $cohort_id ? PolicyLevel::ORG : PolicyLevel::COHORT;
		$own   = PolicyForm::own( $item_id, $org->id, $cohort_id );
		$base  = PolicyForm::base( $item, $org->id, $cohort_id, $level );
		$held  = Services::releases()->sealed( $item_id, $org->id, $cohort_id );
		if ( $held['count'] > 0 ) {
			printf(
				'<p class="rooster-lms-sealed-line" data-sealed="%1$d">%2$s <a href="%3$s">%4$s</a></p>',
				(int) $held['count'],
				esc_html(
					sprintf(
						/* translators: 1: number of attempts, 2: date and time of the next release. */
						_n( 'Results not released yet: %1$s attempt, next release %2$s.', 'Results not released yet: %1$s attempts, next release %2$s.', $held['count'], 'rooster-lms' ),
						number_format_i18n( $held['count'] ),
						PolicyForm::local_text( (string) $held['next_release_at'], $tz )
					)
				),
				esc_url(
					AdminModule::page_url(
						AdminModule::RELEASE_SLUG,
						array(
							'item'   => $item_id,
							'org'    => $org->id,
							'cohort' => $cohort_id,
						)
					)
				),
				esc_html__( 'Preview and release…', 'rooster-lms' )
			);
		}
		echo wp_kses( PolicyForm::warnings_html( Services::policies()->warnings( $item_id, $org->id, $cohort_id ) ), Kses::admin() );
		$extra = array(
			'item'   => $item_id,
			'cohort' => $cohort_id,
		);
		echo wp_kses( self::form_with_id( AdminPost::form( 'rooster_lms_org_policy_save', $org->id, $extra, 'rooster-lms-org-policy' ), 'rooster-lms-org-policy-form' ), Kses::admin() );
		echo wp_kses( PolicyForm::fields_html( 'policy', 'rooster-lms-org-policy', self::FIELDS, $own['values'], $base, $tz, null, true, $level ), Kses::admin() );
		echo '<p class="description">' . esc_html__( 'Saving moves the release of results that are not published yet to the new end of the class period.', 'rooster-lms' ) . '</p>';
		echo '</form>';
		OrgsPage::footer_submit( 0 === $cohort_id ? __( 'Save for our organisation', 'rooster-lms' ) : __( 'Save for this cohort', 'rooster-lms' ), 'rooster-lms-org-policy-form' );
		if ( ! $own['values']->is_empty() ) {
			$asks = \RoosterLMS\UI\Ui::confirm( __( 'Remove every change of this level and inherit again?', 'rooster-lms' ), __( 'Back to inherit', 'rooster-lms' ), true );
			echo wp_kses(
				\RoosterLMS\UI\Ui::button(
					__( 'Back to inherit', 'rooster-lms' ),
					'destructive',
					array( 'href' => RowActions::url( 'rooster_lms_org_policy_clear', $org->id, $extra ) ) + $asks['attrs']
				) . $asks['dialog'],
				Kses::admin()
			);
		}
		Card::close();
	}

	private static function back_action( Org $org ): string {
		return \RoosterLMS\UI\Ui::button(
			__( '← All assessments', 'rooster-lms' ),
			'secondary',
			array(
				'href' => self::url( $org ),
				'size' => 'sm',
			)
		);
	}

	private function render_cohorts( Org $org, \DateTimeZone $tz, array $cohorts, array $catalogue, array $titles ): void {
		Card::open(
			OrgsPage::PAGE,
			'cohorts',
			array(
				'title'   => \RoosterLMS\Orgs\CohortWords::plural( $org ) ?? __( 'Cohorts', 'rooster-lms' ),
				'actions' => OrgTabs::screen_action( AdminModule::COHORTS_SLUG, $org, __( 'Open in the Cohorts list', 'rooster-lms' ) ),
			)
		);
		$programmes = array() !== array_filter( $cohorts, static fn( Cohort $c ): bool => $c->is_programme() );
		if ( array() === $cohorts ) {
			Card::empty_state( __( 'This organisation has no cohort yet.', 'rooster-lms' ), __( 'Without a cohort the organisation is the class.', 'rooster-lms' ) );
		} else {
			$archived = 'archived' === Request::key( self::VIEW_ARG );
			$views    = StateViews::table(
				self::url( $org ),
				self::VIEW_ARG,
				array(
					'active'   => array(
						'label' => __( 'Active', 'rooster-lms' ),
						'count' => count( array_filter( $cohorts, static fn( Cohort $c ): bool => $c->is_active() ) ),
					),
					'archived' => array(
						'label' => __( 'Archived', 'rooster-lms' ),
						'count' => count( array_filter( $cohorts, static fn( Cohort $c ): bool => ! $c->is_active() ) ),
					),
				),
				$archived ? 'archived' : 'active'
			);
			$cohorts  = array_values( array_filter( $cohorts, static fn( Cohort $c ): bool => $c->is_active() !== $archived ) );
			$counts   = array() === $cohorts ? array() : Services::cohort_repo()->member_counts( array_map( static fn( Cohort $c ): int => $c->id, $cohorts ) );
			$lang  = Switcher::current();
			$units = array_values( array_filter( array_unique( array_map( static fn( Cohort $c ): int => $c->unit_id, $cohorts ) ) ) );
			$level = array() === $units ? '' : UnitLabels::member_column( $org, $lang )[0];
			$paths = array() === $units ? array() : Services::org_unit_repo()->path_labels( $units, $lang );
			$rows  = array();
			foreach ( $cohorts as $c ) {
				$course = $c->is_programme() ? '' : (string) ( $titles[ $c->course_id ]['title'] ?? '' );
				$unit   = (string) ( $paths[ $c->unit_id ] ?? '' );
				$rows[] = ScreenTable::row_of(
					sprintf(
						'<tr data-cohort="%1$d" data-kind="%2$s">%13$s<td><a href="%3$s">%4$s</a>%14$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td></tr>',
						(int) $c->id,
						esc_attr( $c->kind()->slug() ),
						esc_url( self::url( $org, array( 'cohort' => $c->id ) ) ),
						esc_html( $c->name ),
						esc_html( '' !== $course ? $course : '—' ),
						esc_html( self::kind_label( $c ) ),
						esc_html( '' !== $unit ? $unit : '—' ),
						esc_html( PolicyForm::local_text( $c->starts_at, $tz ) ),
						esc_html( PolicyForm::local_text( $c->ends_at, $tz ) ),
						esc_html( number_format_i18n( $counts[ $c->id ] ?? 0 ) ),
						$c->is_active() ? esc_html__( 'Active', 'rooster-lms' ) : esc_html__( 'Archived', 'rooster-lms' ),
						self::invite_action( $org, $c ),
						/* translators: %s: the name of a cohort. */
						DataTable::check_cell( $c->id, sprintf( __( 'Select %s', 'rooster-lms' ), $c->name ) ),
						RowActions::html(
							array(
								RowActions::edit( self::url( $org, array( 'cohort' => $c->id ) ) ),
								$c->is_active() ? RowActions::archive( 'rooster_lms_cohort_archive', $c->id ) : RowActions::restore( 'rooster_lms_cohort_restore', $c->id ),
								RowActions::delete( 'rooster_lms_cohort_delete', $c->id, $c->name ),
							)
						)
					),
					array(
						'name'    => $c->name,
						'starts'  => $c->starts_at,
						'ends'    => $c->ends_at,
						'members' => $counts[ $c->id ] ?? 0,
					),
					$c->name . ' ' . $course . ' ' . $unit,
					array(
						'kind' => $c->kind()->slug(),
					)
				);
			}
			DataTable::display(
				( new ScreenTable(
					'admin.org-cohorts',
					array(
						new Column( 'name', \RoosterLMS\Orgs\CohortWords::singular( $org ) ?? __( 'Cohort', 'rooster-lms' ), true, 'start', false ),
						new Column( 'course', __( 'Course', 'rooster-lms' ) ),
						new Column( 'kind', __( 'Kind', 'rooster-lms' ) ),
						new Column( 'unit', '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ) ),
						new Column( 'starts', __( 'Starts', 'rooster-lms' ), true ),
						new Column( 'ends', __( 'Ends', 'rooster-lms' ), true ),
						new Column( 'members', __( 'Learners', 'rooster-lms' ), true, 'end' ),
						new Column( 'state', __( 'Status', 'rooster-lms' ) ),
						new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
					),
					$rows,
					array(
						'class'       => 'rooster-lms-cohorts',
						'caption'     => \RoosterLMS\Orgs\CohortWords::plural( $org ) ?? __( 'Cohorts', 'rooster-lms' ),
						'empty'       => $archived ? __( 'No archived cohorts.', 'rooster-lms' ) : __( 'No active cohorts.', 'rooster-lms' ),
						'cap'         => AdminModule::ORGS_CAP,
						'base'        => self::url( $org, $archived ? array( self::VIEW_ARG => 'archived' ) : array() ),
						'paged'       => true,
						'prefix'      => 'cohorts_',
						'bulk'        => Bulk::standard( $archived ? 'archived' : 'active' ),
						'bulk_fields' => Bulk::fields( 'rooster_lms_cohorts_bulk' ),
						'filters'     => array(
							new Filter(
								'kind',
								__( 'Kind', 'rooster-lms' ),
								array(
									''              => __( 'Any kind', 'rooster-lms' ),
									'course_intake' => \RoosterLMS\Orgs\CohortWords::kind( $org, false ) ?? __( 'Course intake', 'rooster-lms' ),
									'programme'     => \RoosterLMS\Orgs\CohortWords::kind( $org, true ) ?? __( 'Programme cohort', 'rooster-lms' ),
								)
							),
						),
					)
				) )->with_views( $views )
			);
		}
		Card::footer();
		Card::note( __( 'A cohort is an intake of a course with its class period: results kept until the end of an exam window are published for the whole cohort at its end. Without a cohort the organisation is the class.', 'rooster-lms' ) . ( $programmes ? ' ' . __( 'A programme cohort (created by a study programme) spans several courses and years: its members join and leave it one by one.', 'rooster-lms' ) : '' ) );
		Card::close();

		Card::open( OrgsPage::PAGE, 'add_cohort', array( 'title' => \RoosterLMS\Orgs\CohortWords::add( $org ) ?? __( 'Add a cohort', 'rooster-lms' ) ) );
		if ( array() === $catalogue ) {
			Card::empty_state( __( 'Add courses to the catalogue first.', 'rooster-lms' ), '', OrgOfferings::catalogue_action( $org ) );
		} else {
			self::cohort_card_form( $org, null, '', $catalogue, $titles, false );
		}
		Card::close();
	}

	public static function cohort_form( Org $org, ?Cohort $c, string $back = '', ?array $courses = null, array $titles = array(), bool $unit = true, string $form_id = '' ): string {
		$tz    = PolicyForm::org_zone( $org );
		$field = '' !== $back ? AdminPost::back_field( $back ) : '';
		if ( null !== $c ) {
			$html  = self::form_with_id( AdminPost::form( 'rooster_lms_cohort_save', $org->id, array( 'cohort' => $c->id ), 'rooster-lms-cohort-edit' ), $form_id ) . $field;
			$html .= \RoosterLMS\UI\Ui::kit_fields( self::cohort_fields( $c, $tz ) );
			if ( '' !== $form_id ) {
				return $html . '</form>';
			}
			return $html . \RoosterLMS\UI\Ui::button(
				__( 'Save cohort', 'rooster-lms' ),
				'primary',
				array( 'type' => 'submit' )
			) . '</form>';
		}
		if ( null === $courses ) {
			$courses = self::catalogue( $org->id )['courses'];
			$titles  = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		}
		if ( array() === $courses ) {
			return OrgOfferings::catalogue_first( $org, $back );
		}
		$html = self::form_with_id( AdminPost::form( 'rooster_lms_cohort_save', $org->id, array( 'cohort' => 0 ), 'rooster-lms-cohort-add' ), $form_id ) . $field;
		$options = '';
		foreach ( $courses as $course_id ) {
			$options .= '<option value="' . esc_attr( (string) $course_id ) . '">' . esc_html( (string) ( $titles[ $course_id ]['title'] ?? '#' . $course_id ) ) . '</option>';
		}
		$fields = \RoosterLMS\UI\Ui::row_field( __( 'Course', 'rooster-lms' ), 'rooster-lms-cohort-course', '<select id="rooster-lms-cohort-course" name="course" required>' . $options . '</select>' );
		$units = $unit ? Structure\Pickers::unit_options( $org, null, __( 'The organisation itself', 'rooster-lms' ) ) : array();
		if ( count( $units ) > 1 ) {
			$level   = UnitLabels::member_column( $org, Switcher::current() )[0];
			$options = '';
			foreach ( $units as $unit_id => $label ) {
				$options .= '<option value="' . esc_attr( (string) $unit_id ) . '">' . esc_html( $label ) . '</option>';
			}
			$fields .= \RoosterLMS\UI\Ui::row_field( '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ), 'rooster-lms-cohort-unit', '<select id="rooster-lms-cohort-unit" name="unit">' . $options . '</select>' );
		}
		$html .= \RoosterLMS\UI\Ui::kit_grid( $fields . self::cohort_fields( null, $tz ) );
		if ( '' !== $form_id ) {
			return $html . '</form>';
		}
		return $html . \RoosterLMS\UI\Ui::button(
			\RoosterLMS\Orgs\CohortWords::add( $org ) ?? __( 'Add cohort', 'rooster-lms' ),
			'secondary',
			array( 'type' => 'submit' )
		) . '</form>';
	}

	public static function kind_label( Cohort $c ): string {
		return \RoosterLMS\Orgs\CohortWords::kind( $c->org_id, $c->is_programme() ) ?? ( $c->is_programme() ? __( 'Programme cohort', 'rooster-lms' ) : __( 'Course intake', 'rooster-lms' ) );
	}

	public static function invite_action( Org $org, Cohort $c ): string {
		unset( $org );
		$url = self::invite_url( $c );
		if ( '' === $url ) {
			return '—';
		}
		return \RoosterLMS\UI\Ui::button(
			__( 'Invite to join', 'rooster-lms' ),
			'secondary',
			array(
				'size'                  => 'sm',
				'href'                  => $url,
				'data-rl-invite-cohort' => (string) $c->id,
			)
		);
	}

	public static function invite_url( Cohort $c ): string {
		if ( ! $c->is_programme() || ! $c->is_active() ) {
			return '';
		}
		return self::tab_url(
			$c->org_id,
			array(
				'cohort' => $c->id,
				'invite' => 1,
			)
		) . '#' . \RoosterLMS\Invitations\Panel::BOX . '-panel';
	}

	private static function cohort_fields( ?Cohort $c, \DateTimeZone $tz ): string {
		return \RoosterLMS\UI\Ui::row_field(
			__( 'Name', 'rooster-lms' ),
			'rooster-lms-cohort-name',
			'<input type="text" id="rooster-lms-cohort-name" name="name" class="regular-text" maxlength="190" value="' . esc_attr( null === $c ? '' : $c->name ) . '" required />'
		) . \RoosterLMS\UI\Ui::row_field(
			__( 'Class starts', 'rooster-lms' ),
			'rooster-lms-cohort-starts',
			'<input type="datetime-local" id="rooster-lms-cohort-starts" name="starts_at" value="' . esc_attr( null === $c ? '' : PolicyForm::to_local( $c->starts_at, $tz ) ) . '" required />'
		) . \RoosterLMS\UI\Ui::row_field(
			__( 'Class ends', 'rooster-lms' ),
			'rooster-lms-cohort-ends',
			'<input type="datetime-local" id="rooster-lms-cohort-ends" name="ends_at" value="' . esc_attr( null === $c ? '' : PolicyForm::to_local( $c->ends_at, $tz ) ) . '" required aria-describedby="rooster-lms-cohort-ends-help" />',
			/* translators: %s: time zone name. */
			sprintf( __( 'Results kept until the end of an exam window are published at this time. Time zone: %s.', 'rooster-lms' ), $tz->getName() )
			. ( null !== $c ? ' ' . __( 'Changing the dates moves the release of this cohort\'s results that are not published yet.', 'rooster-lms' ) : '' )
		);
	}

	private function render_cohort( Org $org, int $cohort_id ): void {
		$back = self::back_action( $org );
		$c    = Services::cohort_repo()->get( $cohort_id );
		if ( null === $c || $c->org_id !== $org->id ) {
			Card::open(
				OrgsPage::PAGE,
				'cohort',
				array(
					'actions' => $back,
					'pin'     => false,
				)
			);
			echo wp_kses( Notices::message_html( 'error', __( 'That cohort does not belong to this organisation.', 'rooster-lms' ) ), Kses::admin() );
			Card::close();
			return;
		}
		$tz     = PolicyForm::org_zone( $org );
		$titles = $c->is_programme() ? array() : Services::posts()->titles( ObjectType::COURSE, array( $c->course_id ), Switcher::current() );
		Card::open(
			OrgsPage::PAGE,
			'cohort',
			array(
				'title'   => $c->name,
				'meta'    => '<span class="rooster-lms-muted">' . esc_html( $c->is_programme() ? self::kind_label( $c ) : (string) ( $titles[ $c->course_id ]['title'] ?? '' ) ) . '</span>',
				'actions' => $back,
				'pin'     => false,
			)
		);
		if ( ! $c->is_active() ) {
			echo wp_kses( Notices::message_html( 'info', __( 'This cohort is archived: new attempts ignore it; its results not published yet are still released at its end.', 'rooster-lms' ) ), Kses::admin() );
		}
		self::cohort_card_form( $org, $c );
		if ( $c->is_active() ) {
			echo wp_kses( ' ' . \RoosterLMS\UI\Ui::button( __( 'Archive cohort', 'rooster-lms' ), 'secondary', array( 'href' => RowActions::url( 'rooster_lms_cohort_archive', $c->id ) ) ), Kses::admin() );
		}
		Card::close();

		Card::open( OrgsPage::PAGE, 'cohort_quizzes', array( 'pin' => false ) );
		$own = PolicyForm::own( 0, $org->id, $c->id );
		echo wp_kses( self::form_with_id( AdminPost::form( 'rooster_lms_org_policy_save', $org->id, array( 'cohort' => $c->id ), 'rooster-lms-org-policy rooster-lms-cohort-all' ), 'rooster-lms-cohort-all-form' ), Kses::admin() );
		echo wp_kses( PolicyForm::fields_html( 'policy', 'rooster-lms-cohort-all', self::FIELDS, $own['values'], PolicyForm::base( null, $org->id, $c->id, PolicyLevel::COHORT_ALL ), $tz, null, false, PolicyLevel::COHORT_ALL ), Kses::admin() );
		echo '</form>';
		OrgsPage::footer_submit( __( 'Save for this cohort', 'rooster-lms' ), 'rooster-lms-cohort-all-form' );
		Card::close();

		if ( $c->is_programme() ) {
			$this->render_programme_members( $org, $c );
			$compose = Request::int( 'invite' ) > 0;
			Card::open( OrgsPage::PAGE, 'cohort_invitations', array( 'pin' => false ) );
			echo wp_kses( \RoosterLMS\Invitations\Panel::cohort_html( $c->id, $compose ), Kses::admin() );
			Card::close();
			return;
		}
		$this->render_members( $org, $c );
	}

	private function render_programme_members( Org $org, Cohort $c ): void {
		Card::open( OrgsPage::PAGE, 'cohort_members', array( 'pin' => false ) );
		$table = new CohortProgrammeMembersTable( $org->id, $c->id );
		$note  = __( 'The learners of this programme cohort. Their courses come from the cohort\'s study programme; leaving the cohort keeps their history.', 'rooster-lms' );
		if ( $table->is_empty() ) {
			Card::empty_state( __( 'This organisation has no learners yet.', 'rooster-lms' ) );
			Card::footer();
			Card::note( $note );
			Card::close();
			return;
		}
		DataTable::display( $table );
		echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $table->form_id() ) . '" ', AdminPost::form( 'rooster_lms_cohort_programme_members', $org->id, array( 'cohort' => $c->id ), 'rooster-lms-cohort-members-form' ) ), Kses::admin() );
		echo wp_kses( '<p>' . self::cohort_buttons( $c, 'join', 'leave' ) . '</p>', Kses::admin() ) . '</form>';
		Card::footer();
		Card::note( $note );
		Card::close();
	}

	private function render_members( Org $org, Cohort $c ): void {
		Card::open( OrgsPage::PAGE, 'cohort_members', array( 'pin' => false ) );
		$table = new CohortMembersTable( $org->id, $c->id );
		$note  = __( 'Members who have this course from the organisation. Attempts already started keep the cohort they started in.', 'rooster-lms' );
		if ( $table->is_empty() ) {
			Card::empty_state( __( 'Nobody in this organisation has the course yet.', 'rooster-lms' ) );
			Card::footer();
			Card::note( $note );
			Card::close();
			return;
		}
		DataTable::display( $table );
		echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $table->form_id() ) . '" ', AdminPost::form( 'rooster_lms_cohort_members', $org->id, array( 'cohort' => $c->id ), 'rooster-lms-cohort-members-form' ) ), Kses::admin() );
		echo wp_kses( '<p>' . self::cohort_buttons( $c, 'add', 'remove' ) . '</p>', Kses::admin() ) . '</form>';
		Card::footer();
		Card::note( $note );
		Card::close();
	}

	private static function cohort_buttons( Cohort $c, string $in, string $out ): string {
		return \RoosterLMS\UI\Ui::button(
			__( 'Put the selected learners in this cohort', 'rooster-lms' ),
			'primary',
			array(
				'type'     => 'submit',
				'name'     => 'op',
				'value'    => $in,
				'disabled' => ! $c->is_active(),
			)
		) . ' ' . \RoosterLMS\UI\Ui::button(
			__( 'Take the selected learners out of this cohort', 'rooster-lms' ),
			'secondary',
			array(
				'type'  => 'submit',
				'name'  => 'op',
				'value' => $out,
			)
		);
	}

	private function render_accommodations( Org $org ): void {
		Card::open( OrgsPage::PAGE, 'accommodations' );
		$factors = PolicyForm::factor_labels();
		$table = new Tables\OrgAccommodationsTable( $org->id );
		$html  = DataTable::render( $table );
		if ( $table->total() > 0 ) {
			echo wp_kses( $html, Kses::admin() );
			echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $table->form_id() ) . '" ', AdminPost::form( 'rooster_lms_accommodation_save', $org->id, array(), 'rooster-lms-accommodations-form' ) ), Kses::admin() );
			echo '</form>';
			OrgsPage::footer_submit( __( 'Save accommodations', 'rooster-lms' ), $table->form_id() );
		} else {
			Card::empty_state( __( 'No member has extra time yet.', 'rooster-lms' ) );
			Card::footer();
		}
		Card::note( __( 'Extra time on every timed question for a learner who needs it (WCAG 2.2.1 Timing adjustable). No reason is stored; only organisation managers and site admins see it.', 'rooster-lms' ) );
		Card::close();

		Card::open( OrgsPage::PAGE, 'add_accommodation' );
		echo wp_kses( self::form_with_id( AdminPost::form( 'rooster_lms_accommodation_save', $org->id, array(), 'rooster-lms-accommodation-add' ), 'rooster-lms-accommodation-add-form' ), Kses::admin() );
		$options = '';
		foreach ( $factors as $factor => $label ) {
			$options .= '<option value="' . esc_attr( (string) $factor ) . '"' . selected( 150, $factor, false ) . '>' . esc_html( $label ) . '</option>';
		}
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			echo wp_kses(
				'<div class="rooster-admin-filters">'
				. \Rooster\Admin\Ui::filter( __( 'Member (user ID or e-mail address)', 'rooster-lms' ), '<input type="text" id="rooster-lms-accommodation-user" name="identifier" class="rooster-admin-input rooster-admin-input--medium" maxlength="100" required />', 'rooster-lms-accommodation-user' )
				. \Rooster\Admin\Ui::filter( __( 'Time', 'rooster-lms' ), '<select id="rooster-lms-accommodation-factor" name="new_factor" class="rooster-admin-select">' . $options . '</select>', 'rooster-lms-accommodation-factor' )
				. '</div>',
				Kses::admin()
			);
		} else {
			echo '<div class="rooster-lms-form-row"><p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-accommodation-user">' . esc_html__( 'Member (user ID or e-mail address)', 'rooster-lms' ) . '</label><input type="text" id="rooster-lms-accommodation-user" name="identifier" class="regular-text" maxlength="100" required /></p>';
			echo '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-accommodation-factor">' . esc_html__( 'Time', 'rooster-lms' ) . '</label><select id="rooster-lms-accommodation-factor" name="new_factor">';
			echo wp_kses( $options, Kses::admin() );
			echo '</select></p></div>';
		}
		echo '</form>';
		OrgsPage::footer_submit( __( 'Save', 'rooster-lms' ), 'rooster-lms-accommodation-add-form' );
		Card::close();
	}

	private static function form_with_id( string $form, string $form_id ): string {
		return '' === $form_id ? $form : (string) preg_replace( '/^<form /', '<form id="' . esc_attr( $form_id ) . '" ', $form, 1 );
	}

	public static function cohort_card_form( Org $org, ?Cohort $c, string $back = '', ?array $courses = null, array $titles = array(), bool $unit = true ): void {
		$id   = null === $c ? 'rooster-lms-cohort-add-form' : 'rooster-lms-cohort-edit-form';
		$html = self::cohort_form( $org, $c, $back, $courses, $titles, $unit, $id );
		echo wp_kses( $html, Kses::admin() );
		if ( ! str_contains( $html, 'id="' . $id . '"' ) ) {
			return;
		}
		OrgsPage::footer_submit(
			null === $c ? ( \RoosterLMS\Orgs\CohortWords::add( $org ) ?? __( 'Add cohort', 'rooster-lms' ) ) : __( 'Save cohort', 'rooster-lms' ),
			$id,
			null === $c ? 'secondary' : 'primary'
		);
	}

	public function save_policy(): void {
		$org_id = AdminPost::verify( 'rooster_lms_org_policy_save', AdminModule::ORGS_CAP );
		$item   = Request::posted_int( 'item' );
		$cohort = Request::posted_int( 'cohort' );
		$raw    = Request::posted_array( 'policy' );
		$org    = Services::org_repo()->get( $org_id );
		$result = AdminPost::attempt(
			static function () use ( $org_id, $item, $cohort, $raw, $org ): array|string {
				$own = PolicyForm::own( $item, $org_id, $cohort );
				list( $v, $locks ) = PolicyForm::parse( $raw, self::FIELDS, PolicyForm::org_zone( $org ), $own['values'], PolicyLevel::of_row( $item, $org_id, $cohort ) );
				unset( $locks );
				$change = Services::policies()->set( $item, $org_id, $cohort, $v, 0, AdminPost::actor() );
				return $change->changed ? array( 'policy_saved', array( $change->sealed_repinned ) ) : 'nothing_changed';
			},
			PolicyForm::REASONS
		);
		AdminPost::redirect( self::back( $org_id, $item, $cohort ), $result[0], $result[1] );
	}

	public function clear_policy(): void {
		$org_id = AdminPost::verify( 'rooster_lms_org_policy_clear', AdminModule::ORGS_CAP );
		$item   = Request::posted_int( 'item' );
		$cohort = Request::posted_int( 'cohort' );
		$result = AdminPost::attempt(
			static function () use ( $org_id, $item, $cohort ): array|string {
				$change = Services::policies()->clear( $item, $org_id, $cohort, AdminPost::actor() );
				return $change->changed ? array( 'policy_cleared', array( $change->sealed_repinned ) ) : 'nothing_changed';
			}
		);
		AdminPost::redirect( self::back( $org_id, $item, $cohort ), $result[0], $result[1] );
	}

	public function save_cohort(): void {
		$org_id = AdminPost::verify( 'rooster_lms_cohort_save', AdminModule::ORGS_CAP );
		$cohort = Request::posted_int( 'cohort' );
		$course = Request::posted_int( 'course' );
		$unit   = Request::posted_int( 'unit' );
		$name   = Request::posted_text( 'name', 190 );
		$tz     = PolicyForm::org_zone( Services::org_repo()->get( $org_id ) );
		$starts = (string) PolicyForm::to_utc( Request::posted_text( 'starts_at', 25 ), $tz );
		$ends   = (string) PolicyForm::to_utc( Request::posted_text( 'ends_at', 25 ), $tz );
		$id     = $cohort;
		$result = AdminPost::attempt(
			static function () use ( $org_id, $cohort, $course, $unit, $name, $starts, $ends, &$id ): array|string {
				if ( $cohort > 0 ) {
					self::own_cohort( $org_id, $cohort );
					$moved = 0;
					Services::cohorts()->update( $cohort, $name, $starts, $ends, AdminPost::actor(), $moved );
					return array( 'cohort_saved', array( (int) $moved ) );
				}
				$id = Services::cohorts()->create( $org_id, $course, $name, $starts, $ends, AdminPost::actor(), $unit )->id;
				return 'cohort_added';
			},
			array(
				'dates' => 'cohort_dates_invalid',
				'name'  => 'cohort_name_invalid',
				'unit'  => 'placement_unit',
			)
		);
		AdminPost::redirect( AdminPost::posted_back( self::back( $org_id, 0, $id ), array( 'cohort' => $id ) ), $result[0], $result[1] );
	}

	public function archive_cohort(): void {
		if ( Request::is_link() ) {
			RowHandlers::row(
				'rooster_lms_cohort_archive',
				AdminModule::ORGS_CAP,
				static function ( int $id ): string {
					Services::cohorts()->archive( $id, AdminPost::actor() );
					return 'cohort_archived';
				},
				static fn( int $id ): string => self::cohort_tab( $id )
			);
			return;
		}
		$org_id = AdminPost::verify( 'rooster_lms_cohort_archive', AdminModule::ORGS_CAP );
		$cohort = Request::posted_int( 'cohort' );
		$result = AdminPost::attempt(
			static function () use ( $org_id, $cohort ): string {
				self::own_cohort( $org_id, $cohort );
				Services::cohorts()->archive( $cohort, AdminPost::actor() );
				return 'cohort_archived';
			}
		);
		AdminPost::redirect( AdminPost::posted_back( self::back( $org_id, 0, $cohort ), array( 'cohort' => $cohort ) ), $result[0], $result[1] );
	}

	public function restore_cohort(): void {
		RowHandlers::row(
			'rooster_lms_cohort_restore',
			AdminModule::ORGS_CAP,
			static function ( int $id ): string {
				Services::cohorts()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			},
			static fn( int $id ): string => self::cohort_tab( $id, true ),
			array( 'unit' => 'cohort_unit_archived' )
		);
	}

	public function delete_cohort(): void {
		RowHandlers::delete(
			'rooster_lms_cohort_delete',
			AdminModule::ORGS_CAP,
			static fn( int $id ) => Services::cohorts()->delete( $id, AdminPost::actor() ),
			static fn( int $id ): string => self::cohort_tab( $id ),
			static fn( int $id ): string => self::archivable( $id ) ? 'rooster_lms_cohort_archive' : ''
		);
	}

	private static function archivable( int $id ): bool {
		return true === Services::cohort_repo()->get( $id )?->is_active();
	}

	public function cohorts_bulk(): void {
		$actor   = AdminPost::actor();
		$service = Services::cohorts();
		RowHandlers::bulk(
			'rooster_lms_cohorts_bulk',
			AdminModule::ORGS_CAP,
			array(
				Bulk::ARCHIVE => static fn( int $id ) => $service->archive( $id, $actor ),
				Bulk::RESTORE => static fn( int $id ) => $service->restore( $id, $actor ),
				Bulk::DELETE  => static fn( int $id ) => $service->delete( $id, $actor ),
			),
			AdminModule::page_url( AdminModule::ORGS_SLUG ),
			name: static fn( int $id ): string => (string) Services::cohort_repo()->get( $id )?->name,
			failures: array( 'unit' => static fn(): string => __( 'the cohort\'s part of the organisation is archived', 'rooster-lms' ) ),
			archivable: static fn( int $id ): bool => self::archivable( $id )
		);
	}

	private static function cohort_tab( int $cohort_id, bool $archived = false ): string {
		$c = Services::cohort_repo()->get( $cohort_id );
		if ( null === $c ) {
			return AdminModule::page_url( AdminModule::ORGS_SLUG );
		}
		return add_query_arg( $archived ? array( self::VIEW_ARG => 'archived' ) : array(), self::tab_url( $c->org_id ) );
	}

	public function cohort_members(): void {
		$org_id = AdminPost::verify( 'rooster_lms_cohort_members', AdminModule::ORGS_CAP );
		$cohort = Request::posted_int( 'cohort' );
		$users  = Request::posted_ints( 'users' );
		$remove = 'remove' === Request::posted_key( 'op' );
		$result = array() === $users ? array( 'nothing_changed', array() ) : AdminPost::attempt(
			static function () use ( $org_id, $cohort, $users, $remove ): array {
				self::own_cohort( $org_id, $cohort );
				$change = $remove
					? Services::cohorts()->assign( $org_id, 0, $users, AdminPost::actor(), $cohort )
					: Services::cohorts()->assign( $org_id, $cohort, $users, AdminPost::actor() );
				return array( 'cohort_members_saved', array( $change->learners ) );
			}
		);
		AdminPost::redirect( AdminPost::posted_back( self::back( $org_id, 0, $cohort ), array( 'cohort' => $cohort ) ), $result[0], $result[1] );
	}

	public function programme_members(): void {
		$org_id = AdminPost::verify( 'rooster_lms_cohort_programme_members', AdminModule::ORGS_CAP );
		$cohort = Request::posted_int( 'cohort' );
		$users  = Request::posted_ints( 'users' );
		$leave  = 'leave' === Request::posted_key( 'op' );
		$result = array() === $users ? array( 'nothing_changed', array() ) : AdminPost::attempt(
			static function () use ( $org_id, $cohort, $users, $leave ): array {
				self::own_cohort( $org_id, $cohort );
				$change = $leave ? Services::cohorts()->leave( $cohort, $users, AdminPost::actor() ) : Services::cohorts()->join( $cohort, $users, AdminPost::actor() );
				return 0 === $change->learners ? array( 'nothing_changed', array() ) : array( $leave ? 'cohort_members_left' : 'cohort_members_joined', array( $change->learners ) );
			}
		);
		AdminPost::redirect( AdminPost::posted_back( self::back( $org_id, 0, $cohort ), array( 'cohort' => $cohort ) ), $result[0], $result[1] );
	}

	public function save_accommodation(): void {
		$org_id     = AdminPost::verify( 'rooster_lms_accommodation_save', AdminModule::ORGS_CAP );
		$factors    = array();
		$identifier = Request::posted_text( 'identifier', 100 );
		foreach ( Request::posted_array( 'factor' ) as $user => $factor ) {
			if ( absint( $user ) > 0 && is_scalar( $factor ) && is_numeric( $factor ) ) {
				$factors[ absint( $user ) ] = (int) $factor;
			}
		}
		if ( '' !== $identifier ) {
			$user = OrgHandlers::find_user( $identifier );
			if ( null === $user ) {
				AdminPost::redirect( self::back( $org_id, 0, 0 ), 'user_not_found' );
				return;
			}
			$factors[ (int) $user->ID ] = Request::posted_int( 'new_factor' );
		}
		$result = AdminPost::attempt(
			static function () use ( $org_id, $factors ): string {
				$changed = 0;
				foreach ( $factors as $user => $factor ) {
					$changed += Services::accommodations()->set( $user, $factor, $org_id, AdminPost::actor() ) ? 1 : 0;
				}
				return $changed > 0 ? 'accommodation_saved' : 'nothing_changed';
			},
			array( 'factor' => 'policy_bad_value' )
		);
		AdminPost::redirect( self::back( $org_id, 0, 0 ), $result[0], $result[1] );
	}

	public static function catalogue( int $org_id ): array {
		$rows    = Db::rows( 'SELECT oc.course_id AS cat_course, i.id AS item_id, i.course_id, i.unit_id, u.pass_percent, u.max_attempts, u.time_limit_sec, u.settings, u.quiz_mode FROM %i oc LEFT JOIN (%i i JOIN %i u ON u.id = i.unit_id AND u.unit_type = %d) ON i.course_id = oc.course_id AND i.state = 1 WHERE oc.org_id = %d ORDER BY oc.added_at, oc.course_id, i.id', Db::table( 'org_catalogue' ), Db::table( 'items' ), Db::table( 'units' ), UnitType::QUIZ->value, $org_id );
		$courses = array();
		$quizzes = array();
		foreach ( $rows as $row ) {
			$courses[ (int) $row['cat_course'] ] = (int) $row['cat_course'];
			if ( null !== $row['item_id'] ) {
				Services::quizzes()->prime( (int) $row['unit_id'], QuizService::from_row( $row ) );
				$quizzes[] = $row;
			}
		}
		if ( array() !== $quizzes ) {
			Services::curriculum_repo()->items( array_map( static fn( array $r ): int => (int) $r['item_id'], $quizzes ) );
		}
		return array(
			'courses'    => array_values( $courses ),
			'placements' => $quizzes,
		);
	}

	private static function sealed_by_item( int $org_id, array $unit_ids ): array {
		return \RoosterLMS\Assessment\ReleaseService::sealed_by_items( $org_id, $unit_ids );
	}

	private static function own_cohort( int $org_id, int $cohort_id ): void {
		$c = Services::cohort_repo()->get( $cohort_id );
		if ( null === $c || $c->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
	}

	public static function url( Org $org, array $args = array() ): string {
		return self::tab_url( $org->id, $args );
	}

	public static function tab_url( int $org_id, array $args = array() ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array_merge(
				array(
					'action' => 'edit',
					'org'    => $org_id,
					'tab'    => self::TAB,
				),
				array_filter( $args )
			)
		);
	}

	private static function back( int $org_id, int $item_id, int $cohort_id ): string {
		return self::tab_url(
			$org_id,
			array(
				'item'   => $item_id,
				'cohort' => $cohort_id,
			)
		);
	}
}
