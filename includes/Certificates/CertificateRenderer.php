<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Orgs\OrgBranding;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\UI\Output;

defined( 'ABSPATH' ) || exit;

final class CertificateRenderer {

	public const PLACEHOLDERS = array( 'learner_name', 'course_title', 'completed_on', 'expires_on', 'certificate_code', 'verify_url', 'org_name', 'org_logo', 'site_name', 'score' );

	public const ATTENDANCE_PLACEHOLDERS = array( 'event_title', 'event_date', 'event_time', 'event_duration', 'attended_count', 'venue', 'instructor' );

	public const ATTENDANCE_TEMPLATE_FILE = 'attendance.html';

	private const BUILTIN = '<div class="rooster-lms-certificate" style="text-align:center;padding:48px;border:6px double #1d2327;font-family:Georgia,serif;">'
		. '<div class="rooster-lms-certificate__logo">{{org_logo}}</div>'
		. '<p style="font-size:14px;letter-spacing:4px;text-transform:uppercase;">{{site_name}}</p>'
		. '<h1 style="font-size:36px;margin:24px 0;">{{course_title}}</h1>'
		. '<p style="font-size:18px;">{{learner_name}}</p>'
		. '<p style="font-size:14px;">{{completed_on}}</p>'
		. '<p style="font-size:14px;">{{org_name}}</p>'
		. '<p style="font-size:12px;margin-top:32px;">{{certificate_code}}</p>'
		. '<p style="font-size:12px;">{{verify_url}}</p>'
		. '</div>';

	public function render( Certificate $c, string $lang ): string {
		$lang = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		return (string) Switcher::with(
			$lang,
			function () use ( $c, $lang ): string {
				$template = $this->template( $c, $lang );
				preg_match_all( '/\{\{([a-z_]+)\}\}/', $template, $used );
				$values = $this->values( $c, $lang, true, array_values( array_unique( $used[1] ) ) );
				$filtered = apply_filters( 'rooster_lms_certificate_placeholders', $values, $c, $lang );
				$values   = is_array( $filtered ) ? $filtered : $values;
				$map      = array();
				foreach ( $values as $name => $value ) {
					if ( is_string( $name ) && is_scalar( $value ) ) {
						$map[ '{{' . $name . '}}' ] = (string) $value;
					}
				}
				return wp_kses_post( strtr( $template, $map ) );
			}
		);
	}

	public function template_post( Certificate $c, string $lang ): int {
		$template = (int) $c->template_id;
		if ( $template <= 0 || PostTypes::CERTIFICATE_TPL !== get_post_type( $template ) ) {
			$template = (int) Settings::get( $c->is_attendance() ? 'attendance_default_tpl' : 'certificate_default_tpl' );
			if ( $template <= 0 || PostTypes::CERTIFICATE_TPL !== get_post_type( $template ) || 'publish' !== get_post_status( $template ) ) {
				return 0;
			}
		}
		$post = $template;
		foreach ( Providers::current()->post_translations( $template ) as $code => $translation ) {
			if ( Language::normalize( (string) $code ) === $lang && 'publish' === get_post_status( (int) $translation ) ) {
				$post = (int) $translation;
			}
		}
		return $post;
	}

	public function design( Certificate $c, string $lang ): CertificateDesign {
		$post = $this->template_post( $c, $lang );
		return $post > 0 ? Services::cert_templates()->design_of( $post ) : new CertificateDesign();
	}

	public function design_elements( Certificate $c, string $lang, CertificateDesign $design ): string {
		$org  = null;
		$html = '';
		foreach ( $design->elements as $e ) {
			if ( null === $org && $c->org_id > 0 && str_starts_with( (string) $e['source'], 'org_' ) ) {
				$org = Services::org_repo()->get( $c->org_id );
			}
			$shown = self::element_source( $e, $org, $c->user_id, $lang );
			if ( null !== $shown ) {
				$html .= self::element_html( $e, $shown );
			}
		}
		return $html;
	}

	public function preview_html( string $body, CertificateDesign $design, string $lang ): string {
		$lang = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		return (string) Switcher::with(
			$lang,
			function () use ( $body, $design, $lang ): string {
				$map = array();
				foreach ( self::sample_values() as $name => $value ) {
					$map[ '{{' . $name . '}}' ] = $value;
				}
				$elements = '';
				foreach ( $design->elements as $e ) {
					$shown     = str_starts_with( (string) $e['source'], 'org_' ) ? null : self::element_source( $e, null, 0, $lang );
					$elements .= null !== $shown ? self::element_html( $e, $shown ) : self::element_placeholder( $e );
				}
				$page = array(
					'mode'     => 'preview',
					'title'    => __( 'Certificate preview', 'rooster-lms' ),
					'lang'     => $lang,
					'body'     => wp_kses_post( strtr( self::fit_layout( do_blocks( $body ) ), $map ) ),
					'back'     => '',
					'design'   => $design,
					'elements' => $elements,
				);
				return Output::capture(
					static function () use ( $page ): void {
						\RoosterLMS\Routing\CertificateRoute::output( $page );
					}
				);
			}
		);
	}

	private static function sample_values(): array {
		$now   = gmdate( 'Y-m-d H:i:s' );
		$plain = array(
			'learner_name'     => _x( 'Alex Morgan', 'a sample learner on a certificate preview', 'rooster-lms' ),
			'course_title'     => _x( 'Sample course', 'a sample course on a certificate preview', 'rooster-lms' ),
			'completed_on'     => Format::date( $now ),
			'expires_on'       => Format::date( gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ) ),
			'certificate_code' => 'RLM-SAMP-LE00',
			'verify_url'       => home_url( '/' ),
			'org_name'         => _x( 'Sample organisation', 'a sample organisation on a certificate preview', 'rooster-lms' ),
			'site_name'        => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'score'            => Format::percent( 92 ),
			'certificate_kind' => __( 'Certificate', 'rooster-lms' ),
			'attended_text'    => '',
			'event_title'      => _x( 'Sample live event', 'a sample event on a certificate preview', 'rooster-lms' ),
			'event_date'       => Format::date( $now ),
			'event_time'       => '10:00',
			'event_duration'   => self::duration_text( 120 ),
			'attended_count'   => '1',
			'venue'            => _x( 'Main hall', 'a sample venue on a certificate preview', 'rooster-lms' ),
			'instructor'       => _x( 'Sam Lee', 'a sample instructor on a certificate preview', 'rooster-lms' ),
		);
		$out   = array();
		foreach ( $plain as $name => $value ) {
			$out[ $name ] = 'verify_url' === $name ? esc_url( $value ) : esc_html( $value );
		}
		$out['org_logo'] = '';
		return $out;
	}

	private static function element_source( array $e, ?\RoosterLMS\Orgs\Org $org, int $user_id, string $lang ): ?array {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$id   = 0;
		$alt  = '';
		$name = '';
		$role = '';
		switch ( $e['source'] ) {
			case 'image':
				$id   = (int) $e['image'];
				$name = (string) $e['caption']['name'];
				$role = (string) $e['caption']['role'];
				$alt  = '' !== $name ? $name : (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				break;
			case 'site_logo':
				$id  = (int) get_theme_mod( 'custom_logo' );
				$alt = $site;
				break;
			case 'org_logo':
				$brand = null === $org ? null : OrgBranding::of( $org, $lang, $user_id );
				$id    = null === $brand ? 0 : (int) $brand->logo_id;
				$alt   = null === $brand ? '' : $brand->name;
				break;
			case 'org_signature_1':
			case 'org_signature_2':
				$sig  = null !== $org ? OrgBranding::signature( $org, 'org_signature_2' === $e['source'] ? 2 : 1, $lang ) : null;
				$id   = null !== $sig ? $sig['image'] : 0;
				$name = null !== $sig ? $sig['name'] : '';
				$role = null !== $sig ? $sig['role'] : '';
				$alt  = $name;
				break;
		}
		$src = ImageRules::print_url( $id );
		if ( '' === $src ) {
			return null;
		}
		return array(
			'src'  => $src,
			'alt'  => $alt,
			'name' => $name,
			'role' => $role,
		);
	}

	private static function element_html( array $e, array $shown ): string {
		$attrs = ' id="' . esc_attr( 'rooster-lms-cert-el-' . $e['id'] ) . '" data-rl-cert-element="' . esc_attr( (string) $e['id'] ) . '"';
		$class = 'rooster-lms-cert-el is-anchor-' . $e['anchor'] . ' is-' . str_replace( '_', '-', (string) $e['source'] );
		if ( '' === $shown['name'] && '' === $shown['role'] ) {
			return '<img class="' . esc_attr( $class ) . '"' . $attrs . ' src="' . esc_url( $shown['src'] ) . '" alt="' . esc_attr( $shown['alt'] ) . '" />';
		}
		return '<figure class="' . esc_attr( $class . ' is-figure' ) . '"' . $attrs . '><img class="rooster-lms-cert-el__img" src="' . esc_url( $shown['src'] ) . '" alt="' . esc_attr( $shown['alt'] ) . '" />'
			. '<figcaption>' . ( '' !== $shown['name'] ? '<span class="rooster-lms-cert-el__name">' . esc_html( $shown['name'] ) . '</span>' : '' )
			. ( '' !== $shown['role'] ? '<span class="rooster-lms-cert-el__role">' . esc_html( $shown['role'] ) . '</span>' : '' ) . '</figcaption></figure>';
	}

	private static function element_placeholder( array $e ): string {
		$label = array(
			'image'           => __( 'An image of this template', 'rooster-lms' ),
			'org_logo'        => __( 'The organisation\'s logo', 'rooster-lms' ),
			'org_signature_1' => __( 'The organisation\'s signature 1', 'rooster-lms' ),
			'org_signature_2' => __( 'The organisation\'s signature 2', 'rooster-lms' ),
			'site_logo'       => __( 'The site\'s logo', 'rooster-lms' ),
		)[ (string) $e['source'] ] ?? '';
		return '<div class="' . esc_attr( 'rooster-lms-cert-el is-placeholder is-anchor-' . $e['anchor'] . ' is-' . str_replace( '_', '-', (string) $e['source'] ) ) . '" id="' . esc_attr( 'rooster-lms-cert-el-' . $e['id'] ) . '" data-rl-cert-element="' . esc_attr( (string) $e['id'] ) . '"><span>' . esc_html( $label ) . '</span></div>';
	}

	public static function fit_layout( string $html ): string {
		if ( ! str_contains( $html, 'rooster-lms-certificate-layout' ) || ! preg_match( '/class="rooster-lms-certificate-layout" style="([^"]*?)width:(\d+)px;height:(\d+)px;([^"]*)"/', $html, $box ) ) {
			return $html;
		}
		$w      = max( 1, (int) $box[2] );
		$h      = max( 1, (int) $box[3] );
		$marker = 'rooster-lms-certificate-layout-box';
		$html = str_replace( $box[0], 'class="rooster-lms-certificate-layout" data-rl-box="' . $marker . '"', $html );
		$html = (string) preg_replace_callback(
			'/style="([^"]*)"/',
			static function ( array $m ) use ( $w, $h ): string {
				$css = (string) preg_replace_callback(
					'/(^|;)\s*([a-z-]+)\s*:([^;]*)/',
					static function ( array $d ) use ( $w, $h ): string {
						$vertical = in_array( $d[2], array( 'top', 'bottom', 'height', 'min-height', 'max-height' ), true );
						$value    = (string) preg_replace_callback(
							'/(-?\d+(?:\.\d+)?)px/',
							static fn( array $n ): string => round( (float) $n[1] / ( $vertical ? $h : $w ) * 100, 3 ) . ( $vertical ? 'cqh' : 'cqw' ),
							$d[3]
						);
						return $d[1] . $d[2] . ':' . $value;
					},
					$m[1]
				);
				return 'style="' . $css . '"';
			},
			$html
		);
		return str_replace( 'data-rl-box="' . $marker . '"', 'style="' . $box[1] . 'width:100%;height:100%;' . $box[4] . '"', $html );
	}

	public function verification( Certificate $c, string $lang ): array {
		$lang    = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$allowed = array_values( array_filter( (array) Settings::get( 'certificate_verify_fields' ), 'is_string' ) );
		$values  = (array) Switcher::with( $lang, fn(): array => $this->values( $c, $lang, false, $allowed ) );
		$fields  = array();
		foreach ( Settings::VERIFY_FIELDS as $field ) {
			if ( in_array( $field, $allowed, true ) ) {
				$fields[ $field ] = (string) ( $values[ $field ] ?? '' );
			}
		}
		return array(
			'code'   => CertificateCode::display( $c->code ),
			'status' => $c->status(),
			'kind'   => $c->kind->value,
			'fields' => $fields,
		);
	}

	public function print_url( Certificate $c ): string {
		return home_url( user_trailingslashit( Settings::base( 'certificate_base' ) . '/' . $c->code ) );
	}

	public function verify_url( Certificate $c ): string {
		$page = (int) Settings::get( 'certificate_verify_page_id' );
		if ( $page > 0 && 'publish' === get_post_status( $page ) ) {
			$link = get_permalink( $page );
			if ( is_string( $link ) ) {
				return add_query_arg( 'rl_code', CertificateCode::display( $c->code ), $link );
			}
		}
		return $this->print_url( $c );
	}

	private function values( Certificate $c, string $lang, bool $html, ?array $only = null ): array {
		$want   = static fn( string $field ): bool => null === $only || in_array( $field, $only, true );
		$org    = ( $want( 'org_name' ) || ( $html && $want( 'org_logo' ) ) ) && $c->org_id > 0 ? Services::org_repo()->get( $c->org_id ) : null;
		$brand  = null === $org ? null : OrgBranding::of( $org, $lang, $c->user_id );
		$fields = array(
			'learner_name'     => static function () use ( $c ): string {
				$user = get_current_user_id() === $c->user_id ? wp_get_current_user() : get_userdata( $c->user_id );
				return $user instanceof \WP_User ? (string) $user->display_name : '';
			},
			'course_title'     => static fn(): string => (string) ( Services::posts()->titles( ObjectType::COURSE, array( $c->course_id ), $lang )[ $c->course_id ]['title'] ?? '' ),
			'completed_on'     => static fn(): string => Format::date( $c->issued_at ),
			'expires_on'       => static fn(): string => Format::date( $c->expires_at ),
			'certificate_code' => static fn(): string => CertificateCode::display( $c->code ),
			'verify_url'       => fn(): string => $this->verify_url( $c ),
			'org_name'         => static fn(): string => null !== $brand ? $brand->name : ( $c->org_id > 0 ? Services::org_repo()->deleted_name( $c->org_id ) : '' ),
			'site_name'        => static fn(): string => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'score'            => fn(): string => $this->score( $c ),
			'certificate_kind' => static fn(): string => $c->kind->document_title(),
			'attended_text'    => static fn(): string => $c->is_attendance() ? __( 'attended the live event', 'rooster-lms' ) : '',
		);
		if ( $c->is_attendance() ) {
			$fields = array_merge( $fields, $this->attendance_fields( $c, $lang ) );
		} else {
			foreach ( self::ATTENDANCE_PLACEHOLDERS as $name ) {
				$fields[ $name ] = static fn(): string => '';
			}
		}
		$plain = array();
		foreach ( $fields as $name => $value ) {
			if ( $want( $name ) ) {
				$plain[ $name ] = (string) $value();
			}
		}
		if ( ! $html ) {
			return $plain;
		}
		$out = array();
		foreach ( $plain as $name => $value ) {
			$out[ $name ] = 'verify_url' === $name ? esc_url( $value ) : esc_html( $value );
		}
		$out['org_logo'] = '';
		if ( $want( 'org_logo' ) && null !== $brand && null !== $brand->logo_id ) {
			$src = wp_get_attachment_image_url( $brand->logo_id, 'medium' );
			if ( is_string( $src ) && '' !== $src ) {
				$out['org_logo'] = '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $brand->name ) . '" style="max-height:80px;width:auto;" />';
			}
		}
		return $out;
	}

	private array $sources = array();

	private array $dates = array();

	public function prime_sources( array $certificates ): void {
		$miss = array();
		foreach ( $certificates as $c ) {
			if ( $c instanceof Certificate && $c->is_attendance() && ! isset( $this->sources[ $c->id ] ) ) {
				$miss[ $c->id ] = $c;
			}
		}
		if ( array() === $miss ) {
			return;
		}
		$found = Services::certificate_repo()->attendance_sources( array_values( $miss ) );
		foreach ( $miss as $id => $c ) {
			$this->sources[ $id ] = $found[ $id ] ?? array(
				'session'    => null,
				'occurrence' => null,
			);
		}
	}

	public function source( Certificate $c ): array {
		if ( ! isset( $this->sources[ $c->id ] ) ) {
			$this->prime_sources( array( $c ) );
		}
		return $this->sources[ $c->id ];
	}

	public function event_title( Certificate $c, string $lang ): string {
		$session = $this->source( $c )['session'];
		return null === $session ? '' : Services::live_session_repo()->title( $session, $lang );
	}

	public function event_date( Certificate $c, string $lang ): string {
		return (string) Switcher::with( $lang, fn(): string => $this->date_text( $c ) );
	}

	public function forget(): void {
		$this->sources = array();
		$this->dates   = array();
	}

	private function attendance_fields( Certificate $c, string $lang ): array {
		$session = fn(): ?Session => $this->source( $c )['session'];
		return array(
			'course_title'   => function () use ( $c, $lang, $session ): string {
				$s = $session();
				if ( null !== $s && $s->course_id > 0 ) {
					return (string) ( Services::posts()->titles( ObjectType::COURSE, array( $s->course_id ), $lang )[ $s->course_id ]['title'] ?? '' );
				}
				return $this->event_title( $c, $lang );
			},
			'completed_on'   => fn(): string => $this->date_text( $c ),
			'expires_on'     => static fn(): string => '',
			'score'          => static fn(): string => '',
			'event_title'    => fn(): string => $this->event_title( $c, $lang ),
			'event_date'     => fn(): string => $this->date_text( $c ),
			'event_time'     => function () use ( $c, $session ): string {
				$s = $session();
				if ( null === $s ) {
					return '';
				}
				$dates = $this->dates( $c );
				$first = $dates['attended'][0] ?? null;
				if ( null === $first ) {
					$start = $s->start_utc();
					if ( null === $start ) {
						return '';
					}
					$first = array( $start, $start->modify( '+' . $s->duration_min . ' minutes' ) );
				}
				$zone   = new \DateTimeZone( Schedule::is_zone( $s->timezone ) ? $s->timezone : 'UTC' );
				$format = (string) get_option( 'time_format', 'H:i' );
				return sprintf(
					/* translators: 1: start time, 2: end time, 3: city of the meeting's time zone. */
					__( '%1$s–%2$s (%3$s)', 'rooster-lms' ),
					(string) wp_date( $format, $first[0]->getTimestamp(), $zone ),
					(string) wp_date( $format, $first[1]->getTimestamp(), $zone ),
					LiveMarkup::city( $s->timezone )
				);
			},
			'event_duration' => function () use ( $c, $session ): string {
				$s = $session();
				if ( null === $s ) {
					return '';
				}
				$minutes = 0;
				foreach ( $this->dates( $c )['attended'] as $date ) {
					$minutes += max( 0, intdiv( $date[1]->getTimestamp() - $date[0]->getTimestamp(), 60 ) );
				}
				return self::duration_text( $minutes > 0 ? $minutes : $s->duration_min );
			},
			'attended_count' => function () use ( $c, $session ): string {
				if ( null === $session() ) {
					return '';
				}
				$dates = $this->dates( $c );
				/* translators: 1: dates attended, 2: dates of the series. */
				return sprintf( _n( '%1$s of %2$s date', '%1$s of %2$s dates', $dates['total'], 'rooster-lms' ), number_format_i18n( count( $dates['attended'] ) ), number_format_i18n( $dates['total'] ) );
			},
			'venue'          => static function () use ( $lang, $session ): string {
				$s = $session();
				if ( null === $s ) {
					return '';
				}
				if ( $s->venue_id > 0 && in_array( $s->delivery, array( Delivery::IN_PERSON, Delivery::HYBRID ), true ) ) {
					$venue = Services::venue_repo()->get( $s->venue_id );
					$name  = (string) ( Services::venue_repo()->names( array( $s->venue_id ), $lang )[ $s->venue_id ]['name'] ?? '' );
					$city  = null === $venue ? '' : trim( $venue->city );
					return '' === $city ? $name : ( '' === $name ? $city : $name . ', ' . $city );
				}
				return __( 'Online', 'rooster-lms' );
			},
			'instructor'     => fn(): string => $this->instructors( $session(), $lang ),
		);
	}

	private function dates( Certificate $c ): array {
		if ( isset( $this->dates[ $c->id ] ) ) {
			return $this->dates[ $c->id ];
		}
		$source   = $this->source( $c );
		$attended = array();
		$total    = 0;
		if ( null !== $source['occurrence'] ) {
			$attended[] = array( $source['occurrence']->start(), $source['occurrence']->end() );
			$total      = 1;
		} elseif ( null !== $source['session'] && CertificateKind::SERIES === $c->kind ) {
			$rows = Db::rows( 'SELECT o.starts_at, o.ends_at, a.status FROM %i o LEFT JOIN %i a ON a.occurrence_id = o.id AND a.user_id = %d WHERE o.session_id = %d AND o.state = %d ORDER BY o.starts_at, o.id', Db::table( 'live_occurrences' ), Db::table( 'attendance' ), $c->user_id, $source['session']->id, Occurrence::SCHEDULED );
			$total = count( $rows );
			foreach ( $rows as $row ) {
				if ( CertificateService::attended( $row['status'] ) ) {
					$attended[] = array( new \DateTimeImmutable( (string) $row['starts_at'], new \DateTimeZone( 'UTC' ) ), new \DateTimeImmutable( (string) $row['ends_at'], new \DateTimeZone( 'UTC' ) ) );
				}
			}
		}
		$this->dates[ $c->id ] = array(
			'attended' => $attended,
			'total'    => $total,
		);
		return $this->dates[ $c->id ];
	}

	private function date_text( Certificate $c ): string {
		$s = $this->source( $c )['session'];
		if ( null === $s ) {
			return Format::date( $c->issued_at );
		}
		$zone  = new \DateTimeZone( Schedule::is_zone( $s->timezone ) ? $s->timezone : 'UTC' );
		$dates = $this->dates( $c )['attended'];
		if ( array() === $dates ) {
			$start = $s->start_utc();
			$dates = null === $start ? array() : array( array( $start, $start ) );
		}
		if ( array() === $dates ) {
			return Format::date( $c->issued_at );
		}
		/* translators: PHP date format of a certificate's event date, e.g. "Thu 5 Nov 2026". */
		$format = __( 'D j M Y', 'rooster-lms' );
		$days   = array_map( static fn( array $d ): string => (string) wp_date( $format, $d[0]->getTimestamp(), $zone ), $dates );
		if ( count( $days ) <= 3 ) {
			return implode( ', ', array_values( array_unique( $days ) ) );
		}
		/* translators: 1: first date attended, 2: last date attended. */
		return sprintf( __( '%1$s – %2$s', 'rooster-lms' ), $days[0], $days[ count( $days ) - 1 ] );
	}

	private function instructors( ?Session $s, string $lang ): string {
		if ( null === $s ) {
			return '';
		}
		$links = array();
		if ( $s->unit_id > 0 ) {
			$links = Services::person_repo()->links_to( PersonTarget::LESSON, array( $s->unit_id ), LinkState::ACTIVE );
		}
		if ( array() === $links && $s->course_id > 0 ) {
			$links = Services::person_repo()->links_to( PersonTarget::COURSE, array( $s->course_id ), LinkState::ACTIVE );
		}
		$ids = array();
		foreach ( $links as $link ) {
			if ( $link instanceof PersonLink && ! in_array( $link->person_id, $ids, true ) ) {
				$ids[] = $link->person_id;
			}
			if ( count( $ids ) >= 3 ) {
				break;
			}
		}
		if ( array() === $ids ) {
			return '';
		}
		$persons = Services::person_repo()->get_many( $ids );
		$need    = array();
		foreach ( $persons as $p ) {
			$need[ $p->id ] = array(
				'given_name'  => $p->given_name,
				'family_name' => $p->family_name,
				'honorific'   => $p->honorific,
			);
		}
		$found = Language::normalize( $lang ) === Language::normalize( Providers::current()->default_language() ) ? $need : Services::strings()->get_many_fields( TextObject::PERSON, $need, $lang );
		$names = array();
		foreach ( $ids as $id ) {
			$row = $found[ $id ] ?? ( $need[ $id ] ?? null );
			if ( null !== $row ) {
				$names[] = Person::full_name( (string) $row['given_name'], (string) $row['family_name'], (string) $row['honorific'] );
			}
		}
		return implode( ', ', array_filter( $names ) );
	}

	public static function duration_text( int $minutes ): string {
		if ( $minutes < 60 ) {
			/* translators: %d: minutes. */
			return sprintf( __( '%d min', 'rooster-lms' ), $minutes );
		}
		$h = intdiv( $minutes, 60 );
		$m = $minutes % 60;
		/* translators: 1: hours, 2: minutes. */
		return 0 === $m ? sprintf( _n( '%d hour', '%d hours', $h, 'rooster-lms' ), $h ) : sprintf( __( '%1$d h %2$d min', 'rooster-lms' ), $h, $m );
	}

	private function score( Certificate $c ): string {
		$course = Services::course_repo()->get( $c->course_id );
		if ( null === $course || CompletionRule::FINAL_QUIZ !== $course->completion_rule ) {
			return '';
		}
		$score = Db::value( 'SELECT score FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $c->user_id, $c->course_id, $c->cycle );
		return null === $score ? '' : Format::percent( (int) round( (float) $score ) );
	}

	private function template( Certificate $c, string $lang ): string {
		$post = $this->template_post( $c, $lang );
		if ( $post > 0 ) {
			$content = (string) get_post_field( 'post_content', $post, 'raw' );
			if ( '' !== trim( $content ) ) {
				return self::fit_layout( do_blocks( $content ) );
			}
		}
		$file = ROOSTER_LMS_DIR . 'templates/certificate/' . ( $c->is_attendance() ? self::ATTENDANCE_TEMPLATE_FILE : 'default.html' );
		if ( is_readable( $file ) ) {
			$html = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a bundled template file.
			if ( '' !== trim( $html ) ) {
				return do_blocks( $html );
			}
		}
		return self::BUILTIN;
	}
}
