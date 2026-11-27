<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Events\Cta;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventOffers;
use RoosterLMS\Events\EventPosts;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\Venues\Stores;

defined( 'ABSPATH' ) || exit;

final class StoreEvents {

	public const NAME = 'rooster-lms/store-events';

	public const STYLE = 'rooster-lms-store-events';

	private static bool $rendered = false;

	public static function style_policy( $policy ) {
		if ( ! is_array( $policy ) || ! isset( $policy['rooster-lms'] ) || ! is_array( $policy['rooster-lms'] ) ) {
			return $policy;
		}
		$rule                  = $policy['rooster-lms'];
		$before                = $rule['when'] ?? null;
		$rule['when']          = static fn(): bool => self::$rendered || ( is_callable( $before ) && (bool) call_user_func( $before ) );
		$policy['rooster-lms'] = $rule;
		return $policy;
	}

	public static function register(): void {
		add_filter( 'rooster/assets/plugin_style_policy', array( self::class, 'style_policy' ) );
		$file  = ROOSTER_LMS_DIR . 'assets/css/store-events.css';
		$mtime = is_readable( $file ) ? filemtime( $file ) : false;
		wp_register_style( self::STYLE, plugins_url( 'assets/css/store-events.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION . ( false === $mtime ? '' : '.' . $mtime ) );
		wp_style_add_data( self::STYLE, 'path', ROOSTER_LMS_DIR . 'assets/css/store-events.css' );
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::NAME ) ) {
			return;
		}
		register_block_type(
			self::NAME,
			array(
				'api_version'     => 3,
				'title'           => __( 'The events of this shop', 'rooster-lms' ),
				'category'        => 'rooster-lms',
				'attributes'      => array(
					'store'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'heading' => array(
						'type'    => 'string',
						'default' => '',
					),
					'count'   => array(
						'type'    => 'integer',
						'default' => 4,
					),
					'months'  => array(
						'type'    => 'integer',
						'default' => 3,
					),
				),
				'uses_context'    => array( 'postId', 'postType' ),
				'supports'        => array(
					'html'  => false,
					'align' => array( 'wide', 'full' ),
				),
				'render_callback' => array( self::class, 'render' ),
			)
		);
	}

	public static function render( array $attributes, string $content = '', $block = null ): string {
		unset( $content );
		return self::html(
			Stores::in_context( $attributes['store'] ?? 0, $block instanceof \WP_Block ? $block : null ),
			(string) ( $attributes['heading'] ?? '' ),
			(int) ( $attributes['count'] ?? 4 ),
			(int) ( $attributes['months'] ?? 3 )
		);
	}

	public static function html( int $store, string $heading = '', int $count = 4, int $months = 3 ): string {
		$shop = Stores::get( $store );
		if ( null === $shop || array() === Stores::venue_ids( $store ) ) {
			return '';
		}
		$count  = max( 1, min( 12, $count ) );
		$user   = get_current_user_id();
		$now    = new \DateTimeImmutable( '@' . Clock::timestamp() );
		$q      = new EventQuery( months: max( 1, min( 12, $months ) ), per_page: $count, store: (int) $shop['id'] );
		$events = array_slice( EventRepository::find( $q, $user, $now, $user > 0 ? EventRepository::VIEWER : EventRepository::GUEST ), 0, $count );
		if ( array() === $events ) {
			return '';
		}
		$posts  = EventPosts::of( $events );
		$offers = new EventOffers( $events );
		$venues = array();
		foreach ( $events as $e ) {
			if ( null !== $e->venue ) {
				$venues[] = (int) $e->venue['id'];
			}
		}
		$names = array() === $venues ? array() : Services::venue_repo()->names( array_values( array_unique( $venues ) ) );
		$zone  = Stores::zone( $shop );
		$back  = \RoosterLMS\Blocks\Request::url( array(), array( 'rl_ev_notify', 'rl_ev_o' ) );
		$uid   = wp_unique_id( 'rl-store-events-' );
		$html  = '<section class="rooster-lms rooster-lms-store-events" data-rooster-ui="rooster-lms/store-events" aria-labelledby="' . esc_attr( $uid ) . '">'
			. '<h2 class="rooster-lms-store-events__heading" id="' . esc_attr( $uid ) . '">' . esc_html( '' !== trim( $heading ) ? $heading : self::heading( $shop, $events, $zone ) ) . '</h2>'
			. '<ul class="rooster-lms-store-events__list">';
		foreach ( $events as $e ) {
			$post  = $posts[ $e->id() ] ?? array();
			$start = $e->occurrence->start()->getTimestamp();
			$title = (string) ( $post['title'] ?? '' );
			$url   = (string) ( $post['url'] ?? '' );
			$cta   = Cta::choose( $e, $post, $user, $offers, $now, 'link', $back, true, true );
			if ( 'notify' === $cta['kind'] && '' !== $url ) {
				$cta['html'] = '<a class="rooster-lms-events__cta-link" href="' . esc_url( $url ) . '">' . esc_html( 0 === $e->places_left ? __( 'Waiting list', 'rooster-lms' ) : __( 'Notify me', 'rooster-lms' ) ) . '<span class="screen-reader-text">, ' . esc_html( $title ) . '</span></a>';
			}
			$html .= '<li class="rooster-lms-store-events__row">'
				. '<time class="rooster-lms-store-events__when" datetime="' . esc_attr( wp_date( 'Y-m-d\TH:i', $start, $e->zone() ) ) . '">'
				/* translators: 1: a short day ("Thu 10 Dec"), 2: a time ("17:30"). */
				. esc_html( sprintf( __( '%1$s, %2$s', 'rooster-lms' ), wp_date( 'D j M', $start, $e->zone() ), wp_date( (string) get_option( 'time_format', 'H:i' ), $start, $e->zone() ) ) ) . '</time>'
				. '<div class="rooster-lms-store-events__what"><h3 class="rooster-lms-store-events__title">' . ( '' !== $url ? '<a class="rooster-lms-store-events__title-link" href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</h3>'
				. ( '' !== (string) ( $post['excerpt'] ?? '' ) ? '<p class="rooster-lms-store-events__text">' . esc_html( wp_trim_words( (string) $post['excerpt'], 30 ) ) . '</p>' : '' )
				. '</div>'
				. '<span class="rooster-lms-store-events__where">' . self::icon() . esc_html( self::room( $e, $shop, $names ) ) . '</span>'
				. '<span class="rooster-lms-store-events__cta">' . $cta['html'] . '</span>'
				. '</li>';
		}
		self::$rendered = true;
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_BUTTON );
		wp_enqueue_style( self::STYLE );
		return $html . '</ul></section>';
	}

	private static function heading( array $shop, array $events, \DateTimeZone $zone ): string {
		$months = array();
		foreach ( $events as $e ) {
			$months[ wp_date( 'Y-m', $e->occurrence->start()->getTimestamp(), $zone ) ] = $e->occurrence->start()->getTimestamp();
		}
		$town = (string) $shop['town'];
		if ( 1 !== count( $months ) ) {
			/* translators: %s: a town. */
			return sprintf( __( 'Coming up in %s', 'rooster-lms' ), $town );
		}
		/* translators: 1: a town, 2: a month ("In London this December"). */
		return sprintf( __( 'In %1$s this %2$s', 'rooster-lms' ), $town, (string) wp_date( 'F', (int) reset( $months ), $zone ) );
	}

	private static function room( Event $e, array $shop, array $names ): string {
		$stored = null === $e->venue ? '' : trim( (string) $e->venue['name'] );
		$name   = null === $e->venue ? '' : trim( (string) ( $names[ (int) $e->venue['id'] ]['name'] ?? $stored ) );
		$words  = array( mb_strtolower( (string) $shop['name'] ), mb_strtolower( (string) $shop['town'] ) );
		$same   = '' === $name || in_array( mb_strtolower( $stored ), $words, true ) || in_array( mb_strtolower( $name ), $words, true );
		$where  = $same ? __( 'In the shop', 'rooster-lms' ) : $name;
		/* translators: %s: where in the shop ("In the shop", "Classroom"). */
		return \RoosterLMS\Content\Delivery::HYBRID === $e->delivery() ? sprintf( __( 'Online and %s', 'rooster-lms' ), $same ? __( 'in the shop', 'rooster-lms' ) : $name ) : $where;
	}

	private static function icon(): string {
		if ( ! function_exists( 'rooster_icon' ) || ! \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			return '';
		}
		$icon = (string) rooster_icon(
			'door-open',
			array(
				'width'  => 16,
				'height' => 16,
			)
		);
		return '' === $icon ? '' : '<span class="rooster-lms-store-events__icon" aria-hidden="true">' . $icon . '</span>';
	}
}
