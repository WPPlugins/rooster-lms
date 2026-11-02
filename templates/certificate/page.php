<?php

defined( 'ABSPATH' ) || exit;

$rooster_lms_page = isset( $rooster_lms_page ) && is_array( $rooster_lms_page ) ? $rooster_lms_page : array();
$rooster_lms_mode = 'print' === ( $rooster_lms_page['mode'] ?? '' ) ? 'print' : 'card';
$rooster_lms_css  = <<<'CSS'
	*, *::before, *::after { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: #f0f0f1; color: #1d2327; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
	.rooster-lms-certificate-page__bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: center; padding: 16px; }
	.rooster-lms-certificate-page__bar button, .rooster-lms-certificate-page__bar a { font: inherit; font-size: 15px; padding: 8px 18px; border-radius: 4px; border: 1px solid #1d2327; background: #fff; color: #1d2327; text-decoration: none; cursor: pointer; }
	.rooster-lms-certificate-page__bar button { background: #1d2327; color: #fff; }
	.rooster-lms-certificate-page__sheet { position: relative; display: flex; flex-direction: column; width: 297mm; max-width: 100%; aspect-ratio: 297 / 210; margin: 0 auto 32px; padding: 12mm; overflow: hidden; background-color: #fff; box-shadow: 0 2px 12px rgba(0, 0, 0, 0.15); }
	.rooster-lms-certificate-page__body { display: flex; flex: 1 1 auto; flex-direction: column; min-height: 0; }
	.rooster-lms-certificate-page__body > :only-child { flex: 1 1 auto; }
	.rooster-lms-certificate-page__body > .rooster-lms-certificate { display: flex; flex-direction: column; justify-content: center; min-height: 0 !important; }
	.rooster-lms-certificate-page__sheet.is-layout { padding: 0; }
	.rooster-lms-certificate-layout { container-type: size; margin: 0 !important; }
	.rooster-lms-certificate-page__sheet[style*="background-image"] .rooster-lms-certificate-layout { background-image: none !important; background-color: transparent !important; }
	.rooster-lms-certificate-page__logo { position: absolute; z-index: 2; height: auto; max-height: 40%; object-fit: contain; }
	.rooster-lms-certificate-page__logo.is-tl { top: 20mm; left: 20mm; }
	.rooster-lms-certificate-page__logo.is-tc { top: 20mm; left: 50%; transform: translateX(-50%); }
	.rooster-lms-certificate-page__logo.is-tr { top: 20mm; right: 20mm; }
	.rooster-lms-certificate-page__logo.is-bl { bottom: 20mm; left: 20mm; }
	.rooster-lms-certificate-page__logo.is-bc { bottom: 20mm; left: 50%; transform: translateX(-50%); }
	.rooster-lms-certificate-page__logo.is-br { bottom: 20mm; right: 20mm; }
	.rooster-lms-certificate-page__sheet img { max-width: 100%; height: auto; }
	.rooster-lms-certificate-page__card { max-width: 560px; margin: 48px auto; padding: 24px 28px; background: #fff; border-radius: 6px; box-shadow: 0 2px 12px rgba(0, 0, 0, 0.12); }
	.rooster-lms-certificate-card__status { margin: 0 0 16px; font-size: 18px; font-weight: 600; }
	.rooster-lms-certificate-card.is-valid .rooster-lms-certificate-card__status { color: #00703c; }
	.rooster-lms-certificate-card.is-expired .rooster-lms-certificate-card__status, .rooster-lms-certificate-card.is-revoked .rooster-lms-certificate-card__status { color: #b32d2e; }
	.rooster-lms-certificate-card__fields { display: grid; grid-template-columns: max-content 1fr; gap: 8px 16px; margin: 0; }
	.rooster-lms-certificate-card__fields dt { font-weight: 600; }
	.rooster-lms-certificate-card__fields dd { margin: 0; overflow-wrap: anywhere; }
	@page { size: A4 landscape; margin: 0; }
	@media print {
		html, body { background: #fff; }
		.rooster-lms-certificate-page__bar { display: none; }
		html, body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
		.rooster-lms-certificate-page__sheet { width: 297mm; max-width: none; height: 210mm; aspect-ratio: auto; margin: 0; box-shadow: none; page-break-after: avoid; break-after: avoid; }
	}
CSS;
?><!DOCTYPE html>
<html lang="<?php echo esc_attr( (string) ( $rooster_lms_page['lang'] ?? 'en' ) ); ?>" dir="<?php echo is_rtl() ? 'rtl' : 'ltr'; ?>">
<head>
<meta charset="<?php echo esc_attr( (string) get_bloginfo( 'charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title><?php echo esc_html( (string) ( $rooster_lms_page['title'] ?? '' ) ); ?></title>
<?php \RoosterLMS\Core\Output::style( 'rooster-lms-certificate', $rooster_lms_css ); ?>
</head>
<body class="rooster-lms-certificate-page is-<?php echo esc_attr( $rooster_lms_mode ); ?>" data-rooster-ui="rooster-lms/certificate">
<?php if ( 'print' === $rooster_lms_mode ) : ?>
<div class="rooster-lms-certificate-page__bar">
	<button type="button" data-rl-print><?php echo esc_html__( 'Print', 'rooster-lms' ); ?></button>
	<?php if ( '' !== (string) ( $rooster_lms_page['back'] ?? '' ) ) : ?>
		<a href="<?php echo esc_url( (string) $rooster_lms_page['back'] ); ?>"><?php echo esc_html__( 'My certificates', 'rooster-lms' ); ?></a>
	<?php endif; ?>
</div>
	<?php $rooster_lms_layout = str_contains( (string) ( $rooster_lms_page['body'] ?? '' ), 'rooster-lms-certificate-layout' ); ?>
<main class="rooster-lms-certificate-page__sheet<?php echo $rooster_lms_layout ? ' is-layout' : ''; ?>"<?php echo '' !== (string) ( $rooster_lms_page['sheet'] ?? '' ) ? ' style="' . esc_attr( (string) $rooster_lms_page['sheet'] ) . '"' : ''; ?>>
	<?php echo wp_kses( (string) ( $rooster_lms_page['logo'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?>
	<div class="rooster-lms-certificate-page__body"><?php echo wp_kses( (string) ( $rooster_lms_page['body'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?></div>
</main>
	<?php wp_print_inline_script_tag( 'document.querySelector("[data-rl-print]").addEventListener("click",function(){window.print();});' ); ?>
<?php else : ?>
<main class="rooster-lms-certificate-page__card">
	<?php echo wp_kses( (string) ( $rooster_lms_page['body'] ?? '' ), \RoosterLMS\UI\Kses::front() ); ?>
</main>
<?php endif; ?>
</body>
</html>
