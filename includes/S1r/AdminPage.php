<?php

namespace RoosterLMS\S1r;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Registration\Front\Fields;
use RoosterLMS\Registration\Front\RegisterBlock;
use RoosterLMS\Registration\Front\Urls;
use RoosterLMS\Registration\FormService;
use RoosterLMS\Registration\RegistrationForm;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	public const SLUG = 'rooster-lms-registration';

	public const PAGE = 'registration';

	public const NOTICE_ARG = 'rl_notice';

	private const REASONS = array( 'default' => 'registration_form_default' );

	public const ACTIONS = array(
		'rooster_lms_registration_settings' => 'save_settings',
		'rooster_lms_registration_page'     => 'create_page',
		'rooster_lms_registration_form'     => 'save_form',
		'rooster_lms_registration_archive'  => 'archive_form',
		'rooster_lms_registration_restore'  => 'restore_form',
		'rooster_lms_registration_delete'   => 'delete_form',
		'rooster_lms_registration_bulk'     => 'bulk',
	);

	public const VIEW_ARG = 'form_status';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
	}

	public function menu(): void {
		add_submenu_page( AdminModule::PARENT, __( 'Registration', 'rooster-lms' ), __( 'Registration', 'rooster-lms' ), AdminModule::SETTINGS_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( AdminModule::SETTINGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$editing = AdminRequest::has( 'form' ) ? AdminRequest::int( 'form' ) : -1;
		$new     = AdminRequest::has( 'new' );
		$form    = $editing > 0 ? Services::registration_forms()->get( $editing ) : null;
		$missing = $editing > 0 && ( null === $form || RegistrationForm::ACTIVE !== $form->state );
		$back    = Ui::button(
			__( 'All registration forms', 'rooster-lms' ),
			'outline',
			array(
				'href' => self::url(),
				'size' => 'sm',
			)
		);
		if ( $missing ) {
			$opts = array(
				'class'   => 'rooster-lms-registration-admin',
				'pin'     => false,
				'actions' => $back,
			);
		} elseif ( null !== $form ) {
			$opts = array(
				'class'   => 'rooster-lms-registration-admin',
				'record'  => $form->name,
				'meta'    => $form->is_default ? Ui::badge( __( 'Default', 'rooster-lms' ) ) : '',
				'desc'    => '',
				'actions' => $back,
			);
		} elseif ( $new ) {
			$opts = array(
				'class'   => 'rooster-lms-registration-admin',
				'entry'   => 'new_registration_form',
				'pin'     => false,
				'actions' => $back,
			);
		} else {
			$opts = array(
				'class'   => 'rooster-lms-registration-admin',
				'actions' => Ui::button(
					__( 'Add form', 'rooster-lms' ),
					'primary',
					array(
						'href' => self::url( array( 'new' => 1 ) ),
						'size' => 'sm',
					)
				),
			);
		}
		Page::open( self::PAGE, array( 'board' => false ) + $opts );
		echo wp_kses( $this->notice(), Kses::admin() );
		if ( ! get_option( 'users_can_register' ) ) {
			$closed = esc_html__( 'WordPress\'s "Anyone can register" setting is off, so the register form shows "Registration is closed". Turn it on in Settings → General to open registration.', 'rooster-lms' ) . ' <a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Open Settings → General', 'rooster-lms' ) . '</a>';
			echo wp_kses( Ui::kit_markup() ? \Rooster\Admin\Ui::notice( $closed, 'warning' ) : '<div class="notice notice-warning inline"><p>' . $closed . '</p></div>', Kses::admin() );
		}
		Page::board_at_first_card( self::PAGE, $opts );
		if ( $missing ) {
			Card::open( self::PAGE, 'form', array( 'pin' => false ) );
			Card::empty_state( __( 'This form does not exist.', 'rooster-lms' ), __( 'It may have been archived or deleted.', 'rooster-lms' ), $back );
			Card::close();
		} elseif ( $editing > 0 || $new ) {
			$this->editor( $form );
		} else {
			$this->settings();
			$this->forms();
		}
		Page::close();
	}

	public function save_settings(): void {
		$this->verify( 'rooster_lms_registration_settings' );
		$page     = AdminRequest::posted_int( 'registration_page_id' );
		$takeover = ! in_array( AdminRequest::posted_key( 'registration_takeover' ), array( '', '0' ), true );
		$opens    = 'page' === AdminRequest::posted_key( 'register_opens' ) ? 'page' : 'popup';
		if ( $page > 0 && ( 'page' !== get_post_type( $page ) || ! in_array( get_post_status( $page ), array( 'publish', 'private' ), true ) ) ) {
			$page = 0;
		}
		Settings::update(
			array(
				'registration_page_id'  => $page,
				'registration_takeover' => $takeover && $page > 0,
				'register_opens'        => $opens,
			)
		);
		$this->back( 'saved' );
	}

	public function create_page(): void {
		$this->verify( 'rooster_lms_registration_page' );
		if ( Urls::page_id() > 0 ) {
			$this->back( 'page_exists' );
			return;
		}
		$this->back( self::insert_page() > 0 ? 'page_created' : 'error' );
	}

	public static function insert_page(): int {
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Register', 'rooster-lms' ),
				'post_name'    => sanitize_title( _x( 'register', 'registration page slug', 'rooster-lms' ) ),
				'post_content' => '<!-- wp:rooster-lms/' . RegisterBlock::NAME . ' /-->',
			),
			true
		);
		if ( is_wp_error( $page ) || (int) $page <= 0 ) {
			return 0;
		}
		Settings::update( array( 'registration_page_id' => (int) $page ) );
		return (int) $page;
	}

	public function save_form(): void {
		$id = $this->verify( 'rooster_lms_registration_form' );
		$data = self::form_input(
			array(
				'name'     => AdminRequest::posted_text( 'name', 190 ),
				'fields'   => AdminRequest::posted_array( 'fields' ),
				'consents' => AdminRequest::posted_array( 'consents' ),
				'confirm'  => AdminRequest::posted_has( 'confirm' ) ? AdminRequest::posted_int( 'confirm' ) : RegistrationForm::CONFIRM_EMAIL,
				'redirect' => AdminRequest::posted_url( 'redirect' ),
			)
		);
		try {
			$form = Services::registration_forms()->save( $id, $data, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$this->back( 'invalid_' . sanitize_key( (string) ( $e->data['reason'] ?? 'form' ) ), array( 'form' => $id > 0 ? $id : null ) + ( $id > 0 ? array() : array( 'new' => 1 ) ) );
			return;
		}
		$this->back( 'form_saved', array( 'form' => $form->id ) );
	}

	public function archive_form(): void {
		if ( AdminRequest::is_link() ) {
			RowHandlers::row(
				'rooster_lms_registration_archive',
				AdminModule::SETTINGS_CAP,
				static function ( int $id ): string {
					Services::registration_forms()->archive( $id, Actor::admin( get_current_user_id() ) );
					return 'object_archived';
				},
				self::url(),
				self::REASONS
			);
			return;
		}
		$id = $this->verify( 'rooster_lms_registration_archive' );
		try {
			Services::registration_forms()->archive( $id, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$this->back( 'invalid_' . sanitize_key( (string) ( $e->data['reason'] ?? 'form' ) ) );
			return;
		}
		$this->back( 'form_archived' );
	}

	public function restore_form(): void {
		RowHandlers::row(
			'rooster_lms_registration_restore',
			AdminModule::SETTINGS_CAP,
			static function ( int $id ): string {
				Services::registration_forms()->restore( $id, Actor::admin( get_current_user_id() ) );
				return 'object_restored';
			},
			self::url( array( self::VIEW_ARG => 'archived' ) )
		);
	}

	public function delete_form(): void {
		RowHandlers::delete(
			'rooster_lms_registration_delete',
			AdminModule::SETTINGS_CAP,
			static fn( int $id ) => Services::registration_forms()->delete( $id, Actor::admin( get_current_user_id() ) ),
			self::url(),
			static fn( int $id ): string => self::archivable( $id ) ? 'rooster_lms_registration_archive' : '',
			self::REASONS
		);
	}

	public function bulk(): void {
		$actor   = Actor::admin( get_current_user_id() );
		$service = Services::registration_forms();
		RowHandlers::bulk(
			'rooster_lms_registration_bulk',
			AdminModule::SETTINGS_CAP,
			array(
				Bulk::ARCHIVE => static fn( int $id ) => $service->archive( $id, $actor ),
				Bulk::RESTORE => static fn( int $id ) => $service->restore( $id, $actor ),
				Bulk::DELETE  => static fn( int $id ) => $service->delete( $id, $actor ),
			),
			self::url(),
			name: static fn( int $id ): string => (string) Services::registration_forms()->get( $id )?->name,
			failures: array( 'default' => static fn(): string => __( 'the default form cannot be archived or deleted', 'rooster-lms' ) ),
			archivable: static fn( int $id ): bool => self::archivable( $id )
		);
	}

	private static function archivable( int $id ): bool {
		return RegistrationForm::ACTIVE === Services::registration_forms()->get( $id )?->state;
	}

	public static function form_input( $post ): array {
		$post   = is_array( $post ) ? $post : array();
		$fields = array();
		foreach ( FormService::FIELD_KEYS as $i => $key ) {
			$row      = is_array( $post['fields'][ $key ] ?? null ) ? $post['fields'][ $key ] : array();
			$fields[] = array(
				'key'      => $key,
				'shown'    => ! empty( $row['shown'] ),
				'required' => ! empty( $row['required'] ),
				'order'    => isset( $row['order'] ) && is_numeric( $row['order'] ) ? (int) $row['order'] : $i + 1,
			);
		}
		$consents = array();
		foreach ( FormService::CONSENT_KEYS as $key ) {
			$row              = is_array( $post['consents'][ $key ] ?? null ) ? $post['consents'][ $key ] : array();
			$consents[ $key ] = array(
				'shown'    => ! empty( $row['shown'] ),
				'required' => ! empty( $row['required'] ),
			);
		}
		return array(
			'name'     => sanitize_text_field( (string) ( $post['name'] ?? '' ) ),
			'fields'   => $fields,
			'consents' => $consents,
			'confirm'  => (int) ( $post['confirm'] ?? RegistrationForm::CONFIRM_EMAIL ),
			'redirect' => esc_url_raw( trim( (string) ( $post['redirect'] ?? '' ) ) ),
		);
	}

	private function settings(): void {
		$current = Urls::page_id();
		$pages   = wp_dropdown_pages(
			array(
				'name'              => 'registration_page_id',
				'id'                => 'rooster-lms-registration-page',
				'selected'          => (int) $current,
				'show_option_none'  => esc_html__( '— None —', 'rooster-lms' ),
				'option_none_value' => '0',
				'post_status'       => array( 'publish', 'private' ),
				'echo'              => 0,
			)
		);
		Card::open( self::PAGE, 'page' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="rooster-lms-registration-settings">' . wp_kses( $this->fields_for( 'rooster_lms_registration_settings' ), Kses::admin() );
		$page = '' !== $pages ? (string) preg_replace( '/^<select /', '<select aria-describedby="rooster-lms-registration-page-help" ', $pages, 1 ) : '<input type="hidden" name="registration_page_id" value="0">';
		if ( $current > 0 ) {
			$link = get_permalink( $current );
			if ( is_string( $link ) ) {
				$page .= ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'View the page', 'rooster-lms' ) . '</a>';
			}
		}
		$opens = (string) Settings::get( 'register_opens' );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row(
						__( 'Registration page', 'rooster-lms' ),
						$page,
						__( 'The page with the register block. The Register links of the account dialog, the account page and the account links lead there.', 'rooster-lms' ),
						'' !== $pages ? array( 'for' => 'rooster-lms-registration-page' ) : array( 'id' => 'rooster-lms-registration-page-row' )
					),
					Field::row(
						__( 'WordPress registration', 'rooster-lms' ),
						Ui::check( '<input type="checkbox" name="registration_takeover" value="1"' . checked( (bool) Settings::get( 'registration_takeover' ), true, false ) . '>', esc_html__( 'Send WordPress\'s own registration (wp-login.php?action=register and every Register link of other plugins) to the registration page', 'rooster-lms' ) ),
						__( 'Needs a registration page. When off, WordPress\'s registration keeps working as it does today.', 'rooster-lms' ),
						array(
							'id'     => 'rooster-lms-registration-takeover-row',
							'layout' => 'check',
						)
					),
					Field::row(
						__( 'Register links open', 'rooster-lms' ),
						Ui::checks(
							Ui::check( '<input type="radio" name="register_opens" value="popup"' . checked( 'page' !== $opens, true, false ) . '>', esc_html__( 'A popup over the page (recommended)', 'rooster-lms' ) )
							. Ui::check( '<input type="radio" name="register_opens" value="page"' . checked( 'page' === $opens, true, false ) . '>', esc_html__( 'The registration page', 'rooster-lms' ) )
						),
						__( 'The Register link of the login popup and the second part of an account button label such as "Log in/Sign up". The popup holds the registration page\'s form; the page keeps working for links and e-mails.', 'rooster-lms' ),
						array( 'id' => 'rooster-lms-register-opens-row' )
					),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Save', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => 'rooster-lms-registration-settings',
				)
			),
			Kses::admin()
		);
		if ( $current <= 0 ) {
			echo wp_kses(
				Ui::button(
					__( 'Create registration page', 'rooster-lms' ),
					'secondary',
					array(
						'type'  => 'submit',
						'form'  => 'rooster-lms-create-registration-page',
						'class' => 'rooster-lms-create-registration-page',
					)
				),
				Kses::admin()
			);
			Card::note( __( 'Create registration page adds a page called "Register" with the register block and chooses it here.', 'rooster-lms' ) );
		}
		Card::close();
		if ( $current <= 0 ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="rooster-lms-create-registration-page" hidden>' . wp_kses( $this->fields_for( 'rooster_lms_registration_page' ), Kses::admin() ) . '</form>';
		}
	}

	private function forms(): void {
		Services::registration_forms()->default_form();
		$all      = Services::registration_forms()->all_states();
		$archived = 'archived' === AdminRequest::key( self::VIEW_ARG );
		$forms    = array_values( array_filter( $all, static fn( RegistrationForm $f ): bool => ( RegistrationForm::ACTIVE === $f->state ) !== $archived ) );
		$views    = StateViews::table(
			self::url(),
			self::VIEW_ARG,
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => count( array_filter( $all, static fn( RegistrationForm $f ): bool => RegistrationForm::ACTIVE === $f->state ) ),
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => count( array_filter( $all, static fn( RegistrationForm $f ): bool => RegistrationForm::ACTIVE !== $f->state ) ),
				),
			),
			$archived ? 'archived' : 'active'
		);
		$rows     = array();
		foreach ( $forms as $form ) {
			$shown = array();
			foreach ( $form->fields as $field ) {
				if ( $field['shown'] ) {
					$shown[] = Fields::label( $field['key'] ) . ( $field['required'] ? ' *' : '' );
				}
			}
			$code    = $form->is_default ? '[' . RegisterBlock::SHORTCODE . ']' : '[' . RegisterBlock::SHORTCODE . ' form="' . $form->id . '"]';
			$actions = array();
			if ( RegistrationForm::ACTIVE === $form->state ) {
				$actions[] = RowActions::edit( self::url( array( 'form' => $form->id ) ) );
				if ( ! $form->is_default ) {
					$archive = RowActions::archive( 'rooster_lms_registration_archive', $form->id );
					/* translators: %s: the name of a registration form. */
					$archive['confirm'] = sprintf( __( 'Archive “%s”? The register blocks and shortcodes that name it show the default form until you restore it.', 'rooster-lms' ), $form->name );
					$actions[]          = $archive;
				}
			} else {
				$actions[] = RowActions::restore( 'rooster_lms_registration_restore', $form->id );
			}
			if ( ! $form->is_default ) {
				$actions[] = RowActions::delete( 'rooster_lms_registration_delete', $form->id, $form->name );
			}
			$rows[] = ScreenTable::row_of(
				'<tr data-form="' . esc_attr( (string) $form->id ) . '">'
					/* translators: %s: the name of a registration form. */
					. ( $form->is_default ? '<td class="rooster-lms-table__check"></td>' : DataTable::check_cell( $form->id, sprintf( __( 'Select %s', 'rooster-lms' ), $form->name ) ) )
					. '<td><strong>' . esc_html( $form->name ) . '</strong>' . ( $form->is_default ? ' ' . ( Ui::kit_markup() ? Ui::badge( __( 'Default', 'rooster-lms' ) ) : '<span class="rooster-lms-badge">' . esc_html__( 'Default', 'rooster-lms' ) . '</span>' ) : '' ) . RowActions::html( $actions ) . '</td>'
					. '<td>' . esc_html( implode( ', ', $shown ) ) . '</td>'
					. '<td>' . esc_html( RegistrationForm::CONFIRM_NONE === $form->confirm ? __( 'None (account at once)', 'rooster-lms' ) : __( 'E-mail link', 'rooster-lms' ) ) . '</td>'
					. '<td><code>' . esc_html( $code ) . '</code></td></tr>',
				array( 'name' => $form->name ),
				$form->name
			);
		}
		Card::open( self::PAGE, 'forms', array( 'flush' => true ) );
		DataTable::display(
			( new ScreenTable(
				'admin.registration-forms',
				array(
					new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
					new Column( 'fields', __( 'Fields', 'rooster-lms' ) ),
					new Column( 'confirm', __( 'Confirmation', 'rooster-lms' ) ),
					new Column( 'shortcode', __( 'Shortcode', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'       => 'rooster-lms-registration-forms',
					'caption'     => __( 'Registration forms', 'rooster-lms' ),
					'empty'       => $archived ? __( 'No archived registration forms.', 'rooster-lms' ) : __( 'No registration forms yet.', 'rooster-lms' ),
					'cap'         => AdminModule::SETTINGS_CAP,
					'search'      => __( 'Search forms', 'rooster-lms' ),
					'base'        => self::url( $archived ? array( self::VIEW_ARG => 'archived' ) : array() ),
					'paged'       => true,
					'bulk'        => Bulk::standard( $archived ? 'archived' : 'active' ),
					'bulk_fields' => Bulk::fields( 'rooster_lms_registration_bulk' ),
				)
			) )->with_views( $views )
		);
		Card::footer();
		Card::note( __( 'The register block uses the default form unless you choose another one in the block or the shortcode.', 'rooster-lms' ) );
		Card::close();
	}

	private function editor( ?RegistrationForm $form ): void {
		$def      = FormService::default_definition();
		$fields   = null !== $form ? $form->fields : FormService::normalize_fields( $def['fields'] );
		$consents = null !== $form ? $form->consents : FormService::normalize_consents( $def['consents'] );
		$id       = null !== $form ? $form->id : 0;
		Card::open( self::PAGE, 'form', array( 'pin' => false ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-registration-form-editor" id="' . esc_attr( self::EDITOR_FORM ) . '">' . wp_kses( $this->fields_for( 'rooster_lms_registration_form', $id ), Kses::admin() ) . '</form>';
		$confirm = null !== $form ? $form->confirm : RegistrationForm::CONFIRM_EMAIL;
		$rows    = array(
			Field::row(
				__( 'Name', 'rooster-lms' ),
				'<input type="text" class="regular-text" id="rl-reg-name" name="name" maxlength="190" required value="' . esc_attr( null !== $form ? $form->name : '' ) . '" aria-describedby="rl-reg-name-help">',
				__( 'For you; your translation plugin translates it like the plugin\'s other texts.', 'rooster-lms' ),
				array( 'for' => 'rl-reg-name' )
			),
			Field::row(
				__( 'Confirmation', 'rooster-lms' ),
				'<select id="rl-reg-confirm" name="confirm">'
					. '<option value="' . esc_attr( (string) RegistrationForm::CONFIRM_EMAIL ) . '"' . selected( $confirm, RegistrationForm::CONFIRM_EMAIL, false ) . '>' . esc_html__( 'E-mail link: the account is created when the visitor confirms (recommended)', 'rooster-lms' ) . '</option>'
					. '<option value="' . esc_attr( (string) RegistrationForm::CONFIRM_NONE ) . '"' . selected( $confirm, RegistrationForm::CONFIRM_NONE, false ) . '>' . esc_html__( 'None: the account is created at once', 'rooster-lms' ) . '</option>'
					. '</select>',
				'',
				array( 'for' => 'rl-reg-confirm' )
			),
			Field::row(
				__( 'After registering, go to', 'rooster-lms' ),
				'<input type="url" class="regular-text" id="rl-reg-redirect" name="redirect" value="' . esc_attr( null !== $form ? $form->redirect : '' ) . '" placeholder="' . esc_attr( home_url( '/' ) ) . '" aria-describedby="rl-reg-redirect-help">',
				__( 'A page of this site. Empty: the account page. A registration type (admission flow) leads to its own next step.', 'rooster-lms' ),
				array( 'for' => 'rl-reg-redirect' )
			),
		);
		if ( null !== $form ) {
			$code   = $form->is_default ? '[' . RegisterBlock::SHORTCODE . ']' : '[' . RegisterBlock::SHORTCODE . ' form="' . $form->id . '"]';
			$rows[] = Field::row( __( 'Shortcode', 'rooster-lms' ), '<code>' . esc_html( $code ) . '</code>', '', array( 'id' => 'rl-reg-shortcode-row' ) );
		}
		echo wp_kses( self::in_form( Card::rows_html( $rows ) ), Kses::admin() );
		Card::close();

		Card::open(
			self::PAGE,
			'fields',
			array(
				'pin'   => false,
				'flush' => true,
			)
		);
		$body = '';
		foreach ( $fields as $field ) {
			$key  = $field['key'];
			$lock = 'email' === $key;
			$name = 'fields[' . $key . ']';
			$note = match ( $key ) {
				'password' => __( 'Optional: left empty, the visitor gets a link to set it.', 'rooster-lms' ),
				'registration_type' => __( 'Shown only while Rooster LMS Pro has active admission flows.', 'rooster-lms' ),
				'phone' => __( 'Kept with the account (exported and erased with the personal data).', 'rooster-lms' ),
				'organisation', 'job_role' => __( 'Passed on to add-ons; Rooster LMS itself does not store it.', 'rooster-lms' ),
				default => '',
			};
			$label = esc_html( Fields::label( $key ) ) . ( '' !== $note ? '<br><span class="description">' . esc_html( $note ) . '</span>' : '' );
			$shown    = $lock
				? '<input type="hidden" name="' . esc_attr( $name . '[shown]' ) . '" value="1"><span class="rooster-lms-muted">' . esc_html__( 'Always shown', 'rooster-lms' ) . '</span>'
				: '<input type="checkbox" name="' . esc_attr( $name . '[shown]' ) . '" value="1" aria-label="' . esc_attr( Fields::label( $key ) . ': ' . __( 'Shown', 'rooster-lms' ) ) . '"' . checked( $field['shown'], true, false ) . '>';
			$required = $lock
				? '<input type="hidden" name="' . esc_attr( $name . '[required]' ) . '" value="1"><span class="rooster-lms-muted">' . esc_html__( 'Required', 'rooster-lms' ) . '</span>'
				: '<input type="checkbox" name="' . esc_attr( $name . '[required]' ) . '" value="1" aria-label="' . esc_attr( Fields::label( $key ) . ': ' . __( 'Required', 'rooster-lms' ) ) . '"' . checked( $field['required'], true, false ) . '>';
			$body    .= '<tr data-field="' . esc_attr( $key ) . '"><td>' . $label . '</td><td>' . $shown . '</td><td>' . $required . '</td>'
				. '<td><input type="number" class="small-text" min="1" max="20" name="' . esc_attr( $name . '[order]' ) . '" value="' . esc_attr( (string) $field['order'] ) . '" aria-label="' . esc_attr( Fields::label( $key ) . ': ' . _x( 'Order', 'sort position', 'rooster-lms' ) ) . '"></td></tr>';
		}
		echo wp_kses(
			self::in_form(
				DataTable::bare(
					array(
						__( 'Field', 'rooster-lms' ),
						new Column( 'shown', __( 'Shown', 'rooster-lms' ), false, 'center' ),
						new Column( 'required', __( 'Required', 'rooster-lms' ), false, 'center' ),
						new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), width: 'xs' ),
					),
					$body,
					'rooster-lms-registration-fields'
				)
			),
			Kses::admin()
		);
		Card::close();

		Card::open(
			self::PAGE,
			'consents',
			array(
				'pin'   => false,
				'flush' => true,
			)
		);
		$body = '';
		foreach ( $consents as $key => $consent ) {
			$name = 'consents[' . $key . ']';
			$note = match ( $key ) {
				'privacy' => __( 'Links to the privacy policy page of Settings → Privacy.', 'rooster-lms' ),
				'terms' => __( 'Links to WooCommerce\'s terms and conditions page, when there is one.', 'rooster-lms' ),
				default => __( 'Never required and never ticked in advance (unless "Soft opt-in for buyers" is on in Settings → E-mails to members). The answer is recorded with the account.', 'rooster-lms' ),
			};
			$body .= '<tr data-consent="' . esc_attr( $key ) . '"><td>' . esc_html( Fields::consent_label( $key ) ) . '<br><span class="description">' . esc_html( $note ) . '</span></td>'
				. '<td><input type="checkbox" name="' . esc_attr( $name . '[shown]' ) . '" value="1" aria-label="' . esc_attr( Fields::consent_label( $key ) . ': ' . __( 'Shown', 'rooster-lms' ) ) . '"' . checked( $consent['shown'], true, false ) . '></td>'
				. '<td>' . ( 'offers' === $key ? '&mdash;' : '<input type="checkbox" name="' . esc_attr( $name . '[required]' ) . '" value="1" aria-label="' . esc_attr( Fields::consent_label( $key ) . ': ' . __( 'Required', 'rooster-lms' ) ) . '"' . checked( $consent['required'], true, false ) . '>' ) . '</td></tr>';
		}
		echo wp_kses(
			self::in_form(
				DataTable::bare(
					array(
						__( 'Consent', 'rooster-lms' ),
						new Column( 'shown', __( 'Shown', 'rooster-lms' ), false, 'center' ),
						new Column( 'required', __( 'Required', 'rooster-lms' ), false, 'center' ),
					),
					$body,
					'rooster-lms-registration-consents'
				)
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Save form', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => self::EDITOR_FORM,
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	private const EDITOR_FORM = 'rooster-lms-registration-form-editor';

	private static function in_form( string $html ): string {
		return (string) preg_replace( '/<(input|select|textarea)\b(?![^>]*\bform=)/', '<$1 form="' . self::EDITOR_FORM . '"', $html );
	}

	private function notice(): string {
		$free = AdminRequest::notice();
		if ( '' !== $free ) {
			return Notices::html( $free, AdminRequest::notice_counts() );
		}
		$key = AdminRequest::key( self::NOTICE_ARG );
		if ( '' === $key ) {
			return '';
		}
		$ok    = array(
			'saved'         => __( 'Registration settings saved.', 'rooster-lms' ),
			'page_created'  => __( 'Registration page created.', 'rooster-lms' ),
			'page_exists'   => __( 'A registration page is chosen already.', 'rooster-lms' ),
			'form_saved'    => __( 'Registration form saved.', 'rooster-lms' ),
			'form_archived' => __( 'Registration form archived.', 'rooster-lms' ),
		);
		$fail  = array(
			'invalid_name'     => __( 'Give the form a name.', 'rooster-lms' ),
			'invalid_redirect' => __( 'The page to go to must be a page of this site.', 'rooster-lms' ),
			'invalid_default'  => __( 'The default form cannot be archived.', 'rooster-lms' ),
		);
		$good  = isset( $ok[ $key ] );
		$text  = $ok[ $key ] ?? ( $fail[ $key ] ?? __( 'That did not work. Please try again.', 'rooster-lms' ) );
		$class = $good ? 'notice-success' : 'notice-error';
		return '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	private function fields_for( string $action, int $id = 0 ): string {
		return '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">'
			. wp_nonce_field( $action, '_wpnonce', true, false );
	}

	private function verify( string $action ): int {
		if ( ! current_user_can( AdminModule::SETTINGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		AdminRequest::check_referer( $action );
		return AdminRequest::posted_int( 'id' );
	}

	private function back( string $notice, array $args = array() ): void {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array_filter( $args, static fn( $v ): bool => null !== $v ) + array( self::NOTICE_ARG => $notice ) ) ) );
		Urls::halt();
	}
}
