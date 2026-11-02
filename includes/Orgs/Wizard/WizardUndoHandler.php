<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Messages\Events;
use RoosterLMS\Orgs\OrgDeletion;

defined( 'ABSPATH' ) || exit;

final class WizardUndoHandler implements RunHandler {

	private const MEMBERS_BATCH = 200;

	public function kind(): string {
		return OrgWizard::UNDO;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		unset( $deadline );
		return Events::silently( fn(): ?array => $this->step( $run, $cursor ) );
	}

	public function finish( Run $run, RunStatus $status ): void {
		CategoryLinks::forget();
		if ( RunStatus::DONE === $status && $run->parent_id > 0 ) {
			Services::runs()->mark( $run->parent_id, RunStatus::UNDONE );
		}
	}

	public static function own_ranges( Run $parent, int $except = 0, array $current = array() ): array {
		$sets = array( (array) ( $parent->cursor['events'] ?? array() ), $current );
		foreach ( Db::col( 'SELECT cursor_json FROM %i WHERE kind = %s AND parent_id = %d AND id <> %d /* outside-tx */', Db::table( 'runs' ), OrgWizard::UNDO, $parent->id, $except ) as $json ) {
			$cursor = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( is_array( $cursor ) ) {
				$sets[] = (array) ( $cursor['events'] ?? array() );
			}
		}
		return RunEvents::normalise( ...$sets );
	}

	public static function refusals( Run $run ): array {
		$ids = array();
		foreach ( self::entries( $run ) as $entry ) {
			$ids[] = (int) $entry['org_id'];
		}
		return RunEvents::foreign( $ids, (int) ( $run->cursor['ledger_start'] ?? PHP_INT_MAX ), self::own_ranges( $run ) );
	}

	public static function entries( Run $run ): array {
		$out = array();
		foreach ( (array) ( $run->cursor['orgs'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && empty( $entry['skipped'] ) && (int) ( $entry['org_id'] ?? 0 ) > 0 ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	public static function undoable( array $entry, array $multi = array() ): bool {
		return ! empty( $entry['created'] ) || ! empty( $entry['link'] ) || array() !== (array) ( $entry['courses'] ?? array() ) || ! empty( $entry['logo'] ) || array() !== (array) ( $entry['members'] ?? array() ) || in_array( (int) ( $entry['org_id'] ?? 0 ), $multi, true ) || ! empty( $entry['kind'] );
	}

	private function step( Run $run, array $cursor ): ?array {
		$parent = Services::runs()->get( (int) ( $run->options['run'] ?? 0 ) );
		if ( null === $parent ) {
			return null;
		}
		if ( array() === $cursor ) {
			return array(
				'phase'         => 'entries',
				'mark'          => RunEvents::max_id(),
				'i'             => 0,
				'sub'           => '',
				'pos'           => 0,
				'delete'        => array(),
				'dpos'          => 0,
				'events'        => array(),
				'refused'       => array(),
				'reverted'      => 0,
				'deleted'       => 0,
				'deletion_runs' => array(),
				'multi_off'     => array(),
			);
		}
		$actor = $run->actor();
		switch ( (string) ( $cursor['phase'] ?? 'entries' ) ) {
			case 'entries':
				return $this->entry( $run, $parent, $cursor, $actor );
			case 'delete':
				return $this->delete( $run, $parent, $cursor, $actor );
			case 'finish':
				if ( ! isset( $run->totals['deleted'] ) ) {
					Services::runs()->add_totals( $run->id, self::totals( $parent, $cursor ) );
				}
				return null;
		}
		return null;
	}

	private static function totals( Run $parent, array $cursor ): array {
		$refused = array();
		foreach ( (array) $cursor['refused'] as $org => $reason ) {
			$refused[ (string) $org ] = (string) $reason;
		}
		$gone = array_diff( array_map( 'intval', (array) $cursor['delete'] ), array_map( 'intval', array_keys( $refused ) ) );
		$kept = array_diff( array_map( 'intval', (array) ( $parent->cursor['multi'] ?? array() ) ), $gone, array_map( 'intval', (array) $cursor['multi_off'] ) );
		return array(
			'deleted'        => (int) $cursor['deleted'],
			'reverted'       => (int) $cursor['reverted'],
			'deletion_runs'  => array_values( array_map( 'intval', (array) $cursor['deletion_runs'] ) ),
			'refused'        => $refused,
			'multi_org_kept' => count( $kept ),
		);
	}

	private function entry( Run $run, Run $parent, array $cursor, Actor $actor ): array {
		$entries = self::entries( $parent );
		$i       = (int) $cursor['i'];
		if ( $i >= count( $entries ) ) {
			$cursor['phase'] = array() === (array) $cursor['delete'] ? 'finish' : 'delete';
			return $cursor;
		}
		$allowed = array_map( 'intval', (array) ( $run->options['orgs'] ?? array() ) );
		$multi   = array_map( 'intval', (array) ( $parent->cursor['multi'] ?? array() ) );
		$entry   = $entries[ $i ];
		$org_id  = (int) $entry['org_id'];
		$created = array();
		foreach ( $entries as $other ) {
			if ( ! empty( $other['created'] ) ) {
				$created[] = (int) $other['org_id'];
			}
		}
		if ( ! in_array( $org_id, $allowed, true ) || ! self::undoable( $entry, $multi ) || isset( $cursor['refused'][ $org_id ] ) || ( empty( $entry['created'] ) && in_array( $org_id, $created, true ) ) ) {
			return self::next_entry( $cursor );
		}
		$since = (int) ( $parent->cursor['ledger_start'] ?? PHP_INT_MAX );
		if ( ! empty( $entry['created'] ) ) {
			if ( in_array( $org_id, array_map( 'intval', (array) $cursor['delete'] ), true ) ) {
				return self::next_entry( $cursor );
			}
			$own = self::own_ranges( $parent, $run->id, (array) $cursor['events'] );
			try {
				$reason = (string) Transaction::run(
					static function () use ( $org_id, $since, $own, $actor ): string {
						self::lock_orgs( array( $org_id ) );
						$reason = RunEvents::foreign( array( $org_id ), $since, $own )[ $org_id ] ?? '';
						if ( '' === $reason ) {
							Services::orgs()->archive( $org_id, $actor );
						}
						return $reason;
					}
				);
			} catch ( DomainError $e ) {
				unset( $e );
				$reason = 'changed';
			}
			if ( '' === $reason ) {
				$cursor['delete'][] = $org_id;
			} else {
				$cursor['refused'][ $org_id ] = $reason;
			}
			return self::next_entry( self::collect( $cursor, array( $org_id ), $actor ) );
		}
		switch ( (string) $cursor['sub'] ) {
			case '':
				$reason = RunEvents::foreign( array( $org_id ), $since, self::own_ranges( $parent, $run->id, (array) $cursor['events'] ) )[ $org_id ] ?? '';
				if ( '' !== $reason ) {
					$cursor['refused'][ $org_id ] = $reason;
					return self::next_entry( $cursor );
				}
				$cursor['sub'] = 'members';
				$cursor['pos'] = 0;
				return $cursor;
			case 'members':
				$members = (array) ( $entry['members'] ?? array() );
				$pos     = (int) $cursor['pos'];
				$slice   = array_slice( $members, $pos, self::MEMBERS_BATCH, true );
				if ( array() !== $slice ) {
					$this->revert_members( $org_id, $slice, $actor );
				}
				$cursor        = self::collect( $cursor, array( $org_id ), $actor );
				$cursor['pos'] = $pos + self::MEMBERS_BATCH;
				if ( $cursor['pos'] >= count( $members ) ) {
					$cursor['sub'] = 'content';
				}
				return $cursor;
			case 'content':
				$this->revert_content( $org_id, $entry, $actor );
				$cursor['reverted'] = (int) $cursor['reverted'] + 1;
				$cursor             = self::collect( $cursor, array( $org_id ), $actor );
				if ( in_array( $org_id, $multi, true ) ) {
					$cursor['sub'] = 'multi';
					return $cursor;
				}
				return self::next_entry( $cursor );
			case 'multi':
				$reason = RunEvents::foreign( array( $org_id ), $since, self::own_ranges( $parent, $run->id, (array) $cursor['events'] ) )[ $org_id ] ?? '';
				$org    = Services::org_repo()->get( $org_id );
				if ( '' === $reason && null !== $org ) {
					try {
						if ( $org->settings->multi_org ) {
							Services::orgs()->update_settings( $org_id, array( 'multi_org' => false ), $actor );
						}
						$cursor['multi_off'][] = $org_id;
					} catch ( DomainError $e ) {
						unset( $e );
					}
				}
				return self::next_entry( self::collect( $cursor, array( $org_id ), $actor ) );
		}
		return self::next_entry( $cursor );
	}

	private static function lock_orgs( array $ids ): void {
		global $wpdb;
		sort( $ids );
		Db::col( SqlPart::of( 'SELECT id FROM %i WHERE id > 0', Db::table( 'orgs' ) )->add( SqlPart::and_in( 'id', $ids ) )->add( ' ORDER BY id FOR UPDATE' ) );
	}

	private static function collect( array $cursor, array $org_ids, Actor $actor ): array {
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], $org_ids, (int) $cursor['mark'], $actor->user_id );
		$cursor['mark']   = RunEvents::max_id();
		return $cursor;
	}

	private static function next_entry( array $cursor ): array {
		$cursor['i']   = (int) $cursor['i'] + 1;
		$cursor['sub'] = '';
		$cursor['pos'] = 0;
		return $cursor;
	}

	private function revert_members( int $org_id, array $members, Actor $actor ): void {
		global $wpdb;
		$now = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT user_id, roles FROM %i WHERE org_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( SqlPart::and_in( 'user_id', array_map( 'intval', array_keys( $members ) ) ) )->add( ' /* outside-tx */' ) ) as $row ) {
			$now[ (int) $row['user_id'] ] = (int) $row['roles'];
		}
		foreach ( $members as $user => $pair ) {
			$user                 = (int) $user;
			list( $set, $before ) = array_map( 'intval', (array) $pair );
			if ( ( $now[ $user ] ?? -1 ) !== $set ) {
				continue;
			}
			try {
				if ( 0 === $before ) {
					Services::members()->remove( $org_id, $user, $actor );
				} else {
					Services::members()->set_roles( $org_id, $user, $before, $actor );
				}
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
	}

	private function revert_content( int $org_id, array $entry, Actor $actor ): void {
		$courses = array_map( 'intval', (array) ( $entry['courses'] ?? array() ) );
		if ( array() !== $courses ) {
			try {
				Services::catalogue()->remove( $org_id, $courses, $actor );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		if ( ! empty( $entry['link'] ) ) {
			try {
				CategoryLinks::unlink( $org_id, (int) $entry['category_id'], $actor );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( ! empty( $entry['logo'] ) && null !== $org && $org->logo_id === (int) $entry['logo'] ) {
			try {
				Services::orgs()->set_branding( $org_id, null, $org->brand_color, $org->settings->email_footer, $org->settings->sender_name, $actor );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		$kind = array_values( (array) ( $entry['kind'] ?? array() ) );
		if ( 2 === count( $kind ) && null !== $org && $org->settings->kind === (string) $kind[1] ) {
			try {
				Services::orgs()->update_settings( $org_id, array( 'kind' => (string) $kind[0] ), $actor, false );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
	}

	private function delete( Run $run, Run $parent, array $cursor, Actor $actor ): array {
		$ids  = array_values( array_unique( array_map( 'intval', (array) $cursor['delete'] ) ) );
		$dpos = (int) $cursor['dpos'];
		if ( $dpos >= count( $ids ) ) {
			$cursor['phase'] = 'finish';
			return $cursor;
		}
		$org_id = $ids[ $dpos ];
		$since  = (int) ( $parent->cursor['ledger_start'] ?? PHP_INT_MAX );
		$own    = self::own_ranges( $parent, $run->id, (array) $cursor['events'] );
		try {
			list( $reason, $runs ) = Transaction::run(
				static function () use ( $org_id, $since, $own, $actor ): array {
					self::lock_orgs( array( $org_id ) );
					$reason = RunEvents::foreign( array( $org_id ), $since, $own )[ $org_id ] ?? '';
					if ( '' !== $reason ) {
						return array( $reason, array() );
					}
					return array( '', array_map( static fn( Run $r ): int => $r->id, ( new OrgDeletion() )->start( array( $org_id ), false, $actor ) ) );
				}
			);
		} catch ( DomainError $e ) {
			$reason = OrgDeletion::IN_PROGRESS === ( $e->data['reason'] ?? '' ) ? '' : 'changed';
			$runs   = array();
		}
		if ( '' === $reason ) {
			$cursor['deleted']       = (int) $cursor['deleted'] + 1;
			$cursor['deletion_runs'] = array_merge( (array) $cursor['deletion_runs'], $runs );
		} else {
			$cursor['refused'][ $org_id ] = $reason;
		}
		$cursor['dpos'] = $dpos + 1;
		return $cursor;
	}
}
