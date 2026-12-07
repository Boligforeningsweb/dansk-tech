<?php
// Unit and real HTTP checks. Run: php tools/check-language-preferences.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
$cache = sys_get_temp_dir() . '/dts-preferences-' . bin2hex(random_bytes(8));
mkdir($cache);
file_put_contents($cache . '/contributors.json', '[]');
$_SERVER['DTS_CACHE_DIR'] = $cache;
require APP_ROOT . '/lib/bootstrap.php';
function check($condition, $message) {
  if (!$condition) { throw new RuntimeException($message); }
}
$server = null;
register_shutdown_function(function() use (&$server, $cache) {
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  foreach (glob($cache . '/*') as $file) { if (is_file($file)) unlink($file); }
  rmdir($cache);
});
try {
  // Ask the OS for an available local port, then start the actual front controller.
  $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
  check($socket !== false, 'Kunne ikke finde en ledig testport.');
  $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
  fclose($socket);
  $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, APP_ROOT . '/tools/dev-router.php'],
    [['pipe', 'r'], ['file', $cache . '/server.log', 'a'], ['file', $cache . '/server.log', 'a']], $pipes,
    APP_ROOT, array_merge(getenv(), ['DTS_CACHE_DIR' => $cache, 'PHP_CLI_SERVER_WORKERS' => '']));
  check(is_resource($server), 'Kunne ikke starte den lokale testserver.');
  fclose($pipes[0]);
  $ready = false;
  for ($i = 0; $i < 100; $i++) {
    $connection = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.05);
    if ($connection) { fclose($connection); $ready = true; break; }
    usleep(20000);
  }
  check($ready, 'Testserveren blev ikke klar.');
  $request = function($path, $accept = '', $cookie = '', $agent = 'DTS-Preference-Review') use ($port) {
    $headers = ['User-Agent: ' . $agent];
    if ($accept !== '') $headers[] = 'Accept-Language: ' . $accept;
    if ($cookie !== '') $headers[] = 'Cookie: dts_language=' . $cookie;
    $context = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
    $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    check($body !== false, 'HTTP-request fejlede: ' . $path);
    $response = [];
    foreach ($http_response_header as $line) {
      if (preg_match('#^HTTP/\S+ (\d+)#', $line, $match)) $response['status'] = (int) $match[1];
      elseif (str_contains($line, ':')) { [$key, $value] = explode(':', $line, 2); $response[strtolower($key)] = trim($value); }
    }
    return [$response, $body];
  };
  $cases = [
    ['/', '', '', 200, null, 'da'],
    ['/', 'en-US,en;q=0.9', '', 200, null, 'da'],
    ['/', 'de-DE,de;q=0.9', '', 200, null, 'da'],
    ['/', 'da-DK', 'en', 200, null, 'da'],
    ['/en', 'da-DK', 'da', 200, null, 'en'],
    ['/?q=Stripe&utm_source=test', 'en-GB', '', 200, null, 'da'],
    ['/?site_language=da', 'en-US', 'en', 301, '/', null],
    ['/?site_language=en&q=Stripe&utm_source=test', 'da-DK', 'da', 301, '/en?q=Stripe&utm_source=test', null],
    ['/en?site_language=en', 'da-DK', 'da', 301, '/en', null],
    ['/en?site_language=da', 'en-US', 'en', 301, '/', null],
    ['/en?site_language=invalid&q=Stripe', 'en-US', 'en', 301, '/en?q=Stripe', null],
    ['/en?site_language[]=da', 'en-US', 'en', 301, '/en', null],
    ['/alternativer/stripe', 'en-US', 'en', 200, null, 'da'],
    ['/en/alternatives/stripe', 'da-DK', '', 200, null, 'en'],
    ['/en/alternatives/stripe?site_language=da', 'en-US', '', 301, '/alternativer/stripe', null],
    ['/en/badge?produkt=alunta-com&sprog=da', 'da-DK', '', 200, null, 'en'],
    ['/en/badge?produkt=alunta-com&sprog=da&site_language=da', '', '', 301, '/badge?produkt=alunta-com&sprog=da', null],
    ['/', 'en-US', 'en', 200, null, 'da', 'Googlebot'],
    ['/en', 'da-DK', '', 200, null, 'en', 'Googlebot'],
    ['/en//example.com?site_language=da', 'en-US', '', 404, null, 'en'],
  ];
  foreach ($cases as $case) {
    [$path, $accept, $cookie, $status, $location, $language] = $case;
    [$response, $body] = $request($path, $accept, $cookie, $case[6] ?? 'DTS-Preference-Review');
    check($response['status'] === $status, 'Forkert HTTP-status: ' . $path . ' / ' . $accept);
    check(($response['location'] ?? null) === $location, 'Forkert redirect: ' . $path);
    if ($language) {
      check(str_contains($body, '<html lang="' . $language . '"'), 'Forkert HTML-sprog: ' . $path);
      check(($response['content-language'] ?? '') === language_tag($language), 'Forkert Content-Language.');
    }
    check(!isset($response['set-cookie']), 'Sprog afhænger af en cookie: ' . $path);
    check(!str_contains($response['vary'] ?? '', 'Accept-Language'), 'Sprog varierer med browseren: ' . $path);
  }
  foreach (['/sitemap.xml', '/badge/vi-stoetter-dansk-tech.svg', '/en/badge/vi-stoetter-dansk-tech.svg'] as $path) {
    [$response] = $request($path, 'en-US', 'da');
    check($response['status'] === 200 && !isset($response['set-cookie']), 'En ressource ændrer sprogpræferencen: ' . $path);
  }
  echo 'OK: ' . count($cases) . " HTTP-forløb med faste sprog-URL’er, gamle links, crawlere og ressourcer.\n";
} catch (Throwable $error) {
  fwrite(STDERR, 'FEJL: ' . $error->getMessage() . "\n");
  exit(1);
}
