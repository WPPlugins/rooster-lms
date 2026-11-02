<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class ElementorConverter {

	private const MAX_ELEMENTS = 20000;

	private const BREAKPOINT_SUFFIXES = array( '', '_widescreen', '_laptop', '_tablet_extra', '_tablet', '_mobile_extra', '_mobile' );

	private array $map;

	private array $report;

	private int $walked = 0;

	private array $produced = array();

	private array $options;

	public function __construct( ?array $map = null, array $options = array() ) {
		$this->map     = $map ?? ElementorMap::map();
		$this->options = $options;
	}

	public function with_faq_groups( array $groups ): self {
		$this->options['faq_groups'] = array_map( 'intval', $groups );
		return $this;
	}

	public function convert( string $json ): array {
		$this->report   = self::empty_report();
		$this->walked   = 0;
		$this->produced = array();
		$data           = json_decode( $json, true );
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			return array(
				'json'     => $json,
				'changed'  => false,
				'report'   => $this->report,
				'produced' => array(),
			);
		}
		$changed = false;
		$out     = $this->walk( $data, $changed );
		return array(
			'json'     => $changed ? (string) wp_json_encode( $out ) : $json,
			'changed'  => $changed,
			'report'   => $this->report,
			'produced' => $this->produced,
		);
	}

	public static function merge( string $json, array $produced ): string {
		$data = json_decode( $json, true );
		if ( array() === $produced || ! is_array( $data ) || ! array_is_list( $data ) ) {
			return $json;
		}
		$changed = false;
		$walk    = static function ( array $elements ) use ( &$walk, $produced, &$changed ): array {
			foreach ( $elements as $i => $element ) {
				if ( ! is_array( $element ) ) {
					continue;
				}
				$id = is_string( $element['id'] ?? null ) ? $element['id'] : '';
				if ( 'widget' === ( $element['elType'] ?? '' ) && '' !== $id && isset( $produced[ $id ] ) ) {
					if ( $produced[ $id ] !== $element ) {
						$elements[ $i ] = $produced[ $id ];
						$changed        = true;
					}
					continue;
				}
				if ( is_array( $element['elements'] ?? null ) && array() !== $element['elements'] ) {
					$elements[ $i ]['elements'] = $walk( $element['elements'] );
				}
			}
			return $elements;
		};
		$out     = $walk( $data );
		return $changed ? (string) wp_json_encode( $out ) : $json;
	}

	public static function empty_report(): array {
		return array(
			'widgets' => array(),
			'targets' => array(),
			'dropped' => array(),
			'unknown' => array(),
			'notes'   => array(),
		);
	}

	public static function mentions_masterstudy( string $json ): bool {
		foreach ( ElementorMap::PREFIXES as $prefix ) {
			if ( str_contains( $json, '"widgetType":"' . $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private function walk( array $elements, bool &$changed ): array {
		$out = array();
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ++$this->walked > self::MAX_ELEMENTS ) {
				$out[] = $element;
				continue;
			}
			$type = 'widget' === ( $element['elType'] ?? '' ) && is_string( $element['widgetType'] ?? null ) ? $element['widgetType'] : '';
			if ( '' !== $type && ElementorMap::is_masterstudy( $type ) ) {
				$changed = true;
				foreach ( $this->widget( $element, $type ) as $new ) {
					$out[] = $new;
					if ( is_string( $new['id'] ?? null ) && '' !== $new['id'] ) {
						$this->produced[ $new['id'] ] = $new;
					}
				}
				continue;
			}
			if ( is_array( $element['elements'] ?? null ) && array() !== $element['elements'] ) {
				$element['elements'] = $this->walk( $element['elements'], $changed );
			}
			$out[] = $element;
		}
		return $out;
	}

	private function widget( array $element, string $type ): array {
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		$advanced = self::advanced( $settings );
		$row      = $this->map[ $type ] ?? null;
		if ( null === $row ) {
			$this->count( 'unknown', $type );
			return array( $this->placeholder( $element, $type, 'unknown MasterStudy widget', $advanced ) );
		}
		$this->count( 'widgets', $type );
		$this->report['targets'][ $type ] = $row['target'];
		if ( 'rooster-lms-account-links' === $row['target'] ) {
			$advanced = self::self_sized( $advanced );
		}
		if ( ElementorMap::DROP === $row['rule'] ) {
			$this->count( 'dropped', $type );
			return array( $this->placeholder( $element, $type, (string) ( $row['reason'] ?? 'not converted' ), $advanced ) );
		}
		$id = (string) ( $element['id'] ?? '' );
		switch ( $row['rule'] ) {
			case 'faq':
				$group = (int) ( $this->options['faq_groups'][ sanitize_key( $id ) ] ?? 0 );
				if ( $group <= 0 || ! str_starts_with( $row['target'], 'rooster-lms-' ) ) {
					return $this->faq( $element, $settings, $advanced, 'accordion' );
				}
				$title = is_scalar( $settings['title'] ?? null ) ? trim( (string) $settings['title'] ) : '';
				$faq   = array(
					'source'  => 'group',
					'groupId' => $group,
					'layout'  => 'accordion',
				) + ( '' !== $title ? array(
					'heading'     => $title,
					'showHeading' => 'yes',
				) : array( 'showHeading' => '' ) );
				return array( self::element( $element, $id, $row['target'], $faq + $advanced ) );
			case 'testimonials':
				return $this->testimonials( $element, $settings, $advanced, $row['target'], $type );
		}
		$mapped = $this->settings( $row, $settings, $type );
		if ( isset( $mapped['__globals__'] ) ) {
			$advanced['__globals__'] = $mapped['__globals__'] + ( $advanced['__globals__'] ?? array() );
			unset( $mapped['__globals__'] );
		}
		return array( self::element( $element, $id, $row['target'], $mapped + $advanced ) );
	}

	public static function advanced( array $settings ): array {
		$out = array();
		foreach ( $settings as $key => $value ) {
			if ( ! is_string( $key ) || '__globals__' === $key ) {
				continue;
			}
			if ( self::is_advanced_key( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		foreach ( array( '__globals__', '__dynamic__' ) as $bag ) {
			$kept = array();
			foreach ( is_array( $settings[ $bag ] ?? null ) ? $settings[ $bag ] : array() as $key => $value ) {
				if ( is_string( $key ) && self::is_advanced_key( $key ) ) {
					$kept[ $key ] = $value;
				}
			}
			if ( array() !== $kept ) {
				$out[ $bag ] = $kept;
			}
		}
		return $out;
	}

	public static function self_sized( array $advanced ): array {
		foreach ( array_keys( $advanced ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( 1 === preg_match( '/^_element_custom_width(_[a-z_]+)?$/', $key ) ) {
				unset( $advanced[ $key ] );
			} elseif ( 1 === preg_match( '/^_element_width(_[a-z_]+)?$/', $key ) && 'initial' === $advanced[ $key ] ) {
				$advanced[ $key ] = 'auto';
			}
		}
		return $advanced;
	}

	private static function is_advanced_key( string $key ): bool {
		return ( str_starts_with( $key, '_' ) && '__globals__' !== $key && '__dynamic__' !== $key )
			|| 1 === preg_match( '/^(hide_(desktop|laptop|tablet|tablet_extra|mobile|mobile_extra|widescreen)|motion_fx_\w+|sticky\w*|custom_css|custom_attributes)$/', $key );
	}

	private static function copy_style( array $s, array $map, array &$out ): void {
		$globals = is_array( $s['__globals__'] ?? null ) ? $s['__globals__'] : array();
		foreach ( $map as $from => $to ) {
			foreach ( self::BREAKPOINT_SUFFIXES as $suffix ) {
				if ( array_key_exists( $from . $suffix, $s ) && null !== $s[ $from . $suffix ] && '' !== $s[ $from . $suffix ] ) {
					$out[ $to . $suffix ] = $s[ $from . $suffix ];
				}
				if ( is_string( $globals[ $from . $suffix ] ?? null ) && '' !== $globals[ $from . $suffix ] ) {
					$out['__globals__'][ $to . $suffix ] = $globals[ $from . $suffix ];
				}
			}
		}
	}

	private static function copy_typography( array $s, string $from, string $to, array &$out ): void {
		foreach ( $s as $key => $value ) {
			if ( ! is_string( $key ) || ! str_starts_with( $key, $from . '_' ) ) {
				continue;
			}
			$rest = substr( $key, strlen( $from ) );
			if ( str_starts_with( $rest, '_font_size' ) && is_array( $value ) && isset( $value['size'] ) && is_numeric( $value['size'] ) && (float) $value['size'] < 8 && 'px' === ( $value['unit'] ?? 'px' ) ) {
				continue;
			}
			$out[ $to . $rest ] = $value;
		}
		$globals = is_array( $s['__globals__'] ?? null ) ? $s['__globals__'] : array();
		if ( is_string( $globals[ $from . '_typography' ] ?? null ) && '' !== $globals[ $from . '_typography' ] ) {
			$out['__globals__'][ $to . '_typography' ] = $globals[ $from . '_typography' ];
		}
	}

	private static function columns( mixed $value ): int {
		if ( is_string( $value ) && str_ends_with( trim( $value ), '%' ) ) {
			$percent = (float) rtrim( trim( $value ), '%' );
			return $percent > 0 ? max( 1, min( 6, (int) round( 100 / $percent ) ) ) : 0;
		}
		return min( 6, self::int( $value ) );
	}

	private function settings( array $row, array $s, string $type ): array {
		$out = array();
		switch ( $row['rule'] ) {
			case 'categories':
				$ids = self::ids( $s['taxonomy'] ?? array() );
				if ( array() !== $ids ) {
					$out['include'] = array_map( 'strval', $ids );
				}
				$spotlight      = 'style-6' === ( $s['preset'] ?? '' );
				$out['columns'] = self::int( $s['categories_per_row'] ?? 0 ) > 0 ? min( 6, self::int( $s['categories_per_row'] ) ) : ( $spotlight ? 2 : 3 );
				if ( ! empty( $s['card_image_overlay'] ) ) {
					$out['showImage'] = 'yes';
				}
				if ( $spotlight ) {
					$out['tileStyle'] = 'spotlight';
					$out['showCount'] = '';
					if ( is_string( $s['button_text'] ?? null ) && '' !== trim( $s['button_text'] ) ) {
						$out['moreLabel'] = $s['button_text'];
					}
					self::copy_style(
						$s,
						array(
							'container_width'             => 'gridWidth',
							'category_title_background'   => 'titleBackground',
							'category_title_font_color'   => 'titleColor',
							'category_title_padding'      => 'titlePadding',
							'button_text_color'           => 'linkColor',
							'button_icon_background'      => 'iconBackground',
							'button_icon_color'           => 'iconColor',
							'card_shadow_box_shadow_type' => 'card_shadow_box_shadow_type',
							'card_shadow_box_shadow'      => 'card_shadow_box_shadow',
						),
						$out
					);
				} elseif ( isset( $s['button_text'] ) || isset( $s['button_icon'] ) ) {
					$this->note( $type, 'button_dropped' );
				}
				break;
			case 'nav_menu':
				$out['menu']         = (string) self::int( $s['menu'] ?? 0 );
				$out['breakpoint']   = 'mobile';
				$out['mobileLayout'] = 'dropdown';
				$out['toggleAlign']  = 'center';
				self::copy_style(
					$s,
					array(
						'top_item_color'           => 'itemColor',
						'top_item_hover_color'     => 'itemHoverColor',
						'panel_bg'                 => 'dropdownBackground',
						'item_color'               => 'dropdownColor',
						'mobile_toggle_icon_color' => 'toggleColor',
						'mobile_toggle_bg'         => 'toggleBackground',
					),
					$out
				);
				self::copy_typography( $s, 'top_item_typography', 'item_typography', $out );
				if ( ! empty( $s['menu_item_images'] ) || ! empty( $s['images'] ) ) {
					$this->note( $type, 'menu_images_dropped' );
				}
				break;
			case 'icon_box':
				$copy = array(
					'icon_box_heading'     => 'title_text',
					'icon_box_text'        => 'description_text',
					'icon'                 => 'selected_icon',
					'icon_box_button_link' => 'link',
				);
				foreach ( $copy as $from => $to ) {
					if ( array_key_exists( $from, $s ) ) {
						$out[ $to ] = $s[ $from ];
					}
				}
				if ( isset( $s['icon_box_button_title'] ) || isset( $s['button_title'] ) ) {
					$this->note( $type, 'button_title_dropped' );
				}
				break;
			case 'search':
				if ( is_string( $s['search_placeholder'] ?? null ) ) {
					$out['placeholder'] = $s['search_placeholder'];
				}
				$out['mode'] = 'yes' === ( $s['popup'] ?? '' ) ? 'icon' : 'field';
				if ( ( $this->options['results_page'] ?? 0 ) > 0 ) {
					$out['resultsPage'] = (string) (int) $this->options['results_page'];
				}
				if ( 'icon' === $out['mode'] ) {
					self::copy_style(
						$s,
						array(
							'popup_button_background_color' => 'buttonBackground',
							'popup_button_color'       => 'buttonColor',
							'popup_button_hover_background_color' => 'buttonHoverBackground',
							'popup_button_hover_color' => 'buttonHoverColor',
							'popup_button_width'       => 'buttonSize',
						),
						$out
					);
				}
				if ( ! empty( $s['categories'] ) ) {
					$this->note( $type, 'categories_dropped' );
				}
				break;
			case 'course_post':
				$out['coursePost'] = self::int( $s['course'] ?? 0 );
				break;
			case 'account_links':
				$out['mode']           = 'icon';
				$out['showButtonText'] = 'yes';
				if ( is_string( $s['auth_links_btn_text'] ?? null ) && '' !== $s['auth_links_btn_text'] ) {
					$out['buttonLabel'] = $s['auth_links_btn_text'];
				}
				self::copy_style(
					$s,
					array(
						'profile_icon_section_bg_color'    => 'buttonBackground',
						'profile_icon_section_color'       => 'buttonColor',
						'profile_icon_section_bg_focus_color' => 'buttonHoverBackground',
						'profile_icon_section_color_focus' => 'buttonHoverColor',
						'profile_lms_icon_section_width'   => 'buttonSize',
						'profile_icon_section_padding'     => 'buttonPadding',
					),
					$out
				);
				break;
			case 'courses':
				$kind = is_string( $s['type'] ?? null ) && '' !== $s['type'] ? $s['type'] : 'courses-archive';
				if ( self::int( $s['cards_to_show'] ?? 0 ) > 0 ) {
					$out['perPage'] = self::int( $s['cards_to_show'] );
				}
				$out['columns'] = self::columns( $s['cards_per_row'] ?? 0 ) > 0 ? self::columns( $s['cards_per_row'] ) : 4;
				$out['orderBy'] = match ( (string) ( $s['sort_by'] ?? '' ) ) {
					'popular' => 'popularity',
					'alphabetical' => 'title',
					'date_low' => 'oldest',
					'rating' => 'rating',
					default => 'newest',
				};
				if ( 'card-style-4' === (string) ( $s['course_card_presets'] ?? '' ) ) {
					$out['cardStyle']   = 'overlay';
					$out['showExcerpt'] = '';
				}
				$term = self::ids( $s['cards_taxonomy'] ?? array() );
				if ( array() !== $term ) {
					$out['categoryTerm'] = $term[0];
				}
				if ( 'courses-archive' === $kind && 'yes' === ( $s['show_filter'] ?? '' ) ) {
					$out['showFilters']   = 'yes';
					$out['showSearch']    = 'yes';
					$out['filtersLayout'] = 'side';
				}
				if ( 'yes' === (string) ( $s['show_sorting'] ?? 'yes' ) ) {
					$out['showSort'] = 'yes';
				}
				if ( str_contains( $kind, 'carousel' ) ) {
					$out['layout']      = 'carousel';
					$out['showExcerpt'] = '';
				} else {
					$out['centerLastRow'] = 'yes';
				}
				break;
			case 'carousel':
				if ( self::int( $s['posts_per_page'] ?? 0 ) > 0 ) {
					$out['perPage'] = self::int( $s['posts_per_page'] );
				}
				$out['columns'] = self::int( $s['per_row'] ?? 0 ) > 0 ? min( 6, self::int( $s['per_row'] ) ) : 4;
				$term           = self::ids( $s['taxonomy'] ?? array() );
				if ( array() !== $term ) {
					$out['categoryTerm'] = $term[0];
				}
				$out['orderBy']     = 'popular' === (string) ( $s['query'] ?? '' ) ? 'popularity' : 'newest';
				$out['layout']      = 'carousel';
				$out['showExcerpt'] = '';
				break;
			case 'single_carousel':
				$term = self::ids( $s['taxonomy'] ?? array() );
				if ( array() !== $term ) {
					$out['categoryTerm'] = $term[0];
				}
				$out['orderBy']   = 'popular' === (string) ( $s['query'] ?? '' ) ? 'popularity' : 'newest';
				$out['layout']    = 'carousel';
				$out['columns']   = 1;
				$out['perPage']   = 6;
				$out['cardStyle'] = 'feature';
				break;
			case 'legacy_grid':
				if ( self::int( $s['posts_per_page'] ?? 0 ) > 0 ) {
					$out['perPage'] = min( 48, self::int( $s['posts_per_page'] ) );
				}
				if ( self::int( $s['per_row'] ?? 0 ) > 0 ) {
					$out['columns'] = min( 6, self::int( $s['per_row'] ) );
				}
				$term = self::ids( $s['taxonomy'] ?? array() );
				if ( array() !== $term ) {
					$out['categoryTerm'] = $term[0];
				}
				$out['orderBy'] = 'newest';
				if ( 'stm_lms_courses_grid' === $type && 'yes' !== (string) ( $s['hide_sort'] ?? '' ) ) {
					$out['showSort'] = 'yes';
				}
				break;
			case 'legacy_categories':
				$ids = self::ids( $s['taxonomy'] ?? array() );
				if ( array() !== $ids ) {
					$out['include'] = array_map( 'strval', $ids );
				}
				if ( self::int( $s['columns'] ?? 0 ) > 0 ) {
					$out['columns'] = min( 6, self::int( $s['columns'] ) );
				}
				break;
			case 'field':
				$out['field']  = (string) ( $row['field'] ?? 'title' );
				$out['course'] = self::int( $s['course'] ?? 0 );
				break;
			case 'popular':
				$out['orderBy'] = 'popularity';
				if ( self::int( $s['courses_per_page'] ?? 0 ) > 0 ) {
					$out['perPage'] = self::int( $s['courses_per_page'] );
				}
				break;
			case 'related':
				$out['show'] = 'related';
				if ( self::int( $s['courses_per_page'] ?? 0 ) > 0 ) {
					$out['perPage'] = self::int( $s['courses_per_page'] );
				}
				break;
			case 'blog':
				$out['wp'] = array(
					'title'  => '',
					'number' => (string) max( 1, self::int( $s['blog_per_page'] ?? 5 ) ),
				);
				break;
			case 'course_faq':
				$out['source']     = 'course';
				$out['coursePost'] = self::int( $s['course'] ?? 0 );
				break;
			case 'reviews':
				$out['coursePost'] = self::int( $s['course'] ?? 0 );
				$out['show']       = 'all';
				break;
			case 'rating':
				$out['coursePost']  = self::int( $s['course'] ?? 0 );
				$out['show']        = 'summary';
				$out['showHeading'] = '';
				break;
			case 'countdown':
				$out['show'] = 'countdown';
				$date        = is_scalar( $s['datepicker'] ?? null ) ? trim( (string) $s['datepicker'] ) : '';
				if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?)?$/', $date ) ) {
					$out['until'] = substr( $date, 0, 16 );
				}
				break;
		}
		return $out;
	}

	private function faq( array $element, array $s, array $advanced, string $target ): array {
		$id   = (string) ( $element['id'] ?? '' );
		$out  = array();
		$n    = 0;
		$tabs = array();
		foreach ( is_array( $s['faq_items'] ?? null ) ? $s['faq_items'] : array() as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$tabs[] = array(
				'_id'         => self::new_id( $id, 'tab' . $i ),
				'tab_title'   => is_scalar( $item['question'] ?? null ) ? (string) $item['question'] : '',
				'tab_content' => is_scalar( $item['answer'] ?? null ) ? (string) $item['answer'] : '',
			);
		}
		$title = is_scalar( $s['title'] ?? null ) ? trim( (string) $s['title'] ) : '';
		if ( '' !== $title ) {
			$out[] = self::element( $element, self::new_id( $id, (string) $n++ ), 'heading', array( 'title' => $title ) + $advanced );
		}
		$out[] = self::element( $element, self::new_id( $id, (string) $n ), $target, array( 'tabs' => $tabs ) + ( '' === $title ? $advanced : array() ) );
		return $out;
	}

	private function testimonials( array $element, array $s, array $advanced, string $target, string $type ): array {
		$id  = (string) ( $element['id'] ?? '' );
		$out = array();
		foreach ( is_array( $s['testimonials'] ?? null ) ? array_values( $s['testimonials'] ) : array() as $n => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$settings = array(
				'testimonial_content' => is_scalar( $item['content'] ?? null ) ? (string) $item['content'] : '',
				'testimonial_name'    => is_scalar( $item['author_name'] ?? null ) ? (string) $item['author_name'] : '',
			);
			if ( isset( $item['image'] ) ) {
				$settings['testimonial_image'] = $item['image'];
			}
			$out[] = self::element( $element, self::new_id( $id, (string) $n ), $target, $settings + ( 0 === count( $out ) ? $advanced : array() ) );
		}
		$this->note( $type, 'carousel_dropped' );
		if ( array() === $out ) {
			$out[] = $this->placeholder( $element, $type, 'no testimonials', $advanced );
		}
		return $out;
	}

	private function placeholder( array $element, string $type, string $reason, array $advanced ): array {
		$comment = '<!-- Rooster LMS import: "' . self::comment_safe( $type ) . '" removed (' . self::comment_safe( $reason ) . '). -->';
		return self::element( $element, (string) ( $element['id'] ?? '' ), ElementorMap::HTML, array( 'html' => $comment ) + $advanced );
	}

	private static function element( array $source, string $id, string $type, array $settings ): array {
		$out               = $source;
		$out['id']         = $id;
		$out['elType']     = 'widget';
		$out['settings']   = $settings;
		$out['elements']   = array();
		$out['widgetType'] = $type;
		return $out;
	}

	public static function new_id( string $id, string $suffix ): string {
		return substr( md5( $id . $suffix ), 0, 7 );
	}

	private function count( string $bucket, string $type ): void {
		$this->report[ $bucket ][ $type ] = ( $this->report[ $bucket ][ $type ] ?? 0 ) + 1;
	}

	private function note( string $type, string $note ): void {
		if ( ! in_array( $note, $this->report['notes'][ $type ] ?? array(), true ) ) {
			$this->report['notes'][ $type ][] = $note;
		}
	}

	private static function ids( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
			$id = is_scalar( $one ) && is_numeric( $one ) ? (int) $one : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	private static function int( mixed $value ): int {
		if ( is_array( $value ) && isset( $value['size'] ) ) {
			$value = $value['size'];
		}
		return is_scalar( $value ) && is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	private static function comment_safe( string $text ): string {
		return str_replace( array( '--', '<', '>' ), array( '- -', '', '' ), $text );
	}
}
