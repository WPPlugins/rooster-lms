<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Courses\CoursesTree;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\Home\Icons;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Routing\Router;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LessonRows {

	public const BUILDER_SLUG = 'rooster-lms-course';

	private static ?array $memo = null;

	public static function editor_url( int $unit_id ): string {
		return self::page_url( self::BUILDER_SLUG, array( 'lesson' => $unit_id ) );
	}

	public static function course_url( int $course_id ): string {
		return self::page_url(
			self::BUILDER_SLUG,
			array(
				'course' => $course_id,
				'tab'    => 'curriculum',
			)
		);
	}

	public static function course_open_url( int $course_id, int $home_post, bool $can ): string {
		$url = EditorPreference::url( get_current_user_id(), $can ? (string) self::once( 'block:' . $home_post, static fn(): string => EditorPreference::block_url( $home_post ) ) : '', self::course_url( $course_id ) );
		return '' !== $url ? $url : self::course_url( $course_id );
	}

	public static function type_labels(): array {
		return array(
			'text'       => __( 'Text lesson', 'rooster-lms' ),
			'video'      => __( 'Video lesson', 'rooster-lms' ),
			'audio'      => __( 'Audio lesson', 'rooster-lms' ),
			'pdf'        => __( 'PDF lesson', 'rooster-lms' ),
			'live'       => __( 'Live lesson', 'rooster-lms' ),
			'assignment' => __( 'Assignment', 'rooster-lms' ),
			'package'    => __( 'SCORM package', 'rooster-lms' ),
			'external'   => __( 'External tool', 'rooster-lms' ),
		);
	}

	public static function status_html( string $status ): string {
		return match ( $status ) {
			'publish' => Ui::badge( __( 'Published', 'rooster-lms' ), 'success sm' ),
			'private' => Ui::badge( __( 'Private', 'rooster-lms' ), 'secondary sm' ),
			'pending' => Ui::badge( __( 'Pending review', 'rooster-lms' ), 'warning sm' ),
			'future' => Ui::badge( __( 'Scheduled', 'rooster-lms' ), 'info sm' ),
			'trash' => Ui::badge( __( 'In the trash', 'rooster-lms' ), 'destructive sm' ),
			default => Ui::badge( __( 'Draft', 'rooster-lms' ), 'secondary sm' ),
		};
	}

	public static function rows( array $page, array $categories, bool $trash = false, array $course_categories = array() ): array {
		self::$memo = array();
		try {
			return self::build( $page, $categories, $trash, $course_categories );
		} finally {
			self::$memo = null;
		}
	}

	private static function once( string $key, callable $compute ) {
		if ( null === self::$memo ) {
			return $compute();
		}
		if ( ! array_key_exists( $key, self::$memo ) ) {
			self::$memo[ $key ] = $compute();
		}
		return self::$memo[ $key ];
	}

	private static function can( string $cap, int $post_id ): bool {
		return (bool) self::once( 'can:' . get_current_user_id() . ':' . $cap . ':' . $post_id, static fn(): bool => current_user_can( $cap, $post_id ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- edit_post / delete_post, passed through.
	}

	private static function edit_link( int $post_id ): string {
		return (string) self::once( 'edit:' . $post_id, static fn(): string => (string) get_edit_post_link( $post_id, 'raw' ) );
	}

	private static function page_url( string $slug, array $args ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), (string) self::once( 'admin', static fn(): string => admin_url( AdminModule::PARENT ) ) );
	}

	private static function build( array $page, array $categories, bool $trash, array $course_categories ): array {
		$rows      = array();
		$shown     = array();
		$via_shown = array();
		foreach ( $page['lessons'] as $unit => $lesson ) {
			$cats = CoursesTree::deepest( $lesson['cats'], $categories );
			$via = array() === $cats ? CoursesTree::deepest( $lesson['via'] ?? array(), $course_categories ) : array();
			if ( array() === $cats && array() === $via ) {
				$cats = array( 0 );
			}
			foreach ( $via as $cat ) {
				for ( $c = $cat; $c > 0 && ! isset( $via_shown[ $c ] ) && isset( $course_categories[ $c ] ); $c = $course_categories[ $c ]['parent'] ) {
					$via_shown[ $c ] = true;
				}
				foreach ( self::lesson_rows( 'c' . $cat, $lesson, $page['placements'][ $unit ] ?? array(), $trash ) as $row ) {
					$rows[] = $row;
				}
			}
			foreach ( $cats as $cat ) {
				for ( $c = $cat; $c > 0 && ! isset( $shown[ $c ] ) && isset( $categories[ $c ] ); $c = $categories[ $c ]['parent'] ) {
					$shown[ $c ] = true;
				}
				if ( 0 === $cat ) {
					$shown[0] = true;
				}
				foreach ( self::lesson_rows( 'k' . $cat, $lesson, $page['placements'][ $unit ] ?? array(), $trash ) as $row ) {
					$rows[] = $row;
				}
			}
		}
		$heads = array();
		foreach ( $categories as $id => $category ) {
			if ( isset( $shown[ $id ] ) ) {
				$heads[] = array(
					'id'         => 'k' . $id,
					'parent'     => $category['parent'] > 0 ? 'k' . $category['parent'] : '',
					'kind'       => 'lessoncat',
					'title'      => '' !== $category['title'] ? $category['title'] : __( '(no name)', 'rooster-lms' ),
					'open'       => true,
					'selectable' => false,
					'edit'       => false,
					'search'     => '',
				);
			}
		}
		foreach ( $course_categories as $id => $category ) {
			if ( isset( $via_shown[ $id ] ) ) {
				$heads[] = array(
					'id'         => 'c' . $id,
					'parent'     => $category['parent'] > 0 ? 'c' . $category['parent'] : '',
					'kind'       => 'coursecat',
					/* translators: %s: a course category. */
					'title'      => sprintf( __( '%s (course category)', 'rooster-lms' ), '' !== $category['title'] ? $category['title'] : __( '(no name)', 'rooster-lms' ) ),
					'open'       => true,
					'selectable' => false,
					'edit'       => false,
					'search'     => '',
					'class'      => 'is-course-category',
				);
			}
		}
		if ( isset( $shown[0] ) ) {
			$heads[] = array(
				'id'         => 'k0',
				'kind'       => 'lessoncat',
				'title'      => __( 'No lesson category', 'rooster-lms' ),
				'open'       => true,
				'selectable' => false,
				'edit'       => false,
				'class'      => 'is-uncategorised',
			);
		}
		return array_merge( $heads, $rows );
	}

	public static function lesson_rows( string $parent, array $lesson, array $placements, bool $trash = false ): array {
		$unit     = (int) $lesson['id'];
		$id       = $parent . '-l' . $unit;
		$editable = ! $trash && self::can( 'edit_post', (int) $lesson['home'] );
		$learners = 0;
		$done     = 0;
		foreach ( $placements as $p ) {
			$learners += $p['learners'];
			$done     += $p['completed'];
		}
		$type  = (string) $lesson['type'];
		$label = self::type_labels()[ $type ] ?? $type;
		$rows  = array(
			array(
				'id'      => $id,
				'parent'  => $parent,
				'kind'    => 'lesson',
				'title'   => '' !== (string) $lesson['title'] ? (string) $lesson['title'] : __( '(no title)', 'rooster-lms' ),
				'icon'    => (string) ( $lesson['kind'] ?? ( 'package' === $type ? 'scorm' : $type ) ),
				'href'    => $trash ? '' : ( self::can( 'edit_post', (int) $lesson['post'] ) ? EditorPreference::url( get_current_user_id(), self::edit_link( (int) $lesson['post'] ), self::editor_url( $unit ) ) : self::editor_url( $unit ) ),
				'cells'   => array(
					'courses'   => array( 'html' => self::chips_html( $unit, (string) $lesson['title'], $placements, $editable ) ),
					'type'      => $label,
					'status'    => array( 'html' => \RoosterLMS\Content\ObjectState::ARCHIVED->value === (int) ( $lesson['state'] ?? 0 ) ? Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' ) : self::status_html( (string) $lesson['status'] ) ),
					'languages' => array( 'html' => self::languages_html( $lesson, $editable ) ),
					'learners'  => array( 'html' => self::learners_html( $learners, $done ) ),
					'created'   => Format::date( (string) ( $lesson['created'] ?? '' ) ),
					'updated'   => Format::date( (string) ( $lesson['modified'] ?? '' ) ),
					'editor'    => (string) ( $lesson['editor_name'] ?? '' ),
				),
				'count'   => count( $placements ),
				'edit'    => false,
				'actions' => self::lesson_actions( $lesson, $placements, $editable, $trash ),
				'search'  => implode( ' ', array_map( static fn( array $p ): string => (string) $p['course_title'], $placements ) ) . ' ' . $label,
				'data'    => array(
					'unit'     => (string) $unit,
					'type'     => $type,
					'editable' => $editable ? '1' : '0',
				),
				'facets'  => (array) ( $lesson['facets'] ?? array() ),
				'sort'    => (array) ( $lesson['ranks'] ?? array() ),
				'lang'    => self::title_lang( $lesson ),
			),
		);
		foreach ( $placements as $p ) {
			$rows[] = self::placement_row( $id, $p, $editable );
		}
		if ( ! $trash ) {
			$rows[] = array(
				'id'         => $id . '-parts',
				'parent'     => $id,
				'kind'       => 'parts',
				'title'      => UnitType::LESSON->value === (int) $lesson['unit'] ? __( 'Materials, media and live sessions', 'rooster-lms' ) : __( 'Materials and live sessions', 'rooster-lms' ),
				'lazy'       => true,
				'count'      => 1,
				'selectable' => false,
				'edit'       => false,
				'data'       => array( 'unit' => (string) $unit ),
			);
		}
		return $rows;
	}

	public static function placement_row( string $parent, array $p, bool $editable ): array {
		$can   = $editable && self::can_edit_course( $p );
		$where = sprintf(
			/* translators: 1: position of the lesson in the course, 2: number of items of the course. */
			__( '%1$s of %2$s', 'rooster-lms' ),
			Format::number( (int) $p['index'] ),
			Format::number( (int) $p['total'] )
		);
		$where   = '' !== (string) $p['section_title'] ? $p['section_title'] . ' · ' . $where : $where;
		$facts   = array( $p['required'] ? __( 'Required', 'rooster-lms' ) : __( 'Optional', 'rooster-lms' ) );
		$opens   = CurriculumMetaBox::unlock_text( $p['rules'] );
		$facts[] = sprintf(
			/* translators: %s: when the lesson opens, e.g. "At once" or "3 days after enrolment". */
			__( 'Opens: %s', 'rooster-lms' ),
			$opens
		);
		if ( $p['preview'] ) {
			$facts[] = __( 'Free preview', 'rooster-lms' );
		}
		$title = (string) $p['course_title'];
		if ( ObjectState::ACTIVE !== $p['course_state'] ) {
			$title .= ' ' . ( ObjectState::ARCHIVED === $p['course_state'] ? __( '(archived)', 'rooster-lms' ) : __( '(not published)', 'rooster-lms' ) );
		}
		$open    = self::course_open_url( (int) $p['course'], (int) $p['course_home'], self::can_edit_course( $p ) );
		$actions = array(
			array(
				'id'    => 'open-course',
				'label' => __( 'Open the course', 'rooster-lms' ),
				'href'  => $open,
			),
		);
		if ( $can ) {
			$actions[] = array(
				'id'    => 'move-placement',
				'label' => __( 'Move to another course…', 'rooster-lms' ),
			);
			$actions[] = array(
				'id'    => 'add-live',
				'label' => __( 'Add a live activity here', 'rooster-lms' ),
				'href'  => LivePage::new_url(
					array(
						'placement' => 'activity',
						'course'    => (int) $p['course'],
						'unit'      => (int) $p['unit'],
					)
				),
			);
			$actions[] = array(
				'id'     => 'remove-placement',
				'label'  => __( 'Remove from this course…', 'rooster-lms' ),
				'danger' => true,
			);
		}
		return array(
			'id'         => $parent . '-i' . (int) $p['item'],
			'parent'     => $parent,
			'kind'       => 'placement',
			'title'      => $title,
			'href'       => $open,
			'cells'      => array(
				'courses'  => $where,
				'type'     => implode( ' · ', $facts ),
				'learners' => array( 'html' => self::learners_html( (int) $p['learners'], (int) $p['completed'] ) ),
			),
			'selectable' => false,
			'edit'       => false,
			'actions'    => $actions,
			'data'       => array(
				'unit'     => (string) (int) $p['unit'],
				'item'     => (string) (int) $p['item'],
				'course'   => (string) (int) $p['course'],
				'editable' => $can ? '1' : '0',
			),
		);
	}

	public static function can_edit_course( array $p ): bool {
		return (int) $p['course_home'] > 0 && self::can( 'edit_post', (int) $p['course_home'] );
	}

	public const ADD_TIP_ID = 'rooster-lms-lessons-add-tip';

	public const CHIP_TIP_ID = 'rooster-lms-lessons-chip-tip';

	public static function chip_tip(): string {
		return __( 'Drag to another course to move · drag out of the row or × to remove', 'rooster-lms' );
	}

	public static function add_tip(): string {
		return __( 'Click to choose a course, or drag it onto a course in the panel', 'rooster-lms' );
	}

	public static function chips_html( int $unit, string $title, array $placements, bool $editable ): string {
		$html = '<div class="rooster-lms-lesson-courses" data-rl-chips data-unit="' . esc_attr( (string) $unit ) . '" data-title="' . esc_attr( $title ) . '">';
		if ( array() !== $placements && ( Ui::kit_markup() || class_exists( '\Rooster\Admin\Ui', false ) ) ) {
			$html .= '<ul class="rooster-admin-chips" aria-label="' . esc_attr(
				/* translators: %s: lesson title. */
				sprintf( __( 'Courses of “%s”', 'rooster-lms' ), $title )
			) . '">';
			foreach ( $placements as $p ) {
				$can   = $editable && self::can_edit_course( $p );
				$place = sprintf(
					/* translators: 1: course title, 2: position of the lesson in the course, 3: number of items of the course. */
					__( '%1$s · %2$s of %3$s', 'rooster-lms' ),
					(string) $p['course_title'],
					Format::number( (int) $p['index'] ),
					Format::number( (int) $p['total'] )
				);
				$attrs = array(
					'data-rl-chip'      => '',
					'data-item'         => (string) (int) $p['item'],
					'data-course'       => (string) (int) $p['course'],
					'data-unit'         => (string) $unit,
					'data-course-title' => (string) $p['course_title'],
					'data-learners'     => (string) (int) $p['learners'],
				);
				if ( $can ) {
					$attrs['data-editable'] = '1';
					$attrs['data-ra-tip']   = self::chip_tip();
				}
				$html .= '<li>' . \Rooster\Admin\Ui::badge(
					$place,
					'mono',
					array(
						'chip'         => true,
						'clip'         => 24,
						'href'         => self::course_open_url( (int) $p['course'], (int) $p['course_home'], self::can_edit_course( $p ) ),
						'link_attrs'   => $can ? array( 'aria-describedby' => self::CHIP_TIP_ID ) : array(),
						'class'        => trim( ( $can ? 'is-movable' : '' ) . ( ObjectState::ACTIVE !== $p['course_state'] ? ' is-muted' : '' ) ),
						/* translators: 1: lesson title, 2: course title. */
						'remove'       => $can ? sprintf( __( 'Remove “%1$s” from “%2$s”', 'rooster-lms' ), $title, (string) $p['course_title'] ) : '',
						'remove_attrs' => array( 'data-rl-chip-remove' => '' ),
						'attrs'        => $attrs,
					)
				) . '</li>';
			}
			$html .= '</ul>';
		} elseif ( array() === $placements ) {
			$html .= '<span class="rooster-lms-muted rooster-lms-lesson-courses__none">(' . esc_html__( 'Not in any course', 'rooster-lms' ) . ')</span>';
		} else {
			$html .= '<ul class="rooster-lms-lesson-courses__list" aria-label="' . esc_attr(
				/* translators: %s: lesson title. */
				sprintf( __( 'Courses of “%s”', 'rooster-lms' ), $title )
			) . '">';
			foreach ( $placements as $p ) {
				$can   = $editable && self::can_edit_course( $p );
				$place = sprintf(
					/* translators: 1: course title, 2: position of the lesson in the course, 3: number of items of the course. */
					__( '%1$s · %2$s of %3$s', 'rooster-lms' ),
					(string) $p['course_title'],
					Format::number( (int) $p['index'] ),
					Format::number( (int) $p['total'] )
				);
				$html .= '<li class="rooster-lms-chip' . ( $can ? ' is-movable' : '' ) . ( ObjectState::ACTIVE !== $p['course_state'] ? ' is-muted' : '' ) . '" data-rl-chip data-item="' . esc_attr( (string) (int) $p['item'] ) . '" data-course="' . esc_attr( (string) (int) $p['course'] ) . '" data-unit="' . esc_attr( (string) $unit ) . '" data-course-title="' . esc_attr( (string) $p['course_title'] ) . '" data-learners="' . esc_attr( (string) (int) $p['learners'] ) . '"' . ( $can ? ' data-editable="1" data-rl-tip="' . esc_attr( self::chip_tip() ) . '"' : '' ) . '>';
				$html .= '<a class="rooster-lms-chip__link" href="' . esc_url( self::course_open_url( (int) $p['course'], (int) $p['course_home'], self::can_edit_course( $p ) ) ) . '"' . ( $can ? ' aria-describedby="' . esc_attr( self::CHIP_TIP_ID ) . '"' : '' ) . '>' . esc_html( $place ) . '</a>';
				if ( $can ) {
					$html .= '<button type="button" class="rooster-lms-chip__remove" data-rl-chip-remove aria-label="' . esc_attr(
						/* translators: 1: lesson title, 2: course title. */
						sprintf( __( 'Remove “%1$s” from “%2$s”', 'rooster-lms' ), $title, (string) $p['course_title'] )
					) . '"><span aria-hidden="true">×</span></button>';
				}
				$html .= '</li>';
			}
			$html .= '</ul>';
		}
		if ( $editable ) {
			$tip   = Ui::kit_markup() || class_exists( '\Rooster\Admin\Ui', false ) ? 'data-ra-tip' : 'data-rl-tip';
			$html .= '<button type="button" class="rooster-lms-lesson-courses__add" data-rl-lesson-add data-unit="' . esc_attr( (string) $unit ) . '" aria-haspopup="dialog" aria-expanded="false" aria-describedby="' . esc_attr( self::ADD_TIP_ID ) . '" ' . $tip . '="' . esc_attr( self::add_tip() ) . '" aria-label="' . esc_attr(
				/* translators: %s: lesson title. */
				sprintf( __( 'Add to course: “%s”', 'rooster-lms' ), $title )
			) . '">' . Icons::svg( 'grip-vertical', 14, 'rooster-lms-lesson-courses__grip' ) . '<span class="rooster-lms-lesson-courses__add-text">' . esc_html__( 'Add to course', 'rooster-lms' ) . '</span></button>';
		}
		return $html . '</div>';
	}

	public static function learners_html( int $learners, int $done ): string {
		if ( $learners <= 0 ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'None yet', 'rooster-lms' ) . '</span>';
		}
		/* translators: %s: number of learners. */
		$text = sprintf( _n( '%s learner', '%s learners', $learners, 'rooster-lms' ), Format::number( $learners ) );
		/* translators: %s: number of learners who completed the lesson. */
		$text .= ' · ' . sprintf( _n( '%s has completed it', '%s have completed it', $done, 'rooster-lms' ), Format::number( $done ) );
		return esc_html( $text );
	}

	public static function title_lang( array $lesson ): ?array {
		$shown  = (string) ( $lesson['title_lang'] ?? '' );
		$screen = (string) ( $lesson['screen_lang'] ?? '' );
		if ( '' === $shown || '' === $screen || $shown === $screen ) {
			return null;
		}
		return array(
			'code' => $shown,
			/* translators: %s: language name, e.g. "English". */
			'tip'  => sprintf( __( 'No %s version yet', 'rooster-lms' ), Names::native_name( $screen ) ),
		);
	}

	public static function languages_html( array $lesson, bool $editable = false ): string {
		$langs = Names::languages();
		if ( count( $langs ) < 2 ) {
			return '';
		}
		$out = '';
		foreach ( $langs as $lang ) {
			$post = $lesson['posts'][ Language::normalize( $lang ) ] ?? null;
			$name = Names::native_name( $lang );
			$code = strtoupper( Language::primary( $lang ) );
			if ( null !== $post && 'trash' !== $post['status'] ) {
				$url = self::can( 'edit_post', (int) $post['id'] ) ? self::edit_link( (int) $post['id'] ) : '';
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'The %s version', 'rooster-lms' ), $name );
				$out  .= '' !== $url
					? '<a class="rooster-lms-lang-chip" href="' . esc_url( $url ) . '" title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( $code ) . '</a> '
					: '<span class="rooster-lms-lang-chip" title="' . esc_attr( $label ) . '">' . esc_html( $code ) . '</span> ';
			} elseif ( $editable && null === $post && (int) $lesson['post'] > 0 && TranslationLinks::can_create( PostTypes::LESSON ) ) {
				$out .= TranslationLinks::chip( (int) $lesson['post'], $lang, 'rooster-lms-lang-chip' ) . ' ';
			} else {
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'No %s version yet', 'rooster-lms' ), $name );
				$out  .= '<span class="rooster-lms-lang-chip is-missing" title="' . esc_attr( $label ) . '"><span aria-hidden="true">' . esc_html( $code ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span></span> ';
			}
		}
		return trim( $out );
	}

	private static function lesson_actions( array $lesson, array $placements, bool $editable, bool $trash ): array {
		if ( $trash ) {
			return self::can( 'delete_post', (int) $lesson['home'] ) ? array(
				array(
					'id'    => 'restore',
					'label' => __( 'Restore', 'rooster-lms' ),
				),
			) : array();
		}
		if ( ! $editable ) {
			return array(
				array(
					'id'    => 'designer',
					'label' => __( 'Edit with Designer', 'rooster-lms' ),
					'href'  => self::editor_url( (int) $lesson['id'] ),
				),
			);
		}
		$out = EditorPreference::actions( get_current_user_id(), self::edit_link( (int) $lesson['post'] ), self::editor_url( (int) $lesson['id'] ) );
		$course_post = 1 === count( $placements ) ? (int) ( $placements[0]['course_post'] ?? 0 ) : 0;
		$view        = self::view_action( (int) $lesson['post'], (string) $lesson['status'], $course_post );
		if ( null !== $view ) {
			$out[] = $view;
		}
		$out[] = array(
			'id'    => 'add-course',
			'label' => __( 'Add to a course…', 'rooster-lms' ),
		);
		if ( array() !== $placements ) {
			$out[] = array(
				'id'    => 'move-course',
				'label' => __( 'Move to another course…', 'rooster-lms' ),
			);
			$out[] = array(
				'id'    => 'remove-course',
				'label' => __( 'Remove from a course…', 'rooster-lms' ),
			);
		}
		$out[] = array(
			'id'    => 'add-material',
			'label' => __( 'Add a material…', 'rooster-lms' ),
		);
		if ( UnitType::LESSON->value === (int) $lesson['unit'] ) {
			$out[] = array(
				'id'    => 'add-media',
				'label' => __( 'Add a video, audio or PDF…', 'rooster-lms' ),
			);
		}
		if ( array() !== $placements ) {
			$first = $placements[0];
			$out[] = 1 === count( $placements )
				? array(
					'id'    => 'add-live',
					'label' => __( 'Add a live activity…', 'rooster-lms' ),
					'href'  => LivePage::new_url(
						array(
							'placement' => 'activity',
							'course'    => (int) $first['course'],
							'unit'      => (int) $lesson['id'],
						)
					),
				)
				: array(
					'id'    => 'add-live',
					'label' => __( 'Add a live activity…', 'rooster-lms' ),
				);
		}
		if ( LessonDuplicator::can_copy( (int) $lesson['unit'] ) ) {
			$out[] = array(
				'id'    => 'duplicate',
				'label' => __( 'Duplicate', 'rooster-lms' ),
			);
		}
		$out[] = \RoosterLMS\Content\ObjectState::ARCHIVED->value === (int) ( $lesson['state'] ?? 0 )
			? array(
				'id'    => 'unarchive',
				'label' => __( 'Unarchive', 'rooster-lms' ),
			)
			: array(
				'id'    => 'archive',
				'label' => __( 'Archive', 'rooster-lms' ),
			);
		if ( self::can( 'delete_post', (int) $lesson['home'] ) ) {
			$out[] = array(
				'id'     => 'trash',
				'label'  => __( 'Move to the trash', 'rooster-lms' ),
				'danger' => true,
			);
		}
		return $out;
	}

	public static function view_action( int $post_id, string $status, int $course_post = 0 ): ?array {
		$url = 'publish' === $status && $course_post > 0 ? Urls::build( $course_post, $post_id ) : '';
		if ( '' === $url ) {
			$url = (string) Router::plain_links( static fn(): string => 'publish' === $status ? (string) get_permalink( $post_id ) : (string) get_preview_post_link( $post_id ) );
		}
		if ( '' === $url ) {
			return null;
		}
		return array(
			'id'    => 'view',
			'label' => 'publish' === $status ? __( 'View', 'rooster-lms' ) : __( 'Preview', 'rooster-lms' ),
			'href'  => $url,
		);
	}

	public static function parts( int $unit_id, bool $editable ): array {
		$rows      = array();
		$materials = Services::materials()->for_unit( $unit_id );
		$titles    = Services::materials()->titles( $materials );
		foreach ( $materials as $m ) {
			$actions = array();
			if ( $editable ) {
				$actions[] = array(
					'id'     => 'remove-material',
					'label'  => __( 'Remove the material', 'rooster-lms' ),
					'danger' => true,
				);
			}
			$rows[] = array(
				'id'         => 'm' . $m->id,
				'kind'       => 'material',
				'title'      => (string) ( $titles[ $m->id ] ?? $m->title ),
				'cells'      => array(
					'courses' => $m->attachment_id > 0 ? __( 'File', 'rooster-lms' ) : __( 'Link', 'rooster-lms' ),
					'type'    => __( 'Material', 'rooster-lms' ),
				),
				'selectable' => false,
				'edit'       => false,
				'actions'    => $actions,
				'data'       => array(
					'unit'     => (string) $unit_id,
					'material' => (string) $m->id,
				),
			);
		}
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $unit_id, MediaRole::PRIMARY );
		if ( null !== $media ) {
			$kinds   = array(
				'video' => __( 'Video', 'rooster-lms' ),
				'audio' => __( 'Audio', 'rooster-lms' ),
				'pdf'   => __( 'PDF', 'rooster-lms' ),
			);
			$name    = $media->attachment_id > 0 ? (string) get_the_title( $media->attachment_id ) : (string) wp_parse_url( $media->url, PHP_URL_HOST );
			$actions = array();
			if ( $editable ) {
				$actions[] = array(
					'id'    => 'add-media',
					'label' => __( 'Replace…', 'rooster-lms' ),
				);
				$actions[] = array(
					'id'     => 'remove-media',
					'label'  => __( 'Remove the media', 'rooster-lms' ),
					'danger' => true,
				);
			}
			$rows[] = array(
				'id'         => 'media' . $media->id,
				'kind'       => 'media',
				'title'      => '' !== $name ? $name : ( $kinds[ $media->kind->slug() ] ?? '' ),
				'cells'      => array(
					'courses' => ucfirst( $media->source->slug() ),
					'type'    => $kinds[ $media->kind->slug() ] ?? '',
				),
				'selectable' => false,
				'edit'       => false,
				'actions'    => $actions,
				'data'       => array( 'unit' => (string) $unit_id ),
			);
		}
		$sessions = array_values( array_filter( Services::live_session_repo()->for_unit( $unit_id ), static fn( $s ): bool => SessionState::TRASHED !== $s->state ) );
		if ( array() !== $sessions ) {
			$names = Services::live_session_repo()->titles( $sessions );
			foreach ( $sessions as $s ) {
				$rows[] = array(
					'id'         => 'live' . $s->id,
					'kind'       => 'live',
					'title'      => (string) ( $names[ $s->id ] ?? '' ),
					'href'       => Services::live_visibility()->can_edit( $s, get_current_user_id() ) ? LivePage::edit_url( $s->id ) : '',
					'cells'      => array(
						'courses' => null !== $s->starts_at ? Format::date( $s->starts_at ) : '',
						'type'    => __( 'Live session', 'rooster-lms' ),
						'status'  => SessionState::CANCELLED === $s->state ? __( 'Cancelled', 'rooster-lms' ) : '',
					),
					'selectable' => false,
					'edit'       => false,
				);
			}
		}
		if ( array() === $rows ) {
			$rows[] = array(
				'id'         => 'none' . $unit_id,
				'kind'       => 'none',
				'title'      => __( 'No materials, media or live sessions yet. Add them from the lesson’s ⋯ menu.', 'rooster-lms' ),
				'selectable' => false,
				'edit'       => false,
				'class'      => 'is-empty-line',
			);
		}
		return $rows;
	}
}
