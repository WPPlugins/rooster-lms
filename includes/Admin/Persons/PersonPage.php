<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonFlags;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonService;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\SocialKind;
use RoosterLMS\Persons\TextPosts;
use RoosterLMS\Persons\Urls;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\FormTie;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\LibraryTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PersonPage {

	private const FORM = 'rooster-lms-person-editor-form';

	private const SIDE = array( 'person_publish', 'person_account', 'person_org', 'person_privacy', 'person_page' );

	private static bool $detached = false;

	public const SAVE = 'rooster_lms_person_save';

	public const ACTIONS = array( self::SAVE => 'save' );

	public const CV_EDITOR = 'rooster_lms_person_cv';

	private const BLANK_ROWS = 1;

	public function render( int $id ): void {
		$person = $id > 0 ? Services::person_repo()->get( $id ) : null;
		if ( $id > 0 && null === $person ) {
			$back = Ui::button(
				__( 'Back to the persons', 'rooster-lms' ),
				'outline',
				array(
					'href' => PersonsPage::url(),
					'size' => 'sm',
				)
			);
			PersonsPage::open_page(
				'persons',
				array(
					'record'  => __( 'Edit person', 'rooster-lms' ),
					'desc'    => '',
					'actions' => $back,
				),
				false
			);
			Card::open( PersonsPage::PAGE, 'person_missing', array( 'pin' => false ) );
			Card::empty_state( __( 'That person does not exist (any more).', 'rooster-lms' ), '', $back );
			Card::close();
			Page::close();
			return;
		}
		$allowed = null === $person ? PersonsPage::can_add_person() : current_user_can( 'rooster_lms_edit_person', $person->id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
		if ( ! $allowed ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this person.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$lang = NameFields::language();
		$url  = EditLanguage::link( PersonsPage::edit_url( $id ) );
		$site = current_user_can( PersonCaps::SITE_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).

		$parts = null === $person ? array(
			'given_name'  => '',
			'family_name' => '',
			'honorific'   => '',
			'headline'    => '',
		) : Lookup::person_parts( array( $person->id => $person ), $lang )[ $person->id ];
		$header = array(
			'aside' => NameFields::language_bar( $url ),
			'desc'  => __( 'A person\'s profile as the site shows it: name and photo, links, specialities, files and the committees, courses and units they belong to.', 'rooster-lms' ),
		);
		if ( null === $person ) {
			$header['entry'] = 'new_person';
			$header['pin']   = false;
		} else {
			$shown            = Person::full_name( (string) $parts['given_name'], (string) $parts['family_name'] );
			$header['record'] = '' !== trim( $shown ) ? $shown : __( 'Edit person', 'rooster-lms' );
			$header['meta']   = self::state_badge( $person->state );
		}
		PersonsPage::open_page( 'persons', $header, false );
		$notices = PersonsNotice::current() . PersonsPage::apparent_root_notice();
		if ( null !== $person && null === $person->consent_at ) {
			$notices .= \RoosterLMS\Admin\Notices::message_html( 'warning', __( 'No consent date is recorded for this public profile. Record when the person agreed to be shown (Privacy, on the right).', 'rooster-lms' ) );
		}

		$extra = array( 'expect_updated' => null === $person ? '' : $person->updated_at );
		self::$detached = Page::on_board() && method_exists( '\Rooster\Admin\Board', 'band_open' );
		echo wp_kses( FormTie::with_id( AdminPost::form( self::SAVE, $id, $extra, self::FORM ), self::FORM, self::$detached ), Kses::admin() );
		echo wp_kses( NameFields::hidden(), Kses::admin() );
		if ( self::$detached ) {
			echo '</form>';
			\Rooster\Admin\Board::band_open(
				array(
					'cols' => '2:1',
					'key'  => 'person-editor',
				)
			);
		} else {
			echo '<div class="rooster-lms-person-editor" data-rl-person-editor="' . esc_attr( (string) $id ) . '">';
			echo '<div class="rooster-lms-person-editor__main">';
		}
		echo wp_kses( self::in_form( self::name_section( $person, $parts, $notices ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::photo_section( $person ) ), Kses::admin() );
		$this->texts_section( $person, $lang );
		echo wp_kses( self::in_form( self::links_section( $person ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::specialities_section( $person, $lang, $site ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::files_section( $person ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::memberships_section( $person, $lang ) ), Kses::admin() );
		if ( ! self::$detached ) {
			echo '</div><div class="rooster-lms-person-editor__side">';
		}
		echo wp_kses( self::in_form( self::publish_box( $person ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::account_box( $person ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::org_box( $person, $lang, $site ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::privacy_box( $person ) ), Kses::admin() );
		echo wp_kses( self::in_form( self::page_box( $person ) ), Kses::admin() );
		if ( self::$detached ) {
			\Rooster\Admin\Board::band_close();
			self::$detached = false;
		} else {
			echo '</div></div></form>';
		}
		Page::close();
	}

	private static function state_badge( PersonState $state ): string {
		return match ( $state ) {
			PersonState::PUBLISHED => Ui::badge( __( 'Published', 'rooster-lms' ), 'success' ),
			PersonState::ARCHIVED => Ui::badge( __( 'Archived', 'rooster-lms' ) ),
			default => Ui::badge( __( 'Draft', 'rooster-lms' ), 'warning' ),
		};
	}

	private static function open( string $card ): string {
		$opts = array(
			'pin'   => false,
			'class' => 'rooster-lms-person-editor__section',
		);
		if ( self::$detached ) {
			$opts['col'] = in_array( $card, self::SIDE, true ) ? 2 : 1;
		}
		return Card::open_html( PersonsPage::PAGE, $card, $opts );
	}

	private static function in_form( string $html ): string {
		return self::$detached ? FormTie::tie( $html, self::FORM ) : $html;
	}

	private static function name_section( ?Person $person, array $parts, string $notices = '' ): string {
		$slug = null === $person ? '' : $person->slug;
		$follows = NameFields::edits_stored() && ( null === $person || Slug::follows( $slug, $person->given_name . ' ' . $person->family_name, PersonService::SLUG_MAX, '-' ) );
		$base    = trailingslashit( home_url( '/' . Urls::base() ) );
		$html    = self::open( 'person_name' ) . $notices;
		$html   .= '<div class="rooster-lms-person-editor__names">';
		$fields  = array(
			'honorific'   => array( __( 'Honorific', 'rooster-lms' ), PersonService::HONORIFIC_MAX, __( 'e.g. Dr, Prof.', 'rooster-lms' ) ),
			'given_name'  => array( __( 'Given name', 'rooster-lms' ), PersonService::NAME_MAX, '' ),
			'family_name' => array( __( 'Family name', 'rooster-lms' ), PersonService::NAME_MAX, '' ),
		);
		foreach ( $fields as $field => $spec ) {
			$html .= Fields::field(
				$spec[0],
				'rl-person-' . $field,
				'<input type="text" id="rl-person-' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( $parts[ $field ] ) . '" maxlength="' . esc_attr( (string) $spec[1] ) . '" dir="auto" data-rl-name="' . esc_attr( $field ) . '"'
				. ( 'family_name' === $field ? ' required' : '' ) . ( '' !== $spec[2] ? ' placeholder="' . esc_attr( $spec[2] ) . '"' : '' ) . ' />'
			);
		}
		$html .= '</div>';
		$public = null !== $person && $person->is_published() && $person->has_page();
		$html  .= '<div class="rooster-lms-person-editor__slug" data-rl-slug-box data-rl-slug-max="' . esc_attr( (string) PersonService::SLUG_MAX ) . '" data-rl-slug-follows="' . ( $follows ? '1' : '0' ) . '"' . ( $public ? ' data-rl-slug-stored="' . esc_attr( $slug ) . '"' : '' ) . '>';
		$html .= '<p class="rooster-lms-person-editor__address"><span>' . esc_html__( 'Address:', 'rooster-lms' ) . '</span> <code dir="ltr">' . esc_html( $base ) . '<span data-rl-slug-preview>' . esc_html( $slug ) . '</span>/</code> '
			. '<button type="button" class="button-link" data-rl-slug-edit aria-controls="rl-person-slug" aria-expanded="false">' . esc_html__( 'Edit', 'rooster-lms' ) . '</button></p>';
		$html  .= Fields::field(
			__( 'Slug', 'rooster-lms' ),
			'rl-person-slug',
			'<input type="text" id="rl-person-slug" name="slug" value="' . esc_attr( $slug ) . '" maxlength="' . esc_attr( (string) PersonService::SLUG_MAX ) . '" class="regular-text code" dir="ltr" data-rl-slug aria-describedby="rl-person-slug-help" />',
			__( 'The page address follows the name until you change it here. Every language uses the same slug.', 'rooster-lms' ),
			array( 'data-rl-slug-field' => '' )
		);
		if ( $public ) {
			$html .= '<p class="description rooster-lms-person-editor__slug-moved" data-rl-slug-moved role="status" hidden>' . esc_html__( 'This person is published: saving changes their page\'s address. The old address keeps leading to the new one while the page is shown.', 'rooster-lms' ) . '</p>';
		}
		$html .= '</div>';
		$html .= Fields::field(
			__( 'Headline', 'rooster-lms' ),
			'rl-person-headline',
			'<input type="text" id="rl-person-headline" name="headline" value="' . esc_attr( $parts['headline'] ) . '" maxlength="' . esc_attr( (string) PersonService::HEADLINE_MAX ) . '" class="regular-text" dir="auto" aria-describedby="rl-person-headline-help" />',
			__( 'One line: position and affiliation, e.g. "Professor of Cardiology, University of Athens".', 'rooster-lms' )
		);
		return $html . Card::close_html();
	}

	private static function photo_section( ?Person $person ): string {
		$photo   = null === $person ? 0 : (int) $person->photo_id;
		$preview = $photo > 0 ? wp_get_attachment_image(
			$photo,
			'thumbnail',
			false,
			array(
				'alt'   => '',
				'class' => 'rooster-lms-person-editor__photo',
			)
		) : '';
		$html    = self::open( 'person_photo' );
		$html   .= '<div class="rooster-lms-media-field" data-rl-media="image" data-rl-media-title="' . esc_attr__( 'Choose the photo', 'rooster-lms' ) . '" data-rl-media-button="' . esc_attr__( 'Use this photo', 'rooster-lms' ) . '">';
		$html   .= '<input type="hidden" name="photo_id" value="' . esc_attr( (string) $photo ) . '" data-rl-media-id />';
		$html   .= '<div class="rooster-lms-media-field__preview" data-rl-media-preview>' . $preview . '</div>';
		$html   .= '<p>' . Ui::button( __( 'Choose photo', 'rooster-lms' ), 'secondary', array( 'data-rl-media-choose' => '' ) ) . ' '
			. '<button type="button" class="button-link button-link-delete" data-rl-media-remove' . ( $photo > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove photo', 'rooster-lms' ) . '</button></p>';
		$note    = null !== $person && null !== $person->user_id && 0 === $photo
			? __( 'No photo: the linked account\'s avatar is shown instead.', 'rooster-lms' )
			: __( 'A square photo works best: the blocks crop it to a circle or a rounded square.', 'rooster-lms' );
		$html   .= ( null !== $person && null !== $person->user_id && 0 === $photo ? '<p class="rooster-lms-muted">' . esc_html( $note ) . '</p>' : Ui::guidance( $note, array( 'question' => __( 'Which photo works best?', 'rooster-lms' ) ) ) ) . '</div>';
		$focus = null === $person ? 50 : $person->photo_focus;
		$html .= Fields::field(
			__( 'Focal point', 'rooster-lms' ),
			'rl-person-photo-focus',
			'<input type="number" id="rl-person-photo-focus" name="photo_focus" value="' . esc_attr( (string) $focus ) . '" min="0" max="100" step="1" class="small-text" aria-describedby="rl-person-photo-focus-help" /> %',
			__( 'Where the person stands in the photo, from 0 (left edge) to 100 (right edge). A narrow crop keeps this point in view.', 'rooster-lms' )
		);
		return $html . Card::close_html();
	}

	private function texts_section( ?Person $person, string $lang ): void {
		$texts = array(
			'summary' => '',
			'cv'      => '',
			'lang'    => $lang,
		);
		if ( null !== $person ) {
			try {
				$texts = Services::person_texts()->texts( array( $person->id ), $lang )[ $person->id ] ?? $texts;
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		$from    = static fn( string $field ): string => (string) ( $texts[ $field . '_lang' ] ?? $texts['lang'] );
		$falls   = static fn( string $field ): bool => '' !== trim( (string) $texts[ $field ] ) && '' !== $from( $field ) && $from( $field ) !== $lang;
		$s_falls = $falls( 'summary' );
		$c_falls = $falls( 'cv' );
		echo wp_kses( self::open( 'person_texts' ), Kses::admin() );
		echo wp_kses( self::in_form( '<input type="hidden" name="texts_present" value="1" />' ), Kses::admin() );
		$s_note = '';
		$c_note = '';
		if ( $s_falls && $c_falls ) {
			/* translators: %s: language name. */
			$s_note = sprintf( __( 'Not translated yet: the %s text is shown on the page until you write this language\'s here.', 'rooster-lms' ), Names::native_name( $from( 'summary' ) ) );
		} elseif ( $s_falls ) {
			/* translators: %s: language name. */
			$s_note = sprintf( __( 'Not translated yet: the %s summary is shown on the page until you write this language\'s here.', 'rooster-lms' ), Names::native_name( $from( 'summary' ) ) );
		} elseif ( $c_falls ) {
			/* translators: %s: language name. */
			$c_note = sprintf( __( 'Not translated yet: the %s CV is shown on the page until you write this language\'s here.', 'rooster-lms' ), Names::native_name( $from( 'cv' ) ) );
		}
		$summary = $s_falls ? '' : (string) $texts['summary'];
		$cv      = $c_falls ? '' : (string) $texts['cv'];
		$cv_help = __( 'Paragraphs, headings, bold, italic, lists, quotes and links; no images or shortcodes.', 'rooster-lms' );
		$note    = static fn( string $text ): string => '' !== $text ? '<br /><span class="rooster-lms-fallback-note">' . esc_html( $text ) . '</span>' : '';
		$kit = Ui::kit_field(
			__( 'Summary', 'rooster-lms' ),
			'<textarea id="rl-person-summary" name="summary" rows="3" class="large-text" maxlength="' . (int) TextPosts::SUMMARY_MAX . '" dir="auto" data-rl-counter aria-describedby="rl-person-summary-help">' . esc_textarea( $summary ) . '</textarea>',
			array(
				'for'       => 'rl-person-summary',
				'help_html' => esc_html__( 'A few sentences shown on cards (at most 500 characters).', 'rooster-lms' ) . $note( $s_note ),
			)
		);
		if ( null !== $kit ) {
			$cv_row = explode(
				'<!--rl-cv-editor-->',
				Ui::kit_fields(
					$kit . Ui::kit_field(
						__( 'CV', 'rooster-lms' ),
						'<!--rl-cv-editor-->',
						array(
							'id'        => 'rl-person-cv',
							'help_html' => esc_html( $cv_help ) . $note( $c_note ),
						)
					)
				)
			);
			echo wp_kses( self::in_form( $cv_row[0] ), Kses::admin() );
			self::cv_editor( $cv );
			echo wp_kses( self::in_form( $cv_row[1] ?? '' ), Kses::admin() );
			echo wp_kses( Card::close_html(), Kses::admin() );
			return;
		}
		printf(
			'<p class="rooster-lms-field"><label for="rl-person-summary">%1$s</label><textarea id="rl-person-summary" name="summary" rows="3" class="large-text" maxlength="%2$d" dir="auto" data-rl-counter aria-describedby="rl-person-summary-help">%3$s</textarea><span class="description" id="rl-person-summary-help">%4$s</span>%5$s</p>',
			esc_html__( 'Summary', 'rooster-lms' ),
			(int) TextPosts::SUMMARY_MAX,
			esc_textarea( $summary ),
			esc_html__( 'A few sentences shown on cards (at most 500 characters).', 'rooster-lms' ),
			'' !== $s_note ? '<span class="description rooster-lms-fallback-note">' . esc_html( $s_note ) . '</span>' : ''
		);
		echo '<p class="rooster-lms-field__label" id="rl-person-cv-label">' . esc_html__( 'CV', 'rooster-lms' ) . '</p>';
		self::cv_editor( $cv );
		echo '<p class="description">' . esc_html( $cv_help ) . '</p>';
		if ( '' !== $c_note ) {
			echo '<p class="description rooster-lms-fallback-note">' . esc_html( $c_note ) . '</p>';
		}
		echo wp_kses( Card::close_html(), Kses::admin() );
	}

	private static function cv_editor( string $cv ): void {
		$tie = static fn( $html ): string => self::in_form( (string) $html );
		if ( self::$detached ) {
			add_filter( 'the_editor', $tie );
		}
		echo '<label for="' . esc_attr( self::CV_EDITOR ) . '" class="screen-reader-text">' . esc_html__( 'CV', 'rooster-lms' ) . '</label>';
		wp_editor(
			$cv,
			self::CV_EDITOR,
			array(
				'textarea_name' => 'cv',
				'textarea_rows' => 12,
				'media_buttons' => false,
				'teeny'         => false,
				'quicktags'     => array( 'buttons' => 'strong,em,link,block,ul,ol,li,close' ),
				'tinymce'       => array(
					'toolbar1'      => 'formatselect,bold,italic,bullist,numlist,blockquote,link,unlink,undo,redo',
					'toolbar2'      => '',
					'block_formats' => __( 'Paragraph', 'rooster-lms' ) . '=p;' . __( 'Heading 3', 'rooster-lms' ) . '=h3;' . __( 'Heading 4', 'rooster-lms' ) . '=h4',
				),
			)
		);
		remove_filter( 'the_editor', $tie );
	}

	private static function links_section( ?Person $person ): string {
		$kinds = array();
		foreach ( SocialKind::cases() as $kind ) {
			$kinds[ $kind->value ] = $kind->label();
		}
		$links = null === $person ? array() : $person->links;
		$html  = self::open( 'person_links' );
		$html .= '<input type="hidden" name="social_present" value="1" />';
		$html .= '<div class="rooster-lms-repeater" data-rl-repeater="links" data-rl-max="' . esc_attr( (string) SocialKind::MAX ) . '">';
		$rows  = '';
		$key   = 0;
		foreach ( $links as $link ) {
			$rows .= self::link_row( (string) $key++, $kinds, (string) $link['kind'], (string) $link['url'] );
		}
		$blank = count( $links ) < SocialKind::MAX ? self::BLANK_ROWS : 0;
		for ( $i = 0; $i < $blank; $i++ ) {
			$rows .= self::link_row( (string) $key++, $kinds, SocialKind::WEBSITE->value, '' );
		}
		$html .= LibraryTable::editable(
			array( new Column( 'kind', __( 'Kind', 'rooster-lms' ) ), new Column( 'address', __( 'Address', 'rooster-lms' ) ), new Column( 'actions', __( 'Actions', 'rooster-lms' ), sr_only: true ) ),
			$rows,
			self::link_row( '__key__', $kinds, SocialKind::WEBSITE->value, '' ),
			__( 'Links', 'rooster-lms' ),
			'rooster-lms-repeater__table'
		);
		$html .= '<p>' . Ui::button( __( 'Add link', 'rooster-lms' ), 'secondary', array( 'data-rl-add' => '' ) ) . '</p></div>';
		$html .= Ui::guidance( __( 'Web addresses only (https://…). They are shown as icons with their names, in this order.', 'rooster-lms' ), array( 'question' => __( 'Which addresses can I add?', 'rooster-lms' ) ) );
		return $html . Card::close_html();
	}

	private static function link_row( string $key, array $kinds, string $kind, string $url ): string {
		$name = __( 'link', 'rooster-lms' );
		return '<tr data-rl-row><td>' . Fields::select( 'links[' . $key . '][kind]', '', $kinds, $kind, array( 'aria-label' => __( 'Kind of link', 'rooster-lms' ) ) ) . '</td>'
			. '<td><input type="url" name="' . esc_attr( 'links[' . $key . '][url]' ) . '" value="' . esc_attr( $url ) . '" class="large-text code" dir="ltr" placeholder="https://" aria-label="' . esc_attr__( 'Address of the link', 'rooster-lms' ) . '" /></td>'
			. '<td>' . Fields::row_buttons( $name ) . '</td></tr>';
	}

	private static function specialities_section( ?Person $person, string $lang, bool $site ): string {
		$chosen  = null === $person ? array() : ( Services::person_repo()->tags_of( array( $person->id ) )[ $person->id ] ?? array() );
		$options = Lookup::vocab_options( Vocabulary::TAG, $lang );
		$missing = array_diff( $chosen, array_keys( $options ) );
		if ( array() !== $missing ) {
			foreach ( Services::person_vocabularies()->names( Vocabulary::TAG, $missing, $lang ) as $tid => $tname ) {
				/* translators: %s: name of an archived item. */
				$options[ $tid ] = sprintf( __( '%s (archived)', 'rooster-lms' ), $tname );
			}
		}
		$html  = self::open( 'person_tags' );
		$html .= '<input type="hidden" name="tags_present" value="1" />';
		$html .= Fields::field(
			__( 'Specialities', 'rooster-lms' ),
			'rl-person-tags-select',
			Fields::select(
				'tags[]',
				'rl-person-tags-select',
				$options,
				$chosen,
				array(
					'multiple'         => '',
					'data-rl-combo'    => 'tags',
					'data-placeholder' => __( 'Type to find a speciality', 'rooster-lms' ),
					'aria-describedby' => 'rl-person-tags-help',
				)
			)
		);
		if ( $site ) {
			$html .= Fields::field( __( 'New specialities', 'rooster-lms' ), 'rl-person-new-tags', '<input type="text" id="rl-person-new-tags" name="new_tags" maxlength="500" class="regular-text" dir="auto" data-rl-new-tags />' );
		}
		$html .= Ui::guidance( $site ? __( 'Type a new speciality (several separated by commas) to create it. The site\'s list of specialities is on the Specialities tab.', 'rooster-lms' ) : __( 'The site\'s list of specialities is kept by the administrators.', 'rooster-lms' ), array( 'id' => 'rl-person-tags-help', 'question' => __( 'How do I add a speciality?', 'rooster-lms' ) ) );
		return $html . Card::close_html();
	}

	private static function files_section( ?Person $person ): string {
		$files = null === $person ? array() : ( Services::person_repo()->files_of( array( $person->id ) )[ $person->id ] ?? array() );
		$html  = self::open( 'person_files' );
		$html .= '<input type="hidden" name="files_present" value="1" />';
		$html .= '<div class="rooster-lms-repeater" data-rl-repeater="files" data-rl-max="20">';
		$rows  = '';
		$key   = 0;
		foreach ( $files as $file ) {
			$rows .= self::file_row( (string) $key++, $file->id, (int) $file->attachment_id, $file->url, $file->title );
		}
		for ( $i = 0; $i < self::BLANK_ROWS; $i++ ) {
			$rows .= self::file_row( (string) $key++, 0, 0, '', '' );
		}
		$html .= LibraryTable::editable(
			array( new Column( 'title', __( 'Title', 'rooster-lms' ) ), new Column( 'file', __( 'File or address', 'rooster-lms' ) ), new Column( 'actions', __( 'Actions', 'rooster-lms' ), sr_only: true ) ),
			$rows,
			self::file_row( '__key__', 0, 0, '', '' ),
			__( 'Files', 'rooster-lms' ),
			'rooster-lms-repeater__table'
		);
		$html .= '<p>' . Ui::button( __( 'Add file', 'rooster-lms' ), 'secondary', array( 'data-rl-add' => '' ) ) . '</p></div>';
		$html .= Ui::notice( __( 'Files in the media library are public by their address: anyone with the link can open them.', 'rooster-lms' ), 'warning' );
		return $html . Card::close_html();
	}

	private static function file_row( string $key, int $id, int $attachment, string $url, string $title ): string {
		$prefix = 'files[' . $key . ']';
		$name   = '' !== $title ? $title : __( 'file', 'rooster-lms' );
		$file   = $attachment > 0 ? wp_basename( (string) get_attached_file( $attachment ) ) : '';
		return '<tr data-rl-row><td><input type="hidden" name="' . esc_attr( $prefix . '[id]' ) . '" value="' . esc_attr( (string) $id ) . '" />'
			. '<input type="text" name="' . esc_attr( $prefix . '[title]' ) . '" value="' . esc_attr( $title ) . '" maxlength="190" class="regular-text" dir="auto" aria-label="' . esc_attr__( 'Title of the file', 'rooster-lms' ) . '" /></td>'
			. '<td><div class="rooster-lms-media-field rooster-lms-media-field--file" data-rl-media="file" data-rl-media-title="' . esc_attr__( 'Choose the file', 'rooster-lms' ) . '" data-rl-media-button="' . esc_attr__( 'Use this file', 'rooster-lms' ) . '">'
			. '<input type="hidden" name="' . esc_attr( $prefix . '[attachment_id]' ) . '" value="' . esc_attr( (string) $attachment ) . '" data-rl-media-id />'
			. '<span data-rl-media-preview>' . esc_html( $file ) . '</span> '
			. Ui::button(
				__( 'Media file', 'rooster-lms' ),
				'secondary',
				array(
					'size'                 => 'sm',
					'data-rl-media-choose' => '',
				)
			) . ' '
			. '<button type="button" class="button-link button-link-delete" data-rl-media-remove' . ( $attachment > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove file', 'rooster-lms' ) . '</button></div>'
			. '<input type="url" name="' . esc_attr( $prefix . '[url]' ) . '" value="' . esc_attr( $url ) . '" class="regular-text code" dir="ltr" placeholder="https://" aria-label="' . esc_attr__( 'Or the file\'s address', 'rooster-lms' ) . '" /></td>'
			. '<td>' . Fields::row_buttons( $name ) . '</td></tr>';
	}

	private static function memberships_section( ?Person $person, string $lang ): string {
		$links = null === $person ? array() : Services::person_repo()->links_of( $person->id );
		$roles = Lookup::vocab_options( Vocabulary::ROLE, $lang );
		$by    = array();
		foreach ( $links as $link ) {
			$by[ $link->target_type->value ][] = $link->target_id;
		}
		$names = array();
		foreach ( $by as $type => $ids ) {
			$names[ $type ] = Lookup::target_names( PersonTarget::from( (int) $type ), $ids, $lang );
		}
		$today = wp_date( 'Y-m-d' );
		$html  = self::open( 'person_memberships' );
		$html .= '<input type="hidden" name="links_present" value="1" /><input type="hidden" name="links_expect" value="' . esc_attr( LinkService::hash( $links ) ) . '" />';
		$html .= Ui::guidance( __( 'Committees, organisations, units, courses, lessons and categories this person is shown with. The order on each is set there (the committee\'s members, the course\'s Persons tile).', 'rooster-lms' ), array( 'question' => __( 'Where is each order set?', 'rooster-lms' ) ) );
		$html .= '<div class="rooster-lms-links-table" data-rl-links>';
		$rows = '';
		foreach ( array_values( $links ) as $i => $link ) {
			$target = (string) ( $names[ $link->target_type->value ][ $link->target_id ] ?? '#' . $link->target_id );
			$rows  .= self::membership_row( (string) $i, $link->target_type, $link->target_id, $target, $roles, $link, $today );
		}
		$html .= LibraryTable::editable(
			array(
				new Column( 'target', __( 'Shown with', 'rooster-lms' ) ),
				new Column( 'role', _x( 'Role', 'person role', 'rooster-lms' ) ),
				new Column( 'label', __( 'Label', 'rooster-lms' ) ),
				new Column( 'from', __( 'From', 'rooster-lms' ) ),
				new Column( 'until', __( 'Until', 'rooster-lms' ) ),
				new Column( 'status', __( 'Status', 'rooster-lms' ) ),
				new Column( 'actions', __( 'Actions', 'rooster-lms' ), sr_only: true ),
			),
			$rows,
			self::membership_row( '__key__', PersonTarget::COMMITTEE, 0, '', $roles, null, $today ),
			__( 'Shown with', 'rooster-lms' )
		);
		$html .= '<p class="rooster-lms-muted" data-rl-empty' . ( array() === $links ? '' : ' hidden' ) . '>' . esc_html__( 'Not shown anywhere yet.', 'rooster-lms' ) . '</p>';
		$html .= self::add_link_fieldset( $roles, $lang );
		$html .= '</div>';
		return $html . Card::close_html();
	}

	private static function membership_row( string $key, PersonTarget $type, int $target, string $name, array $roles, ?PersonLink $link, string $today ): string {
		$prefix = 'person_links[' . $key . ']';
		$former = null !== $link && $link->is_former( $today );
		$html   = '<tr data-rl-row' . ( $former ? ' class="is-former"' : '' ) . '><td>'
			. '<input type="hidden" name="' . esc_attr( $prefix . '[target_type]' ) . '" value="' . esc_attr( $type->slug() ) . '" data-rl-field="target_type" />'
			. '<input type="hidden" name="' . esc_attr( $prefix . '[target_id]' ) . '" value="' . esc_attr( (string) $target ) . '" data-rl-field="target_id" />'
			. '<span class="rooster-lms-muted" data-rl-field="type_label">' . esc_html( $type->label() ) . '</span><br /><strong data-rl-field="name">' . esc_html( $name ) . '</strong>';
		if ( $former ) {
			$html .= ' ' . ( Ui::kit_badge( __( 'Former', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--secondary">' . esc_html__( 'Former', 'rooster-lms' ) . '</span>' );
		}
		$html .= '</td>' . Fields::link_cells( $prefix, $roles, null === $link ? 0 : $link->role_id, null === $link ? '' : $link->label, $link?->starts_on, $link?->ends_on, null === $link ? LinkState::ACTIVE : $link->state, '' !== $name ? $name : __( 'link', 'rooster-lms' ) );
		/* translators: %s: name of a committee, course … */
		$remove = sprintf( __( 'Remove the link to %s', 'rooster-lms' ), '' !== $name ? $name : __( 'link', 'rooster-lms' ) );
		$html .= '<td>' . Ui::check( '<input type="checkbox" name="' . esc_attr( $prefix . '[remove]' ) . '" value="1" data-rl-remove-check />', '<span aria-hidden="true">' . esc_html__( 'Remove', 'rooster-lms' ) . '</span><span class="screen-reader-text">' . esc_html( $remove ) . '</span>', array( 'class' => 'rooster-lms-remove-check' ) ) . '</td></tr>';
		return $html;
	}

	private static function add_link_fieldset( array $roles, string $lang ): string {
		$pickers = array(
			PersonTarget::COMMITTEE->slug() => Lookup::committee_options( $lang ),
			PersonTarget::ORG->slug()       => Lookup::org_options( $lang, true ),
			PersonTarget::ORG_UNIT->slug()  => Lookup::unit_options( $lang ),
			PersonTarget::COURSE->slug()    => Lookup::content_options( PersonTarget::COURSE, $lang ),
			PersonTarget::LESSON->slug()    => Lookup::content_options( PersonTarget::LESSON, $lang ),
			PersonTarget::CATEGORY->slug()  => Lookup::category_options( $lang ),
		);
		$pickers = array_filter( $pickers, static fn( array $o ): bool => array() !== $o );
		if ( array() === $pickers ) {
			return '';
		}
		$types = array();
		foreach ( array_keys( $pickers ) as $slug ) {
			$types[ $slug ] = PersonTarget::from_slug( (string) $slug )->label();
		}
		$html  = '<fieldset class="rooster-lms-add-link" data-rl-add-link><legend>' . esc_html__( 'Add a membership or link', 'rooster-lms' ) . '</legend>';
		$html .= Fields::field( __( 'Show this person with', 'rooster-lms' ), 'rl-add-link-type', Fields::select( 'person_links_add[target_type]', 'rl-add-link-type', array( '' => __( 'Choose…', 'rooster-lms' ) ) + $types, '', array( 'data-rl-add-type' => '' ) ) );
		foreach ( $pickers as $slug => $options ) {
			$type  = PersonTarget::from_slug( (string) $slug );
			$html .= Fields::field( $type->label(), 'rl-add-link-' . $slug, Fields::select( 'person_links_add[' . $slug . ']', 'rl-add-link-' . $slug, array( '' => __( 'Choose…', 'rooster-lms' ) ) + $options, '', array( 'data-rl-add-target' => (string) $slug ) ), '', array( 'data-rl-add-picker' => (string) $slug ) );
		}
		$html .= Fields::field( _x( 'Role', 'person role', 'rooster-lms' ), 'rl-add-link-role', Fields::select( 'person_links_add[role_id]', 'rl-add-link-role', array( 0 => __( 'No role', 'rooster-lms' ) ) + $roles, 0 ) );
		$html .= Fields::field( __( 'Label', 'rooster-lms' ), 'rl-add-link-label', '<input type="text" id="rl-add-link-label" name="person_links_add[label]" maxlength="190" class="regular-text" dir="auto" aria-describedby="rl-add-link-label-help" />', __( 'Optional: wording shown instead of the role, e.g. "Scientific advisor".', 'rooster-lms' ) );
		$html .= Ui::kit_markup()
			? Fields::field( __( 'From', 'rooster-lms' ), 'rl-add-link-from', '<input type="date" class="rooster-admin-input" id="rl-add-link-from" name="person_links_add[starts_on]" />' )
				. Fields::field( __( 'Until', 'rooster-lms' ), 'rl-add-link-until', '<input type="date" class="rooster-admin-input" id="rl-add-link-until" name="person_links_add[ends_on]" />' )
			: '<p class="rooster-lms-field"><label for="rl-add-link-from">' . esc_html__( 'From', 'rooster-lms' ) . '</label><input type="date" id="rl-add-link-from" name="person_links_add[starts_on]" /> <label for="rl-add-link-until">' . esc_html__( 'Until', 'rooster-lms' ) . '</label><input type="date" id="rl-add-link-until" name="person_links_add[ends_on]" /></p>';
		$html .= Ui::guidance( __( 'Saved with the person. Former memberships stay listed with their dates.', 'rooster-lms' ), array( 'question' => __( 'When is it saved?', 'rooster-lms' ) ) );
		return $html . '</fieldset>';
	}

	private static function publish_box( ?Person $person ): string {
		$state  = null === $person ? PersonState::DRAFT : $person->state;
		$states = array(
			PersonState::PUBLISHED->slug() => __( 'Published', 'rooster-lms' ),
			PersonState::DRAFT->slug()     => __( 'Draft', 'rooster-lms' ),
		);
		if ( PersonState::ARCHIVED === $state ) {
			$states[ PersonState::ARCHIVED->slug() ] = __( 'Archived', 'rooster-lms' );
		}
		$html  = self::open( 'person_publish' );
		$html .= Fields::field( __( 'Status', 'rooster-lms' ), 'rl-person-state', Fields::select( 'state', 'rl-person-state', $states, $state->slug() ) );
		$html .= '<p class="description">' . esc_html__( 'Only published persons are shown on the site.', 'rooster-lms' ) . '</p>';
		if ( null !== $person ) {
			$name    = Person::full_name( $person->given_name, $person->family_name );
			$actions = PersonsPage::row_actions( $person, $name );
			$html   .= \RoosterLMS\Admin\RowActions::buttons( array_values( array_filter( $actions, static fn( array $a ): bool => in_array( $a['key'] ?? '', array( 'archive', 'restore', 'delete' ), true ) ) ) );
		}
		$html .= Card::footer_html() . Ui::button( null === $person ? __( 'Add person', 'rooster-lms' ) : __( 'Save person', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) );
		return $html . Card::close_html();
	}

	private static function account_box( ?Person $person ): string {
		$user = null === $person ? 0 : (int) $person->user_id;
		$html = self::open( 'person_account' );
		if ( current_user_can( 'list_users' ) ) {
			$options = array( 0 => __( 'No account', 'rooster-lms' ) );
			$users   = get_users(
				array(
					'number'  => 200,
					'orderby' => 'display_name',
					'fields'  => array( 'ID', 'display_name' ),
				)
			);
			foreach ( $users as $u ) {
				/* translators: 1: display name, 2: user ID. */
				$options[ (int) $u->ID ] = sprintf( __( '%1$s (#%2$d)', 'rooster-lms' ), (string) $u->display_name, (int) $u->ID );
			}
			if ( $user > 0 && ! isset( $options[ $user ] ) ) {
				$account = get_userdata( $user );
				/* translators: 1: display name, 2: user ID. */
				$options[ $user ] = sprintf( __( '%1$s (#%2$d)', 'rooster-lms' ), false === $account ? '' : (string) $account->display_name, $user );
			}
			$html .= '<input type="hidden" name="account_present" value="1" />';
			$html .= Fields::field(
				__( 'Link to an existing user', 'rooster-lms' ),
				'rl-person-user',
				Fields::select(
					'user_id',
					'rl-person-user',
					$options,
					$user,
					\RoosterLMS\UI\Ui::search_attrs( rest_url( 'wp/v2/users?context=edit&per_page=20&_fields=id,name&search={q}' ) )
				)
			);
		} elseif ( $user > 0 ) {
			/* translators: %d: user ID. */
			$html .= '<p>' . esc_html( sprintf( __( 'Linked to account #%d.', 'rooster-lms' ), $user ) ) . '</p>';
		} else {
			$html .= '<p class="rooster-lms-muted">' . esc_html__( 'Not linked to an account.', 'rooster-lms' ) . '</p>';
		}
		$html .= Ui::guidance( __( 'Optional. A linked account\'s course lines show this profile\'s photo and page. Linking gives the account no rights.', 'rooster-lms' ), array( 'question' => __( 'What does linking do?', 'rooster-lms' ) ) );
		if ( current_user_can( 'create_users' ) ) {
			$html .= '<p><a href="' . esc_url( admin_url( 'user-new.php' ) ) . '">' . esc_html__( 'Add a new user in WordPress', 'rooster-lms' ) . '</a></p>';
		}
		return $html . Card::close_html();
	}

	private static function org_box( ?Person $person, string $lang, bool $site ): string {
		$current = null === $person ? 0 : (int) $person->org_id;
		$options = $site ? array( 0 => __( 'Site-wide (no organisation)', 'rooster-lms' ) ) : array();
		$options = $options + Lookup::org_options( $lang, true );
		if ( $current > 0 && ! isset( $options[ $current ] ) ) {
			$options[ $current ] = (string) ( Services::org_repo()->names( array( $current ), $lang )[ $current ] ?? '#' . $current );
		}
		$html  = self::open( 'person_org' );
		$html .= Fields::field( __( 'Organisation', 'rooster-lms' ), 'rl-person-org-select', Fields::select( 'org_id', 'rl-person-org-select', $options, $current ), __( 'Its managers may edit this person. It is a filter of the list too; the person can be shown with any organisation.', 'rooster-lms' ) );
		return $html . Card::close_html();
	}

	private static function privacy_box( ?Person $person ): string {
		$email   = null === $person ? '' : (string) $person->email;
		$consent = null === $person || null === $person->consent_at ? '' : (string) wp_date( 'Y-m-d', (int) strtotime( $person->consent_at . ' UTC' ) );
		$flags   = null === $person ? PersonFlags::DEFAULT : $person->flags;
		$html    = self::open( 'person_privacy' );
		$html   .= Fields::field( __( 'Contact e-mail (never shown)', 'rooster-lms' ), 'rl-person-email', '<input type="email" id="rl-person-email" name="email" value="' . esc_attr( $email ) . '" maxlength="190" class="regular-text" dir="ltr" />' );
		$html   .= Fields::field(
			__( 'Agreed to be shown on', 'rooster-lms' ),
			'rl-person-consent',
			'<input type="date"' . ( Ui::kit_markup() ? ' class="rooster-admin-input"' : '' ) . ' id="rl-person-consent" name="consent_on" value="' . esc_attr( $consent ) . '" data-rl-consent /> '
			. Ui::button(
				__( 'Today', 'rooster-lms' ),
				'secondary',
				array(
					'data-rl-today'       => 'rl-person-consent',
					'data-rl-today-value' => (string) wp_date( 'Y-m-d' ),
				)
			)
		);
		$html   .= '<input type="hidden" name="flags_present" value="1" />';
		$html   .= Ui::checks(
			Ui::check( '<input type="checkbox" name="has_page" value="1"' . checked( ( $flags & PersonFlags::HAS_PAGE ) !== 0, true, false ) . ' />', esc_html__( 'Has a public page', 'rooster-lms' ) )
			. Ui::check( '<input type="checkbox" name="noindex" value="1"' . checked( ( $flags & PersonFlags::NOINDEX ) !== 0, true, false ) . ' />', esc_html__( 'Hide the page from search engines', 'rooster-lms' ) ),
			array( 'inline' => true )
		);
		$html   .= Ui::guidance( __( 'The e-mail lets the privacy tools find this profile. Without a page, the person is still shown in lists.', 'rooster-lms' ), array( 'question' => __( 'What are these for?', 'rooster-lms' ) ) );
		return $html . Card::close_html();
	}

	private static function page_box( ?Person $person ): string {
		if ( null === $person || ! $person->is_published() || ! $person->has_page() ) {
			return '';
		}
		$html  = self::open( 'person_page' ) . '<ul class="rooster-lms-person-editor__pages">';
		$langs = Names::languages();
		foreach ( array() === $langs ? array( '' ) : $langs as $lang ) {
			$label = '' === $lang || count( $langs ) < 2 ? __( 'View page', 'rooster-lms' ) : sprintf( /* translators: %s: language name. */ __( 'View page (%s)', 'rooster-lms' ), Names::native_name( $lang ) );
			$html .= '<li><a href="' . esc_url( Urls::profile( $person->slug, $lang ) ) . '"' . ( '' !== $lang ? ' hreflang="' . esc_attr( $lang ) . '"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return $html . '</ul>' . Card::close_html();
	}

	public function save(): void {
		$id     = AdminPost::verify( self::SAVE, PersonsPage::CAP );
		$person = $id > 0 ? Services::person_repo()->get( $id ) : null;
		$org    = Request::posted_has( 'org_id' ) ? Request::posted_int( 'org_id' ) : 0;
		$may    = null !== $person ? current_user_can( 'rooster_lms_edit_person', $id ) : current_user_can( 'rooster_lms_create_person', $org ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capabilities (Persons\PersonCaps).
		if ( ( $id > 0 && null === $person ) || ! $may ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$saved = $id;
		$key   = PersonsPage::attempt(
			static function () use ( $person, &$saved ): string {
				$saved = self::save_person( $person, AdminPost::actor() );
				return null === $person ? 'person_created' : 'person_saved';
			}
		);
		$url   = EditLanguage::back( PersonsPage::edit_url( $saved ) );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( $url, $key ) ) );
		exit;
	}

	public static function save_person( ?Person $person, \RoosterLMS\Domain\Actor $actor ): int {
		$lang = NameFields::posted_language();
		$data = self::posted_data( $person, $actor );
		if ( null === $person ) {
			$saved = Services::persons()->create( $data, $actor, $lang );
		} else {
			$saved = Services::persons()->update( $person->id, $data, $actor, $lang, Request::posted_text( 'expect_updated', 19 ) );
		}
		if ( Request::posted_flag( 'links_present' ) ) {
			$rows    = Fields::posted_person_rows( 'person_links' );
			$current = null === $person ? array() : Services::person_repo()->links_of( $person->id );
			if ( ! Fields::same( $rows, $current, true ) ) {
				Services::person_links()->replace_for_person( $saved->id, $rows, $actor, null === $person ? '' : Request::posted_text( 'links_expect', 16 ) );
			}
		}
		if ( Request::posted_flag( 'account_present' ) && current_user_can( 'list_users' ) ) {
			$user = max( 0, Request::posted_int( 'user_id' ) );
			if ( $user !== (int) $saved->user_id ) {
				Services::persons()->link_account( $saved->id, $user, $actor );
			}
		}
		return $saved->id;
	}

	public static function posted_data( ?Person $person, \RoosterLMS\Domain\Actor $actor ): array {
		$data = array(
			'given_name'  => Request::posted_text( 'given_name', PersonService::NAME_MAX ),
			'family_name' => Request::posted_text( 'family_name', PersonService::NAME_MAX ),
			'honorific'   => Request::posted_text( 'honorific', PersonService::HONORIFIC_MAX ),
			'headline'    => Request::posted_text( 'headline', PersonService::HEADLINE_MAX ),
		);
		$slug = self::posted_slug( $person, $data['given_name'], $data['family_name'] );
		if ( null !== $slug ) {
			$data['slug'] = $slug;
		}
		if ( Request::posted_has( 'org_id' ) ) {
			$data['org_id'] = max( 0, Request::posted_int( 'org_id' ) );
		}
		if ( Request::posted_has( 'photo_id' ) ) {
			$data['photo_id'] = max( 0, Request::posted_int( 'photo_id' ) );
		}
		if ( Request::posted_has( 'photo_focus' ) ) {
			$data['photo_focus'] = max( 0, min( 100, Request::posted_int( 'photo_focus' ) ) );
		}
		if ( Request::posted_flag( 'social_present' ) ) {
			$data['links'] = self::posted_social_links();
		}
		if ( Request::posted_has( 'email' ) ) {
			$data['email'] = sanitize_email( Request::posted_text( 'email', 190 ) );
		}
		if ( Request::posted_flag( 'flags_present' ) ) {
			$data['flags'] = ( Request::posted_flag( 'has_page' ) ? PersonFlags::HAS_PAGE : 0 ) | ( Request::posted_flag( 'noindex' ) ? PersonFlags::NOINDEX : 0 );
		}
		$state = PersonState::from_slug( Request::posted_key( 'state' ) );
		if ( null !== $state ) {
			$data['state'] = $state->slug();
		}
		if ( Request::posted_has( 'consent_on' ) ) {
			$data['consent_at'] = self::consent_at( Request::posted_text( 'consent_on', 10 ), null === $person ? null : $person->consent_at );
		}
		if ( Request::posted_flag( 'texts_present' ) ) {
			$data['summary'] = TextPosts::clean_summary( Request::posted_textarea( 'summary', TextPosts::SUMMARY_MAX + 50 ) );
			$data['cv']      = self::posted_cv();
		}
		if ( Request::posted_flag( 'tags_present' ) ) {
			$tags = Request::posted_ints( 'tags' );
			foreach ( self::new_tag_names() as $name ) {
				$tags[] = Services::person_vocabularies()->create( Vocabulary::TAG, $name, $actor, '', NameFields::posted_language() )->id;
			}
			$data['tags'] = array_values( array_unique( $tags ) );
		}
		if ( Request::posted_flag( 'files_present' ) ) {
			$data['files'] = self::posted_files();
		}
		return $data;
	}

	public static function posted_slug( ?Person $person, string $given, string $family ): ?string {
		$typed   = Request::posted_text( 'slug', PersonService::SLUG_MAX );
		$slug    = '' === $typed ? '' : Slug::clean( $typed, PersonService::SLUG_MAX, '-' );
		$stored  = '' === NameFields::posted_language();
		$derived = $stored ? Slug::from_name( $given . ' ' . $family, PersonService::SLUG_MAX, '-' ) : '';
		if ( null === $person ) {
			return '' === $slug || ( '' !== $derived && Slug::is_form_of( $slug, $derived, PersonService::SLUG_MAX, '-' ) ) ? '' : $slug;
		}
		if ( $slug === $person->slug ) {
			return null;
		}
		if ( '' !== $derived && $slug === $derived && Slug::follows( $person->slug, $person->given_name . ' ' . $person->family_name, PersonService::SLUG_MAX, '-' ) ) {
			return null;
		}
		return $slug;
	}

	public static function consent_at( string $day, ?string $stored ): string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			return '';
		}
		if ( null !== $stored && wp_date( 'Y-m-d', (int) strtotime( $stored . ' UTC' ) ) === $day ) {
			return $stored;
		}
		$local = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		return false === $local ? '' : $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function posted_cv(): string {
		return Request::posted_html( 'cv', array( TextPosts::class, 'clean_cv' ) );
	}

	public static function posted_social_links(): array {
		$out = array();
		foreach ( Request::posted_rows( 'links' ) as $row ) {
			$url = esc_url_raw( (string) ( $row['url'] ?? '' ), array( 'http', 'https' ) );
			if ( '' === $url ) {
				continue;
			}
			$out[] = array(
				'kind' => sanitize_key( (string) ( $row['kind'] ?? 'other' ) ),
				'url'  => $url,
			);
		}
		return $out;
	}

	public static function posted_files(): array {
		$out = array();
		foreach ( Request::posted_rows( 'files' ) as $row ) {
			$attachment = absint( $row['attachment_id'] ?? 0 );
			$url        = esc_url_raw( (string) ( $row['url'] ?? '' ), array( 'http', 'https' ) );
			$title      = mb_substr( trim( (string) ( $row['title'] ?? '' ) ), 0, 190 );
			if ( 0 === $attachment && '' === $url ) {
				continue;
			}
			$file = array( 'title' => $title );
			$id   = absint( $row['id'] ?? 0 );
			if ( $id > 0 ) {
				$file['id'] = $id;
			}
			if ( $attachment > 0 ) {
				$file['attachment_id'] = $attachment;
			} else {
				$file['url'] = $url;
			}
			$out[] = $file;
		}
		return $out;
	}

	private static function new_tag_names(): array {
		if ( ! current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return array();
		}
		$names = array();
		foreach ( explode( ',', Request::posted_text( 'new_tags', 500 ) ) as $name ) {
			$name = trim( $name );
			if ( '' !== $name && ! in_array( $name, $names, true ) && count( $names ) < 10 ) {
				$names[] = mb_substr( $name, 0, 190 );
			}
		}
		return $names;
	}
}
