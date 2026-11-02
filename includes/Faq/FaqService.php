<?php

namespace RoosterLMS\Faq;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class FaqService {

	public const CAP_EDIT_ALL = 'edit_others_rooster_courses';

	public const CAP_WRITE = 'edit_rooster_courses';

	public const SLUG_MAX = 190;

	public const QUESTION_MAX = 500;

	public const ANSWER_MAX = 20000;

	private ?array $groups = null;

	public function groups(): array {
		if ( null === $this->groups ) {
			$this->groups = array();
			foreach ( Db::rows( 'SELECT * FROM %i ORDER BY parent_id, position, id', Db::table( 'faq_groups' ) ) as $row ) {
				$group                      = FaqGroup::from_row( $row );
				$this->groups[ $group->id ] = $group;
			}
		}
		return $this->groups;
	}

	public function group( int $id ): ?FaqGroup {
		return $this->groups()[ $id ] ?? null;
	}

	public function tree( bool $archived = false ): array {
		$children = array();
		foreach ( $this->groups() as $group ) {
			$children[ $group->parent_id ][] = $group;
		}
		$out  = array();
		$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $children, $archived ): void {
			foreach ( $children[ $parent ] ?? array() as $group ) {
				if ( ! $archived && ! $group->is_active() ) {
					continue;
				}
				$out[] = array(
					'group' => $group,
					'depth' => $depth,
				);
				if ( $depth < 20 ) {
					$walk( $group->id, $depth + 1 );
				}
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	public function group_names( array $groups, string $lang = '' ): array {
		$defaults = array();
		foreach ( $groups as $group ) {
			$defaults[ $group->id ] = $group->name;
		}
		return array() === $defaults ? array() : Services::strings()->translate_many( TextObject::FAQ_GROUP, $defaults, '' !== $lang ? $lang : Names::display_language(), 'name' );
	}

	public function create_group( string $name, int $parent_id, Actor $actor, string $slug = '', string $lang = '' ): FaqGroup {
		self::authorize_all( $actor );
		$name = mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		if ( $parent_id > 0 && null === $this->group( $parent_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		$id = $this->insert_group( $name, max( 0, $parent_id ), $slug );
		Services::strings()->register( TextObject::FAQ_GROUP, $id, $name, 'name' );
		Services::strings()->created_in( TextObject::FAQ_GROUP, $id, $name, $lang, Actor::system(), 'name' );
		return $this->group( $id );
	}

	public function insert_group( string $name, int $parent_id, string $slug = '' ): int {
		$typed = '' !== trim( $slug );
		$id    = (int) Transaction::run(
			static function () use ( $name, $parent_id, $slug, $typed ): int {
			$table = Db::table( 'faq_groups' );
				$base  = Slug::from_name( $typed ? $slug : $name, self::SLUG_MAX, '-' );
				$base  = '' !== $base ? $base : 'faq';
				$taken = static fn( string $s ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', $table, $s );
				if ( $typed && $taken( $base ) ) {
					DomainError::raise( ErrorCode::SLUG_TAKEN );
				}
				$final = Slug::unique( $base, $taken, self::SLUG_MAX, '-' );
				$pos   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE parent_id = %d', $table, $parent_id ) + 1;
				$now   = Transaction::now();
				Db::query( 'INSERT INTO %i (parent_id, slug, name, position, state, created_at, updated_at) VALUES (%d, %s, %s, %d, %d, %s, %s)', $table, $parent_id, $final, $name, $pos, FaqGroup::ACTIVE, $now, $now );
				return Db::insert_id();
			}
		);
		$this->forget();
		return $id;
	}

	public function update_group( int $id, ?string $name, ?int $parent_id, Actor $actor, string $lang = '', ?string $slug = null, ?int $state = null ): FaqGroup {
		self::authorize_all( $actor );
		$old = $this->group( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$stored = $old->name;
		if ( null !== $name ) {
			$name = mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
			if ( '' === $name ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
			}
			if ( Strings::writes_stored( $lang ) ) {
				$stored = $name;
			} else {
				Services::strings()->save_translation( TextObject::FAQ_GROUP, $id, $old->name, $lang, $name, Actor::system(), 'name' );
			}
		}
		$parent = $old->parent_id;
		if ( null !== $parent_id && $parent_id !== $old->parent_id ) {
			$parent = max( 0, $parent_id );
			if ( $parent > 0 && ( null === $this->group( $parent ) || in_array( $parent, $this->subtree( $id ), true ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
			}
		}
		$slugv = $old->slug;
		if ( null !== $slug && '' !== trim( $slug ) ) {
			$slugv = Slug::clean( $slug, self::SLUG_MAX, '-' );
		} elseif ( $stored !== $old->name && Slug::follows( $old->slug, $old->name, self::SLUG_MAX, '-' ) ) {
			$slugv = Slug::from_name( $stored, self::SLUG_MAX, '-' );
		}
		$slugv  = '' !== $slugv ? $slugv : $old->slug;
		$statev = in_array( $state, array( FaqGroup::ACTIVE, FaqGroup::ARCHIVED ), true ) ? (int) $state : $old->state;
		$typed  = null !== $slug && '' !== trim( $slug );
		Transaction::run(
			static function () use ( $id, $stored, $parent, $slugv, $statev, $old, $typed ): void {
			$table = Db::table( 'faq_groups' );
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $table, $id );
				if ( $slugv !== $old->slug ) {
					$taken = static fn( string $s ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s AND id <> %d FOR UPDATE', $table, $s, $id );
					if ( $typed && $taken( $slugv ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$slugv = Slug::unique( $slugv, $taken, self::SLUG_MAX, '-' );
				}
				$position = $old->position;
				if ( $parent !== $old->parent_id ) {
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE parent_id = %d', $table, $parent ) + 1;
				}
				Db::query( 'UPDATE %i SET name = %s, parent_id = %d, slug = %s, state = %d, position = %d, updated_at = %s WHERE id = %d', $table, $stored, $parent, $slugv, $statev, $position, Transaction::now(), $id );
			}
		);
		$this->forget();
		if ( $stored !== $old->name ) {
			Services::strings()->register( TextObject::FAQ_GROUP, $id, $stored, 'name', $old->name );
		}
		return $this->group( $id );
	}

	public function delete_group( int $id, Actor $actor ): int {
		self::authorize_all( $actor );
		$old = $this->group( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$moved = (int) Transaction::run(
			static function () use ( $id, $old ): int {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'faq_groups' ), $id );
				$moved = Db::query( 'UPDATE %i SET group_id = 0 WHERE group_id = %d', Db::table( 'faqs' ), $id );
				Db::query( 'UPDATE %i SET parent_id = %d WHERE parent_id = %d', Db::table( 'faq_groups' ), $old->parent_id, $id );
				Db::query( 'DELETE FROM %i WHERE kind = %d AND ref_id = %d', Db::table( 'faq_links' ), FaqLinks::KIND_GROUP, $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'faq_groups' ), $id );
				Services::strings()->delete_objects( TextObject::FAQ_GROUP, array( $id ) );
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'import_map' ), ImportObject::FAQ_GROUP->value, $id );
				return $moved;
			}
		);
		$this->forget();
		Services::faq_links()->forget();
		return $moved;
	}

	public function reorder_groups( int $parent_id, array $ids, Actor $actor ): void {
		self::authorize_all( $actor );
		self::reorder( 'faq_groups', 'parent_id', max( 0, $parent_id ), $ids );
		$this->forget();
	}

	public function subtree( int $id ): array {
		$children = array();
		foreach ( $this->groups() as $group ) {
			$children[ $group->parent_id ][] = $group->id;
		}
		$out   = array( $id );
		$queue = array( $id );
		while ( array() !== $queue ) {
			$next = array_shift( $queue );
			foreach ( $children[ $next ] ?? array() as $child ) {
				if ( ! in_array( $child, $out, true ) ) {
					$out[]   = $child;
					$queue[] = $child;
				}
			}
		}
		return $out;
	}

	public function get( int $id ): ?Faq {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'faqs' ), $id );
		return null === $row ? null : Faq::from_row( $row );
	}

	public function get_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'faqs' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) as $row ) {
			$faq             = Faq::from_row( $row );
			$out[ $faq->id ] = $faq;
		}
		return $out;
	}

	public function in_group( int $group_id, int $state = 0, int $limit = 500 ): array {
		global $wpdb;
		$sql = $state > 0
			? SqlPart::of( 'SELECT * FROM %i WHERE group_id = %d AND state = %d ORDER BY position, id LIMIT %d', Db::table( 'faqs' ), $group_id, $state, max( 1, $limit ) )
			: SqlPart::of( 'SELECT * FROM %i WHERE group_id = %d ORDER BY state, position, id LIMIT %d', Db::table( 'faqs' ), $group_id, max( 1, $limit ) );
		return array_map( array( Faq::class, 'from_row' ), Db::rows( $sql ) );
	}

	public function search( string $term, int $limit = 50 ): array {
		$term = trim( $term );
		if ( '' === $term ) {
			return array();
		}
		global $wpdb;
		return array_map(
			array( Faq::class, 'from_row' ),
			Db::rows( 'SELECT * FROM %i WHERE question LIKE %s ORDER BY state, group_id, position, id LIMIT %d', Db::table( 'faqs' ), '%' . $wpdb->esc_like( $term ) . '%', max( 1, min( 100, $limit ) ) )
		);
	}

	public function texts( array $faqs, string $lang = '' ): array {
		$defaults = array();
		foreach ( $faqs as $faq ) {
			$defaults[ $faq->id ] = array(
				'question' => $faq->question,
				'answer'   => $faq->answer,
			);
		}
		if ( array() === $defaults ) {
			return array();
		}
		$found = Services::strings()->get_many_fields( TextObject::FAQ, $defaults, '' !== $lang ? $lang : Names::display_language() );
		$out   = array();
		foreach ( $defaults as $id => $fields ) {
			$out[ $id ] = array(
				'question' => (string) ( $found[ $id ]['question'] ?? $fields['question'] ),
				'answer'   => (string) ( $found[ $id ]['answer'] ?? $fields['answer'] ),
			);
		}
		return $out;
	}

	public function create( string $question, string $answer, int $group_id, Actor $actor, string $lang = '', int $state = Faq::PUBLISHED ): Faq {
		self::authorize_write( $actor );
		$question = self::clean_question( $question );
		$answer   = self::clean_answer( $answer );
		if ( '' === $question ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'question' ) );
		}
		if ( $group_id > 0 && null === $this->group( $group_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'group' ) );
		}
		$id = $this->insert( $question, $answer, max( 0, $group_id ), in_array( $state, array( Faq::PUBLISHED, Faq::DRAFT, Faq::ARCHIVED ), true ) ? $state : Faq::PUBLISHED, $actor->user_id );
		Services::strings()->register( TextObject::FAQ, $id, $question, 'question' );
		Services::strings()->register( TextObject::FAQ, $id, $answer, 'answer' );
		Services::strings()->created_in( TextObject::FAQ, $id, $question, $lang, Actor::system(), 'question' );
		Services::strings()->created_in( TextObject::FAQ, $id, $answer, $lang, Actor::system(), 'answer' );
		return $this->get( $id );
	}

	public function insert( string $question, string $answer, int $group_id, int $state, int $user_id ): int {
		return (int) Transaction::run(
			static function () use ( $question, $answer, $group_id, $state, $user_id ): int {
			$table = Db::table( 'faqs' );
				$pos   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE group_id = %d', $table, $group_id ) + 1;
				$now   = Transaction::now();
				Db::query( 'INSERT INTO %i (group_id, question, answer, position, state, created_by, created_at, updated_at) VALUES (%d, %s, %s, %d, %d, %d, %s, %s)', $table, $group_id, $question, $answer, $pos, $state, max( 0, $user_id ), $now, $now );
				return Db::insert_id();
			}
		);
	}

	public function update( int $id, ?string $question, ?string $answer, ?int $group_id, ?int $state, Actor $actor, string $lang = '' ): Faq {
		$old = $this->get( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$this->authorize_faq( $old, $actor );
		$q = $old->question;
		$a = $old->answer;
		if ( null !== $question ) {
			$question = self::clean_question( $question );
			if ( '' === $question ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'question' ) );
			}
			if ( Strings::writes_stored( $lang ) ) {
				$q = $question;
			} else {
				Services::strings()->save_translation( TextObject::FAQ, $id, $old->question, $lang, $question, Actor::system(), 'question' );
			}
		}
		if ( null !== $answer ) {
			$answer = self::clean_answer( $answer );
			if ( Strings::writes_stored( $lang ) || '' === $old->answer ) {
				$a = $answer;
			} else {
				Services::strings()->save_translation( TextObject::FAQ, $id, $old->answer, $lang, $answer, Actor::system(), 'answer' );
			}
		}
		$group = null === $group_id ? $old->group_id : max( 0, $group_id );
		if ( $group > 0 && $group !== $old->group_id && null === $this->group( $group ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'group' ) );
		}
		$statev = in_array( $state, array( Faq::PUBLISHED, Faq::DRAFT, Faq::ARCHIVED ), true ) ? (int) $state : $old->state;
		Transaction::run(
			static function () use ( $id, $q, $a, $group, $statev, $old ): void {
			$table = Db::table( 'faqs' );
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $table, $id );
				$position = $old->position;
				if ( $group !== $old->group_id ) {
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE group_id = %d', $table, $group ) + 1;
				}
				Db::query( 'UPDATE %i SET question = %s, answer = %s, group_id = %d, state = %d, position = %d, updated_at = %s WHERE id = %d', $table, $q, $a, $group, $statev, $position, Transaction::now(), $id );
			}
		);
		if ( $q !== $old->question ) {
			Services::strings()->register( TextObject::FAQ, $id, $q, 'question', $old->question );
		}
		if ( $a !== $old->answer ) {
			Services::strings()->register( TextObject::FAQ, $id, $a, 'answer', $old->answer );
		}
		Services::faq_links()->forget();
		return $this->get( $id );
	}

	public function delete( int $id, Actor $actor ): bool {
		$old = $this->get( $id );
		if ( null === $old ) {
			return false;
		}
		$this->authorize_faq( $old, $actor );
		self::delete_rows( array( $id ) );
		Services::faq_links()->forget();
		return true;
	}

	public static function delete_rows( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $ids ): void {
				global $wpdb;
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE kind = %d', Db::table( 'faq_links' ), FaqLinks::KIND_FAQ )->add( SqlPart::and_in( 'ref_id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'faqs' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE object_type = %d', Db::table( 'import_map' ), ImportObject::FAQ->value )->add( SqlPart::and_in( 'object_id', $ids ) ) );
				Services::strings()->delete_objects( TextObject::FAQ, $ids );
			}
		);
	}

	public function reorder_faqs( int $group_id, array $ids, Actor $actor ): void {
		self::authorize_all( $actor );
		self::reorder( 'faqs', 'group_id', max( 0, $group_id ), $ids );
		Services::faq_links()->forget();
	}

	public static function can_edit_all( int $user_id ): bool {
		return $user_id > 0 && Users::can( $user_id, self::CAP_EDIT_ALL );
	}

	public static function can_write( int $user_id ): bool {
		return $user_id > 0 && ( Users::can( $user_id, self::CAP_WRITE ) || self::can_edit_all( $user_id ) );
	}

	public static function can_edit( Faq $faq, int $user_id ): bool {
		return self::can_edit_all( $user_id ) || ( $faq->created_by > 0 && $faq->created_by === $user_id && self::can_write( $user_id ) );
	}

	public static function authorize_all( Actor $actor ): void {
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! self::can_edit_all( $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function authorize_write( Actor $actor ): void {
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! self::can_write( $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private function authorize_faq( Faq $faq, Actor $actor ): void {
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! self::can_edit( $faq, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function clean_question( string $text ): string {
		return mb_substr( trim( sanitize_text_field( $text ) ), 0, self::QUESTION_MAX );
	}

	public static function clean_answer( string $html ): string {
		return mb_substr( trim( wp_kses_post( $html ) ), 0, self::ANSWER_MAX );
	}

	private static function reorder( string $table, string $column, int $parent, array $ids ): void {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		Transaction::run(
			static function () use ( $table, $column, $parent, $ids ): void {
			$have  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE %i = %d ORDER BY position, id FOR UPDATE', Db::table( $table ), $column, $parent ) );
				$order = array_merge( array_values( array_intersect( $ids, $have ) ), array_values( array_diff( $have, $ids ) ) );
				foreach ( $order as $i => $id ) {
					Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( $table ), $i + 1, $id );
				}
			}
		);
	}

	public function forget(): void {
		$this->groups = null;
	}
}
