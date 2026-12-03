<?php

/**
 * Regression: the stream fallback must expose the real HTTP status so callers
 * can refuse redirects (follow_location = 0) and error responses instead of
 * treating a redirect body as upstream content.
 */

use Modules\ZabbixTemplateUpdateManager\Support\StreamHttpFetch;

require_once dirname(__DIR__, 2).'/src/Support/StreamHttpFetch.php';

function assertStreamFetch($expected, $actual, string $message): void {
	if ($expected !== $actual) {
		fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
		exit(1);
	}
}

assertStreamFetch(302, StreamHttpFetch::statusFromHeaders(['HTTP/1.1 302 Found', 'Location: https://example.invalid/']),
	'The first status line must be parsed.');
assertStreamFetch(0, StreamHttpFetch::statusFromHeaders([]), 'Missing headers must yield status 0.');
assertStreamFetch(0, StreamHttpFetch::statusFromHeaders(['garbage']), 'Malformed status lines must yield status 0.');

$dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ztum-stream-fetch-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$router = $dir.DIRECTORY_SEPARATOR.'router.php';
file_put_contents($router, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/ok') {
	echo 'official-template-bytes';
}
elseif ($path === '/redirect') {
	header('Location: /ok', true, 302);
	echo 'redirect-body';
}
else {
	http_response_code(404);
	echo 'missing';
}
PHP);

$port = random_int(20000, 45000);
$server = proc_open(
	[PHP_BINARY, '-S', '127.0.0.1:'.$port, $router],
	[0 => ['pipe', 'r'], 1 => ['file', $dir.DIRECTORY_SEPARATOR.'out.log', 'a'], 2 => ['file', $dir.DIRECTORY_SEPARATOR.'err.log', 'a']],
	$pipes
);
if (!is_resource($server)) {
	fwrite(STDERR, "Unable to start the local PHP test server.\n");
	exit(1);
}

try {
	$ready = false;
	for ($i = 0; $i < 50 && !$ready; $i++) {
		$socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
		if (is_resource($socket)) {
			fclose($socket);
			$ready = true;
		}
		else {
			usleep(100000);
		}
	}
	assertStreamFetch(true, $ready, 'The local PHP test server did not start.');
	// A bind failure makes `php -S` exit; never probe a foreign listener on a reused port.
	assertStreamFetch(true, proc_get_status($server)['running'], 'The local PHP test server is not running (port in use?).');

	$context = static fn() => stream_context_create(['http' => ['method' => 'GET', 'timeout' => 5, 'follow_location' => 0]]);
	$base = 'http://127.0.0.1:'.$port;

	$ok = StreamHttpFetch::get($base.'/ok', $context(), 1024);
	assertStreamFetch(200, $ok['status'], 'A direct response must report 200.');
	assertStreamFetch('official-template-bytes', $ok['content'], 'A direct response body must be returned.');

	$redirect = StreamHttpFetch::get($base.'/redirect', $context(), 1024);
	assertStreamFetch(302, $redirect['status'], 'A redirect must not be followed and must report 302.');

	$missing = StreamHttpFetch::get($base.'/missing', $context(), 1024);
	assertStreamFetch(true, $missing['status'] !== 200, 'An error response must never report 200.');

	$bounded = StreamHttpFetch::get($base.'/ok', $context(), 4);
	assertStreamFetch(5, strlen((string) $bounded['content']), 'The body read must stop at maxBytes + 1 so callers can detect oversize.');
}
finally {
	if (isset($pipes[0]) && is_resource($pipes[0])) {
		fclose($pipes[0]);
	}
	proc_terminate($server);
	proc_close($server);
	foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
		@unlink($file);
	}
	@rmdir($dir);
}

echo "StreamHttpFetch tests passed.\n";
