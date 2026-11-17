<?php
/**
 * brand.php - Penjenamaan berpusat untuk halaman auth.
 *
 * ======================================================================
 *  JANGAN letak logo terus dalam login.php / forgot.php / reset_password.php.
 *
 *  Tetapan logo disimpan DI SINI supaya apabila mana-mana halaman auth
 *  diganti pada masa hadapan, penjenamaan tidak hilang. Sebelum ini
 *  login.php yang diganti telah memadam logo secara tidak sengaja -
 *  fail ini menghalang perkara itu berulang.
 * ======================================================================
 *
 * Fail imej diperlukan (letak dalam folder yang sama):
 *   logoMCTL.png       - halaman auth (latar putih)
 *   logoMCTL_Dash.png  - sidebar (latar gelap) - lihat sidebar.php
 */

// Nama fail logo dan tinggi paparan. Ubah di sini sahaja.
define('BRAND_LOGO',        'logoMCTL.png');
define('BRAND_LOGO_HEIGHT', '64px');
define('BRAND_ALT',         'Micro-CTL Automation Sendirian Berhad');
define('BRAND_SUBTITLE',    'Micro-CTL Employee Management System');

// Company photo for the left panel of the sign-in pages.
// Drop the file in the same folder as this script. If it is missing the
// panel falls back to a plain gradient rather than showing a broken image.
define('BRAND_LOGIN_IMAGE', 'loginBG.jpg');
define('BRAND_TAGLINE',     'Leave, claims and memos - managed in one secure system.');

/**
 * Kepala kad auth: logo + subtajuk.
 * Gantikan seluruh blok <div class="auth-header"> dengan panggilan ini.
 */
function authHeader()
{
    $logo     = htmlspecialchars(BRAND_LOGO, ENT_QUOTES, 'UTF-8');
    $alt      = htmlspecialchars(BRAND_ALT, ENT_QUOTES, 'UTF-8');
    $subtitle = htmlspecialchars(BRAND_SUBTITLE, ENT_QUOTES, 'UTF-8');
    $height   = BRAND_LOGO_HEIGHT;

    return <<<HTML
<style>
/* ---------------------------------------------------------------------
   Logo halaman auth.

   Kunci penyelesaian sama seperti sidebar:
     max-width: 100%   -> tidak melimpah keluar kad
     max-height        -> mengehadkan logo memanjang
     width: auto       -> mengecil mengikut nisbah asal
     margin: 0 auto    -> berada di tengah

   TIADA penapis warna di sini kerana kad auth berlatar putih dan
   logo asal berwarna gelap.
   --------------------------------------------------------------------- */
.auth-header {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    overflow: hidden;
}

.auth-header .brand-logo {
    display: block;
    width: 100%;
    max-width: 100%;
    line-height: 0;
    margin-bottom: 0.6rem;
}

.auth-header .brand-logo img {
    display: block;
    width: auto;
    max-width: 100%;
    max-height: {$height};
    height: auto;
    margin: 0 auto;
    object-fit: contain;
    filter: brightness(0) invert(1);
}

.auth-header .subtitle {
    margin: 0;
    text-align: center;
}

@media (max-width: 480px) {
    .auth-header .brand-logo img { max-height: 48px; }
}
</style>
<div class="auth-header">
    <span class="brand-logo"><img src="{$logo}" alt="{$alt}"></span>
    <p class="subtitle">{$subtitle}</p>
</div>
HTML;
}

/**
 * Copyright line for the auth pages.
 *
 * The signed-in pages get their copyright from the sticky footer in
 * sidebar.php, but login has no sidebar, so it needs its own. The year
 * is taken from Malaysian time so it does not roll over early or late
 * for a server set to another zone.
 */
function authFooter()
{
    $year = (new DateTime('now', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y');
    return '<div class="auth-copyright">'
         . '&copy; ' . $year . ' Micro-CTL Automation Sdn. Bhd. Hakcipta Terpelihara.'
         . '<span>MEMS &middot; Employee Management System</span>'
         . '</div>';
}

/**
 * Left panel for the sign-in pages.
 *
 * Emits the panel plus the styles that turn .auth-container into a
 * two-column split. Kept here rather than in style.css so the photo
 * path and the missing-file fallback are decided in one place, and so
 * the four auth pages need only a single call each.
 *
 * On phones the panel is hidden and the same photo becomes the page
 * background behind the form, with a scrim so the fields stay readable.
 */
function authPanel()
{
    $img      = BRAND_LOGIN_IMAGE;
    $hasImg   = $img !== '' && is_file(__DIR__ . '/' . $img);
    $imgUrl   = $hasImg ? htmlspecialchars($img, ENT_QUOTES, 'UTF-8') : '';
    $logo     = htmlspecialchars(BRAND_LOGO, ENT_QUOTES, 'UTF-8');
    $hasLogo  = BRAND_LOGO !== '' && is_file(__DIR__ . '/' . BRAND_LOGO);
    $tagline  = htmlspecialchars(BRAND_TAGLINE, ENT_QUOTES, 'UTF-8');
    $alt      = htmlspecialchars(BRAND_ALT, ENT_QUOTES, 'UTF-8');
    $year     = (new DateTime('now', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y');

    // The photo is applied through a CSS custom property so the desktop
    // panel and the mobile background read from the same value.
    $imgCss = $hasImg
        ? "--auth-photo: url('" . $imgUrl . "');"
        : "--auth-photo: none;";

    $photoNote = $hasImg ? '' :
        '<div class="auth-photo-missing">'
      . 'Add <code>' . htmlspecialchars($img, ENT_QUOTES, 'UTF-8') . '</code> '
      . 'to the MEMS folder to show a company photo here.'
      . '</div>';

    $logoHtml = $hasLogo
        ? '<img class="auth-panel-logo" src="' . $logo . '" alt="' . $alt . '">'
        : '<div class="auth-panel-wordmark">MEMS</div>';

    return <<<HTML
<style>:root { {$imgCss} }</style>
<aside class="auth-panel">
  <div class="auth-panel-photo"></div>
  <div class="auth-panel-scrim"></div>
  <div class="auth-panel-body">
    {$logoHtml}
    <h2 class="auth-panel-title">Building a Better Workplace</h2>
    <p class="auth-panel-tagline">{$tagline}</p>
    {$photoNote}
  </div>
  <div class="auth-panel-copy">
    &copy; {$year} Micro-CTL Automation Sdn. Bhd. Hakcipta Terpelihara.
  </div>
</aside>
HTML;
}
