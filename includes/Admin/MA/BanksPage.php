<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\Tables\BanksTable;
use RoosterLMS\Admin\MA\Tables\QuestionCategoriesTable;
use RoosterLMS\Admin\Questions\AllQuestions;
use RoosterLMS\Admin\Questions\QuestionsPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class BanksPage {

	public const SLUG = 'rooster-lms-question-banks';

	public const PAGE = 'question_banks';

	public const CAP = \RoosterLMS\Rest\QuestionBanksController::CAP;

	public const CATEGORIES_BULK = 'rooster_lms_w2_qcats_bulk';

	public const ACTIONS = array(
		self::CATEGORIES_BULK => 'categories_bulk',
	);

	public const DIALOG = 'rooster-lms-qcat-dialog';

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- quiz authors' capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to manage question banks.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$categories = Services::question_categories()->all( true );
		$tabs       = array(
			'banks'      => __( 'Banks', 'rooster-lms' ),
			'categories' => array(
				'label' => __( 'Categories', 'rooster-lms' ),
				'count' => count( array_filter( $categories, static fn( array $c ): bool => 1 === $c['state'] ) ),
			),
			QuestionsPage::TAB => __( 'Questions', 'rooster-lms' ),
			AllQuestions::TAB  => __( 'All questions', 'rooster-lms' ),
		);
		$tab        = Tabs::current( $tabs, array( 'default' => 'banks' ) );
		$store      = QuestionsPage::TAB === $tab ? QuestionsPage::store() : null;
		if ( QuestionsPage::TAB === $tab ) {
			Page::open( self::PAGE, QuestionsPage::page_opts( $store ) );
			Tabs::strip( self::PAGE, $tabs, $tab, null !== $store ? array( 'base_args' => array( 'quiz' => $store->unit->id ) ) : array() );
			( new QuestionsPage() )->render( $store );
			Page::close();
			return;
		}
		if ( AllQuestions::TAB === $tab ) {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-ma-banks-page' ) );
			Tabs::strip( self::PAGE, $tabs, $tab );
			( new AllQuestions() )->render();
			Page::close();
			return;
		}
		$action     = 'categories' === $tab
			? Ui::button(
				__( 'Add category', 'rooster-lms' ),
				'primary',
				array(
					'type'              => 'button',
					'size'              => 'sm',
					'data-rl-ma-open'   => self::DIALOG,
					'data-rl-ma-save'   => 'question-categories',
					'data-rl-ma-method' => 'POST',
					'data-rl-ma-values' => (string) wp_json_encode( array( 'name' => '' ) ),
				)
			)
			: Ui::button(
				__( 'Add question bank', 'rooster-lms' ),
				'primary',
				array(
					'href' => admin_url( 'post-new.php?post_type=' . PostTypes::QUIZ ),
					'size' => 'sm',
				)
			);
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-ma-banks-page',
				'actions' => $action,
			)
		);
		Tabs::strip( self::PAGE, $tabs, $tab );
		if ( 'categories' === $tab ) {
			$archived = 'archived' === Request::key( 'category_status' );
			$active   = count( array_filter( $categories, static fn( array $c ): bool => 1 === $c['state'] ) );
			$views    = StateViews::table(
				self::url( array( 'tab' => 'categories' ) ),
				'category_status',
				array(
					'active'   => array(
						'label' => __( 'Active', 'rooster-lms' ),
						'count' => $active,
					),
					'archived' => array(
						'label' => __( 'Archived', 'rooster-lms' ),
						'count' => count( $categories ) - $active,
					),
				),
				$archived ? 'archived' : 'active'
			);
			Card::open( self::PAGE, 'categories', array( 'flush' => true ) );
			DataTable::display( ( new QuestionCategoriesTable() )->with_context( $archived ? array( 'archived' => 1 ) : array() )->with_views( $views ) );
			Card::close();
			$body = Ui::field( __( 'Name', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class() ) . '" type="text" id="rooster-lms-qcat-name" name="name" maxlength="190" required dir="auto" />', array( 'for' => 'rooster-lms-qcat-name' ) );
			echo wp_kses( Ui::dialog( self::DIALOG, __( 'Add category', 'rooster-lms' ), Ui::kit_fields( $body ), __( 'Add', 'rooster-lms' ) ), Kses::admin() );
		} else {
			Card::open(
				self::PAGE,
				'banks',
				array(
					'flush' => true,
					'title' => __( 'All question banks', 'rooster-lms' ),
				)
			);
			DataTable::display( new BanksTable() );
			Card::footer();
			Card::note( __( 'A bank is a quiz in bank mode that sits in no course. Quizzes draw a number of its questions, of every category or of one, for each attempt.', 'rooster-lms' ) );
			Card::close();
		}
		Page::close();
	}

	public function categories_bulk(): void {
		$request    = Bulk::read( self::CATEGORIES_BULK, self::CAP );
		$categories = Services::question_categories();
		$actor      = AdminPost::actor();
		$call       = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $id ) => $categories->archive( $id, true, $actor ),
			Bulk::RESTORE => static fn( int $id ) => $categories->archive( $id, false, $actor ),
			Bulk::DELETE => static fn( int $id ) => $categories->delete( $id, $actor ),
			default => null,
		};
		$back       = AdminPost::back( self::url( array( 'tab' => 'categories' ) ) );
		if ( null === $call || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], $call, $back );
	}
}
