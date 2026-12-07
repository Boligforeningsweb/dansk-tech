<?php
if (!defined('APP_ROOT')) { http_response_code(404); exit; }

// Danish keeps its established URLs. English has explicit, shareable URLs.
function locale() {
  $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
  return $path === '/en' || str_starts_with($path, '/en/') ? 'en' : 'da';
}

function language_tag($language = null) {
  return ($language ?? locale()) === 'en' ? 'en-GB' : 'da-DK';
}

// Keep old shared language links working and consolidate them on the clean URL.
function redirect_legacy_language() {
  if (!array_key_exists('site_language', $_GET)) {
    return;
  }
  $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
  $selected = query_value('site_language');
  unset($_GET['site_language']);
  $query = http_build_query($_GET);
  $language = in_array($selected, ['da', 'en'], true) ? $selected : locale();
  redirect(locale_path($path, $language) . ($query === '' ? '' : '?' . $query));
}

function t($message, array $parameters = []) {
  static $english = null;
  if (locale() === 'en') {
    $english ??= load_json('data/translations/en.json');
    $message = $english[$message] ?? $message;
  }
  return strtr($message, $parameters);
}

function locale_path($path = '/', $language = null) {
  $language ??= locale();
  // Keep fragments outside path translation, including links to the homepage.
  $fragment = '';
  if (($hash = strpos($path, '#')) !== false) {
    $fragment = substr($path, $hash);
    $path = substr($path, 0, $hash);
  }
  if ($path === '/en' || str_starts_with($path, '/en/')) {
    $path = substr($path, 3) ?: '/';
    $path = preg_replace('#^/alternatives(?=/|$)#', '/alternativer', $path);
  }
  if ($language === 'en') {
    $path = preg_replace('#^/alternativer(?=/|$)#', '/alternatives', $path);
    return '/en' . ($path === '/' ? '' : $path) . $fragment;
  }
  return $path . $fragment;
}

function badge_language() {
  return isset($_GET['sprog']) && in_array($_GET['sprog'], ['da', 'en'], true) ? $_GET['sprog'] : locale();
}

function query_value($key, $default = '') {
  return is_string($_GET[$key] ?? null) ? $_GET[$key] : $default;
}

function locale_url($path = '/', $language = null) {
  return SITE_URL . ltrim(locale_path($path, $language), '/');
}

function switch_language_url($language) {
  $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
  $query = http_build_query(array_diff_key($_GET, ['site_language' => true]));
  return locale_path($path, $language) . ($query === '' ? '' : '?' . $query);
}

// Translation files stay separate from the community-maintained product list.
// A changed source description invalidates its translation until reviewed.
function product_translation(array $product) {
  static $translations = null;
  $translations ??= load_json('data/translations/products.en.json');
  $translation = $translations[$product['url']] ?? [];
  $hash = hash('sha256', $product['name'] . "\n" . $product['description']);
  return ($translation['sourceHash'] ?? '') === $hash && is_string($translation['description'] ?? null)
    && trim($translation['description']) !== '' ? $translation['description'] : null;
}

function product_description(array $product) {
  return locale() === 'en' ? (product_translation($product) ?? $product['description']) : $product['description'];
}

function product_description_language(array $product) {
  return locale() === 'en' && product_translation($product) !== null ? 'en' : 'da';
}
