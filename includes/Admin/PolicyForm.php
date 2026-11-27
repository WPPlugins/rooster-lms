<?php

namespace RoosterLMS\Admin;

use RoosterLMS\I18n\Format;
use RoosterLMS\Assessment\AssessmentWindow;
use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\Disclosure;
use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyResolver;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Assessment\SealedProgress;
use RoosterLMS\Assessment\WindowAnchor;
use RoosterLMS\Assessment\WindowKind;
use RoosterLMS\Content\Item;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Org;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PolicyForm {

	public const GROUPS = array(
		'window'  => array( 'window' ),
		'results' => array( 'disclosure', 'review', 'sealed_progress' ),
		'timing'  => array( 'timed', 'question_time_sec', 'time_factor', 'allow_back' ),
		'retakes' => array( 'max_attempts', 'retake_after_pass' ),
	);

	public const PLACEMENT_FIELDS = array( 'window', 'disclosure', 'review', 'sealed_progress', 'timed', 'question_time_sec', 'time_factor', 'allow_back', 'max_attempts', 'retake_after_pass' );

	public const REASONS = array(
		'bad_value'                   => 'policy_bad_value',
		'not_org_field'               => 'policy_bad_value',
		'window_order'                => 'policy_window_order',
		'disclosure_needs_sequential' => 'policy_needs_sequential',
		'not_level_field'             => 'policy_bad_value',
	);

	public static function group_labels(): array {
		return array(
			'window'  => __( 'Exam window', 'rooster-lms' ),
			'results' => __( 'Results', 'rooster-lms' ),
			'timing'  => __( 'Timing', 'rooster-lms' ),
			'retakes' => __( 'Retakes', 'rooster-lms' ),
		);
	}

	public static function field_labels(): array {
		return array(
			'delivery'          => __( 'Delivery', 'rooster-lms' ),
			'allow_back'        => __( 'Going back', 'rooster-lms' ),
			'timed'             => __( 'Time limits', 'rooster-lms' ),
			'question_time_sec' => __( 'Default time per question', 'rooster-lms' ),
			'time_factor'       => __( 'Time for everyone', 'rooster-lms' ),
			'disclosure'        => __( 'When learners see results', 'rooster-lms' ),
			'review'            => __( 'What learners see', 'rooster-lms' ),
			'max_attempts'      => __( 'Attempts', 'rooster-lms' ),
			'retake_after_pass' => __( 'Retake after passing', 'rooster-lms' ),
			'window'            => __( 'Exam window', 'rooster-lms' ),
			'sealed_progress'   => __( 'While results are not published', 'rooster-lms' ),
		);
	}

	public static function factor_labels(): array {
		$out = array();
		foreach ( Services::accommodations()->factors() as $factor ) {
			$out[ $factor ] = self::factor_text( $factor );
		}
		return $out;
	}

	public static function factor_text( int $factor ): string {
		return match ( $factor ) {
			0 => __( 'No time limit', 'rooster-lms' ),
			100 => __( 'Normal time', 'rooster-lms' ),
			125 => __( 'Extra time: +25 %', 'rooster-lms' ),
			150 => __( 'Extra time: +50 %', 'rooster-lms' ),
			200 => __( 'Double time', 'rooster-lms' ),
			300 => __( 'Triple time', 'rooster-lms' ),
			/* translators: %s: percentage of the normal time, e.g. 175. */
			default => sprintf( __( '%s %% of the time', 'rooster-lms' ), number_format_i18n( $factor ) ),
		};
	}

	public static function sealed_labels(): array {
		return array(
			SealedProgress::CONTINUE->slug()  => __( 'Learners continue with the next lesson at once', 'rooster-lms' ),
			SealedProgress::WAIT->slug()      => __( 'The next lesson opens when results are published', 'rooster-lms' ),
			SealedProgress::IF_PASSED->slug() => __( 'Learners continue only if they passed (the score and the answers stay hidden)', 'rooster-lms' ),
		);
	}

	public static function anchor_labels(): array {
		return array(
			WindowAnchor::CHAPTER_AVAILABLE->slug() => __( 'the chapter became available to the learner', 'rooster-lms' ),
			WindowAnchor::ITEM_AVAILABLE->slug()    => __( 'the quiz became available to the learner', 'rooster-lms' ),
			WindowAnchor::ENROLMENT->slug()         => __( 'the learner enrolled', 'rooster-lms' ),
			WindowAnchor::COHORT_START->slug()      => __( 'the cohort started', 'rooster-lms' ),
		);
	}

	public static function value_text( string $field, $value, ?\DateTimeZone $tz = null ): string {
		if ( null === $value ) {
			return '—';
		}
		switch ( $field ) {
			case 'delivery':
				return $value instanceof Delivery ? $value->label() : '—';
			case 'allow_back':
				return $value ? __( 'Learners may go back and change answers', 'rooster-lms' ) : __( 'Forward only', 'rooster-lms' );
			case 'timed':
				return $value ? __( 'Question time limits apply', 'rooster-lms' ) : __( 'Switched off: no time limits', 'rooster-lms' );
			case 'question_time_sec':
				/* translators: %s: number of seconds. */
				return sprintf( _n( '%s second', '%s seconds', (int) $value, 'rooster-lms' ), number_format_i18n( (int) $value ) );
			case 'time_factor':
				return self::factor_text( (int) $value );
			case 'disclosure':
				return $value instanceof Disclosure ? $value->label() : '—';
			case 'review':
				return $value instanceof ReviewMode ? ( QuizMetaBox::review_labels()[ $value->value ] ?? '—' ) : '—';
			case 'max_attempts':
				return 0 === (int) $value ? __( 'Unlimited', 'rooster-lms' ) : number_format_i18n( (int) $value );
			case 'retake_after_pass':
				return $value ? __( 'Allowed', 'rooster-lms' ) : __( 'Not allowed', 'rooster-lms' );
			case 'sealed_progress':
				return $value instanceof SealedProgress ? ( self::sealed_labels()[ $value->slug() ] ?? '—' ) : '—';
			case 'window':
				return $value instanceof AssessmentWindow ? self::window_text( $value, $tz ) : '—';
		}
		return '—';
	}

	public static function window_text( AssessmentWindow $w, ?\DateTimeZone $tz = null ): string {
		if ( WindowKind::DATES === $w->kind ) {
			$from = null === $w->opens_at ? '…' : self::local_text( $w->opens_at, $tz );
			$to   = null === $w->closes_at ? '…' : self::local_text( $w->closes_at, $tz );
			/* translators: 1: opening date and time, 2: closing date and time. */
			return sprintf( __( 'From %1$s to %2$s', 'rooster-lms' ), $from, $to );
		}
		if ( WindowKind::RELATIVE === $w->kind && null !== $w->anchor ) {
			return sprintf(
				/* translators: 1: days, 2: days, 3: what the days count from (e.g. "the learner enrolled"). */
				__( 'From day %1$s to day %2$s after %3$s', 'rooster-lms' ),
				number_format_i18n( (int) $w->open_days ),
				number_format_i18n( (int) $w->close_days ),
				self::anchor_labels()[ $w->anchor->slug() ] ?? ''
			);
		}
		return __( 'No exam window', 'rooster-lms' );
	}

	public static function local_text( string $utc, ?\DateTimeZone $tz = null ): string {
		$time = strtotime( $utc . ' UTC' );
		if ( false === $time ) {
			return '—';
		}
		$text = wp_date( Format::datetime_format(), $time, $tz ?? wp_timezone() );
		return is_string( $text ) ? $text : '—';
	}

	public static function to_utc( string $local, \DateTimeZone $tz ): ?string {
		$local = trim( $local );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $local, $m )
			|| ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ( $m[6] ?? 0 ) > 59 ) {
			return null;
		}
		$seconds = isset( $m[6] ) && '' !== $m[6] ? $m[6] : '00';
		$time    = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . $seconds, $tz );
		return false === $time ? null : $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function to_local( ?string $utc, \DateTimeZone $tz ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		return false === $time ? '' : $time->setTimezone( $tz )->format( 'Y-m-d\TH:i' );
	}

	public static function org_zone( ?Org $org ): \DateTimeZone {
		if ( null !== $org && '' !== $org->timezone ) {
			try {
				return new \DateTimeZone( $org->timezone );
			} catch ( \Exception $e ) {
				return wp_timezone();
			}
		}
		return wp_timezone();
	}

	public static function base( ?Item $item, int $org_id, int $cohort_id, PolicyLevel $level ): array {
		$values  = PolicyResolver::built_in();
		$sources = array_fill_keys( array_merge( PolicyValues::FIELDS, array_keys( PolicyValues::extra_fields() ) ), PolicyLevel::BUILT_IN );
		$apply   = static function ( PolicyValues $v, PolicyLevel $at ) use ( &$values, &$sources ): void {
			$v = $v->at_level( $at );
			foreach ( $v->set_fields() as $field ) {
				$sources[ $field ] = $at;
			}
			$values = $v->over( $values );
		};
		$locked  = array();
		if ( null !== $item ) {
			$apply( Services::quizzes()->settings( $item->unit_id )->quiz_level(), PolicyLevel::QUIZ );
		}
		$rows = null === $item && $level->value <= PolicyLevel::ORG_ALL->value ? array() : Services::policy_repo()->rows( null === $item ? 0 : $item->id, $org_id, $cohort_id );
		if ( null !== $item && isset( $rows[ PolicyLevel::PLACEMENT->value ] ) ) {
			$locked = array_merge( PolicyValues::locked_fields( $rows[ PolicyLevel::PLACEMENT->value ]['locks'] ), array_values( array_intersect( $rows[ PolicyLevel::PLACEMENT->value ]['values']->extra_locks, array_keys( PolicyValues::extra_fields() ) ) ) );
			if ( $level->value > PolicyLevel::PLACEMENT->value ) {
				$apply( $rows[ PolicyLevel::PLACEMENT->value ]['values'], PolicyLevel::PLACEMENT );
			}
		}
		$allowed = array_values( array_diff( array_merge( PolicyValues::ORG_FIELDS, array_keys( PolicyValues::extra_fields() ) ), $locked ) );
		foreach ( array( PolicyLevel::ORG_ALL, PolicyLevel::ORG, PolicyLevel::COHORT_ALL, PolicyLevel::COHORT ) as $at ) {
			if ( $at->value < $level->value && isset( $rows[ $at->value ] ) ) {
				$apply( $rows[ $at->value ]['values']->only( $allowed ), $at );
			}
		}
		return array(
			'values'   => $values,
			'sources'  => $sources,
			'locks'    => $locked,
			'adaptive' => null !== $item && array() !== Services::banks()->adaptive( $item->unit_id ),
		);
	}

	public static function own( int $item_id, int $org_id, int $cohort_id ): array {
		$level = PolicyLevel::of_row( $item_id, $org_id, $cohort_id );
		$row   = null === $level ? null : ( Services::policy_repo()->rows( $item_id, $org_id, $cohort_id )[ $level->value ] ?? null );
		return array(
			'values' => null === $row ? new PolicyValues() : $row['values'],
			'locks'  => null === $row ? 0 : (int) $row['locks'],
		);
	}

	public static function fields_html( string $name, string $id, array $fields, PolicyValues $own, array $base, \DateTimeZone $tz, ?int $locks = null, bool $quiz_base = true, ?PolicyLevel $level = null ): string {
		$labels = self::field_labels();
		$groups = self::group_labels();
		$locked = null === $locks ? $base['locks'] : array();
		$html   = '<input type="hidden" name="' . esc_attr( $name . '[present]' ) . '" value="1" />';
		foreach ( self::GROUPS as $group => $members ) {
			$members = array_values( array_intersect( $members, $fields ) );
			if ( array() === $members ) {
				continue;
			}
			$rows = '';
			foreach ( $members as $field ) {
				$fid   = $id . '-' . str_replace( '_', '-', $field );
				$label = $labels[ $field ] ?? $field;
				$attrs = array( 'data-field' => $field );
				if ( in_array( $field, $locked, true ) ) {
					$rows .= self::row( $label, '', self::locked_html( self::value_text( $field, $base['values']->{$field}, $tz ) ), '', $attrs, $fid );
					continue;
				}
				list( $control, $help ) = self::control( $name, $fid, $field, $own, self::inherited_text( $field, $base, $tz, $quiz_base ), $tz );
				if ( null !== $locks && in_array( $field, PolicyValues::ORG_FIELDS, true ) ) {
					$on       = 0 !== ( $locks & PolicyValues::lock_bit( $field ) );
					$control .= self::lock_html( $name, $field, $on );
				}
				if ( 'allow_back' === $field && ! empty( $base['adaptive'] ) ) {
					$help .= ( '' !== $help ? ' ' : '' ) . '<span class="rooster-lms-policy-note" data-note="adaptive">' . esc_html( self::adaptive_text() ) . '</span>';
				}
				$rows .= self::row( $label, $fid, $control, $help, $attrs );
			}
			$html .= self::group( $groups[ $group ], self::group_descriptions()[ $group ] ?? '', $rows, $group, $id . '-group-' . $group );
		}
		if ( null !== $level ) {
			$html .= self::extras_html( $name, $id, $level, $own, $base, null !== $locks, $quiz_base );
		}
		return $html;
	}

	public static function adaptive_note(): string {
		return '<p class="description rooster-lms-policy-note" data-note="adaptive">' . esc_html( self::adaptive_text() ) . '</p>';
	}

	private static function adaptive_text(): string {
		return __( 'Learners cannot go back in this quiz: it chooses its questions as the learner answers (a question bank draw set to choose as the learner answers), so going back stays off whatever is set here.', 'rooster-lms' );
	}

	private static function row( string $label, string $fid, string $control, string $help, array $attrs, string $gid = '' ): string {
		$kit = Ui::kit_field(
			$label,
			$control,
			array(
				'for'       => $fid,
				'id'        => $gid,
				'help_html' => $help,
				'attrs'     => $attrs,
			)
		);
		if ( null !== $kit ) {
			return $kit;
		}
		if ( '' !== $help && '' !== $fid && class_exists( '\Rooster\Admin\Ui' ) ) {
			$control = \Rooster\Admin\Ui::describe( $control, $fid, array( $fid . '-help' ) );
		}
		$row        = '<div class="rooster-lms-fieldrow"';
		$label_html = '<label for="' . esc_attr( $fid ) . '">' . esc_html( $label ) . '</label>';
		if ( '' === $fid ) {
			$row       .= ' role="group" aria-labelledby="' . esc_attr( $gid . '-label' ) . '"';
			$label_html = '<span id="' . esc_attr( $gid . '-label' ) . '">' . esc_html( $label ) . '</span>';
		}
		foreach ( $attrs as $key => $value ) {
			$row .= ' ' . $key . '="' . esc_attr( $value ) . '"';
		}
		return $row . '><div class="rooster-lms-fieldrow__label">' . $label_html . '</div>'
			. '<div class="rooster-lms-fieldrow__control">' . $control . ( '' !== $help ? '<p class="rooster-lms-field__help" id="' . esc_attr( $fid . '-help' ) . '">' . $help . '</p>' : '' ) . '</div></div>';
	}

	private static function group( string $legend, string $description, string $rows, string $group, string $dom_id ): string {
		if ( Ui::kit_markup() && function_exists( 'rooster_admin_card' ) ) {
			return rooster_admin_card(
				'',
				$legend,
				Ui::kit_fields( $rows ),
				array(
					'dom_id'      => $dom_id,
					'level'       => 3,
					'class'       => 'is-sub rooster-lms-policy-group',
					'pin'         => false,
					'description' => $description,
					'attrs'       => array( 'data-group' => $group ),
				)
			);
		}
		return '<fieldset class="rooster-lms-policy-group" data-group="' . esc_attr( $group ) . '"><legend>' . esc_html( $legend ) . '</legend>'
			. ( '' !== $description ? '<p class="description">' . esc_html( $description ) . '</p>' : '' ) . $rows . '</fieldset>';
	}

	private static function group_descriptions(): array {
		return array(
			'window'  => __( 'When learners may take the quiz: any time, between two dates, or within some days after a start.', 'rooster-lms' ),
			'results' => __( 'When learners see their results and answers, and what happens to their progress while results wait.', 'rooster-lms' ),
			'timing'  => __( 'Whether the quiz is timed, the time per question, extra time for everyone, and whether learners may go back.', 'rooster-lms' ),
			'retakes' => __( 'How many attempts learners have, and whether they may take the quiz again once they pass.', 'rooster-lms' ),
		);
	}

	private static function locked_html( string $value ): string {
		$icon = Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( 'lock', 14 ) : '<span class="dashicons dashicons-lock" aria-hidden="true"></span>';
		/* translators: %s: the value the site set. */
		return '<span class="rooster-lms-policy-locked" data-locked="1">' . $icon . ' ' . esc_html( sprintf( __( 'Locked by the site: %s', 'rooster-lms' ), $value ) ) . '</span>';
	}

	private static function lock_html( string $name, string $field, bool $on ): string {
		return ' ' . \RoosterLMS\UI\Ui::check(
			'<input type="checkbox" name="' . esc_attr( $name . '[lock][]' ) . '" value="' . esc_attr( $field ) . '"' . checked( $on, true, false ) . ' />',
			esc_html__( 'Lock for organisations', 'rooster-lms' ),
			array(
				'class'  => 'rooster-lms-policy-lock',
				'markup' => 'lms',
			)
		);
	}

	private static function select_attr(): string {
		$class = Ui::select_class( '' );
		return '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '';
	}

	public static function extras_html( string $name, string $id, PolicyLevel $level, PolicyValues $own, array $base, bool $lockable, bool $quiz_base = true ): string {
		$fields = PolicyValues::extra_fields();
		$groups = array();
		foreach ( PolicyValues::extras_at( $level ) as $key ) {
			if ( ! $fields[ $key ]['hidden'] ) {
				$groups[ '' !== $fields[ $key ]['group'] ? $fields[ $key ]['group'] : __( 'More settings', 'rooster-lms' ) ][] = $key;
			}
		}
		$org    = self::org_extras();
		$locked = $lockable ? array() : (array) ( $base['locks'] ?? array() );
		$html   = '';
		foreach ( $groups as $legend => $keys ) {
			$rows = '';
			foreach ( $keys as $key ) {
				$field = $fields[ $key ];
				$fid   = $id . '-x-' . str_replace( '_', '-', $key );
				$attrs = array(
					'data-field' => $key,
					'data-extra' => '1',
				);
				if ( in_array( $key, $locked, true ) ) {
					$rows .= self::row( $field['label'], '', self::locked_html( self::extra_text( $field, $base['values']->extra( $key ) ) ), '', $attrs, $fid );
					continue;
				}
				$source    = $base['sources'][ $key ] ?? PolicyLevel::BUILT_IN;
				$inherited = $quiz_base
					? sprintf(
						/* translators: 1: the inherited value, 2: where it is set (Default, Quiz, Site, Organisation, Cohort). */
						__( 'Inherit: %1$s (%2$s)', 'rooster-lms' ),
						self::extra_text( $field, $base['values']->extra( $key ) ),
						$source instanceof PolicyLevel ? $source->label() : ''
					)
					: __( 'Inherit: each quiz keeps its own setting', 'rooster-lms' );
				list( $control, $help ) = self::extra_control( $name . '[' . $key . ']', $fid, $field, $own->extra( $key ), $inherited );
				if ( $lockable && in_array( $key, $org, true ) ) {
					$control .= self::lock_html( $name, $key, in_array( $key, $own->extra_locks, true ) );
				}
				$rows .= self::row( $field['label'], $fid, $control, $help, $attrs );
			}
			$html .= self::group( (string) $legend, __( 'More rules from an add-on: each inherits the value set above it unless you change it here.', 'rooster-lms' ), $rows, 'extra', $id . '-group-x-' . sanitize_title( (string) $legend ) );
		}
		return $html;
	}

	public static function org_extras(): array {
		return array_values( array_unique( array_merge( PolicyValues::extras_at( PolicyLevel::ORG_ALL ), PolicyValues::extras_at( PolicyLevel::ORG ), PolicyValues::extras_at( PolicyLevel::COHORT_ALL ), PolicyValues::extras_at( PolicyLevel::COHORT ) ) ) );
	}

	private static function extra_control( string $fname, string $fid, array $field, $value, string $inherited ): array {
		$help = '' !== $field['help'] ? esc_html( $field['help'] ) : '';
		if ( 'int' === $field['type'] || 'float' === $field['type'] ) {
			return array(
				sprintf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s"%4$s%5$s step="%6$s" class="%7$s" />',
					esc_attr( $fid ),
					esc_attr( $fname ),
					esc_attr( null === $value ? '' : (string) $value ),
					null === $field['min'] ? '' : ' min="' . esc_attr( (string) $field['min'] ) . '"',
					null === $field['max'] ? '' : ' max="' . esc_attr( (string) $field['max'] ) . '"',
					'int' === $field['type'] ? '1' : 'any',
					esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) )
				),
				esc_html( $inherited . ' ' . __( 'Empty: inherit.', 'rooster-lms' ) ) . ( '' !== $help ? ' ' . $help : '' ),
			);
		}
		if ( 'set' === $field['type'] ) {
			$chosen = is_array( $value ) ? $value : array();
			$html   = '<select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $fname . '[mode]' ) . '"' . self::select_attr() . '><option value=""' . selected( null === $value, true, false ) . '>' . esc_html( $inherited ) . '</option><option value="set"' . selected( null !== $value, true, false ) . '>' . esc_html__( 'Only the ones ticked:', 'rooster-lms' ) . '</option></select>';
			foreach ( $field['values'] as $option ) {
				$html .= ' ' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="' . esc_attr( $fname . '[values][]' ) . '" value="' . esc_attr( $option ) . '"' . checked( in_array( $option, $chosen, true ), true, false ) . ' />', esc_html( $field['labels'][ $option ] ?? $option ), array( 'markup' => 'lms' ) );
			}
			return array( $html, $help );
		}
		$options = array();
		if ( 'bool' === $field['type'] ) {
			$options = array(
				'1' => __( 'Yes', 'rooster-lms' ),
				'0' => __( 'No', 'rooster-lms' ),
			);
		} else {
			foreach ( $field['values'] as $option ) {
				$options[ $option ] = $field['labels'][ $option ] ?? $option;
			}
		}
		$current = null === $value ? '' : ( is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value );
		$html    = '<select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $fname ) . '"' . self::select_attr() . '><option value=""' . selected( '', $current, false ) . '>' . esc_html( $inherited ) . '</option>';
		foreach ( $options as $option => $label ) {
			$html .= '<option value="' . esc_attr( (string) $option ) . '"' . selected( (string) $option, $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return array( $html . '</select>', $help );
	}

	public static function extra_text( array $field, $value ): string {
		if ( null === $value ) {
			return '—';
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' );
		}
		if ( is_array( $value ) ) {
			return array() === $value ? __( 'None', 'rooster-lms' ) : implode( ', ', array_map( static fn( $v ): string => (string) ( $field['labels'][ (string) $v ] ?? $v ), $value ) );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return number_format_i18n( $value, is_float( $value ) && floor( $value ) !== $value ? 2 : 0 );
		}
		return (string) ( $field['labels'][ (string) $value ] ?? $value );
	}

	private static function inherited_text( string $field, array $base, \DateTimeZone $tz, bool $quiz_base ): string {
		if ( ! $quiz_base ) {
			return __( 'Inherit: each quiz keeps its own setting', 'rooster-lms' );
		}
		$source = $base['sources'][ $field ] ?? PolicyLevel::BUILT_IN;
		return sprintf(
			/* translators: 1: the inherited value, 2: where it is set (Default, Quiz, Site, Organisation, Cohort). */
			__( 'Inherit: %1$s (%2$s)', 'rooster-lms' ),
			self::value_text( $field, $base['values']->{$field}, $tz ),
			$source instanceof PolicyLevel ? $source->label() : ''
		);
	}

	private static function control( string $name, string $fid, string $field, PolicyValues $own, string $inherited, \DateTimeZone $tz ): array {
		$value = $own->{$field};
		$fname = $name . '[' . $field . ']';
		switch ( $field ) {
			case 'question_time_sec':
			case 'max_attempts':
				$min  = 'question_time_sec' === $field ? PolicyValues::QUESTION_TIME_MIN : 0;
				$max  = 'question_time_sec' === $field ? PolicyValues::QUESTION_TIME_MAX : 65535;
				$help = 'question_time_sec' === $field ? __( 'Seconds. Empty: inherit.', 'rooster-lms' ) : __( 'Empty: inherit. 0: unlimited.', 'rooster-lms' );
				return array(
					sprintf(
						'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$d" max="%5$d" step="1" class="%6$s" />',
						esc_attr( $fid ),
						esc_attr( $fname ),
						esc_attr( null === $value ? '' : (string) (int) $value ),
						(int) $min,
						(int) $max,
						esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) )
					),
					esc_html( $inherited . ' ' . $help ),
				);
			case 'window':
				return array( self::window_control( $fname, $fid, $value instanceof AssessmentWindow ? $value : null, $inherited, $tz ), '' );
		}
		$options = self::options( $field );
		$current = self::option_value( $field, $value );
		$html    = '<select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $fname ) . '"' . self::select_attr() . '><option value=""' . selected( '', $current, false ) . '>' . esc_html( $inherited ) . '</option>';
		foreach ( $options as $option => $label ) {
			$html .= '<option value="' . esc_attr( (string) $option ) . '"' . selected( (string) $option, $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$help = '';
		if ( 'sealed_progress' === $field ) {
			$help = esc_html__( 'Applies while results wait for the end of the exam window. "Continue only if passed" reveals pass or fail (never the score) through the next lesson opening, and retakes then let learners probe it: allow one attempt.', 'rooster-lms' );
		} elseif ( 'disclosure' === $field ) {
			$help = esc_html__( 'After the exam window: answers are marked at once and staff see them; learners see their results when the window closes for the whole class (the cohort\'s end or the window\'s close).', 'rooster-lms' );
		}
		return array( $html . '</select>', $help );
	}

	public static function options( string $field ): array {
		switch ( $field ) {
			case 'allow_back':
				return array(
					'1' => __( 'Learners may go back and change answers (untimed, one question at a time)', 'rooster-lms' ),
					'0' => __( 'Forward only', 'rooster-lms' ),
				);
			case 'timed':
				return array(
					'1' => __( 'Question time limits apply', 'rooster-lms' ),
					'0' => __( 'Switch off: no time limits', 'rooster-lms' ),
				);
			case 'retake_after_pass':
				return array(
					'1' => __( 'Allowed', 'rooster-lms' ),
					'0' => __( 'Not allowed', 'rooster-lms' ),
				);
			case 'time_factor':
				$out = array();
				foreach ( self::factor_labels() as $factor => $label ) {
					$out[ (string) $factor ] = 0 === $factor ? __( 'Switch off: no time limit', 'rooster-lms' ) : $label;
				}
				return $out;
			case 'disclosure':
				return array(
					Disclosure::AFTER_EACH_QUESTION->slug() => Disclosure::AFTER_EACH_QUESTION->label(),
					Disclosure::AFTER_ATTEMPT->slug() => __( 'Switch off: show results after the attempt', 'rooster-lms' ),
					Disclosure::AFTER_WINDOW->slug()  => Disclosure::AFTER_WINDOW->label(),
				);
			case 'review':
				return QuizMetaBox::review_labels();
			case 'sealed_progress':
				return self::sealed_labels();
		}
		return array();
	}

	private static function option_value( string $field, $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( $value instanceof ReviewMode ) {
			return $value->value;
		}
		if ( $value instanceof \UnitEnum && method_exists( $value, 'slug' ) ) {
			return (string) $value->slug();
		}
		unset( $field );
		return (string) $value;
	}

	private static function window_control( string $fname, string $fid, ?AssessmentWindow $w, string $inherited, \DateTimeZone $tz ): string {
		$kind  = null === $w ? '' : $w->kind->slug();
		$kinds = array(
			''                           => $inherited,
			WindowKind::NONE->slug()     => __( 'Switch off: no exam window', 'rooster-lms' ),
			WindowKind::DATES->slug()    => __( 'Between two dates', 'rooster-lms' ),
			WindowKind::RELATIVE->slug() => __( 'A number of days after…', 'rooster-lms' ),
		);
		$html  = '<div class="rooster-lms-window" data-rl-window="1"><select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $fname . '[kind]' ) . '"' . self::select_attr() . '>';
		foreach ( $kinds as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $kind, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select>';
		$zone  = $tz->getName();
		$hide  = static fn( WindowKind $part ): string => $part->slug() === $kind ? '' : ' hidden';
		$html .= '<span class="rooster-lms-window__dates" data-rl-kind="dates"' . $hide( WindowKind::DATES ) . '>';
		$html .= sprintf(
			' <label for="%1$s-opens">%2$s</label> <input type="datetime-local" id="%1$s-opens" name="%3$s[opens_at]" value="%4$s" /> <label for="%1$s-closes">%5$s</label> <input type="datetime-local" id="%1$s-closes" name="%3$s[closes_at]" value="%6$s" /> <span class="description">%7$s</span>',
			esc_attr( $fid ),
			esc_html__( 'Opens', 'rooster-lms' ),
			esc_attr( $fname ),
			esc_attr( null !== $w && WindowKind::DATES === $w->kind ? self::to_local( $w->opens_at, $tz ) : '' ),
			esc_html__( 'Closes', 'rooster-lms' ),
			esc_attr( null !== $w && WindowKind::DATES === $w->kind ? self::to_local( $w->closes_at, $tz ) : '' ),
			/* translators: %s: time zone name. */
			esc_html( sprintf( __( 'Time zone: %s', 'rooster-lms' ), $zone ) )
		);
		$html  .= '</span><span class="rooster-lms-window__relative" data-rl-kind="relative"' . $hide( WindowKind::RELATIVE ) . '>';
		$html  .= sprintf(
			' <label for="%1$s-open-days">%2$s</label> <input type="number" id="%1$s-open-days" name="%3$s[open_days]" value="%4$s" min="0" max="%5$d" step="1" class="%9$s" /> <label for="%1$s-close-days">%6$s</label> <input type="number" id="%1$s-close-days" name="%3$s[close_days]" value="%7$s" min="1" max="%5$d" step="1" class="%9$s" /> <label for="%1$s-anchor">%8$s</label> <select id="%1$s-anchor" name="%3$s[anchor]"%10$s>',
			esc_attr( $fid ),
			esc_html__( 'From day', 'rooster-lms' ),
			esc_attr( $fname ),
			esc_attr( null !== $w && WindowKind::RELATIVE === $w->kind ? (string) (int) $w->open_days : '0' ),
			(int) AssessmentWindow::MAX_DAYS,
			esc_html__( 'to day', 'rooster-lms' ),
			esc_attr( null !== $w && WindowKind::RELATIVE === $w->kind ? (string) (int) $w->close_days : '' ),
			esc_html__( 'after', 'rooster-lms' ),
			esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ),
			self::select_attr()
		);
		$anchor = null !== $w && null !== $w->anchor ? $w->anchor->slug() : WindowAnchor::CHAPTER_AVAILABLE->slug();
		foreach ( self::anchor_labels() as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $anchor, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></span></div>';
		return $html;
	}

	public static function parse( array $raw, array $fields, \DateTimeZone $tz, PolicyValues $keep, ?PolicyLevel $level = null ): array {
		$out = $keep->to_array();
		$shown  = array();
		$extras = PolicyValues::extra_fields();
		foreach ( null === $level ? array() : PolicyValues::extras_at( $level ) as $key ) {
			if ( $extras[ $key ]['hidden'] ) {
				continue;
			}
			$shown[] = $key;
			$value   = $raw[ $key ] ?? '';
			if ( 'set' === $extras[ $key ]['type'] ) {
				$value       = is_array( $value ) ? $value : array();
				$out[ $key ] = 'set' === ( $value['mode'] ?? '' ) ? array_values( array_map( 'strval', array_filter( is_array( $value['values'] ?? null ) ? $value['values'] : array(), 'is_scalar' ) ) ) : null;
				continue;
			}
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( '' === $value ) {
				$out[ $key ] = null;
			} elseif ( 'int' === $extras[ $key ]['type'] ) {
				$out[ $key ] = 1 === preg_match( '/^-?\d{1,9}$/', $value ) ? (int) $value : 'x';
			} elseif ( 'float' === $extras[ $key ]['type'] ) {
				$out[ $key ] = is_numeric( $value ) ? (float) $value : 'x';
			} else {
				$out[ $key ] = $value;
			}
		}
		foreach ( $fields as $field ) {
			$value = $raw[ $field ] ?? '';
			if ( 'window' === $field ) {
				$out['window'] = self::parse_window( is_array( $value ) ? $value : array(), $tz );
				continue;
			}
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( '' === $value ) {
				$out[ $field ] = null;
				continue;
			}
			if ( in_array( $field, array( 'question_time_sec', 'max_attempts', 'time_factor' ), true ) ) {
				$out[ $field ] = 1 === preg_match( '/^\d{1,6}$/', $value ) ? (int) $value : 'x';
				continue;
			}
			$out[ $field ] = $value;
		}
		$locks = array();
		$extra_locks = array_values( array_diff( $keep->extra_locks, $shown ) );
		foreach ( is_array( $raw['lock'] ?? null ) ? $raw['lock'] : array() as $field ) {
			if ( is_string( $field ) && in_array( $field, PolicyValues::ORG_FIELDS, true ) && in_array( $field, $fields, true ) ) {
				$locks[] = $field;
			} elseif ( is_string( $field ) && in_array( $field, $shown, true ) && in_array( $field, self::org_extras(), true ) ) {
				$extra_locks[] = $field;
			}
		}
		if ( array() !== $extra_locks ) {
			$out[ PolicyValues::EXTRA_LOCKS_KEY ] = $extra_locks;
		}
		$values = PolicyValues::from_array( $out, true );
		return array( $values, PolicyValues::lock_mask( $locks ) );
	}

	private static function parse_window( array $w, \DateTimeZone $tz ): ?array {
		$kind = is_scalar( $w['kind'] ?? null ) ? sanitize_key( (string) $w['kind'] ) : '';
		if ( '' === $kind ) {
			return null;
		}
		if ( WindowKind::DATES->slug() === $kind ) {
			$dates = array();
			foreach ( array( 'opens_at', 'closes_at' ) as $key ) {
				$typed = is_scalar( $w[ $key ] ?? null ) ? trim( (string) $w[ $key ] ) : '';
				$utc   = '' === $typed ? null : self::to_utc( $typed, $tz );
				if ( '' !== $typed && null === $utc ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'bad_value',
							'field'  => 'window',
						)
					);
				}
				$dates[ $key ] = $utc;
			}
			return array( 'kind' => $kind ) + $dates;
		}
		if ( WindowKind::RELATIVE->slug() === $kind ) {
			$open  = is_scalar( $w['open_days'] ?? null ) ? trim( (string) $w['open_days'] ) : '';
			$close = is_scalar( $w['close_days'] ?? null ) ? trim( (string) $w['close_days'] ) : '';
			return array(
				'kind'       => $kind,
				'anchor'     => is_scalar( $w['anchor'] ?? null ) ? sanitize_key( (string) $w['anchor'] ) : '',
				'open_days'  => 1 === preg_match( '/^\d{1,4}$/', $open ) ? (int) $open : 0,
				'close_days' => 1 === preg_match( '/^\d{1,4}$/', $close ) ? (int) $close : 0,
			);
		}
		return array( 'kind' => WindowKind::NONE->slug() );
	}

	public static function warning_text( string $code ): string {
		return match ( $code ) {
			'release_falls_back' => __( 'Results after the exam window need a class end: a cohort, or an exam window with dates or days. Without one, learners see their results after the attempt.', 'rooster-lms' ),
			'per_learner_release' => __( 'The window is counted per learner and there is no cohort: each learner gets results when their own window closes, so early finishers learn their results before the others.', 'rooster-lms' ),
			'retake_reveals_keys' => __( 'Learners see the correct answers and may take the quiz again: a first attempt shows them the answers. Allow one attempt or show less after an attempt.', 'rooster-lms' ),
			'if_passed_reveals' => __( '"Continue only if passed" reveals pass or fail (never the score) through the next lesson opening, and retakes then let learners probe it: allow one attempt.', 'rooster-lms' ),
			'set_pass_mark' => __( 'Set a pass mark: without one every submitted attempt passes, so "continue only if passed" lets everyone continue.', 'rooster-lms' ),
			default => '',
		};
	}

	public static function warnings_html( array $codes ): string {
		$html = '';
		foreach ( $codes as $code ) {
			$text = self::warning_text( (string) $code );
			if ( '' !== $text ) {
				$html .= '<div class="notice notice-warning inline rooster-lms-box-notice rooster-lms-policy-warning" data-warning="' . esc_attr( (string) $code ) . '"><p>' . esc_html( $text ) . '</p></div>';
			}
		}
		return $html;
	}

	public static function source_badge( PolicyLevel $level, bool $locked = false ): string {
		$html = \RoosterLMS\UI\Ui::kit_markup()
			? \RoosterLMS\UI\Ui::badge(
				$level->label(),
				'secondary',
				array(
					'class' => 'rooster-lms-source',
					'attrs' => array( 'data-source' => $level->slug() ),
				)
			)
			: '<span class="rooster-lms-badge rooster-lms-source" data-source="' . esc_attr( $level->slug() ) . '">' . esc_html( $level->label() ) . '</span>';
		if ( $locked ) {
			$html .= ' <span class="dashicons dashicons-lock" title="' . esc_attr__( 'Locked by the site', 'rooster-lms' ) . '"></span><span class="screen-reader-text">' . esc_html__( 'Locked by the site', 'rooster-lms' ) . '</span>';
		}
		return $html;
	}
}
