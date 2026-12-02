<?php

/*
 * Regression guard: PHP 8.5 deprecates the magic $http_response_header local at compile time,
 * so any module file that names it emits E_DEPRECATED on every load. Response headers must be
 * read from stream metadata (stream_get_meta_data()['wrapper_data']) instead, which works on
 * every PHP version supported by Zabbix 7.x and 8.x frontends.
 */

$root = dirname(__DIR__, 2);
$forbiddenVariables = ['$http_response_header'];
$violations = [];
$scanned = 0;

foreach (['Module.php', 'actions', 'src', 'views'] as $entry) {
	$path = $root.'/'.$entry;
	$files = [];

	if (is_file($path)) {
		$files[] = $path;
	}
	elseif (is_dir($path)) {
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->isFile() && $file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}
	}

	foreach ($files as $file) {
		$scanned++;
		foreach (token_get_all((string) file_get_contents($file)) as $token) {
			if (is_array($token) && $token[0] === T_VARIABLE && in_array($token[1], $forbiddenVariables, true)) {
				$violations[] = substr($file, strlen($root) + 1).':'.$token[2].' uses '.$token[1];
			}
		}
	}
}

if ($scanned === 0) {
	fwrite(STDERR, "PHP runtime deprecation guard scanned no files.\n");
	exit(1);
}

if ($violations !== []) {
	fwrite(STDERR, "Deprecated PHP runtime variables are not allowed (PHP 8.5 E_DEPRECATED):\n- "
		.implode("\n- ", $violations)."\n");
	exit(1);
}

echo "PHP runtime deprecation guard passed ($scanned files).\n";
