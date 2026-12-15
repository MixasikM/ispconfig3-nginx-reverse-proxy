<?php

error_reporting(E_ALL);

$repo_root = dirname(__DIR__);
require_once __DIR__ . '/Stubs/IspConfigStubs.php';
require_once $repo_root . '/usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php';

$options = getopt('', array(
	'nginx-dir::',
	'apache-dir::',
	'web-root::',
	'ssl-cert::',
	'ssl-key::',
	'http2-mode::',
));

$nginx_dir = $options['nginx-dir'] ?? '';
$apache_dir = $options['apache-dir'] ?? '';
$web_root = rtrim((string) ($options['web-root'] ?? '/tmp/nrp-web'), '/');
$ssl_cert = $options['ssl-cert'] ?? ($web_root . '/clients/client1/web1/ssl/https.example.com-le.crt');
$ssl_key = $options['ssl-key'] ?? ($web_root . '/clients/client1/web1/ssl/https.example.com-le.key');
$http2_mode = $options['http2-mode'] ?? 'modern';

tpl::$template_dir = $repo_root . '/usr/local/ispconfig/server/conf-custom';

global $app, $conf;
$app = new IspConfigFakeApp();
$app->getconf->server_config['web'] = array(
	'website_basedir' => $web_root,
	'website_symlinks_rel' => 'n',
);
$conf = array(
	'server_id' => 1,
	'services' => array('web' => true),
);

$dirs = array(
	$web_root . '/http.example.com/web',
	$web_root . '/https.example.com/web',
	$web_root . '/dual.example.com/web',
	$web_root . '/clients/client1/web1/web',
	$web_root . '/clients/client1/web1/tmp',
	$web_root . '/clients/client1/web1/webdav',
	$web_root . '/clients/client1/web1/ssl',
	$web_root . '/clients/client1/web2/web',
	$web_root . '/clients/client1/web2/tmp',
	$web_root . '/clients/client1/web2/webdav',
	$web_root . '/clients/client1/web2/ssl',
);
foreach ($dirs as $dir) {
	if (!is_dir($dir)) {
		mkdir($dir, 0755, true);
	}
}

if (!is_file($ssl_cert)) {
	file_put_contents($ssl_cert, "-----BEGIN CERTIFICATE-----\nDUMMY1\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nDUMMY2\n-----END CERTIFICATE-----\n");
}
if (!is_file($ssl_key)) {
	file_put_contents($ssl_key, "DUMMYKEY\n");
}

if ($nginx_dir !== '') {
	if (!is_dir($nginx_dir)) {
		mkdir($nginx_dir, 0755, true);
	}

	$plugin = new nginx_reverse_proxy_plugin();
	$plugin->nginx_sites_available = $nginx_dir;
	$plugin->nginx_sites_enabled = $nginx_dir . '/enabled';
	$plugin->http2_directive_supported = ($http2_mode === 'modern');
	$plugin->test_nginx_callback = function () {
		return true;
	};
	$plugin->reload_nginx_callback = function () {
		return true;
	};

	// Fixture 1: Plain HTTP site
	$plugin->insert('web_domain_insert', array(
		'old' => array(),
		'new' => array(
			'domain_id' => 1,
			'domain' => 'http.example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'ip_address' => '*',
			'ipv6_address' => '',
			'document_root' => $web_root . '/clients/client1/web1',
			'ssl' => 'n',
			'errordocs' => 'y',
			'nginx_directives' => "client_max_body_size 50m;\nlocation /healthz { return 200 'ok'; }",
			'active' => 'y',
		),
	));

	// Prepare SSL dir for Fixture 2 matching $ssl_cert / $ssl_key
	$fixture2_ssl_dir = $web_root . '/clients/client1/web2/ssl';
	copy($ssl_cert, $fixture2_ssl_dir . '/https.example.com-le.crt');
	copy($ssl_key, $fixture2_ssl_dir . '/https.example.com-le.key');

	// Fixture 2: HTTPS + ACME + rewrite_to_https + SEO redirect
	$plugin->insert('web_domain_insert', array(
		'old' => array(),
		'new' => array(
			'domain_id' => 2,
			'domain' => 'https.example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'seo_redirect' => 'non_www_to_www',
			'ip_address' => '*',
			'ipv6_address' => '',
			'document_root' => $web_root . '/clients/client1/web2',
			'ssl' => 'y',
			'ssl_letsencrypt' => 'y',
			'rewrite_to_https' => 'y',
			'enable_http2' => 'y',
			'errordocs' => 'n',
			'active' => 'y',
		),
	));
}

if ($apache_dir !== '') {
	if (!is_dir($apache_dir)) {
		mkdir($apache_dir, 0755, true);
	}

	$tpl = new tpl();
	$tpl->newTemplate('vhost.conf.master');
	$tpl->setVar(array(
		'web_basedir' => $web_root,
		'domain' => 'https.example.com',
		'alias' => 'ServerAlias www.https.example.com',
		'web_document_root' => $web_root . '/clients/client1/web1/web',
		'web_document_root_www' => $web_root . '/https.example.com/web',
		'document_root' => $web_root . '/clients/client1/web1',
		'allow_override' => 'All',
		'php' => 'php-fpm',
		'use_socket' => 1,
		'use_tcp' => 0,
		'fpm_socket' => $web_root . '/clients/client1/web1/tmp/php.sock',
		'rewrite_enabled' => 1,
		'rewrite_to_https' => 'y',
		'logging' => 'none',
		'errordocs' => 1,
		'ssi' => 'n',
		'suexec' => 'n',
		'apache_directives' => 'Header always set X-Proxy-Backend "apache2"',
	));
	$tpl->setLoop('vhosts', array(
		array('port' => 80, 'ip_address' => '203.0.113.10', 'ssl_enabled' => 0),
		array('port' => 443, 'ip_address' => '203.0.113.10', 'ssl_enabled' => 1),
	));

	file_put_contents($apache_dir . '/https.example.com.vhost', $tpl->grab());
}

echo "Rendered fixtures successfully.\n";
