<?php

class PluginTestSuite {

	/** @var string */
	private $repo_root;

	/** @var string */
	private $tmp_root;

	/** @var int */
	private $assertions = 0;

	public function __construct($repo_root) {
		$this->repo_root = rtrim($repo_root, '/');
		$this->tmp_root = sys_get_temp_dir() . '/ispconfig-nrp-test-' . bin2hex(random_bytes(4));
		mkdir($this->tmp_root, 0755, true);
	}

	public function __destruct() {
		$this->removeDir($this->tmp_root);
	}

	public function runAll() {
		$tests = array(
			'testOnInstallAndOnLoad',
			'testBasicHttpVhostAndNoIpv6Leak',
			'testDedicatedIpAndIpv6',
			'testAcmeShFullchainRelativeAndAbsoluteSymlink',
			'testRewriteToHttpsOffPreservesHttpsVhost',
			'testCertbotFallbackAndRelativeSymlink',
			'testCustomSslBundleAndDeleteCleanup',
			'testHttp2AutoDetectAndDisable',
			'testAliasSubdomainVhostSubdomainVhostAliasLifecycle',
			'testClientDeleteAndDbFalseGuard',
			'testSeoRedirectsDirectivesAndErrordocs',
			'testInactiveSiteInsertAndUpdate',
			'testNginxTestFailureRollbackAndErrArtifact',
			'testApacheVhostMasterReverseProxyBehavior',
			'testStaticConfigFilesSanity',
		);

		foreach ($tests as $method) {
			$this->$method();
			echo "[PASS] {$method}\n";
		}

		echo "All " . count($tests) . " tests passed ({$this->assertions} assertions).\n";
	}

	private function makeEnv($case_name, $nginx_test_ok = true) {
		global $app, $conf;

		$base = $this->tmp_root . '/' . $case_name;
		$sites_avail = $base . '/etc/nginx/sites-available';
		$sites_en = $base . '/etc/nginx/sites-enabled';
		$le_live = $base . '/etc/letsencrypt/live';
		$web_base = $base . '/var/www';

		foreach (array($sites_avail, $sites_en, $le_live, $web_base) as $dir) {
			if (!is_dir($dir)) {
				mkdir($dir, 0755, true);
			}
		}

		tpl::$template_dir = $this->repo_root . '/usr/local/ispconfig/server/conf-custom';

		$app = new IspConfigFakeApp();
		$app->getconf->server_config['web'] = array(
			'website_basedir' => $web_base,
			'website_symlinks_rel' => 'n',
		);
		$conf = array(
			'server_id' => 1,
			'services' => array('web' => true),
		);

		$plugin = new nginx_reverse_proxy_plugin();
		$plugin->nginx_sites_available = $sites_avail;
		$plugin->nginx_sites_enabled = $sites_en;
		$plugin->letsencrypt_live_dir = $le_live;
		$plugin->http2_directive_supported = true;

		$state = (object) array(
			'test_calls' => 0,
			'reload_calls' => 0,
			'test_ok' => $nginx_test_ok,
		);

		$plugin->test_nginx_callback = function () use ($state) {
			$state->test_calls++;
			return $state->test_ok;
		};
		$plugin->reload_nginx_callback = function () use ($state) {
			$state->reload_calls++;
			return true;
		};

		return array($plugin, $app, $base, $state);
	}

	private function testOnInstallAndOnLoad() {
		global $conf;
		list($plugin, $app) = $this->makeEnv('install_load');

		$this->assertTrue($plugin->onInstall(), 'onInstall should return true when web service is enabled');
		$conf['services']['web'] = false;
		$this->assertFalse($plugin->onInstall(), 'onInstall should return false when web service is disabled');

		$plugin->onLoad();
		$this->assertEquals(7, count($app->plugins->events), 'onLoad should register 7 events');
	}

	private function testBasicHttpVhostAndNoIpv6Leak() {
		list($plugin, $app, $base, $state) = $this->makeEnv('basic_http');

		$record = array(
			'domain_id' => 10,
			'domain' => 'example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'ip_address' => '*',
			'ipv6_address' => '',
			'document_root' => $base . '/var/www/clients/client1/web10',
			'ssl' => 'n',
			'ssl_letsencrypt' => 'n',
			'rewrite_to_https' => 'n',
			'errordocs' => 'n',
			'nginx_directives' => null,
			'active' => 'y',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));

		$vhost_file = $plugin->nginx_sites_available . '/example.com.vhost';
		$vhost_link = $plugin->nginx_sites_enabled . '/example.com.vhost';
		$this->assertTrue(is_file($vhost_file), 'vhost file should exist');
		$this->assertTrue(is_link($vhost_link), 'vhost symlink should exist');
		$this->assertEquals(1, $state->test_calls, 'nginx -t should run once');
		$this->assertEquals(1, $state->reload_calls, 'nginx reload should run once');

		$content = file_get_contents($vhost_file);
		$this->assertContains('listen 80;', $content);
		$this->assertNotContains('[::]:80', $content, 'must not emit [::]:80 when ipv6_address is empty');
		$this->assertContains('server_name example.com www.example.com;', $content);
		$this->assertContains('location ^~ /stats/', $content);
		$this->assertNotContains('client1/web1/web/stats/.htpasswd_stats', $content);
		$this->assertContains('proxy_http_version 1.1;', $content);
		$this->assertContains('location ^~ /awstats-icon/', $content);
		$this->assertNotContains('location ^~ /error/', $content);
	}

	private function testDedicatedIpAndIpv6() {
		list($plugin, $app, $base) = $this->makeEnv('ded_ip_v6');

		$record = array(
			'domain_id' => 11,
			'domain' => 'ipv6.example.com',
			'type' => 'vhost',
			'subdomain' => 'none',
			'ip_address' => '203.0.113.10',
			'ipv6_address' => '2001:db8::10',
			'document_root' => $base . '/var/www/clients/client1/web11',
			'ssl' => 'n',
			'active' => 'y',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$content = file_get_contents($plugin->nginx_sites_available . '/ipv6.example.com.vhost');

		$this->assertContains('listen 203.0.113.10:80;', $content);
		$this->assertContains('listen [2001:db8::10]:80;', $content);
	}

	private function testAcmeShFullchainRelativeAndAbsoluteSymlink() {
		foreach (array('y', 'n') as $rel) {
			list($plugin, $app, $base, $state) = $this->makeEnv('acmesh_' . $rel);
			$app->getconf->server_config['web']['website_symlinks_rel'] = $rel;

			$doc_root = $base . '/var/www/clients/client2/web20';
			$ssl_dir = $doc_root . '/ssl';
			mkdir($ssl_dir, 0755, true);

			$fullchain = "-----BEGIN CERTIFICATE-----\nLEAF\n-----END CERTIFICATE-----\n"
				. "-----BEGIN CERTIFICATE-----\nINTERMEDIATE\n-----END CERTIFICATE-----\n";
			file_put_contents($ssl_dir . '/acme.example.com-le.crt', $fullchain);
			file_put_contents($ssl_dir . '/acme.example.com-le.key', "-----BEGIN PRIVATE KEY-----\nKEY\n-----END PRIVATE KEY-----\n");

			$record = array(
				'domain_id' => 20,
				'domain' => 'acme.example.com',
				'type' => 'vhost',
				'subdomain' => 'www',
				'ip_address' => '*',
				'ipv6_address' => '',
				'document_root' => $doc_root,
				'ssl' => 'y',
				'ssl_letsencrypt' => 'y',
				'rewrite_to_https' => 'y',
				'active' => 'y',
			);

			$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
			$content = file_get_contents($plugin->nginx_sites_available . '/acme.example.com.vhost');

			$this->assertContains('ssl_certificate ' . $ssl_dir . '/acme.example.com-le.crt;', $content);
			$this->assertContains('ssl_certificate_key ' . $ssl_dir . '/acme.example.com-le.key;', $content);
			$this->assertContains('return 301 https://$host$request_uri;', $content);
			$this->assertNotContains('$server_name$request_uri', $content);
			$this->assertContains('listen 443 ssl;', $content);
			$this->assertContains('http2 on;', $content);

			// Port 80 redirect block must not include static.conf or proxy_pass
			$parts = explode('listen 443 ssl;', $content);
			$this->assertEquals(2, count($parts), 'Expected HTTP and HTTPS server blocks');
			$this->assertContains('include /etc/nginx/letsencrypt.conf;', $parts[0]);
			$this->assertNotContains('include /etc/nginx/static.conf;', $parts[0]);
			$this->assertNotContains('proxy_pass http://apache2;', $parts[0]);
			$this->assertEquals(1, $state->reload_calls);
		}
	}

	private function testRewriteToHttpsOffPreservesHttpsVhost() {
		list($plugin, $app, $base) = $this->makeEnv('no_force_https');
		$doc_root = $base . '/var/www/clients/client2/web21';
		$ssl_dir = $doc_root . '/ssl';
		mkdir($ssl_dir, 0755, true);

		$fullchain = "-----BEGIN CERTIFICATE-----\nLEAF\n-----END CERTIFICATE-----\n"
			. "-----BEGIN CERTIFICATE-----\nCHAIN\n-----END CERTIFICATE-----\n";
		file_put_contents($ssl_dir . '/dual.example.com-le.crt', $fullchain);
		file_put_contents($ssl_dir . '/dual.example.com-le.key', "KEY");

		$record = array(
			'domain_id' => 21,
			'domain' => 'dual.example.com',
			'type' => 'vhost',
			'subdomain' => 'none',
			'ip_address' => '*',
			'document_root' => $doc_root,
			'ssl' => 'y',
			'ssl_letsencrypt' => 'y',
			'rewrite_to_https' => 'n',
			'active' => 'y',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$content = file_get_contents($plugin->nginx_sites_available . '/dual.example.com.vhost');

		$this->assertNotContains('return 301 https://$host$request_uri;', $content);
		$this->assertContains('listen 443 ssl;', $content);
		$this->assertContains('listen 80;', $content);
	}

	private function testCertbotFallbackAndRelativeSymlink() {
		foreach (array('y', 'n') as $rel) {
			list($plugin, $app, $base) = $this->makeEnv('certbot_' . $rel);
			$app->getconf->server_config['web']['website_symlinks_rel'] = $rel;

			$doc_root = $base . '/var/www/clients/client3/web30';
			$ssl_dir = $doc_root . '/ssl';
			mkdir($ssl_dir, 0755, true);

			$live_domain_dir = $plugin->letsencrypt_live_dir . '/certbot.example.com';
			mkdir($live_domain_dir, 0755, true);
			file_put_contents($live_domain_dir . '/fullchain.pem', "CERT\nCHAIN\n");
			file_put_contents($live_domain_dir . '/privkey.pem', "PRIVKEY\n");

			$record = array(
				'domain_id' => 30,
				'domain' => 'certbot.example.com',
				'type' => 'vhost',
				'subdomain' => 'none',
				'ip_address' => '*',
				'document_root' => $doc_root,
				'ssl' => 'y',
				'ssl_letsencrypt' => 'y',
				'rewrite_to_https' => 'y',
				'active' => 'y',
			);

			$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
			$target_link = $ssl_dir . '/certbot.example.com-le.nginx.crt';
			$this->assertTrue(is_link($target_link), 'Certbot fallback should create -le.nginx.crt symlink');
			$link_val = readlink($target_link);
			if ($rel === 'y') {
				$this->assertTrue(strpos($link_val, '../') === 0, 'Relative symlink expected when website_symlinks_rel=y, got ' . $link_val);
			} else {
				$this->assertTrue(strpos($link_val, '/') === 0, 'Absolute symlink expected when website_symlinks_rel=n, got ' . $link_val);
			}

			$content = file_get_contents($plugin->nginx_sites_available . '/certbot.example.com.vhost');
			$this->assertContains('listen 443 ssl;', $content);
			$this->assertContains($target_link, $content);
		}
	}

	private function testCustomSslBundleAndDeleteCleanup() {
		list($plugin, $app, $base) = $this->makeEnv('custom_ssl');
		$doc_root = $base . '/var/www/clients/client4/web40';
		$ssl_dir = $doc_root . '/ssl';
		mkdir($ssl_dir, 0755, true);

		file_put_contents($ssl_dir . '/shop.example.com.crt', "-----BEGIN CERTIFICATE-----\nLEAF\n-----END CERTIFICATE-----\n");
		file_put_contents($ssl_dir . '/shop.example.com.bundle', "-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----\n");
		file_put_contents($ssl_dir . '/shop.example.com.key', "KEYDATA");

		$record = array(
			'domain_id' => 40,
			'domain' => 'shop.example.com',
			'ssl_domain' => 'shop.example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'ip_address' => '*',
			'document_root' => $doc_root,
			'ssl' => 'y',
			'ssl_letsencrypt' => 'n',
			'ssl_action' => 'save',
			'rewrite_to_https' => 'y',
			'active' => 'y',
		);

		$plugin->ssl('web_domain_insert', array('old' => array(), 'new' => $record));
		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));

		$nginx_crt = $ssl_dir . '/shop.example.com.nginx.crt';
		$this->assertTrue(is_file($nginx_crt), '.nginx.crt should be generated');
		$merged = file_get_contents($nginx_crt);
		$this->assertContains('LEAF', $merged);
		$this->assertContains('CA', $merged);

		$content = file_get_contents($plugin->nginx_sites_available . '/shop.example.com.vhost');
		$this->assertContains('ssl_certificate ' . $nginx_crt . ';', $content);

		// Test web_domain_delete cleans up .nginx.crt without PHP 8 warnings when new is empty
		$plugin->ssl('web_domain_delete', array('old' => $record, 'new' => array()));
		$this->assertFalse(is_file($nginx_crt), '.nginx.crt should be removed on web_domain_delete');
	}

	private function testHttp2AutoDetectAndDisable() {
		list($plugin, $app, $base) = $this->makeEnv('h2_modes');
		$doc_root = $base . '/var/www/clients/client5/web50';
		$ssl_dir = $doc_root . '/ssl';
		mkdir($ssl_dir, 0755, true);
		file_put_contents($ssl_dir . '/h2.example.com-le.crt', "-----BEGIN CERTIFICATE-----\nA\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nB\n-----END CERTIFICATE-----\n");
		file_put_contents($ssl_dir . '/h2.example.com-le.key', "KEY");

		$record = array(
			'domain_id' => 50,
			'domain' => 'h2.example.com',
			'type' => 'vhost',
			'ip_address' => '*',
			'document_root' => $doc_root,
			'ssl' => 'y',
			'ssl_letsencrypt' => 'y',
			'enable_http2' => 'y',
			'active' => 'y',
		);

		// Legacy Nginx (< 1.25.1)
		$plugin->http2_directive_supported = false;
		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$legacy = file_get_contents($plugin->nginx_sites_available . '/h2.example.com.vhost');
		$this->assertContains('listen 443 ssl http2;', $legacy);
		$this->assertNotContains('http2 on;', $legacy);

		// Modern Nginx (>= 1.25.1) with enable_http2 = 'n'
		$plugin->http2_directive_supported = true;
		$record['enable_http2'] = 'n';
		$plugin->update('web_domain_update', array('old' => $record, 'new' => $record));
		$disabled = file_get_contents($plugin->nginx_sites_available . '/h2.example.com.vhost');
		$this->assertContains('listen 443 ssl;', $disabled);
		$this->assertNotContains('http2', $disabled);
	}

	private function testAliasSubdomainVhostSubdomainVhostAliasLifecycle() {
		list($plugin, $app, $base, $state) = $this->makeEnv('aliases');
		$doc_root = $base . '/var/www/clients/client6/web60';
		mkdir($doc_root . '/web', 0755, true);

		$parent = array(
			'domain_id' => 60,
			'domain' => 'main.example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'ip_address' => '*',
			'document_root' => $doc_root,
			'ssl' => 'n',
			'active' => 'y',
		);

		$alias = array(
			'domain_id' => 61,
			'parent_domain_id' => 60,
			'domain' => 'alias.example.org',
			'type' => 'alias',
			'subdomain' => 'www',
			'active' => 'y',
		);

		$vhostalias = array(
			'domain_id' => 62,
			'parent_domain_id' => 60,
			'domain' => 'separate.example.net',
			'type' => 'vhostalias',
			'subdomain' => 'none',
			'web_folder' => 'web/separate',
			'ip_address' => '*',
			'document_root' => $doc_root,
			'ssl' => 'n',
			'active' => 'y',
		);

		$app->dbmaster->one_records['domain_id = 60'] = $parent;
		$app->dbmaster->all_records['parent_domain_id = 60'] = array($alias);

		// Insert alias -> parent rebuilt with single reload
		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $alias));
		$this->assertEquals(1, $state->reload_calls, 'Alias insert should trigger exactly 1 reload');
		$main_conf = file_get_contents($plugin->nginx_sites_available . '/main.example.com.vhost');
		$this->assertContains('server_name main.example.com www.main.example.com www.alias.example.org alias.example.org;', $main_conf);

		// Insert vhostalias -> gets its own vhost file, NOT in parent
		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $vhostalias));
		$this->assertTrue(is_file($plugin->nginx_sites_available . '/separate.example.net.vhost'));
		$sep_conf = file_get_contents($plugin->nginx_sites_available . '/separate.example.net.vhost');
		$this->assertContains('/separate.example.net/web/separate;', $sep_conf);

		// Delete alias (new is empty; parent_domain_id is in old!)
		$app->dbmaster->all_records['parent_domain_id = 60'] = array();
		$plugin->delete('web_domain_delete', array('old' => $alias, 'new' => array()));
		$main_after_del = file_get_contents($plugin->nginx_sites_available . '/main.example.com.vhost');
		$this->assertNotContains('alias.example.org', $main_after_del);

		// Delete vhostalias -> removes file and reloads
		$reloads_before = $state->reload_calls;
		$plugin->delete('web_domain_delete', array('old' => $vhostalias, 'new' => array()));
		$this->assertFalse(is_file($plugin->nginx_sites_available . '/separate.example.net.vhost'));
		$this->assertEquals($reloads_before + 1, $state->reload_calls);
	}

	private function testClientDeleteAndDbFalseGuard() {
		list($plugin, $app, $base, $state) = $this->makeEnv('client_del');

		file_put_contents($plugin->nginx_sites_available . '/c1.example.com.vhost', 'server {}');
		symlink($plugin->nginx_sites_available . '/c1.example.com.vhost', $plugin->nginx_sites_enabled . '/c1.example.com.vhost');
		file_put_contents($plugin->nginx_sites_available . '/sub.c1.example.com.vhost', 'server {}');
		symlink($plugin->nginx_sites_available . '/sub.c1.example.com.vhost', $plugin->nginx_sites_enabled . '/sub.c1.example.com.vhost');

		$app->dbmaster->all_records['g.client_id = 7'] = array(
			array('domain' => 'c1.example.com'),
			array('domain' => 'sub.c1.example.com'),
		);

		$plugin->client_delete('client_delete', array('old' => array('client_id' => 7)));
		$this->assertFalse(is_file($plugin->nginx_sites_available . '/c1.example.com.vhost'));
		$this->assertFalse(is_link($plugin->nginx_sites_enabled . '/c1.example.com.vhost'));
		$this->assertFalse(is_file($plugin->nginx_sites_available . '/sub.c1.example.com.vhost'));
		$this->assertEquals(1, $state->reload_calls);

		// Verify queryAllRecords returning false does NOT throw PHP 8 TypeError
		$app->dbmaster->all_records['g.client_id = 8'] = false;
		$plugin->client_delete('client_delete', array('old' => array('client_id' => 8)));
		$app->dbmaster->all_records['parent_domain_id = 88'] = false;
		$plugin->insert('web_domain_insert', array(
			'old' => array(),
			'new' => array(
				'domain_id' => 88,
				'domain' => 'falseguard.example.com',
				'type' => 'vhost',
				'document_root' => $base . '/var/www/clients/client8/web88',
				'active' => 'y',
			),
		));
		$this->assertTrue(is_file($plugin->nginx_sites_available . '/falseguard.example.com.vhost'));
	}

	private function testSeoRedirectsDirectivesAndErrordocs() {
		list($plugin, $app, $base) = $this->makeEnv('seo_directives');
		$doc_root = $base . '/var/www/clients/client9/web90';

		$modes = array(
			'non_www_to_www' => '=',
			'www_to_non_www' => '=',
			'*_domain_tld_to_www_domain_tld' => '~*',
			'*_domain_tld_to_domain_tld' => '~*',
			'*_to_www_domain_tld' => '!=',
			'*_to_domain_tld' => '!=',
		);

		foreach ($modes as $mode => $expected_op) {
			$seo = $plugin->get_seo_redirects(array('domain' => 'seo.example.com', 'subdomain' => 'www', 'seo_redirect' => $mode));
			$this->assertEquals($expected_op, $seo['seo_redirect_operator'], 'SEO mode ' . $mode);
		}

		$record = array(
			'domain_id' => 90,
			'domain' => 'seo.example.com',
			'type' => 'vhost',
			'subdomain' => 'www',
			'seo_redirect' => 'non_www_to_www',
			'errordocs' => 'y',
			'nginx_directives' => "location /healthz {\r\n    return 200 'ok';\r\n}",
			'document_root' => $doc_root,
			'ssl' => 'n',
			'active' => 'y',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$content = file_get_contents($plugin->nginx_sites_available . '/seo.example.com.vhost');

		$this->assertContains('if ($host = "seo.example.com")', $content);
		$this->assertContains('if ($request_uri ~* "^/\.well-known/acme-challenge/")', $content);
		$this->assertContains('return 301 $scheme://www.seo.example.com$request_uri;', $content);
		$this->assertContains('location ^~ /error/', $content);
		$this->assertContains('location /healthz {', $content);
		$this->assertNotContains("\r", $content);
	}

	private function testInactiveSiteInsertAndUpdate() {
		list($plugin, $app, $base) = $this->makeEnv('inactive');
		$record = array(
			'domain_id' => 95,
			'domain' => 'paused.example.com',
			'type' => 'vhost',
			'document_root' => $base . '/var/www/clients/client9/web95',
			'active' => 'n',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$this->assertTrue(is_file($plugin->nginx_sites_available . '/paused.example.com.vhost'));
		$this->assertFalse(is_link($plugin->nginx_sites_enabled . '/paused.example.com.vhost'), 'Inactive site must not be symlinked on insert');

		// Activate on update -> symlink created
		$record_active = $record;
		$record_active['active'] = 'y';
		$plugin->update('web_domain_update', array('old' => $record, 'new' => $record_active));
		$this->assertTrue(is_link($plugin->nginx_sites_enabled . '/paused.example.com.vhost'));

		// Deactivate on update -> symlink removed
		$plugin->update('web_domain_update', array('old' => $record_active, 'new' => $record));
		$this->assertFalse(is_link($plugin->nginx_sites_enabled . '/paused.example.com.vhost'));
	}

	private function testNginxTestFailureRollbackAndErrArtifact() {
		list($plugin, $app, $base, $state) = $this->makeEnv('rollback', true);
		$record = array(
			'domain_id' => 99,
			'domain' => 'safe.example.com',
			'type' => 'vhost',
			'document_root' => $base . '/var/www/clients/client9/web99',
			'nginx_directives' => '# good config',
			'active' => 'y',
		);

		$plugin->insert('web_domain_insert', array('old' => array(), 'new' => $record));
		$vhost_file = $plugin->nginx_sites_available . '/safe.example.com.vhost';
		$err_file = $vhost_file . '.err';
		$this->assertEquals(1, $state->reload_calls);

		// Now break nginx -t
		$state->test_ok = false;
		$bad_record = $record;
		$bad_record['nginx_directives'] = 'invalid_directive_boom;';
		$plugin->update('web_domain_update', array('old' => $record, 'new' => $bad_record));

		$this->assertEquals(1, $state->reload_calls, 'Reload must NOT run when nginx -t fails');
		$this->assertTrue(is_file($err_file), '.err file must be written on failed nginx -t');
		$this->assertContains('invalid_directive_boom;', file_get_contents($err_file));
		$this->assertContains('# good config', file_get_contents($vhost_file), 'Previous working config must be restored');
		$this->assertNotContains('invalid_directive_boom;', file_get_contents($vhost_file));

		// Fix config -> .err should be removed
		$state->test_ok = true;
		$fixed_record = $record;
		$fixed_record['nginx_directives'] = '# fixed config';
		$plugin->update('web_domain_update', array('old' => $record, 'new' => $fixed_record));
		$this->assertFalse(is_file($err_file), '.err file must be removed after successful nginx -t');
		$this->assertContains('# fixed config', file_get_contents($vhost_file));
		$this->assertEquals(2, $state->reload_calls);
	}

	private function testApacheVhostMasterReverseProxyBehavior() {
		tpl::$template_dir = $this->repo_root . '/usr/local/ispconfig/server/conf-custom';
		$tpl = new tpl();
		$tpl->newTemplate('vhost.conf.master');
		$tpl->setVar(array(
			'web_basedir' => '/var/www',
			'domain' => 'apache.example.com',
			'alias' => 'ServerAlias www.apache.example.com',
			'web_document_root' => '/var/www/clients/client1/web1/web',
			'web_document_root_www' => '/var/www/apache.example.com/web',
			'document_root' => '/var/www/clients/client1/web1',
			'allow_override' => 'All',
			'php' => 'php-fpm',
			'use_socket' => 1,
			'use_tcp' => 0,
			'fpm_socket' => '/var/lib/php8.3-fpm/web1.sock',
			'rewrite_enabled' => 1,
			'rewrite_to_https' => 'y',
			'logging' => 'yes',
			'errordocs' => 1,
			'ssi' => 'n',
			'suexec' => 'y',
			'system_user' => 'web1',
			'system_group' => 'client1',
			'apache_directives' => 'Header set X-Backend "apache"',
		));
		$tpl->setLoop('vhosts', array(
			array('port' => 80, 'ip_address' => '203.0.113.10', 'ssl_enabled' => 0),
			array('port' => 443, 'ip_address' => '203.0.113.10', 'ssl_enabled' => 1),
		));

		$rendered = $tpl->grab();
		$this->assertContains('<VirtualHost *:82>', $rendered);
		$this->assertNotContains(':444>', $rendered);
		$this->assertNotContains('SSLEngine', $rendered);
		$this->assertNotContains('RewriteCond %{HTTPS} off', $rendered);
		$this->assertContains('Header set X-Backend "apache"', $rendered);
	}

	private function testStaticConfigFilesSanity() {
		$this->assertFalse(file_exists($this->repo_root . '/etc/nginx/restrictions.conf'), 'Old etc/nginx/restrictions.conf must be moved');
		$this->assertTrue(is_file($this->repo_root . '/etc/nginx/conf.d/restrictions.conf'));
		$this->assertTrue(is_file($this->repo_root . '/etc/apache2/conf-available/remoteip-reverse-proxy.conf'));

		$cache_conf = file_get_contents($this->repo_root . '/etc/nginx/conf.d/proxy_cache.conf');
		$this->assertContains('proxy_cache_key', $cache_conf);
		$this->assertContains('$host', $cache_conf);

		$ssl_conf = file_get_contents($this->repo_root . '/etc/nginx/ssl_settings.conf');
		$this->assertContains('TLSv1.2 TLSv1.3', $ssl_conf);
		$this->assertNotContains('TLSv1 ', $ssl_conf);
		$this->assertNotContains('TLSv1.1', $ssl_conf);
		$this->assertNotContains('DES-CBC3-SHA', $ssl_conf);
		$this->assertNotContains('dhparams.pem', $ssl_conf);
		$this->assertNotContains('ssl_stapling', $ssl_conf);

		$upstream_conf = file_get_contents($this->repo_root . '/etc/nginx/conf.d/upstreams.conf');
		$this->assertContains('127.0.0.1:82', $upstream_conf);
		$this->assertContains('keepalive 32;', $upstream_conf);
		$this->assertContains("''      '';", $upstream_conf);

		$static_conf = file_get_contents($this->repo_root . '/etc/nginx/static.conf');
		$this->assertContains('webp|avif', $static_conf);
		$this->assertContains('woff2?', $static_conf);
		$this->assertContains('proxy_http_version 1.1;', $static_conf);
	}

	private function assertTrue($cond, $msg = '') {
		$this->assertions++;
		if (!$cond) {
			throw new AssertionError($msg !== '' ? $msg : 'Expected true');
		}
	}

	private function assertFalse($cond, $msg = '') {
		$this->assertions++;
		if ($cond) {
			throw new AssertionError($msg !== '' ? $msg : 'Expected false');
		}
	}

	private function assertEquals($expected, $actual, $msg = '') {
		$this->assertions++;
		if ($expected !== $actual) {
			throw new AssertionError(($msg !== '' ? $msg . ': ' : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
		}
	}

	private function assertContains($needle, $haystack, $msg = '') {
		$this->assertions++;
		if (strpos($haystack, $needle) === false) {
			throw new AssertionError(($msg !== '' ? $msg . ': ' : '') . "Expected to find '{$needle}'");
		}
	}

	private function assertNotContains($needle, $haystack, $msg = '') {
		$this->assertions++;
		if (strpos($haystack, $needle) !== false) {
			throw new AssertionError(($msg !== '' ? $msg . ': ' : '') . "Did not expect to find '{$needle}'");
		}
	}

	private function removeDir($dir) {
		if (!is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			if (is_dir($path) && !is_link($path)) {
				$this->removeDir($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}

}
