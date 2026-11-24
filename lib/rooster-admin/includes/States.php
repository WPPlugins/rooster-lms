<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class States {

	public const HANDLE = 'rooster-admin-states';

	public const KINDS = array(
		'first-use'  => 'inbox',
		'no-results' => 'list-filter',
		'all-done'   => 'circle-check',
		'not-set-up' => 'plug',
		'not-run'    => 'clock',
		'off'        => 'zap',
		'failed'     => 'circle-alert',
		'pro'        => 'sparkles',
		'loading'    => 'refresh-cw',
	);

	public const STATUSES = array(
		'not-set'   => 'mono',
		'active'    => 'success',
		'connected' => 'success',
		'on'        => 'success',
		'off'       => 'mono',
		'attention' => 'warning',
		'scheduled' => 'info',
		'not-run'   => 'mono',
	);

	public const LEVELS = array( 'reset', 'apply', 'off', 'delete', 'replace', 'loss' );

	public const JOBS = array( 'not-run', 'idle', 'scheduled', 'running', 'done', 'partly', 'failed' );

	public static function enqueue(): void {
		if ( ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script(
				self::HANDLE,
				Library::asset( 'assets/states' . Library::suffix() . '.js' ),
				array( Library::HANDLE ),
				Library::VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_add_inline_script( self::HANDLE, 'window.roosterAdminStatesL10n = ' . wp_json_encode( self::words(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
		wp_enqueue_script( self::HANDLE );
	}

	public static function words(): array {
		return array(
			'saved'     => __( 'Saved', 'rooster-lms' ),
			'notSaved'  => __( 'Not saved', 'rooster-lms' ),
			/* translators: %s: why the save failed. */
			'failed'    => __( 'Not saved: %s', 'rooster-lms' ),
			'network'   => __( 'The site did not answer. Check the connection and try again.', 'rooster-lms' ),
			'unsaved'   => __( 'Unsaved', 'rooster-lms' ),
			/* translators: %s: the card's title. */
			'unsavedIn' => __( 'Unsaved changes in %s', 'rooster-lms' ),
			'undo'      => __( 'Undo', 'rooster-lms' ),
			'undone'    => __( 'Undone', 'rooster-lms' ),
			/* translators: %s: the card's title (the feature the switch turns on). */
			'offTitle'  => __( 'Switch off %s?', 'rooster-lms' ),
			'switchOff' => __( 'Switch off', 'rooster-lms' ),
			'keepOn'    => __( 'Keep it on', 'rooster-lms' ),
			/* translators: %s: how many fields (one). */
			'checkOne'  => __( 'Check %s field', 'rooster-lms' ),
			/* translators: %s: how many fields (several). */
			'checkMany' => __( 'Check %s fields', 'rooster-lms' ),
			'fixToSave' => __( 'Fix these to save the card.', 'rooster-lms' ),
			'fixToSaveForm' => __( 'Fix these to save.', 'rooster-lms' ),
			'jobFailed' => __( 'Could not finish', 'rooster-lms' ),
			'notRun'    => __( 'Not run yet', 'rooster-lms' ),
			'numNone'   => __( 'Enter a number.', 'rooster-lms' ),
			/* translators: 1: the smallest number allowed, 2: the largest. */
			'numRange'  => __( 'Enter a number from %1$s to %2$s.', 'rooster-lms' ),
			/* translators: %s: the smallest number allowed. */
			'numMin'    => __( 'Enter %s or more.', 'rooster-lms' ),
			/* translators: %s: the largest number allowed. */
			'numMax'    => __( 'Enter %s or less.', 'rooster-lms' ),
		);
	}

	public static function status_words(): array {
		return array(
			'not-set'   => __( 'Not set', 'rooster-lms' ),
			'active'    => __( 'Active', 'rooster-lms' ),
			'connected' => __( 'Connected', 'rooster-lms' ),
			'on'        => __( 'On', 'rooster-lms' ),
			'off'       => __( 'Off', 'rooster-lms' ),
			'attention' => __( 'Needs attention', 'rooster-lms' ),
			'scheduled' => __( 'Scheduled', 'rooster-lms' ),
			'not-run'   => __( 'Not run yet', 'rooster-lms' ),
		);
	}

	public static function outcome( string $text = '', string $tone = '', array $opts = array() ): string {
		$attrs = array(
			'class'     => 'rooster-admin-outcome',
			'id'        => '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : null,
			'role'      => 'status',
			'aria-live' => 'polite',
			'data-tone' => in_array( $tone, array( 'success', 'warning', 'destructive' ), true ) ? $tone : null,
		);
		$attrs = Ui::merge_attrs( $attrs, $opts['attrs'] ?? null );
		return '<span' . Ui::attrs( $attrs ) . '>' . esc_html( $text ) . '</span>';
	}

	public static function status( string $key, array $opts = array() ): string {
		if ( ! isset( self::STATUSES[ $key ] ) ) {
			return '';
		}
		$attrs = array( 'data-ra-status' => $key ) + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() );
		if ( '' !== (string) ( $opts['for'] ?? '' ) ) {
			$attrs['data-ra-off-for'] = (string) $opts['for'];
			$attrs['hidden']          = ! empty( $opts['on'] ) ? true : null;
			self::enqueue();
		}
		$label = (string) ( $opts['label'] ?? self::status_words()[ $key ] );
		return Ui::badge(
			$label,
			self::STATUSES[ $key ],
			array(
				'dot'   => true,
				'sm'    => true,
				'attrs' => $attrs,
			)
		);
	}

	public static function result_head( string $count, array $opts = array() ): string {
		$attrs   = array(
			'class'          => trim( 'rooster-admin-result ' . (string) ( $opts['class'] ?? '' ) ),
			'id'             => '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : null,
			'data-ra-result' => '',
		);
		$attrs   = Ui::merge_attrs( $attrs, $opts['attrs'] ?? null );
		$actions = (string) ( $opts['actions'] ?? '' );
		return '<div' . Ui::attrs( $attrs ) . '><p class="rooster-admin-result__text" role="status">' . self::result_words( $count, (string) ( $opts['after'] ?? '' ), (array) ( $opts['facts'] ?? array() ) ) . '</p>'
			. ( '' !== $actions ? '<div class="rooster-admin-result__actions">' . $actions . '</div>' : '' ) . '</div>';
	}

	private static function result_words( string $count, string $after, array $facts ): string {
		$html = '<strong class="rooster-admin-result__count">' . esc_html( $count ) . '</strong>';
		$sep  = '' !== $count || '' !== $after;
		if ( '' !== $after ) {
			$html .= ( 1 === preg_match( '/^[,.;:)]/', $after ) ? '' : ' ' ) . esc_html( $after );
		}
		foreach ( $facts as $fact ) {
			$fact = trim( (string) $fact );
			if ( '' === $fact ) {
				continue;
			}
			if ( 1 === preg_match( '/^(\p{Lu})(\p{Ll}[^:]{0,40}:\s)/u', $fact, $m ) ) {
				$fact = mb_strtolower( $m[1] ) . mb_substr( $fact, 1 );
			}
			$html .= ( $sep ? '<span class="rooster-admin-result__sep" aria-hidden="true">·</span><span class="screen-reader-text">, </span>' : '' ) . '<span class="rooster-admin-result__fact">' . esc_html( $fact ) . '</span>';
			$sep   = true;
		}
		return $html;
	}

	private static function title( string $kind, array $opts ): string {
		$items   = (string) ( $opts['items'] ?? '' );
		$feature = (string) ( $opts['feature'] ?? '' );
		switch ( $kind ) {
			case 'first-use':
				/* translators: %s: what the list holds, in the plural ("declarations"). */
				return '' !== $items ? sprintf( __( 'No %s yet', 'rooster-lms' ), $items ) : __( 'Nothing here yet', 'rooster-lms' );
			case 'no-results':
				/* translators: %s: what the list holds, in the plural ("products"). */
				return '' !== $items ? sprintf( __( 'No %s match these filters', 'rooster-lms' ), $items ) : __( 'Nothing matches these filters', 'rooster-lms' );
			case 'all-done':
				return __( 'All caught up', 'rooster-lms' );
			case 'not-set-up':
				/* translators: %s: the feature ("Search Console"). */
				return '' !== $feature ? sprintf( __( '%s is not set up', 'rooster-lms' ), $feature ) : __( 'Not set up yet', 'rooster-lms' );
			case 'not-run':
				/* translators: %s: the job or the prediction ("The daily sweep"). */
				return '' !== $feature ? sprintf( __( '%s has not run yet', 'rooster-lms' ), $feature ) : __( 'Not run yet', 'rooster-lms' );
			case 'off':
				/* translators: %s: the feature ("Price recording"). */
				return '' !== $feature ? sprintf( __( '%s is off', 'rooster-lms' ), $feature ) : __( 'Switched off', 'rooster-lms' );
			case 'failed':
				/* translators: %s: what could not be done ("load the report"). */
				return '' !== (string) ( $opts['verb'] ?? '' ) ? sprintf( __( 'Could not %s', 'rooster-lms' ), (string) $opts['verb'] ) : __( 'Something went wrong', 'rooster-lms' );
			case 'pro':
				/* translators: 1: the feature, 2: the Pro edition ("Rooster One Pro"). */
				return sprintf( __( '%1$s is part of %2$s', 'rooster-lms' ), '' !== $feature ? $feature : __( 'This', 'rooster-lms' ), (string) ( $opts['pro'] ?? __( 'Pro', 'rooster-lms' ) ) );
			case 'loading':
				/* translators: %s: what is loading, in the plural ("orders"). */
				return '' !== $items ? sprintf( __( 'Loading %s…', 'rooster-lms' ), $items ) : __( 'Loading…', 'rooster-lms' );
		}
		return '';
	}

	public static function state( string $kind, array $opts = array() ): string {
		$kind   = isset( self::KINDS[ $kind ] ) ? $kind : 'first-use';
		$title  = (string) ( $opts['title'] ?? '' );
		$title  = '' !== $title ? $title : self::title( $kind, $opts );
		$action = (string) ( $opts['action'] ?? '' );
		if ( '' === $action && '' !== (string) ( $opts['href'] ?? '' ) && '' !== (string) ( $opts['label'] ?? '' ) ) {
			$action = Ui::button( (string) $opts['label'], array( 'href' => (string) $opts['href'] ) );
		}
		if ( '' === $action && 'no-results' === $kind && '' !== (string) ( $opts['clear'] ?? '' ) ) {
			$action = Ui::button( __( 'Clear filters', 'rooster-lms' ), array( 'href' => (string) $opts['clear'], 'icon' => 'x' ) );
		}
		if ( '' === $action && 'off' === $kind && '' !== (string) ( $opts['switch'] ?? '' ) ) {
			$action = self::turn_on( (string) $opts['switch'] );
		}
		$text  = (string) ( $opts['text'] ?? ( 'no-results' === $kind ? __( 'Try fewer filters or a wider period.', 'rooster-lms' ) : '' ) );
		$attrs = array(
			'class'         => 'rooster-admin-state is-' . $kind,
			'id'            => '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : null,
			'data-ra-state' => $kind,
		) + ( 'loading' === $kind ? array(
			'role'      => 'status',
			'aria-busy' => 'true',
		) : array() );
		$attrs = Ui::merge_attrs( $attrs, $opts['attrs'] ?? null );
		return '<div' . Ui::attrs( $attrs ) . '>' . Ui::empty_state(
			$title,
			$text,
			array(
				'icon'    => self::KINDS[ $kind ],
				'action'  => $action,
				'compact' => ! empty( $opts['compact'] ),
			)
		) . '</div>';
	}

	public static function kind( array $data ): string {
		if ( ! empty( $data['loading'] ) ) {
			return 'loading';
		}
		if ( ! empty( $data['pro'] ) ) {
			return 'pro';
		}
		if ( array_key_exists( 'ready', $data ) && false === (bool) $data['ready'] ) {
			return 'not-set-up';
		}
		if ( array_key_exists( 'on', $data ) && false === (bool) $data['on'] ) {
			return 'off';
		}
		if ( '' !== (string) ( $data['error'] ?? '' ) ) {
			return 'failed';
		}
		if ( array_key_exists( 'ran', $data ) && false === (bool) $data['ran'] ) {
			return 'not-run';
		}
		$total = isset( $data['total'] ) ? (int) $data['total'] : null;
		$shown = isset( $data['shown'] ) ? (int) $data['shown'] : $total;
		if ( 0 === $total ) {
			return 'first-use';
		}
		if ( 0 === $shown ) {
			return ! empty( $data['filtered'] ) ? 'no-results' : 'all-done';
		}
		return '';
	}

	public static function from( array $data, array $opts = array() ): string {
		$kind = self::kind( $data );
		if ( '' === $kind ) {
			return '';
		}
		$own = is_array( $opts[ $kind ] ?? null ) ? $opts[ $kind ] : array();
		foreach ( array_keys( self::KINDS ) as $key ) {
			unset( $opts[ $key ] );
		}
		if ( 'failed' === $kind && ! isset( $own['text'] ) ) {
			$own['text'] = (string) $data['error'];
		}
		return self::state( $kind, $own + $opts );
	}

	private static function turn_on( string $target ): string {
		self::enqueue();
		return Ui::button(
			__( 'Turn on', 'rooster-lms' ),
			array(
				'variant' => 'primary',
				'size'    => 'sm',
				'attrs'   => array( 'data-ra-flips' => $target ),
			)
		);
	}

	public static function save_attrs( string $url, array $opts = array() ): array {
		self::enqueue();
		$attrs = array( 'data-ra-save' => $url );
		if ( is_array( $opts['data'] ?? null ) && array() !== $opts['data'] ) {
			$attrs['data-ra-save-data'] = (string) wp_json_encode( $opts['data'] );
		}
		if ( '' !== (string) ( $opts['key'] ?? '' ) ) {
			$attrs['data-ra-save-key'] = (string) $opts['key'];
		}
		if ( ! empty( $opts['undo'] ) ) {
			$attrs['data-ra-undo'] = '';
		}
		return $attrs;
	}

	public static function form( string $id, string $html, array $opts = array() ): string {
		self::enqueue();
		$url   = (string) ( $opts['url'] ?? '' );
		$attrs = array(
			'class'          => trim( 'rooster-admin-form ' . (string) ( $opts['class'] ?? '' ) ),
			'id'             => $id,
			'method'         => 'get' === strtolower( (string) ( $opts['method'] ?? 'post' ) ) ? 'get' : 'post',
			'action'         => (string) ( $opts['action'] ?? $url ),
			'data-ra-submit' => $url,
		) + ( is_array( $opts['data'] ?? null ) && array() !== $opts['data'] ? array( 'data-ra-save-data' => (string) wp_json_encode( $opts['data'] ) ) : array() );
		$attrs = Ui::merge_attrs( $attrs, $opts['attrs'] ?? null );
		if ( '' === $attrs['action'] ) {
			unset( $attrs['action'] );
		} else {
			$attrs['action'] = esc_url( $attrs['action'] );
		}
		$hidden = '';
		foreach ( is_array( $opts['hidden'] ?? null ) ? $opts['hidden'] : array() as $name => $value ) {
			$hidden .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return '<form' . Ui::attrs( $attrs ) . '>' . $hidden . $html . '</form>';
	}

	public static function save_button( string $form, array $opts = array() ): string {
		self::enqueue();
		return Ui::button(
			(string) ( $opts['label'] ?? __( 'Save', 'rooster-lms' ) ),
			array(
				'variant' => 'primary',
				'type'    => 'submit',
				'attrs'   => array(
					'form'                => $form,
					'data-ra-save-submit' => '',
				) + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ),
			)
		) . self::saved();
	}

	private static function saved(): string {
		return '<span class="rooster-admin-saved" role="status" aria-live="polite"></span>';
	}

	public static function invalid( array $errors, array $opts = array() ): string {
		$items = '';
		$count = 0;
		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) || '' === (string) ( $error['message'] ?? '' ) ) {
				continue;
			}
			++$count;
			$text   = ( '' !== (string) ( $error['label'] ?? '' ) ? (string) $error['label'] . ': ' : '' ) . (string) $error['message'];
			$items .= '<li>' . ( '' !== (string) ( $error['id'] ?? '' ) ? '<a href="#' . esc_attr( (string) $error['id'] ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text ) ) . '</li>';
		}
		if ( 0 === $count ) {
			return '';
		}
		self::enqueue();
		return Ui::notice(
			esc_html( (string) ( $opts['text'] ?? __( 'Fix these to save the card.', 'rooster-lms' ) ) ),
			'destructive',
			array(
				'inline' => true,
				/* translators: %s: how many fields are in error. */
				'title'  => sprintf( _n( 'Check %s field', 'Check %s fields', $count, 'rooster-lms' ), number_format_i18n( $count ) ),
				'detail' => '<ul>' . $items . '</ul>',
				'id'     => (string) ( $opts['id'] ?? '' ),
				'attrs'  => array(
					'data-ra-invalid' => '',
					'tabindex'        => '-1',
				),
			)
		);
	}

	public static function head_switch( string $card_title, bool $on, array $opts = array() ): string {
		self::enqueue();
		$id       = (string) ( $opts['id'] ?? '' );
		$id       = '' !== $id ? $id : 'rooster-admin-switch-' . sanitize_title( $card_title );
		$reason   = (string) ( $opts['reason'] ?? '' );
		$disabled = ! empty( $opts['disabled'] );
		$attrs    = array( 'data-ra-headswitch' => '' );
		if ( '' !== (string) ( $opts['confirm_off'] ?? '' ) ) {
			$attrs['data-ra-confirm-off'] = (string) $opts['confirm_off'];
		}
		if ( $disabled && '' !== $reason ) {
			$attrs['aria-describedby'] = $id . '-reason';
		}
		$toggle = Ui::toggle(
			(string) ( $opts['name'] ?? '' ),
			$on,
			array(
				'id'         => $id,
				'value'      => (string) ( $opts['value'] ?? '1' ),
				'hidden'     => false,
				'label'      => __( 'Enable', 'rooster-lms' ),
				/* translators: %s: the card's title. */
				'aria-label' => sprintf( __( 'Enable %s', 'rooster-lms' ), $card_title ),
				'tip'        => $disabled ? '' : __( 'Saves as you switch it', 'rooster-lms' ),
				'disabled'   => $disabled,
				'attrs'      => $attrs,
			)
		);
		$wrap   = array( 'class' => 'rooster-admin-headswitch' );
		if ( '' !== (string) ( $opts['save'] ?? '' ) ) {
			$wrap += self::save_attrs( (string) $opts['save'], $opts );
		}
		return '<span' . Ui::attrs( $wrap ) . '>' . $toggle . self::saved()
			. ( $disabled && '' !== $reason ? '<span class="rooster-admin-headswitch__reason" id="' . esc_attr( $id ) . '-reason">' . esc_html( $reason ) . '</span>' : '' ) . '</span>';
	}

	public static function off_notice( string $feature, string $text, array $opts = array() ): string {
		$switch = (string) ( $opts['switch'] ?? '' );
		$action = (string) ( $opts['action'] ?? ( '' !== $switch ? self::turn_on( $switch ) : '' ) );
		$attrs  = array( 'data-ra-off-notice' => '' );
		if ( '' !== $switch ) {
			self::enqueue();
			$attrs['data-ra-off-for'] = $switch;
		}
		if ( ! empty( $opts['on'] ) ) {
			$attrs['hidden'] = true;
		}
		return Ui::notice(
			esc_html( $text ),
			! empty( $opts['legal'] ) ? 'warning' : 'info',
			array(
				/* translators: %s: the feature ("Withdrawal right"). */
				'title'   => (string) ( $opts['title'] ?? sprintf( __( '%s is off', 'rooster-lms' ), $feature ) ),
				'actions' => $action,
				'id'      => (string) ( $opts['id'] ?? '' ),
				'icon'    => 'zap',
				'attrs'   => $attrs,
			)
		);
	}

	public static function depends( string $html, string $master, bool $on, array $opts = array() ): string {
		return '<div' . Ui::attrs( array( 'class' => 'rooster-admin-depends' ) + self::depends_attrs( $master, $on, $opts ) + ( '' !== (string) ( $opts['id'] ?? '' ) ? array( 'id' => (string) $opts['id'] ) : array() ) ) . '>' . $html . '</div>';
	}

	public static function depends_attrs( string $master, bool $on, array $opts = array() ): array {
		self::enqueue();
		$attrs = array( 'data-ra-master' => $master );
		if ( is_array( $opts['value'] ?? null ) ) {
			$attrs['data-ra-master-values'] = (string) wp_json_encode( array_values( array_map( 'strval', $opts['value'] ) ) );
		} elseif ( isset( $opts['value'] ) ) {
			$attrs['data-ra-master-value'] = (string) $opts['value'];
		}
		if ( ! $on ) {
			$attrs['hidden'] = true;
		}
		return $attrs;
	}

	public static function confirm( string $id, string $level, string $title, string $body, array $opts = array() ): string {
		$level  = in_array( $level, self::LEVELS, true ) ? $level : 'reset';
		$labels = array(
			'reset'   => __( 'Reset', 'rooster-lms' ),
			'apply'   => __( 'Apply', 'rooster-lms' ),
			'off'     => __( 'Switch off', 'rooster-lms' ),
			'delete'  => __( 'Delete', 'rooster-lms' ),
			'replace' => __( 'Replace', 'rooster-lms' ),
			'loss'    => __( 'Delete', 'rooster-lms' ),
		);
		$dialog = array(
			'confirm'      => (string) ( $opts['confirm'] ?? $labels[ $level ] ),
			'variant'      => in_array( $level, array( 'reset', 'apply' ), true ) ? '' : 'destructive',
			'dialog_attrs' => array( 'data-ra-level' => $level ) + ( is_array( $opts['dialog_attrs'] ?? null ) ? $opts['dialog_attrs'] : array() ),
		);
		if ( 'off' === $level ) {
			$dialog['cancel'] = __( 'Keep it on', 'rooster-lms' );
		}
		if ( 'loss' === $level ) {
			$dialog['confirm_word'] = (string) ( $opts['word'] ?? __( 'DELETE', 'rooster-lms' ) );
		}
		$field = is_array( $opts['field'] ?? null ) ? self::confirm_field( $id, $opts['field'] ) : '';
		$say   = ! empty( $opts['say'] ) ? '<p data-ra-confirm-say hidden></p>' : '';
		unset( $opts['word'], $opts['dialog_attrs'], $opts['field'], $opts['say'] );
		self::enqueue();
		return Ui::dialog( $id, $title, $body . $say . $field, $dialog + $opts );
	}

	private static function confirm_field( string $dialog, array $field ): string {
		$id       = $dialog . '-field';
		$required = false !== ( $field['required'] ?? true );
		$step     = (string) ( $field['step'] ?? '1' );
		$name     = (string) ( $field['name'] ?? '' );
		$number   = static fn( string $key ): ?string => isset( $field[ $key ] ) && is_scalar( $field[ $key ] ) && '' !== (string) $field[ $key ] ? (string) $field[ $key ] : null;
		$input    = Ui::input(
			'',
			(string) ( $number( 'value' ) ?? '' ),
			array(
				'id'           => $id,
				'type'         => 'number',
				'xs'           => empty( $field['short'] ),
				'short'        => ! empty( $field['short'] ),
				'min'          => $number( 'min' ),
				'max'          => $number( 'max' ),
				'step'         => $step,
				'inputmode'    => 1 === preg_match( '/^\d+$/', $step ) ? 'numeric' : 'decimal',
				'required'     => $required,
				'unit'         => (string) ( $field['unit'] ?? '' ),
				'autocomplete' => 'off',
				'attrs'        => array( 'data-ra-confirm-field' => '' !== $name ? $name : 'value' ),
			)
		);
		return '<div class="rooster-admin-fields rooster-admin-fields--stacked rooster-admin-confirmfield">' . Ui::field_row(
			array(
				'id'       => $id,
				'label'    => (string) ( $field['label'] ?? __( 'Quantity', 'rooster-lms' ) ),
				'control'  => $input,
				'help'     => (string) ( $field['help'] ?? '' ),
				'required' => $required,
			)
		) . '</div>';
	}

	public static function confirm_attrs( string $dialog, array $opts = array() ): array {
		self::enqueue();
		$attrs = array(
			'data-ra-confirm' => $dialog,
			'aria-haspopup'   => 'dialog',
		);
		foreach ( array( 'value', 'min', 'max', 'say' ) as $key ) {
			if ( isset( $opts[ $key ] ) && is_scalar( $opts[ $key ] ) && '' !== (string) $opts[ $key ] ) {
				$attrs[ 'data-ra-confirm-' . $key ] = (string) $opts[ $key ];
			}
		}
		return $attrs;
	}

	public static function job( array $job ): string {
		self::enqueue();
		$state   = in_array( $job['state'] ?? '', self::JOBS, true ) ? (string) $job['state'] : 'idle';
		$id      = (string) ( $job['id'] ?? '' );
		$running = 'running' === $state;
		$run     = (string) ( $job['run'] ?? __( 'Run now', 'rooster-lms' ) );
		$stop    = (string) ( $job['stop'] ?? '' );
		$attrs   = ( is_array( $job['run_attrs'] ?? null ) ? $job['run_attrs'] : array() ) + array( 'data-ra-job-run' => '' );
		if ( '' !== (string) ( $job['confirm'] ?? '' ) ) {
			$attrs += self::confirm_attrs( (string) $job['confirm'] );
		}
		if ( ! empty( $job['disabled'] ) ) {
			$attrs['data-ra-job-off'] = '';
		}
		$button = array(
			'variant'  => false === ( $job['primary'] ?? true ) ? 'outline' : 'primary',
			'icon'     => 'play',
			'disabled' => $running || ! empty( $job['disabled'] ),
			'attrs'    => $attrs,
		);
		if ( '' !== (string) ( $job['reason'] ?? '' ) ) {
			$button['reason'] = (string) $job['reason'];
		}
		if ( '' !== (string) ( $job['run_href'] ?? '' ) ) {
			$button['href'] = (string) $job['run_href'];
		}
		$html  = '<div' . Ui::attrs(
			array(
				'class'       => 'rooster-admin-job is-' . $state,
				'id'          => '' !== $id ? $id : null,
				'data-ra-job' => $state,
				'aria-busy'   => $running ? 'true' : null,
			)
		) . '>';
		$halt  = '' === $stop ? '' : Ui::button(
			$stop,
			array(
				'icon'  => 'square',
				'attrs' => ( is_array( $job['stop_attrs'] ?? null ) ? $job['stop_attrs'] : array() ) + array(
					'data-ra-job-stop' => '',
					'hidden'           => ! $running,
				),
			)
		);
		$html .= '<div class="rooster-admin-job__run">' . Ui::button( $run, $button ) . $halt . '</div>';
		$label = (string) ( $job['progress_label'] ?? '' );
		$label = '' !== $label ? $label : $run;
		$pid   = '' !== $id ? $id . '-progress' : '';
		$bar   = isset( $job['progress'] ) && is_numeric( $job['progress'] ) ? Ui::progress(
			(float) $job['progress'],
			100,
			array(
				'label'      => $label,
				'show_value' => true,
				'id'         => $pid,
			)
		) : self::indeterminate( $label, $pid );
		$html .= '<div class="rooster-admin-job__progress"' . ( $running ? '' : ' hidden' ) . '>' . $bar . '</div>';
		$facts = array_values( array_filter( array_map( 'strval', (array) ( $job['facts'] ?? array() ) ) ) );
		if ( ! empty( $job['last'] ) && is_numeric( $job['last'] ) ) {
			/* translators: %s: how long ago ("2 minutes"). */
			$facts[] = sprintf( __( '%s ago', 'rooster-lms' ), human_time_diff( (int) $job['last'] ) );
		}
		if ( '' !== (string) ( $job['next'] ?? '' ) ) {
			$facts[] = (string) $job['next'];
		}
		$actions = (string) ( $job['actions'] ?? '' );
		if ( '' !== (string) ( $job['log'] ?? '' ) ) {
			$actions .= Ui::button(
				__( 'See the log', 'rooster-lms' ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'icon'    => 'scroll-text',
					'href'    => (string) $job['log'],
				)
			);
		}
		$result = (string) ( $job['result'] ?? '' );
		if ( '' === $result && in_array( $state, array( 'not-run', 'scheduled' ), true ) ) {
			$result = 'scheduled' === $state ? self::status_words()['scheduled'] : __( 'Not run yet', 'rooster-lms' );
		}
		$html .= self::result_head(
			$result,
			array(
				'after'   => (string) ( $job['after'] ?? '' ),
				'facts'   => $facts,
				'actions' => $actions,
				'class'   => 'rooster-admin-job__result',
				'attrs'   => '' === $result && '' === $actions && array() === $facts ? array( 'hidden' => true ) : array(),
			)
		);
		if ( '' !== (string) ( $job['detail'] ?? '' ) ) {
			$html .= '<div class="rooster-admin-job__detail">' . (string) $job['detail'] . '</div>';
		}
		if ( 'failed' === $state ) {
			$html .= Ui::notice(
				esc_html( (string) ( $job['error'] ?? '' ) ),
				'destructive',
				array(
					'inline' => true,
					'title'  => (string) ( $job['error_title'] ?? __( 'Could not finish', 'rooster-lms' ) ),
					'attrs'  => array( 'data-ra-job-error' => '' ),
				)
			);
		}
		return $html . '</div>';
	}

	private static function indeterminate( string $label, string $id ): string {
		return '<span class="rooster-admin-progress is-primary is-indeterminate"><span class="rooster-admin-progress__label"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-label"' : '' ) . '>' . esc_html( $label ) . '</span>'
			. '<progress class="rooster-admin-progress__bar" max="100"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-label"' : ' aria-label="' . esc_attr( $label ) . '"' ) . '></progress>'
			. '<span class="rooster-admin-progress__value" hidden></span></span>';
	}
}
