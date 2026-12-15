<?php

error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) {
		return false;
	}
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$repo_root = dirname(__DIR__);

require_once __DIR__ . '/Stubs/IspConfigStubs.php';
require_once $repo_root . '/usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php';
require_once __DIR__ . '/PluginTest.php';

$suite = new PluginTestSuite($repo_root);
$suite->runAll();
