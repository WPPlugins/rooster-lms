<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class MessagesStep extends BaseStep {

	public const CONVERSATIONS = 'stm_lms_user_conversation';

	public const MESSAGES = 'stm_lms_user_chat';

	public function key(): string {
		return 'messages';
	}

	public function source_counts(): array {
		$out = array(
			'conversations' => 0,
			'messages'      => 0,
		);
		foreach ( array(
			'conversations' => self::CONVERSATIONS,
			'messages'      => self::MESSAGES,
		) as $slot => $short ) {
			if ( $this->site->has( $short ) ) {
				$out[ $slot ] = (int) Db::value( 'SELECT COUNT(*) FROM %i', Schema::table( $short ) );
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$n = $this->source_counts();
		return new StepCount( $n['conversations'] + $n['messages'], array( 'not_imported' => $n['conversations'] + $n['messages'] ) + $n );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$n = $this->source_counts();
		if ( $n['conversations'] + $n['messages'] > 0 ) {
			$this->finding( $c, 'messages_not_imported', ImportObject::CONVERSATION, 0, $n );
			$this->totals( $c, array( 'not_imported' => $n['conversations'] + $n['messages'] ) );
		}
		return null;
	}
}
