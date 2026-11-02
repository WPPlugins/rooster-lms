<?php

namespace RoosterLMS\Materials;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Phase;

defined( 'ABSPATH' ) || exit;

final class MaterialService {

	public const MAX_PER_UNIT = 100;

	private array $memo = array();

	public function add( int $unit_id, int $attachment_id, string $url, string $title, MaterialRelease $release, Actor $actor ): Material {
		$this->authorize( $unit_id, $actor );
		$url = trim( $url );
		if ( ( $attachment_id > 0 ) === ( '' !== $url ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'material' ) );
		}
		if ( $attachment_id > 0 && 'attachment' !== get_post_type( $attachment_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'material' ) );
		}
		if ( $attachment_id > 0 && ! $actor->is_trusted() ) {
			AttachmentAccess::check( $actor->user_id, $attachment_id, 'material', true );
		} elseif ( $attachment_id > 0 && AttachmentAccess::is_submission_file( $attachment_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'material' ) );
		}
		if ( '' !== $url ) {
			$url = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' === $url ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'material' ) );
			}
		}
		$title = trim( sanitize_text_field( $title ) );
		if ( '' === $title && $attachment_id > 0 ) {
			$title = trim( (string) get_post_field( 'post_title', $attachment_id, 'raw' ) );
		}
		$title = mb_substr( $title, 0, 190 );
		if ( '' === $title ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
		}
		$id = (int) Transaction::run(
			static function () use ( $unit_id, $attachment_id, $url, $title, $release, $actor ): int {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				$rows = Db::rows( 'SELECT sort FROM %i WHERE unit_id = %d FOR UPDATE', Db::table( 'unit_materials' ), $unit_id );
				if ( count( $rows ) >= self::MAX_PER_UNIT ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'limit' ) );
				}
				$sort = 0;
				foreach ( $rows as $row ) {
					$sort = max( $sort, (int) $row['sort'] + 1 );
				}
				if ( $attachment_id > 0 ) {
					Db::query( 'INSERT INTO %i (unit_id, attachment_id, url, title, release_phase, sort, added_by, added_at) VALUES (%d, %d, NULL, %s, %d, %d, %d, %s)', Db::table( 'unit_materials' ), $unit_id, $attachment_id, $title, $release->value, $sort, $actor->user_id, Transaction::now() );
				} else {
					Db::query( 'INSERT INTO %i (unit_id, attachment_id, url, title, release_phase, sort, added_by, added_at) VALUES (%d, NULL, %s, %s, %d, %d, %d, %s)', Db::table( 'unit_materials' ), $unit_id, $url, $title, $release->value, $sort, $actor->user_id, Transaction::now() );
				}
				return Db::insert_id();
			}
		);
		$this->forget();
		Services::strings()->register( TextObject::MATERIAL, $id, $title );
		$this->changed( $unit_id, $id, 'added' );
		return $this->get( $id );
	}

	public function update( int $id, string $title, MaterialRelease $release, Actor $actor ): Material {
		$old = $this->get( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$this->authorize( $old->unit_id, $actor );
		$title = mb_substr( trim( sanitize_text_field( $title ) ), 0, 190 );
		if ( '' === $title ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
		}
		Transaction::run(
			static function () use ( $id, $title, $release ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'unit_materials' ), $id );
				Db::query( 'UPDATE %i SET title = %s, release_phase = %d WHERE id = %d', Db::table( 'unit_materials' ), $title, $release->value, $id );
			}
		);
		$this->forget();
		Services::strings()->register( TextObject::MATERIAL, $id, $title, '', $old->title );
		$this->changed( $old->unit_id, $id, 'updated' );
		return $this->get( $id );
	}

	public function remove( int $id, Actor $actor ): bool {
		$old = $this->get( $id );
		if ( null === $old ) {
			return false;
		}
		$this->authorize( $old->unit_id, $actor );
		Transaction::run(
			static function () use ( $id ): void {
			Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'unit_materials' ), $id );
			}
		);
		$this->forget();
		Services::strings()->unregister( TextObject::MATERIAL, array( $id ) );
		$this->changed( $old->unit_id, $id, 'removed' );
		return true;
	}

	public function reorder( int $unit_id, array $ids, Actor $actor ): void {
		$this->authorize( $unit_id, $actor );
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		Transaction::run(
			static function () use ( $unit_id, $ids ): void {
			$have  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_id = %d ORDER BY sort, id FOR UPDATE', Db::table( 'unit_materials' ), $unit_id ) );
				$order = array_merge( array_values( array_intersect( $ids, $have ) ), array_values( array_diff( $have, $ids ) ) );
				foreach ( $order as $i => $id ) {
					Db::query( 'UPDATE %i SET sort = %d WHERE id = %d', Db::table( 'unit_materials' ), $i, $id );
				}
			}
		);
		$this->forget();
		$this->changed( $unit_id, 0, 'reordered' );
	}

	public function get( int $id ): ?Material {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'unit_materials' ), $id );
		return null === $row ? null : Material::from_row( $row );
	}

	public function for_unit( int $unit_id ): array {
		if ( ! isset( $this->memo[ $unit_id ] ) ) {
			$this->memo[ $unit_id ] = array_map( array( Material::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE unit_id = %d ORDER BY sort, id', Db::table( 'unit_materials' ), $unit_id ) );
		}
		return $this->memo[ $unit_id ];
	}

	public static function released( MaterialRelease $release, Phase $phase ): bool {
		return match ( $release ) {
			MaterialRelease::BEFORE => true,
			MaterialRelease::DURING => Phase::SCHEDULED !== $phase,
			MaterialRelease::AFTER => Phase::ENDED === $phase || Phase::RECORDED === $phase,
		};
	}

	public function visible( int $unit_id, Phase $phase ): array {
		return array_values( array_filter( $this->for_unit( $unit_id ), static fn( Material $m ): bool => self::released( $m->release, $phase ) ) );
	}

	public function for_viewer( int $unit_id, int $user_id, ?\DateTimeImmutable $now = null ): array {
		if ( array() === $this->for_unit( $unit_id ) ) {
			return array();
		}
		if ( $this->can_manage( $unit_id, $user_id ) ) {
			return $this->for_unit( $unit_id );
		}
		if ( $user_id <= 0 || ! Services::gate()->can_open_unit( $user_id, $unit_id )->allowed ) {
			return array();
		}
		return $this->visible( $unit_id, Services::live_phases()->unit_phase( $unit_id, $now ) );
	}

	public function can_view( int $id, int $user_id ): bool {
		$material = $this->get( $id );
		if ( null === $material ) {
			return false;
		}
		foreach ( $this->for_viewer( $material->unit_id, $user_id ) as $visible ) {
			if ( $visible->id === $id ) {
				return true;
			}
		}
		return false;
	}

	public function titles( array $materials, string $lang = '' ): array {
		$defaults = array();
		foreach ( $materials as $material ) {
			$defaults[ $material->id ] = $material->title;
		}
		return array() === $defaults ? array() : Services::strings()->translate_many( TextObject::MATERIAL, $defaults, '' !== $lang ? $lang : Names::display_language() );
	}

	public function can_manage( int $unit_id, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null !== $unit && (int) $unit->home_post_id > 0 && Users::can( $user_id, 'edit_post', (int) $unit->home_post_id ) ) {
			return true;
		}
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			if ( Services::live_visibility()->can_edit( $session, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	public function forget(): void {
		$this->memo = array();
	}

	private function authorize( int $unit_id, Actor $actor ): void {
		if ( array() === Services::unit_repo()->get_many( array( $unit_id ) ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || ! $this->can_manage( $unit_id, $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private function changed( int $unit_id, int $material_id, string $what ): void {
		do_action( 'rooster_lms_materials_changed', $unit_id, $material_id, $what );
	}
}
