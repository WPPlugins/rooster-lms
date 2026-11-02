<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Rest\NotificationCentreController;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CentreView {

	public const HANDLE = 'rooster-lms-notification-centre';

	public const FILTER_ARG = 'centre_filter';

	public const FILTERS = array( 'all', 'event', 'timed' );

	public static function html(): string {
		if ( ! current_user_can( TemplateService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- our capability.
			return '';
		}
		$lang = \RoosterLMS\Admin\NameFields::language();
		$data = NotificationCentreController::payload( $lang ) + array(
			'filter' => self::filter(),
			'i18n'   => self::strings(),
		);
		$list = '';
		foreach ( \RoosterLMS\Notify\NotificationKey::cases() as $key ) {
			if ( $key->is_staff() ) {
				continue;
			}
			$on    = \RoosterLMS\Notify\Notifier::enabled( $key );
			$state = $on ? ( '' === $key->setting() && '' !== $key->without_switch() ? $key->without_switch() : __( 'on', 'rooster-lms' ) ) : __( 'off', 'rooster-lms' );
			$list .= '<li>' . esc_html( $key->label() ) . ': <strong>' . esc_html( $state ) . '</strong></li>';
		}
		foreach ( $data['templates'] as $t ) {
			if ( 'staff' === $t['side'] || 'custom' === $t['msg_key'] ) {
				$list .= '<li>' . esc_html( (string) $t['name'] ) . ' (' . esc_html( Side::from_slug( (string) $t['side'] )?->label() ?? '' ) . '): <strong>' . ( $t['enabled'] ? esc_html__( 'on', 'rooster-lms' ) : esc_html__( 'off', 'rooster-lms' ) ) . '</strong></li>';
			}
		}
		return '<div class="rooster-lms-centre" id="rooster-lms-centre" data-rl-centre="' . esc_attr( (string) wp_json_encode( $data ) ) . '">'
			. '<div class="rooster-lms-centre__app" data-rl-centre-app>' . self::app_html( $data ) . '</div>'
			. '<ul class="rooster-lms-switches rooster-lms-centre__fallback">' . $list . '</ul>'
			. '</div>';
	}

	private static function app_html( array $data ): string {
		$t      = (array) $data['i18n'];
		$filter = (string) $data['filter'];
		$sides  = '';
		foreach ( array( 'learner', 'staff' ) as $side ) {
			$sides .= Ui::button(
				(string) $t[ $side ],
				'learner' === $side ? 'primary' : 'outline',
				array(
					'size'          => 'sm',
					'role'          => 'tab',
					'aria-selected' => 'learner' === $side ? 'true' : 'false',
					'data-rl-side'  => $side,
				)
			);
		}
		$options = '';
		foreach ( array(
			'all'   => $t['all'],
			'event' => $t['onEvent'],
			'timed' => $t['timed'],
		) as $value => $label ) {
			$options .= '<option value="' . esc_attr( $value ) . '"' . ( $filter === $value ? ' selected="selected"' : '' ) . '>' . esc_html( (string) $label ) . '</option>';
		}
		$toolbar = '<div class="rooster-lms-centre__toolbar">'
			. '<div class="rooster-lms-centre__sides" role="tablist" aria-label="' . esc_attr( $t['learner'] . ' / ' . $t['staff'] ) . '">' . $sides . '</div>'
			. self::search_html( (string) $t['search'] )
			. '<select class="' . esc_attr( Ui::select_class() ) . '" aria-label="' . esc_attr( (string) $t['timing'] ) . '">' . $options . '</select>'
			. Ui::button(
				(string) $t['add'],
				'secondary',
				array(
					'data-rl-add' => '1',
				)
			)
			. Ui::button(
				(string) $t['settings'],
				'ghost',
				array(
					'aria-expanded' => 'false',
				)
			)
			. '</div>';
		$list    = '';
		foreach ( (array) $data['groups'] as $group => $label ) {
			$rows = '';
			foreach ( (array) $data['templates'] as $row ) {
				if ( (string) $row['group'] !== (string) $group || ! self::first_visible( $row, $filter ) ) {
					continue;
				}
				$name  = (string) $row['name'];
				$clock = $row['timed'] ? '<span class="rooster-lms-centre__timed" title="' . esc_attr( (string) $t['timedRow'] ) . '">'
					. '<svg viewbox="0 0 20 20" width="14" height="14" aria-hidden="true" class="rooster-lms-centre__clock"><circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-width="1.8"></circle><path d="M10 5.5V10l3 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path></svg>'
					. '<span class="screen-reader-text">' . esc_html( (string) $t['timedRow'] ) . '</span></span>' : '';
				$rows .= '<li class="rooster-lms-centre__row" data-rl-row="' . esc_attr( (string) $row['id'] ) . '">'
					. '<button type="button" class="rooster-lms-centre__open"><span class="rooster-lms-centre__name">' . esc_html( $name ) . '</span>' . $clock . '</button>'
					. ( \RoosterLMS\UI\Ui::kit_toggle( '', (bool) $row['enabled'], array( 'id' => 'rooster-lms-centre-row-' . (string) $row['id'], 'label' => $name, 'label_hidden' => true ) )
						?? '<label class="rooster-lms-toggle rooster-lms-toggle--sm"><input class="rooster-lms-toggle__input" type="checkbox" role="switch"' . ( $row['enabled'] ? ' checked' : '' ) . ' />'
						. '<span class="screen-reader-text">' . esc_html( $name ) . '</span></label>' ) . '</li>';
			}
			if ( '' !== $rows ) {
				$list .= '<h3 class="rooster-lms-centre__group">' . esc_html( (string) $label ) . '</h3><ul class="rooster-lms-centre__rows">' . $rows . '</ul>';
			}
		}
		if ( '' === $list ) {
			$list = '<p class="rooster-lms-muted">' . esc_html( (string) $t['empty'] ) . '</p>';
		}
		return $toolbar . '<span></span><p class="rooster-lms-centre__status" role="status" aria-live="polite"></p>'
			. '<div class="rooster-lms-centre__grid"><div class="rooster-lms-centre__list">' . $list . '</div>'
			. '<div class="rooster-lms-centre__editor"><p class="rooster-lms-muted">' . esc_html( (string) $t['choose'] ) . '</p></div></div>';
	}

	private static function search_html( string $label ): string {
		return '<input type="search" class="' . esc_attr( Ui::input_class( 'rooster-lms-input', array( 'medium' => true ) ) ) . '" placeholder="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '" />';
	}

	private static function first_visible( array $row, string $filter ): bool {
		if ( 'learner' !== $row['side'] || ( 'timed' === $filter && ! $row['timed'] ) || ( 'event' === $filter && $row['timed'] ) ) {
			return false;
		}
		return (int) $row['parent_id'] <= 0 && ( 'site' === $row['scope_type'] || $row['is_default'] || 'custom' === $row['msg_key'] );
	}

	public static function filter(): string {
		$filter = \RoosterLMS\Blocks\Request::key( self::FILTER_ARG );
		return in_array( $filter, self::FILTERS, true ) ? $filter : 'all';
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! \RoosterLMS\Admin\AdminModule::is_page( $hook_suffix, \RoosterLMS\Admin\AdminModule::NOTIFICATIONS_SLUG ) || ! current_user_can( TemplateService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- our capability.
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin/notification-centre.css', ROOSTER_LMS_FILE ), array( 'rooster-lms-admin' ), ROOSTER_LMS_VERSION );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/admin/notification-centre.js', ROOSTER_LMS_FILE ),
			array( 'wp-api-fetch' ),
			ROOSTER_LMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function strings(): array {
		return array(
			'learner'       => __( 'To the learner', 'rooster-lms' ),
			'staff'         => __( 'To staff', 'rooster-lms' ),
			'search'        => __( 'Search notifications', 'rooster-lms' ),
			'all'           => __( 'All', 'rooster-lms' ),
			'onEvent'       => __( 'On their event', 'rooster-lms' ),
			'timed'         => __( 'Timed', 'rooster-lms' ),
			'timedRow'      => __( 'Sent at a time', 'rooster-lms' ),
			'add'           => __( '+ Notification', 'rooster-lms' ),
			'settings'      => __( 'Settings', 'rooster-lms' ),
			'on'            => __( 'On', 'rooster-lms' ),
			'name'          => __( 'Name', 'rooster-lms' ),
			'subject'       => __( 'Subject', 'rooster-lms' ),
			'body'          => __( 'Text', 'rooster-lms' ),
			'visual'        => __( 'Visual', 'rooster-lms' ),
			'html'          => __( 'HTML', 'rooster-lms' ),
			'plain'         => __( 'Plain text', 'rooster-lms' ),
			'placeholders'  => __( 'Placeholders', 'rooster-lms' ),
			'insert'        => __( 'Insert', 'rooster-lms' ),
			'whichStaff'    => __( 'Which staff', 'rooster-lms' ),
			'timing'        => __( 'Timing', 'rooster-lms' ),
			'before'        => __( 'Before the lesson starts', 'rooster-lms' ),
			'after'         => __( 'After the lesson starts', 'rooster-lms' ),
			'afterEvent'    => __( 'After the event', 'rooster-lms' ),
			'atTime'        => __( 'At a time of day', 'rooster-lms' ),
			'minutes'       => __( 'minutes', 'rooster-lms' ),
			'hours'         => __( 'hours', 'rooster-lms' ),
			'days'          => __( 'days', 'rooster-lms' ),
			'daysBefore'    => __( 'days before (0 = the same day)', 'rooster-lms' ),
			'daysAfter'     => __( 'days after', 'rooster-lms' ),
			'at'            => __( 'at', 'rooster-lms' ),
			'minLead'       => __( 'Not when the lesson is scheduled less than this many minutes ahead', 'rooster-lms' ),
			'trigger'       => __( 'Sent when', 'rooster-lms' ),
			'liveLesson'    => __( 'A live lesson (before or after its start)', 'rooster-lms' ),
			'scope'         => __( 'Limited to', 'rooster-lms' ),
			'scopeSite'     => __( 'The whole site', 'rooster-lms' ),
			'scopeCourse'   => __( 'Courses (IDs)', 'rooster-lms' ),
			'scopeCategory' => __( 'Categories (IDs)', 'rooster-lms' ),
			'scopeLesson'   => __( 'Lessons (IDs)', 'rooster-lms' ),
			'onlyThis'      => __( 'Send only this instead of the default', 'rooster-lms' ),
			'save'          => __( 'Save', 'rooster-lms' ),
			'saved'         => __( 'Saved.', 'rooster-lms' ),
			'test'          => __( 'Send a test', 'rooster-lms' ),
			'testTo'        => __( 'Test address', 'rooster-lms' ),
			'preview'       => __( 'Preview', 'rooster-lms' ),
			'previewTitle'  => __( 'E-mail preview (sample data)', 'rooster-lms' ),
			'reset'         => __( 'Restore the default text', 'rooster-lms' ),
			'resetConfirm'  => __( 'Replace this text with the default text?', 'rooster-lms' ),
			'duplicate'     => __( 'Duplicate', 'rooster-lms' ),
			'delete'        => __( 'Delete', 'rooster-lms' ),
			'deleteConfirm' => __( 'Delete this notification?', 'rooster-lms' ),
			'defaultText'   => __( 'Default text (translated with the plugin)', 'rooster-lms' ),
			'editedText'    => __( 'Edited text', 'rooster-lms' ),
			'sent'          => __( 'Sent', 'rooster-lms' ),
			'empty'         => __( 'No notification matches.', 'rooster-lms' ),
			'choose'        => __( 'Choose a notification to edit it.', 'rooster-lms' ),
			'newName'       => __( 'New notification', 'rooster-lms' ),
			'error'         => __( 'Something went wrong. Please try again.', 'rooster-lms' ),
			'track'         => __( 'Track opens and clicks (a pixel and signed links on this site; off by default)', 'rooster-lms' ),
			'quiet'         => __( 'Quiet hours: hold e-mails on their event back between these hours (the site\'s time zone)', 'rooster-lms' ),
			'from'          => __( 'From', 'rooster-lms' ),
			'to'            => __( 'to', 'rooster-lms' ),
			'inactive'      => __( 'A learner counts as inactive after this many days without activity (0 = off)', 'rooster-lms' ),
			'delay'         => __( 'Digest e-mails wait this many minutes after the first change', 'rooster-lms' ),
			'weeklyCap'     => __( 'Offer e-mails per week (earlier learners and invitations, per person; 0 = no limit)', 'rooster-lms' ),
			'notEditable'   => __( 'This e-mail is written each time it is sent ("Tell earlier learners"); here you switch it on or off.', 'rooster-lms' ),
			'sharedSwitch'  => __( 'Learners can switch reminders and lesson changes off in their account.', 'rooster-lms' ),
			'rooster'       => __( 'Multi-step automations on these events (waits, A/B tests, coupons): install Rooster One.', 'rooster-lms' ),
		);
	}
}
