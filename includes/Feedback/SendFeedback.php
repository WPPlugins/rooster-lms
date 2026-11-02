<?php

namespace RoosterLMS\Feedback;

use RoosterLMS\Account\PortalClient;
use RoosterLMS\Admin\Home\Chrome;
use RoosterLMS\Admin\Home\HomeModule;

defined( 'ABSPATH' ) || exit;

final class SendFeedback {

	public const PATH = 'feedback';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		PortalClient::register();
		add_filter( 'rooster/admin/feedback_sender', array( self::class, 'sender' ), 10, 2 );
	}

	public static function can_send(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_rooster_lms_categories' );
	}

	public static function applies(): bool {
		return Chrome::is_ours() && self::can_send();
	}

	public static function sender( $sender, string $product ) {
		if ( null !== $sender || HomeModule::PRODUCT !== $product || ! self::can_send() ) {
			return $sender;
		}
		return array( self::class, 'send' );
	}

	public static function send( array $payload, string $product ): array {
		unset( $product );
		$result = PortalClient::submit( self::PATH, $payload );
		return array(
			'ok'     => ! empty( $result['ok'] ),
			'queued' => ! empty( $result['queued'] ),
		);
	}
}
