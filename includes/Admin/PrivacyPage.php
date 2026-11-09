<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Privacy\UserCleanup;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PrivacyPage {

	public const ACTIONS = array(
		'rooster_lms_privacy_clean' => 'clean',
	);

	public const BUDGET = 20.0;

	public const PAGE = 'privacy';

	public function render(): void {
		AdminPost::require_cap( AdminModule::SETTINGS_CAP );
		$status = Services::user_cleanup()->status();
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-privacy' ) );

		Card::open( self::PAGE, 'requests' );
		echo wp_kses( Ui::guidance( __( 'WordPress\'s export and erasure tools include the Rooster LMS data of a person: organisation memberships, course assignments, enrolments, progress, quiz attempts with answers and feedback, certificates, notifications, learning events and course staff roles.', 'rooster-lms' ), array( 'question' => __( 'What do they include?', 'rooster-lms' ) ) ), Kses::admin() );
		$tools = '';
		if ( current_user_can( 'export_others_personal_data' ) ) {
			$tools .= Ui::button( __( 'Export Personal Data', 'rooster-lms' ), 'secondary', array( 'href' => admin_url( 'export-personal-data.php' ) ) ) . ' ';
		}
		if ( current_user_can( 'erase_others_personal_data' ) ) {
			$tools .= Ui::button( __( 'Erase Personal Data', 'rooster-lms' ), 'secondary', array( 'href' => admin_url( 'erase-personal-data.php' ) ) );
		}
		if ( '' !== $tools ) {
			echo '<p class="rooster-lms-privacy-tools">' . wp_kses( $tools, Kses::admin() ) . '</p>';
		}
		Card::close();

		Card::open( self::PAGE, 'deleted' );
		echo wp_kses( Ui::guidance( __( 'When an account is deleted, its learning records are removed at once or by a background clean-up. Records of accounts deleted while Rooster LMS was inactive, or by other tools, are listed here. Who did something to whom (for example who graded an essay) keeps the ID of an account that no longer exists.', 'rooster-lms' ), array( 'question' => __( 'What happens to a deleted account\'s records?', 'rooster-lms' ) ) ), Kses::admin() );
		$total = $status->total();
		printf(
			'<p class="rooster-lms-privacy-total" data-rows="%1$d" data-users="%2$d"><strong>%3$s</strong></p>',
			(int) $total,
			(int) $status->users,
			esc_html(
				0 === $total
					? __( 'Nothing is left behind by deleted accounts.', 'rooster-lms' )
					: sprintf(
						/* translators: 1: number of rows, 2: number of deleted accounts. */
						_n( '%1$s row of deleted accounts (%2$s) is left.', '%1$s rows of deleted accounts (%2$s) are left.', $total, 'rooster-lms' ),
						self::capped( $total ),
						self::capped( $status->users )
					)
			)
		);
		$groups = array();
		foreach ( Services::user_data()->tables() as $t ) {
			$groups[ $t->table ] = $t->group_label;
		}
		$body = '';
		foreach ( $status->orphans as $table => $count ) {
			$body .= sprintf(
				'<tr data-table="%1$s" data-rows="%2$d"><td>%3$s</td><td><code>%5$s</code></td><td>%4$s</td></tr>',
				esc_attr( (string) $table ),
				(int) $count,
				esc_html( (string) ( $groups[ $table ] ?? '' ) ),
				esc_html( self::capped( (int) $count ) ),
				esc_html( Db::table( (string) $table ) )
			);
		}
		DataTable::display_bare( array( __( 'Holds', 'rooster-lms' ), __( 'Database table', 'rooster-lms' ), new Column( 'rows', __( 'Rows of deleted accounts', 'rooster-lms' ), false, 'end' ) ), $body, 'rooster-lms-privacy-tables' );

		$last      = $status->last_run;
		$last_rows = (int) ( $last['rows'] ?? 0 );
		Card::footer();
		echo wp_kses( AdminPost::form( 'rooster_lms_privacy_clean' ), Kses::admin() );
		echo wp_kses(
			Ui::button(
				__( 'Clean up now', 'rooster-lms' ),
				0 === $total ? 'secondary' : 'primary',
				array(
					'type'                     => 'submit',
					'name'                     => 'submit',
					'data-rooster-lms-confirm' => __( 'Remove the learning records of every deleted account now?', 'rooster-lms' ),
				)
			),
			Kses::admin()
		);
		echo ' <span class="description">' . esc_html(
			sprintf(
				/* translators: %s: number of seconds. */
				__( 'Works for up to %s seconds; the rest continues in the background. The same clean-up runs from WP-CLI: wp rooster-lms users clean.', 'rooster-lms' ),
				number_format_i18n( (int) self::BUDGET )
			)
		) . '</span></form>';
		Card::note(
			null === $last
				? __( 'No clean-up has run yet.', 'rooster-lms' )
				: sprintf(
					/* translators: 1: date and time, 2: number of rows. */
					_n( 'Last clean-up: %1$s, %2$s row removed.', 'Last clean-up: %1$s, %2$s rows removed.', $last_rows, 'rooster-lms' ),
					QuizScreens::when( is_string( $last['at'] ?? null ) ? $last['at'] : null ),
					number_format_i18n( $last_rows )
				)
		);
		Card::close();
		Page::close();
	}

	private static function capped( int $n ): string {
		/* translators: %s: a number that is the counting limit. */
		return $n >= UserCleanup::CAP ? sprintf( __( '%s+', 'rooster-lms' ), number_format_i18n( UserCleanup::CAP ) ) : number_format_i18n( $n );
	}

	public function clean(): void {
		AdminPost::verify( 'rooster_lms_privacy_clean', AdminModule::SETTINGS_CAP );
		$result = AdminPost::attempt(
			static function (): array {
				$out = Services::user_cleanup()->clean( self::BUDGET, AdminPost::actor() );
				return array( $out['done'] ? 'privacy_cleaned' : 'privacy_clean_continues', array( $out['users'], array_sum( $out['rows'] ) ) );
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::PRIVACY_SLUG ), $result[0], $result[1] );
	}
}
