<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\DeletableAccounts;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class OrgDeletePage {

	public function render( array $org_ids ): void {
		$back = OrgsPage::list_url( 'archived' );
		Page::open( OrgsPage::PAGE, array( 'pin' => false ) );
		Card::open( OrgsPage::PAGE, 'delete', array( 'pin' => false ) );
		$this->body( $org_ids, $back );
		Card::close();
		Page::close();
	}

	private function body( array $org_ids, string $back ): void {
		$ids = CourseRepository::ids( $org_ids );
		if ( array() === $ids ) {
			echo wp_kses( Notices::message_html( 'error', __( 'Organisation not found.', 'rooster-lms' ) ), Kses::admin() );
			echo wp_kses( self::back_link( $back ), Kses::admin() );
			return;
		}
		if ( count( $ids ) > OrgDeletion::MAX ) {
			echo wp_kses( Notices::html( 'org_delete_too_many' ), Kses::admin() );
			echo wp_kses( self::back_link( $back ), Kses::admin() );
			return;
		}
		$actor    = AdminPost::actor();
		$deletion = new OrgDeletion();
		$orgs     = Services::org_repo()->get_many( $ids );
		$names    = Services::org_repo()->names( array_keys( $orgs ), Names::display_language() );
		$allowed  = DeletableAccounts::allowed( $actor );
		$accounts = 0;
		$more     = false;
		$blocked  = array();
		$ready    = array();
		echo '<p>' . esc_html__( 'A permanent delete removes the organisation and everything it owns, and cannot be undone. The learners\' accounts, progress, attempts and certificates stay; the history keeps the organisation\'s name.', 'rooster-lms' ) . '</p>';
		foreach ( $ids as $id ) {
			if ( ! isset( $orgs[ $id ] ) ) {
				/* translators: %d: organisation ID. */
				echo wp_kses( Notices::message_html( 'error', sprintf( __( 'Organisation #%d was not found (it may have been deleted already).', 'rooster-lms' ), $id ) ), Kses::admin() );
				$blocked[] = $id;
				continue;
			}
			$blockers = $deletion->blockers( $id, $actor );
			echo '<section class="rooster-lms-org-delete" data-org="' . esc_attr( (string) $id ) . '">';
			echo '<h3>' . esc_html( (string) ( $names[ $id ] ?? $orgs[ $id ]->name ) ) . '</h3>';
			$failure = OrgDeletion::last_failure( $id );
			if ( null !== $failure ) {
				/* translators: %s: the reason the earlier attempt failed. */
				echo '<div class="notice notice-warning inline rooster-lms-org-delete__failed"><p>' . esc_html( sprintf( __( 'An earlier attempt to delete it failed: %s Deleting it again continues where it stopped.', 'rooster-lms' ), $failure ) ) . '</p></div>';
			}
			if ( array() !== $blockers ) {
				$blocked[] = $id;
				echo '<div class="notice notice-error inline rooster-lms-org-delete__blockers"><p>' . esc_html__( 'It cannot be deleted yet:', 'rooster-lms' ) . '</p><ul>';
				foreach ( $blockers as $b ) {
					echo '<li data-key="' . esc_attr( $b['key'] ) . '">' . esc_html( $b['text'] );
					if ( '' !== $b['url'] ) {
						echo ' <a href="' . esc_url( $b['url'] ) . '">' . esc_html_x( 'Open', 'action', 'rooster-lms' ) . '</a>';
					}
					echo '</li>';
				}
				echo '</ul></div>';
			} else {
				$ready[] = $id;
			}
			$lines = $deletion->summary( $id, $actor );
			echo '<p>' . esc_html__( 'What the delete removes:', 'rooster-lms' ) . '</p><ul class="ul-disc rooster-lms-org-delete__summary">';
			foreach ( $lines as $line ) {
				echo '<li data-key="' . esc_attr( $line['key'] ) . '">' . esc_html( $line['text'] ) . '</li>';
			}
			if ( array() === $lines ) {
				echo '<li>' . esc_html__( 'Only the organisation itself: it has nothing else.', 'rooster-lms' ) . '</li>';
			}
			echo '</ul>';
			$warnings = $deletion->warnings( $id, $actor );
			if ( array() !== $warnings ) {
				echo '<div class="notice notice-warning inline rooster-lms-org-delete__warnings"><ul>';
				foreach ( $warnings as $w ) {
					echo '<li data-key="' . esc_attr( $w['key'] ) . '">' . esc_html( $w['text'] ) . '</li>';
				}
				echo '</ul></div>';
			}
			if ( $allowed ) {
				$count     = $deletion->accounts( $id, $actor );
				$accounts += $count['count'];
				$more      = $more || $count['more'];
			}
			echo '</section>';
		}
		if ( array() !== $blocked ) {
			echo '<p><strong>' . esc_html( _n( 'Nothing is deleted while the organisation cannot be deleted.', 'Nothing is deleted while one of these organisations cannot be deleted.', count( $ids ), 'rooster-lms' ) ) . '</strong></p>';
			if ( array() !== $ready ) {
				echo '<p>' . wp_kses( \RoosterLMS\UI\Ui::button( __( 'Continue without the organisations that cannot be deleted', 'rooster-lms' ), 'secondary', array( 'href' => OrgsPage::delete_url( $ready ) ) ), Kses::admin() ) . '</p>';
			}
			echo wp_kses( self::back_link( $back ), Kses::admin() );
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-org-delete__form">';
		echo wp_kses( AdminPost::fields( OrgLifecycle::DELETE ), Kses::admin() );
		foreach ( $ids as $id ) {
			echo '<input type="hidden" name="orgs[]" value="' . esc_attr( (string) $id ) . '" />';
		}
		if ( $allowed ) {
			$num = number_format_i18n( $accounts );
			$how = $more
				/* translators: %s: number of accounts (a lower bound). */
				? sprintf( _n( 'At least %s account would be deleted.', 'At least %s accounts would be deleted.', $accounts, 'rooster-lms' ), $num )
				/* translators: %s: number of accounts. */
				: sprintf( _n( '%s account would be deleted.', '%s accounts would be deleted.', $accounts, 'rooster-lms' ), $num );
			echo '<fieldset class="rooster-lms-org-delete__accounts"><p><label><input type="checkbox" name="delete_accounts" value="1" /> ' . esc_html__( 'Also delete the accounts that belong to no other organisation', 'rooster-lms' ) . '</label></p>';
			echo '<p class="description">' . esc_html( $how . ' ' . DeletableAccounts::rule_text() ) . '</p></fieldset>';
		}
		echo '<p class="submit">' . wp_kses( \RoosterLMS\UI\Ui::button( __( 'Delete permanently', 'rooster-lms' ), 'destructive', array( 'type' => 'submit' ) ) . ' ' . \RoosterLMS\UI\Ui::button( __( 'Cancel', 'rooster-lms' ), 'secondary', array( 'href' => $back ) ), Kses::admin() ) . '</p>';
		echo '</form>';
	}

	private static function back_link( string $url ): string {
		return '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Back to organisations', 'rooster-lms' ) . '</a></p>';
	}
}
