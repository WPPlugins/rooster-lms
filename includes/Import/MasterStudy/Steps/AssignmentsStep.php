<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Assessment\AssignmentService;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Adopter;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\QuestionMapper;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class AssignmentsStep extends BaseStep {

	public const TYPE = 'stm-assignments';

	public const USER_TYPE = 'stm-user-assignment';

	public const TABLE = 'stm_lms_user_assignments';

	private const META = array( 'assignment_tries', 'passing_grade', 'assignment_time_limit', 'assignment_time_limit_unit', 'assignment_retake_limit_reset', 'assignment_files' );

	private const USER_META = array( 'student_id', 'assignment_id', 'course_id', 'try_num', 'status', 'editor_comment', 'student_attachments', 'instructor_attachments' );

	public function key(): string {
		return 'assignments';
	}

	private function assignments(): array {
		global $wpdb;
		$rows = Db::rows( "SELECT ID, post_status FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit', 'trash') UNION SELECT p.ID, p.post_status FROM %i p JOIN %i m ON m.object_type = %d AND m.object_id = p.ID WHERE m.source_lms = %s AND m.source_type = %s ORDER BY ID", $wpdb->posts, self::TYPE, $wpdb->posts, Db::table( 'import_map' ), ImportObject::POST->value, Schema::SOURCE, 'assignment_post' );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['post_status'];
		}
		$translations = 0;
		if ( array() !== $out && $this->site->has_icl() ) {
			$ids = array_keys( $out );
			foreach ( Db::col( 'SELECT element_id FROM %i WHERE element_type IN (%s, %s) AND source_language_code IS NOT NULL AND element_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::ICL ), 'post_' . self::TYPE, 'post_' . PostTypes::LESSON ), $ids ) ) as $id ) {
				unset( $out[ (int) $id ] );
				++$translations;
			}
		}
		return array(
			'posts'        => $out,
			'translations' => $translations,
		);
	}

	private static function submissions(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( "SELECT ID, post_author, post_status, post_content, post_date_gmt, post_modified_gmt FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit', 'trash') ORDER BY ID", $wpdb->posts, self::USER_TYPE ) as $row ) {
			$out[ (int) $row['ID'] ] = $row;
		}
		return $out;
	}

	public static function wanted_settings(): array {
		$ms  = get_option( Schema::OPT_MS_SETTINGS, array() );
		$ms  = is_array( $ms ) ? $ms : array();
		$out = array();
		$ext = trim( Reader::str( $ms['files_ext'] ?? '' ) );
		if ( '' !== $ext ) {
			$out['assignment_file_types'] = array_values( array_filter( array_map( static fn( string $e ): string => sanitize_key( ltrim( trim( $e ), '.' ) ), explode( ',', $ext ) ) ) );
		}
		foreach ( array(
			'max_file_size'                       => 'assignment_max_file_mb',
			'max_files'                           => 'assignment_max_files',
			'assignments_audio_recording_maxsize' => 'assignment_media_max_mb',
		) as $from => $to ) {
			if ( Reader::int( $ms[ $from ] ?? 0 ) > 0 ) {
				$out[ $to ] = Reader::int( $ms[ $from ] );
			}
		}
		foreach ( array(
			'assignments_allow_audio_recording' => 'assignment_audio',
			'assignments_allow_video_recording' => 'assignment_video',
		) as $from => $to ) {
			if ( array_key_exists( $from, $ms ) ) {
				$out[ $to ] = Reader::flag( $ms[ $from ] );
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$a = $this->assignments();
		$s = self::submissions();
		return new StepCount(
			count( $a['posts'] ) + count( $s ),
			array(
				'assignments'  => count( $a['posts'] ),
				'translations' => $a['translations'],
				'submissions'  => count( $s ),
				'settings'     => count( self::wanted_settings() ),
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$sum = array();
		$this->settings( $c, $sum );
		$a = $this->assignments();
		if ( $a['translations'] > 0 ) {
			$this->finding( $c, 'assignment_translations', ImportObject::ASSIGNMENT, 0, array( 'count' => $a['translations'] ) );
		}
		$units = array();
		foreach ( array_keys( $a['posts'] ) as $post_id ) {
			$units[ $post_id ] = $this->assignment( $c, $post_id, $sum );
		}
		$this->place( $c, array_filter( $units ), $sum );
		foreach ( self::submissions() as $id => $row ) {
			$outcome                          = $this->submission( $c, $id, $row, $units );
			$sum[ 'submissions_' . $outcome ] = ( $sum[ 'submissions_' . $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null;
	}

	private function settings( ImportContext $c, array &$sum ): void {
		$wanted = self::wanted_settings();
		if ( array() === $wanted ) {
			return;
		}
		$check = self::checksum( $wanted );
		$entry = $this->entry( 'q_setting', 'assignments' );
		if ( null !== $entry && $entry->checksum === $check ) {
			return;
		}
		$all  = Settings::all();
		$prev = null !== $entry && is_array( $entry->prev ) ? $entry->prev : array_intersect_key( $all, $wanted );
		Settings::update( $wanted );
		Transaction::run(
			static function () use ( $c, $check, $prev ): void {
				$c->ledger->put( 'q_setting', 'assignments', ImportObject::Q_SETTINGS, 1, $check, LedgerMode::ADOPTED, $prev, $c->run->id );
			}
		);
		$sum['settings'] = count( $wanted );
	}

	private function assignment( ImportContext $c, int $post_id, array &$sum ): int {
		$meta  = Reader::post_meta( array( $post_id ), self::META )[ $post_id ] ?? array();
		$check = self::checksum( $meta );
		$entry = $this->entry( 'assignment', (string) $post_id );
		if ( null !== $entry && $entry->checksum === $check && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ) {
			$sum['assignments_unchanged'] = ( $sum['assignments_unchanged'] ?? 0 ) + 1;
			return $entry->object_id;
		}
		$lang    = $this->site->default_lang();
		$unit_id = (int) Transaction::run(
			function () use ( $c, $post_id, $lang ): int {
				foreach ( Adopter::adopt_posts( array( $post_id ), PostTypes::LESSON, array(), $this->site->has_icl() ) as $id => $values ) {
					$c->ledger->put( 'assignment_post', (string) $id, ImportObject::POST, $id, self::checksum( $values ), LedgerMode::ADOPTED, $values, $c->run->id );
				}
				return Services::courses()->register_group( ObjectType::UNIT, array( $lang => $post_id ), $post_id, $c->actor );
			}
		);
		clean_post_cache( $post_id );
		Services::unit_repo()->forget( array(), array( $post_id ) );
		if ( $unit_id <= 0 ) {
			$this->finding( $c, 'assignment_not_created', ImportObject::POST, $post_id );
			return 0;
		}
		try {
			Services::courses()->set_unit_type( $unit_id, UnitType::ASSIGNMENT, $c->actor );
			$value   = Reader::int( $meta['assignment_time_limit'] ?? 0 );
			$seconds = $value * match ( strtolower( Reader::str( $meta['assignment_time_limit_unit'] ?? '' ) ) ) {
				'hours' => HOUR_IN_SECONDS,
				'days' => DAY_IN_SECONDS,
				'weeks' => WEEK_IN_SECONDS,
				default => MINUTE_IN_SECONDS,
			};
			$tries = Reader::int( $meta['assignment_tries'] ?? 0 );
			$pass  = Reader::str( $meta['passing_grade'] ?? '' );
			Services::assignments()->save_settings( $unit_id, $tries > 0 ? min( 65535, $tries ) : null, $seconds > 0 ? min( 30 * DAY_IN_SECONDS, $seconds ) : null, is_numeric( $pass ) ? max( 0, min( 100, (int) $pass ) ) : null, Reader::flag( $meta['assignment_retake_limit_reset'] ?? false ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'assignment_settings', ImportObject::UNIT, $unit_id, array( 'code' => $e->error->value ) );
		}
		$have = array_map( static fn( $m ): int => (int) $m->attachment_id, Services::materials()->for_unit( $unit_id ) );
		foreach ( self::id_list( $meta['assignment_files'] ?? null ) as $file ) {
			$id = QuestionMapper::attachment( $file );
			if ( $id <= 0 ) {
				$this->finding( $c, 'assignment_file_missing', ImportObject::UNIT, $unit_id, array( 'attachment' => (int) $file ) );
				continue;
			}
			if ( ! in_array( $id, $have, true ) ) {
				Services::materials()->add( $unit_id, $id, '', '', MaterialRelease::BEFORE, $c->actor );
			}
		}
		Transaction::run(
			static function () use ( $c, $post_id, $unit_id, $check ): void {
				$c->ledger->put( 'assignment', (string) $post_id, ImportObject::ASSIGNMENT, $unit_id, $check, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		$key         = null === $entry ? 'assignments_created' : 'assignments_updated';
		$sum[ $key ] = ( $sum[ $key ] ?? 0 ) + 1;
		return $unit_id;
	}

	private function place( ImportContext $c, array $units, array &$sum ): void {
		if ( array() === $units || ! $this->site->has( Schema::MATERIALS ) || ! $this->site->has( Schema::SECTIONS ) ) {
			return;
		}
		$posts   = array_keys( $units );
		$rows    = Db::rows( 'SELECT m.id, m.post_id, m.section_id, s.course_id FROM %i m JOIN %i s ON s.id = m.section_id WHERE m.post_id IN (' . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ') ORDER BY m.id', array_merge( array( Schema::table( Schema::MATERIALS ), Schema::table( Schema::SECTIONS ) ), $posts ) );
		$courses = Site::objects_of( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$touched = array();
		foreach ( $rows as $row ) {
			$course  = $courses[ (int) $row['course_id'] ] ?? 0;
			$section = $this->entry( 'section', (string) (int) $row['section_id'] );
			$unit    = $units[ (int) $row['post_id'] ];
			if ( $course <= 0 || null === $section ) {
				$this->finding( $c, 'assignment_not_placed', ImportObject::POST, (int) $row['post_id'] );
				continue;
			}
			$old   = $this->entry( 'assignment_material', (string) (int) $row['id'] );
			$known = null === $old ? null : ( Services::curriculum_repo()->items( array( $old->object_id ) )[ $old->object_id ] ?? null );
			if ( null !== $known ) {
				continue;
			}
			try {
				$items = Services::curriculum()->add_units( $course, array( $unit ), $section->object_id, $c->actor );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'assignment_not_placed', ImportObject::POST, (int) $row['post_id'], array( 'code' => $e->error->value ) );
				continue;
			}
			$item = (int) ( $items[ $unit ] ?? 0 );
			if ( $item > 0 ) {
				$key = (string) (int) $row['id'];
				Transaction::run(
					static function () use ( $c, $key, $item ): void {
						$c->ledger->put( 'assignment_material', $key, ImportObject::ITEM, $item, '', LedgerMode::COPIED, null, $c->run->id );
					}
				);
				$touched[ $course ] = (int) $row['course_id'];
				$sum['placed']      = ( $sum['placed'] ?? 0 ) + 1;
			}
		}
		foreach ( $touched as $course => $course_post ) {
			$this->layout( $c, $course, $course_post );
		}
	}

	private function layout( ImportContext $c, int $course_id, int $course_post ): void {
		$material = Db::rows( 'SELECT m.post_id, m.section_id FROM %i m JOIN %i s ON s.id = m.section_id WHERE s.course_id = %d ORDER BY s.`order`, s.id, m.`order`, m.id', Schema::table( Schema::MATERIALS ), Schema::table( Schema::SECTIONS ), $course_post );
		$units    = Site::objects_of( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['post_id'], $material ) );
		$rank     = array();
		foreach ( $material as $i => $m ) {
			$unit = $units[ (int) $m['post_id'] ] ?? 0;
			if ( $unit > 0 && ! isset( $rank[ $unit ] ) ) {
				$rank[ $unit ] = $i;
			}
		}
		$order = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course_id ) );
		$rows  = Db::rows( 'SELECT id, unit_id, section_id, position FROM %i WHERE course_id = %d AND state = 1 ORDER BY position, id', Db::table( 'items' ), $course_id );
		$by    = array();
		foreach ( $rows as $row ) {
			$by[ null === $row['section_id'] ? 0 : (int) $row['section_id'] ][] = $row;
		}
		$items = array();
		foreach ( array_merge( array( 0 ), $order ) as $sid ) {
			$list = $by[ $sid ] ?? array();
			usort(
				$list,
				static function ( array $a, array $b ) use ( $rank ): int {
					$ra = $rank[ (int) $a['unit_id'] ] ?? null;
					$rb = $rank[ (int) $b['unit_id'] ] ?? null;
					return array( null === $ra ? 1 : 0, $ra ?? 0, (int) $a['position'], (int) $a['id'] ) <=> array( null === $rb ? 1 : 0, $rb ?? 0, (int) $b['position'], (int) $b['id'] );
				}
			);
			foreach ( $list as $row ) {
				$items[] = array(
					'item_id'    => (int) $row['id'],
					'section_id' => 0 === $sid ? null : $sid,
				);
			}
		}
		try {
			Services::curriculum()->apply_layout( $course_id, new CurriculumLayout( $order, $items ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'assignment_layout_failed', ImportObject::COURSE, $course_id, array( 'code' => $e->error->value ) );
		}
	}

	private function submission( ImportContext $c, int $id, array $row, array $units ): string {
		global $wpdb;
		$meta  = Reader::post_meta( array( $id ), self::USER_META )[ $id ] ?? array();
		$grade = $this->site->has( self::TABLE ) ? Db::value( 'SELECT grade FROM %i WHERE user_assignment_id = %d ORDER BY id DESC LIMIT 1', Schema::table( self::TABLE ), $id ) : null;
		$check = self::checksum( array( $row, $meta, $grade ) );
		$entry = $this->entry( 'submission', (string) $id );
		if ( null !== $entry && $entry->checksum === $check && null !== Services::assignments()->get_row( $entry->object_id ) ) {
			return 'unchanged';
		}
		$user   = Reader::int( $meta['student_id'] ?? 0 );
		$user   = $user > 0 ? $user : (int) $row['post_author'];
		$unit   = $units[ Reader::int( $meta['assignment_id'] ?? 0 ) ] ?? 0;
		$course = Site::objects_of( ObjectType::COURSE, array( Reader::int( $meta['course_id'] ?? 0 ) ) )[ Reader::int( $meta['course_id'] ?? 0 ) ] ?? 0;
		$item   = $unit > 0 && $course > 0 ? (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = 1 ORDER BY id LIMIT 1', Db::table( 'items' ), $course, $unit ) : 0;
		$cycle  = $item > 0 ? (int) Db::value( 'SELECT cycle FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), $user, $course ) : 0;
		if ( $user <= 0 || $item <= 0 || $cycle <= 0 || array() === Reader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'submission_not_mapped', ImportObject::SUBMISSION, $id, array( 'reason' => $item <= 0 ? 'not_placed' : ( $cycle <= 0 ? 'not_enrolled' : 'user' ) ) );
			return 'skipped';
		}
		$status = SubmissionStatus::from_masterstudy( Reader::str( $meta['status'] ?? '' ) );
		if ( null === $status || SubmissionStatus::DRAFT === $status ) {
			$status = match ( (string) $row['post_status'] ) {
				'draft' => SubmissionStatus::DRAFT,
				default => SubmissionStatus::SUBMITTED,
			};
		}
		$files = array();
		$staff = array();
		foreach ( array(
			'student_attachments'    => &$files,
			'instructor_attachments' => &$staff,
		) as $key => &$list ) {
			foreach ( self::id_list( $meta[ $key ] ?? null ) as $file ) {
				$aid = QuestionMapper::attachment( $file );
				if ( $aid > 0 ) {
					$mime   = (string) get_post_mime_type( $aid );
					$list[] = array(
						'id'   => $aid,
						'kind' => str_starts_with( $mime, 'audio/' ) ? AssignmentService::KIND_AUDIO : ( str_starts_with( $mime, 'video/' ) ? AssignmentService::KIND_VIDEO : AssignmentService::KIND_FILE ),
					);
				}
			}
		}
		unset( $list );
		$this->protect_files( $c, $id, array_merge( array_column( $files, 'id' ), array_column( $staff, 'id' ) ) );
		$date   = '0000-00-00 00:00:00' !== (string) $row['post_date_gmt'] ? (string) $row['post_date_gmt'] : gmdate( 'Y-m-d H:i:s' );
		$mod    = '0000-00-00 00:00:00' !== (string) $row['post_modified_gmt'] ? (string) $row['post_modified_gmt'] : $date;
		$values = array(
			'user_id'      => $user,
			'item_id'      => $item,
			'unit_id'      => $unit,
			'course_id'    => $course,
			'cycle'        => $cycle,
			'try_no'       => max( 1, Reader::int( $meta['try_num'] ?? 1 ) ),
			'status'       => $status->value,
			'body'         => wp_kses_post( GreekEntities::decode( (string) $row['post_content'] ) ),
			'files'        => array() === $files ? null : (string) wp_json_encode( $files ),
			'staff_files'  => array() === $staff ? null : (string) wp_json_encode( $staff ),
			'feedback'     => sanitize_textarea_field( GreekEntities::decode( Reader::str( $meta['editor_comment'] ?? '' ) ) ),
			'score'        => is_numeric( $grade ) ? max( 0, min( 100, (float) $grade ) ) : null,
			'started_at'   => $date,
			'submitted_at' => SubmissionStatus::DRAFT === $status ? null : $date,
			'graded_at'    => $status->is_graded() ? $mod : null,
			'updated_at'   => $mod,
		);
		Transaction::run(
			static function () use ( $c, $id, $entry, $values, $check, $status, $user, $course, $item, $date ): int {
				global $wpdb;
				if ( SubmissionStatus::PASSED === $status ) {
					Services::progress()->import_progress( $user, $course, new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( $item => $date ), 0 ), $c->actor );
				}
				$table = Db::table( 'submissions' );
				$sid   = null !== $entry ? $entry->object_id : 0;
				if ( $sid <= 0 ) {
					$sid = (int) Db::value( 'SELECT id FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND try_no = %d FOR UPDATE', $table, $values['user_id'], $values['item_id'], $values['cycle'], $values['try_no'] );
				}
				if ( $sid > 0 ) {
					$wpdb->update( $table, $values, array( 'id' => $sid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the transaction.
				} else {
					$wpdb->insert( $table, $values ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the transaction.
					$sid = (int) $wpdb->insert_id;
				}
				$c->ledger->put( 'submission', (string) $id, ImportObject::SUBMISSION, $sid, $check, LedgerMode::COPIED, null, $c->run->id );
				return $sid;
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private function protect_files( ImportContext $c, int $source, array $ids ): void {
		$public = 0;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
				continue;
			}
			if ( ! \RoosterLMS\Assessment\SubmissionFiles::is_submission_file( $id ) ) {
				++$public;
			}
			if ( 'private' === $post->post_status || null !== $this->entry( 'submission_file', (string) $id ) ) {
				continue;
			}
			$prev = $post->post_status;
			Transaction::run(
				static function () use ( $c, $id, $prev ): void {
					global $wpdb;
					$c->ledger->put( 'submission_file', (string) $id, ImportObject::POST, $id, '', LedgerMode::ADOPTED, array( 'post_status' => $prev ), $c->run->id );
					$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an attachment's status, as ProtectedFiles::make_existing_private() does.
				}
			);
			clean_post_cache( $id );
		}
		if ( $public > 0 ) {
			$this->finding( $c, 'submission_files_public_folder', ImportObject::SUBMISSION, $source, array( 'count' => $public ) );
		}
	}

	private static function id_list( $value ): array {
		if ( is_string( $value ) ) {
			$json  = json_decode( $value, true );
			$value = is_array( $json ) ? $json : explode( ',', $value );
		}
		return array_values( array_filter( is_array( $value ) ? $value : array(), static fn( $v ): bool => is_array( $v ) || ( is_numeric( $v ) && (int) $v > 0 ) ) );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::SUBMISSION,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'submissions' ) ), $ids ) );
						return $ids;
					},
					200
				),
				static function ( array $cur ) use ( $c, $deadline ): ?array {
					do {
						if ( 0 === $c->ledger->forget_type( $c->run->id, 'assignment_material', 1000 ) ) {
							return null;
						}
					} while ( self::in_time( $deadline ) );
					return $cur + array( 'more' => 1 );
				},
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ASSIGNMENT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Db::query( 'DELETE FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'unit_materials' ) ), $ids ) );
						LessonsStep::delete_units( $ids );
						return $ids;
					},
					20
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POST,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						$mine = array_values( array_filter( $entries, static fn( $e ): bool => 'assignment_post' === $e->source_type ) );
						$done = array() === $mine ? array() : CoursesStep::restore_posts( $mine, self::TYPE, PostTypes::LESSON, array() );
						foreach ( $entries as $e ) {
							if ( 'submission_file' === $e->source_type ) {
								$prev = is_array( $e->prev ) ? (string) ( $e->prev['post_status'] ?? 'inherit' ) : 'inherit';
								$wpdb->update( $wpdb->posts, array( 'post_status' => $prev ), array( 'ID' => $e->object_id, 'post_status' => 'private' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see protect_files().
								clean_post_cache( $e->object_id );
								$done[] = $e->object_id;
							}
						}
						return $done;
					},
					100
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::Q_SETTINGS,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						foreach ( $entries as $entry ) {
							if ( 'q_setting' === $entry->source_type && is_array( $entry->prev ) && array() !== $entry->prev ) {
								Settings::update( $entry->prev );
							}
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
			)
		);
	}
}
