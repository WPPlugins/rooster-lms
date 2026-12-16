<?php

defined( 'ABSPATH' ) || exit;

$rooster_lms_page   = isset( $rooster_lms_page ) && is_array( $rooster_lms_page ) ? $rooster_lms_page : array();
$rooster_lms_mode   = in_array( $rooster_lms_page['mode'] ?? '', array( 'print', 'preview' ), true ) ? (string) $rooster_lms_page['mode'] : 'card';
$rooster_lms_design = ( $rooster_lms_page['design'] ?? null ) instanceof \RoosterLMS\Certificates\CertificateDesign ? $rooster_lms_page['design'] : new \RoosterLMS\Certificates\CertificateDesign();
$rooster_lms_css    = <<<'CSS'
	*, *::before, *::after { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: #f0f0f1; color: #1d2327; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
	.rooster-lms-certificate-page__bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: center; padding: 16px; }
	.rooster-lms-certificate-page__bar button, .rooster-lms-certificate-page__bar a { font: inherit; font-size: 15px; padding: 8px 18px; border-radius: 4px; border: 1px solid #1d2327; background: #fff; color: #1d2327; text-decoration: none; cursor: pointer; }
	.rooster-lms-certificate-page__bar button { background: #1d2327; color: #fff; }
	.rooster-lms-certificate-page__sheet { position: relative; display: flex; flex-direction: column; max-width: 100%; margin: 0 auto 32px; padding: 12mm; overflow: hidden; background-color: #fff; box-shadow: 0 2px 12px rgba(0, 0, 0, 0.15); }
	.rooster-lms-certificate-page__body { display: flex; flex: 1 1 auto; flex-direction: column; min-height: 0; }
	.rooster-lms-certificate-page__body > :only-child { flex: 1 1 auto; }
	.rooster-lms-certificate-page__body > .rooster-lms-certificate { display: flex; flex-direction: column; justify-content: center; min-height: 0 !important; }
	.rooster-lms-certificate-page__sheet.is-layout { padding: 0; }
	.rooster-lms-certificate-layout { container-type: size; margin: 0 !important; }
	.rooster-lms-certificate-page__sheet.has-image .rooster-lms-certificate-layout { background-image: none !important; background-color: transparent !important; }
	.rooster-lms-certificate-page__veil { position: absolute; inset: 0; z-index: 0; pointer-events: none; }
	.rooster-lms-certificate-page__sheet.has-veil > .rooster-lms-certificate-page__body { position: relative; z-index: 1; }
	.rooster-lms-cert-el { position: absolute; z-index: 2; height: auto; max-height: 40%; object-fit: contain; }
	.rooster-lms-cert-el.is-figure { margin: 0; text-align: center; }
	.rooster-lms-cert-el__img { display: block; width: 100%; height: auto; }
	.rooster-lms-cert-el__name, .rooster-lms-cert-el__role { display: block; line-height: 1.3; }
	.rooster-lms-cert-el__name { margin-top: 1.5mm; font-weight: 600; }
	.rooster-lms-cert-el__role { font-size: 0.85em; }
	.rooster-lms-cert-el.is-placeholder { display: flex; align-items: center; justify-content: center; aspect-ratio: 3 / 1; padding: 1mm; border: 1px dashed currentColor; font-size: 11px; text-align: center; opacity: 0.65; }
	.rooster-lms-certificate-page__sheet img { max-width: 100%; height: auto; }
	.rooster-lms-certificate-page__card { max-width: 560px; margin: 48px auto; padding: 24px 28px; background: #fff; border-radius: 6px; box-shadow: 0 2px 12px rgba(0, 0, 0, 0.12); }
	.rooster-lms-certificate-card__status { margin: 0 0 16px; font-size: 18px; font-weight: 600; }
	.rooster-lms-certificate-card.is-valid .rooster-lms-certificate-card__status { color: #00703c; }
	.rooster-lms-certificate-card.is-expired .rooster-lms-certificate-card__status, .rooster-lms-certificate-card.is-revoked .rooster-lms-certificate-card__status { color: #b32d2e; }
	.rooster-lms-certificate-card__fields { display: grid; grid-template-columns: max-content 1fr; gap: 8px 16px; margin: 0; }
	.rooster-lms-certificate-card__fields dt { font-weight: 600; }
	.rooster-lms-certificate-card__fields dd { margin: 0; overflow-wrap: anywhere; }
	.rooster-lms-certificate-page.is-preview, .rooster-lms-certificate-page.is-preview body { background: transparent; }
	.rooster-lms-certificate-page.is-preview .rooster-lms-certificate-page__sheet { margin: 0; box-shadow: none; }
	@media print {
		html, body { background: #fff; }
		.rooster-lms-certificate-page__bar { display: none; }
		html, body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
		.rooster-lms-certificate-page__sheet { max-width: none; aspect-ratio: auto; margin: 0; box-shadow: none; page-break-after: avoid; break-after: avoid; }
	}
CSS;
$rooster_lms_sheet  = 'card' !== $rooster_lms_mode;
?><!DOCTYPE html>
<html lang="<?php echo esc_attr( (string) ( $rooster_lms_page['lang'] ?? 'en' ) ); ?>" dir="<?php echo is_rtl() ? 'rtl' : 'ltr'; ?>"<?php echo 'preview' === $rooster_lms_mode ? ' class="rooster-lms-certificate-page is-preview"' : ''; ?>>
<head>
<meta charset="<?php echo esc_attr( (string) get_bloginfo( 'charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title><?php echo esc_html( (string) ( $rooster_lms_page['title'] ?? '' ) ); ?></title>
<?php
\RoosterLMS\Core\Output::style( 'rooster-lms-certificate', $rooster_lms_css );
if ( $rooster_lms_sheet ) {
	$rooster_lms_print_css = ROOSTER_LMS_DIR . 'assets/css/certificate.css';
	if ( is_readable( $rooster_lms_print_css ) ) {
		wp_register_style( 'rooster-lms-certificate-print', plugins_url( 'assets/css/certificate.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION . '.' . (int) filemtime( $rooster_lms_print_css ) );
		wp_print_styles( array( 'rooster-lms-certificate-print' ) );
	}
	\RoosterLMS\Core\Output::style( 'rooster-lms-certificate-design', $rooster_lms_design->page_css() );
}
?>
</head>
<body class="rooster-lms-certificate-page is-<?php echo esc_attr( $rooster_lms_mode ); ?>" data-rooster-ui="rooster-lms/certificate">
<?php if ( 'print' === $rooster_lms_mode ) : ?>
<div class="rooster-lms-certificate-page__bar">
	<button type="button" data-rl-print><?php echo esc_html__( 'Print', 'rooster-lms' ); ?></button>
	<?php if ( '' !== (string) ( $rooster_lms_page['back'] ?? '' ) ) : ?>
		<a href="<?php echo esc_url( (string) $rooster_lms_page['back'] ); ?>"><?php echo esc_html__( 'My certificates', 'rooster-lms' ); ?></a>
	<?php endif; ?>
</div>
<?php endif; ?>
<?php if ( $rooster_lms_sheet ) : ?>
	<?php
	$rooster_lms_classes = $rooster_lms_design->sheet_classes();
	if ( str_contains( (string) ( $rooster_lms_page['body'] ?? '' ), 'rooster-lms-certificate-layout' ) ) {
		$rooster_lms_classes[] = 'is-layout';
	}
	?>
<main class="rooster-lms-certificate-page__sheet <?php echo esc_attr( implode( ' ', $rooster_lms_classes ) ); ?>">
	<?php if ( $rooster_lms_design->veil_strength > 0 ) : ?>
	<div class="rooster-lms-certificate-page__veil" aria-hidden="true"></div>
	<?php endif; ?>
	<?php \RoosterLMS\UI\Kses::out( (string) ( $rooster_lms_page['elements'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?>
	<div class="rooster-lms-certificate-page__body"><?php \RoosterLMS\UI\Kses::out( (string) ( $rooster_lms_page['body'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?></div>
</main>
	<?php if ( 'print' === $rooster_lms_mode ) : ?>
		<?php wp_print_inline_script_tag( 'document.querySelector("[data-rl-print]").addEventListener("click",function(){window.print();});' ); ?>
	<?php endif; ?>
<?php else : ?>
<main class="rooster-lms-certificate-page__card">
	<?php \RoosterLMS\UI\Kses::out( (string) ( $rooster_lms_page['body'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?>
</main>
<?php endif; ?>
</body>
</html>
