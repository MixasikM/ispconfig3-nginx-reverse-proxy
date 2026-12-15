<?php

/**
 * ISPConfig Nginx Reverse Proxy Plugin (v2.0).
 *
 * Extends ISPConfig's Apache2 vhost management to run Nginx in front of Apache2
 * as a reverse proxy (TLS termination, HTTP/2, static offloading, caching, and
 * ACME/Let's Encrypt handling) on ISPConfig 3.2/3.3 and PHP 8.0-8.4.
 *
 * @author Rackster Internet Services (original v1)
 * @author MixasikM & Contributors (v2.0)
 * @license BSD-3-Clause
 */
class nginx_reverse_proxy_plugin {

	/**
	 * Internal plugin name.
	 *
	 * @var string
	 */
	public $plugin_name = 'nginx_reverse_proxy_plugin';

	/**
	 * Internal class name (must match $plugin_name for ISPConfig).
	 *
	 * @var string
	 */
	public $class_name = 'nginx_reverse_proxy_plugin';

	/**
	 * Current vhost action ('insert', 'update', 'delete', or '').
	 *
	 * @var string
	 */
	public $action = '';

	/**
	 * Directory for available Nginx vhost files.
	 *
	 * @var string
	 */
	public $nginx_sites_available = '/etc/nginx/sites-available';

	/**
	 * Directory for enabled Nginx vhost symlinks.
	 *
	 * @var string
	 */
	public $nginx_sites_enabled = '/etc/nginx/sites-enabled';

	/**
	 * Certbot live certificate directory (fallback for legacy setups).
	 *
	 * @var string
	 */
	public $letsencrypt_live_dir = '/etc/letsencrypt/live';

	/**
	 * Path or binary name for Nginx CLI.
	 *
	 * @var string
	 */
	public $nginx_binary = 'nginx';

	/**
	 * Cached flag indicating Nginx >= 1.25.1 (`http2 on;` directive support).
	 * Set to bool explicitly to bypass CLI auto-detection (useful in tests).
	 *
	 * @var bool|null
	 */
	public $http2_directive_supported = null;

	/**
	 * Optional callback overriding `nginx -t` execution (returns bool).
	 *
	 * @var callable|null
	 */
	public $test_nginx_callback = null;

	/**
	 * Optional callback overriding Nginx reload execution (returns bool).
	 *
	 * @var callable|null
	 */
	public $reload_nginx_callback = null;

	/**
	 * ISPConfig onInstall hook.
	 *
	 * @return bool
	 */
	public function onInstall() {
		global $conf;

		return !empty($conf['services']['web']);
	}

	/**
	 * ISPConfig onLoad hook.
	 *
	 * Registers site, SSL, and client lifecycle events.
	 */
	public function onLoad() {
		global $app;

		$app->plugins->registerEvent('web_domain_insert', $this->plugin_name, 'ssl');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'ssl');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'ssl');

		$app->plugins->registerEvent('web_domain_insert', $this->plugin_name, 'insert');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'update');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'delete');

		$app->plugins->registerEvent('client_delete', $this->plugin_name, 'client_delete');
	}

	/**
	 * Check whether a web_domain type gets its own Nginx vhost file.
	 *
	 * @param string $type
	 * @return bool
	 */
	public function is_vhost_type($type) {
		return in_array($type, array('vhost', 'vhostsubdomain', 'vhostalias'), true);
	}

	/**
	 * ISPConfig SSL lifecycle hook.
	 *
	 * Handles combined certificate generation (`.nginx.crt`) for custom SSL certs
	 * with intermediate `.bundle` files and cleanup on deletion.
	 *
	 * @param string $event_name
	 * @param array  $data
	 */
	public function ssl($event_name, $data) {
		global $app;

		$app->uses('system');

		$is_delete = ($event_name === 'web_domain_delete' || empty($data['new']));
		$record = $is_delete ? ($data['old'] ?? array()) : ($data['new'] ?? array());
		$type = (string) ($record['type'] ?? '');

		if (!$this->is_vhost_type($type)) {
			return;
		}

		$doc_root = rtrim((string) ($record['document_root'] ?? ''), '/');
		if ($doc_root === '') {
			return;
		}
		$ssl_dir = $doc_root . '/ssl';
		if (!is_dir($ssl_dir)) {
			return;
		}

		$domain = (string) ($record['domain'] ?? '');
		$ssl_domain = (string) (($record['ssl_domain'] ?? '') !== '' ? $record['ssl_domain'] : $domain);
		$le_domain = (substr($domain, 0, 2) === '*.') ? substr($domain, 2) : $domain;

		$nginx_crt = ($ssl_domain !== '') ? ($ssl_dir . '/' . $ssl_domain . '.nginx.crt') : '';
		$le_nginx_crt = ($le_domain !== '') ? ($ssl_dir . '/' . $le_domain . '-le.nginx.crt') : '';

		if ($is_delete || (($record['ssl_action'] ?? '') === 'del')) {
			if ($nginx_crt !== '' && (is_file($nginx_crt) || is_link($nginx_crt))) {
				$app->system->unlink($nginx_crt);
				$app->log('Removed Nginx SSL cert file: ' . $nginx_crt, LOGLEVEL_DEBUG);
			}
			if ($le_nginx_crt !== '' && (is_file($le_nginx_crt) || is_link($le_nginx_crt))) {
				$app->system->unlink($le_nginx_crt);
				$app->log('Removed Nginx LE SSL cert file: ' . $le_nginx_crt, LOGLEVEL_DEBUG);
			}
			return;
		}

		if (($record['ssl'] ?? '') !== 'y' || ($record['ssl_letsencrypt'] ?? '') === 'y') {
			return;
		}

		if ($ssl_domain === '') {
			return;
		}

		$crt_file = $ssl_dir . '/' . $ssl_domain . '.crt';
		$bundle_file = $ssl_dir . '/' . $ssl_domain . '.bundle';
		$this->sync_combined_cert($crt_file, $bundle_file, $nginx_crt);
	}

	/**
	 * ISPConfig insert hook.
	 *
	 * @param string $event_name
	 * @param array  $data
	 */
	public function insert($event_name, $data) {
		$this->action = 'insert';
		$this->update($event_name, $data);
	}

	/**
	 * ISPConfig update hook.
	 *
	 * @param string $event_name
	 * @param array  $data
	 */
	public function update($event_name, $data) {
		global $app;

		$is_insert = ($this->action === 'insert');
		$this->action = '';

		$new = $data['new'] ?? array();
		$type = (string) ($new['type'] ?? '');

		if ($type === 'alias' || $type === 'subdomain') {
			$parent_id = intval($new['parent_domain_id'] ?? 0);
			if ($parent_id <= 0) {
				return;
			}
			$parent_domain = $app->dbmaster->queryOneRecord(
				'SELECT * FROM web_domain WHERE domain_id = ' . $parent_id
			);
			if (is_array($parent_domain) && !empty($parent_domain['domain'])) {
				$parent_data = array(
					'old' => $parent_domain,
					'new' => $parent_domain,
				);
				$this->rebuild_vhost($event_name, $parent_data, false);
			}
			return;
		}

		if (!$this->is_vhost_type($type)) {
			return;
		}

		$this->rebuild_vhost($event_name, $data, $is_insert);
	}

	/**
	 * ISPConfig delete hook.
	 *
	 * @param string $event_name
	 * @param array  $data
	 */
	public function delete($event_name, $data) {
		global $app;

		$this->action = '';
		$old = $data['old'] ?? array();
		$type = (string) ($old['type'] ?? '');

		if ($this->is_vhost_type($type)) {
			$domain = (string) ($old['domain'] ?? '');
			if ($domain !== '' && $this->delete_vhost_files($domain)) {
				if ($this->test_nginx_config()) {
					$this->reload_nginx();
				}
			}
			return;
		}

		if ($type === 'alias' || $type === 'subdomain') {
			$parent_id = intval($old['parent_domain_id'] ?? 0);
			if ($parent_id <= 0) {
				return;
			}
			$parent_domain = $app->dbmaster->queryOneRecord(
				'SELECT * FROM web_domain WHERE domain_id = ' . $parent_id
			);
			if (is_array($parent_domain) && !empty($parent_domain['domain'])) {
				$parent_data = array(
					'old' => $parent_domain,
					'new' => $parent_domain,
				);
				$this->rebuild_vhost($event_name, $parent_data, false);
			}
		}
	}

	/**
	 * ISPConfig client_delete hook.
	 *
	 * @param string $event_name
	 * @param array  $data
	 */
	public function client_delete($event_name, $data) {
		global $app;

		$client_id = intval($data['old']['client_id'] ?? 0);
		if ($client_id <= 0) {
			return;
		}

		$client_vhosts = $app->dbmaster->queryAllRecords(
			'SELECT w.domain FROM web_domain w '
			. 'INNER JOIN sys_group g ON w.sys_groupid = g.groupid '
			. 'WHERE g.client_id = ' . $client_id . " AND w.type IN ('vhost', 'vhostsubdomain', 'vhostalias')"
		);

		if (!is_array($client_vhosts) || count($client_vhosts) === 0) {
			return;
		}

		$deleted_any = false;
		foreach ($client_vhosts as $vhost) {
			$domain = (string) ($vhost['domain'] ?? '');
			if ($domain !== '' && $this->delete_vhost_files($domain)) {
				$deleted_any = true;
				$app->log('Removed Nginx vhost file on client delete: ' . $domain, LOGLEVEL_DEBUG);
			}
		}

		if ($deleted_any && $this->test_nginx_config()) {
			$this->reload_nginx();
		}
	}

	/**
	 * Build template variables and apply Nginx vhost configuration for a vhost record.
	 *
	 * @param string $event_name
	 * @param array  $data
	 * @param bool   $is_insert
	 * @return bool
	 */
	protected function rebuild_vhost($event_name, $data, $is_insert = false) {
		global $app, $conf;

		$app->uses('getconf');
		$app->uses('system');
		$app->load('tpl');

		$web_config = $app->getconf->get_server_config($conf['server_id'], 'web');
		if (!is_array($web_config)) {
			$web_config = array();
		}

		$record = $data['new'] ?? array();
		$old_record = $data['old'] ?? array();
		$new_domain = trim((string) ($record['domain'] ?? ''));
		$old_domain = trim((string) ($old_record['domain'] ?? ''));

		if ($new_domain === '') {
			return false;
		}

		$built = $this->build_vhost_vars($record, $web_config);

		$tpl = new tpl();
		$tpl->newTemplate('nginx_reverse_proxy_plugin.vhost.conf.master');
		$tpl->setLoop('vhosts', $built['vhosts']);
		$tpl->setVar($built['vhost_data']);

		$rendered = $tpl->grab();
		$active = (($record['active'] ?? 'y') === 'y') ? 'y' : 'n';

		return $this->apply_vhost_config($is_insert ? '' : $old_domain, $new_domain, $active, $rendered);
	}

	/**
	 * Assemble vhost_data and vhosts loop entries from a web_domain record.
	 *
	 * @param array $record
	 * @param array $web_config
	 * @return array{vhost_data: array, vhosts: array}
	 */
	public function build_vhost_vars($record, $web_config) {
		global $app;

		$type = (string) ($record['type'] ?? 'vhost');
		$domain = trim((string) ($record['domain'] ?? ''));
		$doc_root = rtrim((string) ($record['document_root'] ?? ''), '/');
		$website_basedir = rtrim((string) ($web_config['website_basedir'] ?? '/var/www'), '/');

		$web_folder = 'web';
		if (($type === 'vhostsubdomain' || $type === 'vhostalias') && !empty($record['web_folder'])) {
			$web_folder = trim((string) $record['web_folder'], '/');
		}

		$ip_address = trim((string) ($record['ip_address'] ?? '*'));
		$has_ip_address = ($ip_address !== '' && $ip_address !== '*') ? 1 : 0;
		$ipv6_address = trim((string) ($record['ipv6_address'] ?? ''));
		$ipv6_enabled = ($ipv6_address !== '') ? 1 : 0;

		// Collect server aliases from subdomain setting and active child alias/subdomain records.
		$server_alias = array();
		$is_wildcard_domain = (substr($domain, 0, 2) === '*.');
		if (!$is_wildcard_domain) {
			switch ($record['subdomain'] ?? '') {
				case 'www':
					$server_alias[] = 'www.' . $domain;
					break;
				case '*':
					$server_alias[] = '*.' . $domain;
					break;
			}
		}

		$domain_id = intval($record['domain_id'] ?? 0);
		$alias_result = array();
		if ($domain_id > 0) {
			$queried = $app->dbmaster->queryAllRecords(
				'SELECT * FROM web_domain WHERE parent_domain_id = ' . $domain_id
				. " AND active = 'y' AND type IN ('alias', 'subdomain')"
			);
			if (is_array($queried)) {
				$alias_result = $queried;
			}
		}

		$alias_seo_redirects = array();
		foreach ($alias_result as $alias) {
			$alias_domain = trim((string) ($alias['domain'] ?? ''));
			if ($alias_domain === '') {
				continue;
			}
			$alias_is_wildcard = (substr($alias_domain, 0, 2) === '*.');
			switch ($alias['subdomain'] ?? '') {
				case 'www':
					if (!$alias_is_wildcard) {
						$server_alias[] = 'www.' . $alias_domain;
					}
					$server_alias[] = $alias_domain;
					break;
				case '*':
					if (!$alias_is_wildcard) {
						$server_alias[] = '*.' . $alias_domain;
					}
					$server_alias[] = $alias_domain;
					break;
				default:
					$server_alias[] = $alias_domain;
					break;
			}
			$app->log('Add server alias: ' . $alias_domain, LOGLEVEL_DEBUG);

			$alias_seo = $this->get_seo_redirects($alias, 'alias_');
			if (!empty($alias_seo)) {
				$alias_seo_redirects[] = $alias_seo;
			}
		}

		$server_alias = array_values(array_unique(array_filter($server_alias)));
		$server_alias_str = implode(' ', $server_alias);

		$seo_redirects = $this->get_seo_redirects($record);
		$seo_redirect_enabled = !empty($seo_redirects) ? 1 : 0;

		$errordocs = (($record['errordocs'] ?? 'n') === 'y') ? 1 : 0;

		$nginx_directives = (string) ($record['nginx_directives'] ?? '');
		$nginx_directives = str_replace(array("\r\n", "\r"), "\n", $nginx_directives);
		$nginx_directives = trim($nginx_directives);

		$ssl = $this->resolve_ssl_files($record, $web_config);
		$ssl_enabled = $ssl['ssl_enabled'];
		$http_to_https = $ssl['http_to_https'];

		$http2_enabled = (($record['enable_http2'] ?? 'y') !== 'n');
		$use_http2_directive = ($ssl_enabled === 1 && $http2_enabled && $this->detect_http2_directive_support()) ? 1 : 0;
		$use_http2_listen_param = ($ssl_enabled === 1 && $http2_enabled && $use_http2_directive === 0) ? 1 : 0;

		$vhost_data = $record;
		$vhost_data['domain'] = $domain;
		$vhost_data['alias'] = $server_alias_str;
		$vhost_data['web_document_root'] = $doc_root . '/' . $web_folder;
		$vhost_data['web_document_root_www'] = $website_basedir . '/' . $domain . '/' . $web_folder;
		$vhost_data['web_document_root_ssl'] = $doc_root . '/ssl';
		$vhost_data['web_basedir'] = $website_basedir;
		$vhost_data['ssl_domain'] = $ssl['ssl_domain'];
		$vhost_data['ssl_crt_file'] = $ssl['crt_file'];
		$vhost_data['ssl_key_file'] = $ssl['key_file'];
		$vhost_data['ssl_bundle_file'] = $ssl['bundle_file'];
		$vhost_data['ssl_letsencrypt'] = (($record['ssl_letsencrypt'] ?? 'n') === 'y') ? 'y' : 'n';
		$vhost_data['ipv6_enabled'] = $ipv6_enabled;
		$vhost_data['ipv6_address'] = $ipv6_address;
		$vhost_data['ip_address'] = $ip_address;
		$vhost_data['has_ip_address'] = $has_ip_address;
		$vhost_data['seo_redirect_enabled'] = $seo_redirect_enabled;
		$vhost_data['seo_redirect_origin_domain'] = $seo_redirects['seo_redirect_origin_domain'] ?? '';
		$vhost_data['seo_redirect_target_domain'] = $seo_redirects['seo_redirect_target_domain'] ?? '';
		$vhost_data['seo_redirect_operator'] = $seo_redirects['seo_redirect_operator'] ?? '=';

		$vhosts = array();

		// HTTP server block (port 80): if http_to_https is active, emit redirect-only block
		$vhosts[] = array(
			'ip_address' => $ip_address,
			'has_ip_address' => $has_ip_address,
			'ipv6_enabled' => $ipv6_enabled,
			'ipv6_address' => $ipv6_address,
			'ssl_enabled' => 0,
			'http2_directive' => 0,
			'http2_listen_param' => 0,
			'http_to_https' => $http_to_https,
			'seo_redirect_enabled' => ($http_to_https === 1) ? 0 : $seo_redirect_enabled,
			'seo_redirect_origin_domain' => $vhost_data['seo_redirect_origin_domain'],
			'seo_redirect_target_domain' => $vhost_data['seo_redirect_target_domain'],
			'seo_redirect_operator' => $vhost_data['seo_redirect_operator'],
			'alias_seo_redirects' => ($http_to_https === 1) ? array() : $alias_seo_redirects,
			'nginx_directives' => ($http_to_https === 1) ? '' : $nginx_directives,
			'errordocs' => $errordocs,
			'port' => 80,
		);

		// HTTPS server block (port 443)
		if ($ssl_enabled === 1) {
			$vhosts[] = array(
				'ip_address' => $ip_address,
				'has_ip_address' => $has_ip_address,
				'ipv6_enabled' => $ipv6_enabled,
				'ipv6_address' => $ipv6_address,
				'ssl_enabled' => 1,
				'http2_directive' => $use_http2_directive,
				'http2_listen_param' => $use_http2_listen_param,
				'http_to_https' => 0,
				'seo_redirect_enabled' => $seo_redirect_enabled,
				'seo_redirect_origin_domain' => $vhost_data['seo_redirect_origin_domain'],
				'seo_redirect_target_domain' => $vhost_data['seo_redirect_target_domain'],
				'seo_redirect_operator' => $vhost_data['seo_redirect_operator'],
				'alias_seo_redirects' => $alias_seo_redirects,
				'nginx_directives' => $nginx_directives,
				'errordocs' => $errordocs,
				'port' => 443,
			);
		}

		return array(
			'vhost_data' => $vhost_data,
			'vhosts' => $vhosts,
		);
	}

	/**
	 * Resolve SSL certificate/key files for acme.sh, Certbot fallback, and custom certs.
	 *
	 * @param array $record
	 * @param array $web_config
	 * @return array{ssl_domain: string, crt_file: string, key_file: string, bundle_file: string, ssl_enabled: int, http_to_https: int}
	 */
	public function resolve_ssl_files($record, $web_config) {
		global $app;

		$domain = trim((string) ($record['domain'] ?? ''));
		$ssl_domain = trim((string) ($record['ssl_domain'] ?? ''));
		if ($ssl_domain === '') {
			$ssl_domain = $domain;
		}

		$result = array(
			'ssl_domain' => $ssl_domain,
			'crt_file' => '',
			'key_file' => '',
			'bundle_file' => '',
			'ssl_enabled' => 0,
			'http_to_https' => 0,
		);

		if (($record['ssl'] ?? '') !== 'y') {
			return $result;
		}

		$doc_root = rtrim((string) ($record['document_root'] ?? ''), '/');
		$ssl_dir = $doc_root . '/ssl';
		$use_rel_links = (($web_config['website_symlinks_rel'] ?? 'n') === 'y');

		if (($record['ssl_letsencrypt'] ?? '') === 'y') {
			$le_domain = (substr($domain, 0, 2) === '*.') ? substr($domain, 2) : $domain;
			if ($le_domain !== $domain) {
				$app->log('Wildcard prefix stripped for Let\'s Encrypt lookup: ' . $domain . ' -> ' . $le_domain, LOGLEVEL_DEBUG);
			}

			$result['ssl_domain'] = $le_domain;
			$le_crt = $ssl_dir . '/' . $le_domain . '-le.crt';
			$le_key = $ssl_dir . '/' . $le_domain . '-le.key';
			$le_bundle = $ssl_dir . '/' . $le_domain . '-le.bundle';
			$le_nginx_crt = $ssl_dir . '/' . $le_domain . '-le.nginx.crt';

			$live_dir = rtrim((string) $this->letsencrypt_live_dir, '/') . '/' . $le_domain;
			$live_fullchain = $live_dir . '/fullchain.pem';
			$live_privkey = $live_dir . '/privkey.pem';

			$result['key_file'] = is_file($le_key) ? $le_key : (is_file($live_privkey) ? $live_privkey : $le_key);
			$result['bundle_file'] = is_file($le_bundle) ? $le_bundle : '';

			if (is_file($le_crt) && filesize($le_crt) > 0) {
				$crt_contents = (string) @file_get_contents($le_crt);
				$cert_count = substr_count($crt_contents, '-----BEGIN CERTIFICATE-----');
				if ($cert_count >= 2) {
					// ISPConfig 3.2/3.3 acme.sh writes the fullchain directly to <domain>-le.crt
					$result['crt_file'] = $le_crt;
				} elseif (is_file($le_bundle) && filesize($le_bundle) > 0) {
					$this->sync_combined_cert($le_crt, $le_bundle, $le_nginx_crt);
					$result['crt_file'] = is_file($le_nginx_crt) ? $le_nginx_crt : $le_crt;
				} elseif (is_file($live_fullchain) && filesize($live_fullchain) > 0) {
					$this->create_symlink($live_fullchain, $le_nginx_crt, $use_rel_links);
					$result['crt_file'] = is_file($le_nginx_crt) ? $le_nginx_crt : $le_crt;
				} else {
					$result['crt_file'] = $le_crt;
				}
			} elseif (is_file($live_fullchain) && filesize($live_fullchain) > 0) {
				$this->create_symlink($live_fullchain, $le_nginx_crt, $use_rel_links);
				$result['crt_file'] = is_file($le_nginx_crt) ? $le_nginx_crt : '';
			} else {
				$result['crt_file'] = $le_crt;
			}
		} else {
			if ($ssl_domain !== '') {
				$raw_crt = $ssl_dir . '/' . $ssl_domain . '.crt';
				$raw_bundle = $ssl_dir . '/' . $ssl_domain . '.bundle';
				$nginx_crt = $ssl_dir . '/' . $ssl_domain . '.nginx.crt';

				$result['key_file'] = $ssl_dir . '/' . $ssl_domain . '.key';
				$result['bundle_file'] = is_file($raw_bundle) ? $raw_bundle : '';

				if (is_file($raw_bundle) && filesize($raw_bundle) > 0) {
					if (is_file($raw_crt) && filesize($raw_crt) > 0) {
						$this->sync_combined_cert($raw_crt, $raw_bundle, $nginx_crt);
					}
					$result['crt_file'] = is_file($nginx_crt) ? $nginx_crt : $raw_crt;
				} else {
					$result['crt_file'] = is_file($nginx_crt) ? $nginx_crt : $raw_crt;
				}
			}
		}

		$has_valid_ssl = (
			$result['ssl_domain'] !== ''
			&& $result['crt_file'] !== ''
			&& $result['key_file'] !== ''
			&& is_file($result['crt_file'])
			&& is_file($result['key_file'])
			&& filesize($result['crt_file']) > 0
			&& filesize($result['key_file']) > 0
		);

		$result['ssl_enabled'] = $has_valid_ssl ? 1 : 0;
		$result['http_to_https'] = ($has_valid_ssl && (($record['rewrite_to_https'] ?? 'n') === 'y')) ? 1 : 0;

		return $result;
	}

	/**
	 * Merge leaf certificate and optional intermediate bundle into Nginx `.nginx.crt`.
	 *
	 * @param string $crt_file
	 * @param string $bundle_file
	 * @param string $target_file
	 * @return bool
	 */
	protected function sync_combined_cert($crt_file, $bundle_file, $target_file) {
		global $app;

		if (!is_file($crt_file) || filesize($crt_file) === 0) {
			return false;
		}

		$crt_content = trim((string) @file_get_contents($crt_file));
		if ($crt_content === '') {
			return false;
		}

		$combined = $crt_content . "\n";
		if ($bundle_file !== '' && is_file($bundle_file) && filesize($bundle_file) > 0) {
			$bundle_content = trim((string) @file_get_contents($bundle_file));
			if ($bundle_content !== '') {
				$combined .= $bundle_content . "\n";
			}
		}

		$app->system->file_put_contents($target_file, $combined);
		$app->log('Updated combined Nginx SSL cert: ' . $target_file, LOGLEVEL_DEBUG);
		return true;
	}

	/**
	 * Atomically write vhost config, manage symlink, validate via `nginx -t`,
	 * roll back with `.err` artifact on error, and reload Nginx on success.
	 *
	 * @param string $old_domain
	 * @param string $new_domain
	 * @param string $active ('y' or 'n')
	 * @param string $rendered_conf
	 * @return bool
	 */
	protected function apply_vhost_config($old_domain, $new_domain, $active, $rendered_conf) {
		global $app;

		$app->uses('system');

		$new_file = $this->nginx_sites_available . '/' . $new_domain . '.vhost';
		$new_link = $this->nginx_sites_enabled . '/' . $new_domain . '.vhost';
		$err_file = $new_file . '.err';

		$is_rename = ($old_domain !== '' && $old_domain !== $new_domain);
		$old_file = $is_rename ? ($this->nginx_sites_available . '/' . $old_domain . '.vhost') : '';
		$old_link = $is_rename ? ($this->nginx_sites_enabled . '/' . $old_domain . '.vhost') : '';

		// Snapshot existing state for safe rollback if `nginx -t` fails
		$prev_new_exists = is_file($new_file);
		$prev_new_content = $prev_new_exists ? @file_get_contents($new_file) : false;
		$prev_new_link_exists = is_link($new_link);
		$prev_new_link_target = $prev_new_link_exists ? @readlink($new_link) : false;

		$prev_old_exists = ($old_file !== '' && is_file($old_file));
		$prev_old_content = $prev_old_exists ? @file_get_contents($old_file) : false;
		$prev_old_link_exists = ($old_link !== '' && is_link($old_link));
		$prev_old_link_target = $prev_old_link_exists ? @readlink($old_link) : false;

		$app->system->file_put_contents($new_file, $rendered_conf);
		if (is_file($new_file . '~')) {
			$app->system->unlink($new_file . '~');
		}
		$app->log('Writing Nginx vhost file: ' . $new_file, LOGLEVEL_DEBUG);

		if ($active === 'y') {
			$this->create_symlink($new_file, $new_link, false);
			$app->log('Enabled Nginx vhost symlink: ' . $new_link, LOGLEVEL_DEBUG);
		} elseif (is_link($new_link) || file_exists($new_link)) {
			$app->system->unlink($new_link);
			$app->log('Disabled Nginx vhost symlink: ' . $new_link, LOGLEVEL_DEBUG);
		}

		if ($is_rename) {
			if (is_link($old_link) || file_exists($old_link)) {
				$app->system->unlink($old_link);
			}
			if (is_file($old_file)) {
				$app->system->unlink($old_file);
			}
		}

		if ($this->test_nginx_config()) {
			if (is_file($err_file)) {
				$app->system->unlink($err_file);
			}
			$this->reload_nginx();
			return true;
		}

		// Save invalid configuration as `.err` and restore previous working state
		$app->system->file_put_contents($err_file, $rendered_conf);
		if ($prev_new_exists && $prev_new_content !== false) {
			$app->system->file_put_contents($new_file, $prev_new_content);
		} elseif (is_file($new_file)) {
			$app->system->unlink($new_file);
		}

		if ($prev_new_link_exists && $prev_new_link_target !== false) {
			$this->create_symlink($prev_new_link_target, $new_link, false);
		} elseif (is_link($new_link) || file_exists($new_link)) {
			$app->system->unlink($new_link);
		}

		if ($is_rename) {
			if ($prev_old_exists && $prev_old_content !== false) {
				$app->system->file_put_contents($old_file, $prev_old_content);
			}
			if ($prev_old_link_exists && $prev_old_link_target !== false) {
				$this->create_symlink($prev_old_link_target, $old_link, false);
			}
		}

		$app->log(
			'Nginx configuration test failed for ' . $new_domain . '; rolled back and saved error config to ' . $err_file,
			LOGLEVEL_WARN
		);
		return false;
	}

	/**
	 * Remove vhost file, enabled symlink, and any `.err` artifact for a domain.
	 *
	 * @param string $domain
	 * @return bool True if at least one file/symlink was removed
	 */
	protected function delete_vhost_files($domain) {
		global $app;

		$app->uses('system');

		$file = $this->nginx_sites_available . '/' . $domain . '.vhost';
		$link = $this->nginx_sites_enabled . '/' . $domain . '.vhost';
		$err = $file . '.err';

		$removed = false;

		if (is_link($link) || file_exists($link)) {
			$app->system->unlink($link);
			$app->log('Removed Nginx vhost symlink: ' . $link, LOGLEVEL_DEBUG);
			$removed = true;
		}

		if (is_file($file) || is_link($file)) {
			$app->system->unlink($file);
			$app->log('Removed Nginx vhost file: ' . $file, LOGLEVEL_DEBUG);
			$removed = true;
		}

		if (is_file($err)) {
			$app->system->unlink($err);
		}

		return $removed;
	}

	/**
	 * Detect whether the installed Nginx supports `http2 on;` (>= 1.25.1).
	 *
	 * @return bool
	 */
	public function detect_http2_directive_support() {
		if ($this->http2_directive_supported !== null) {
			return (bool) $this->http2_directive_supported;
		}

		$output = array();
		$exit_code = 0;
		@exec(escapeshellarg($this->nginx_binary) . ' -v 2>&1', $output, $exit_code);
		$version_output = implode("\n", $output);

		if (preg_match('/nginx\/([0-9]+\.[0-9]+\.[0-9]+)/i', $version_output, $matches)) {
			$this->http2_directive_supported = version_compare($matches[1], '1.25.1', '>=');
		} else {
			$this->http2_directive_supported = true;
		}

		return $this->http2_directive_supported;
	}

	/**
	 * Validate Nginx configuration using `nginx -t` (or test callback).
	 *
	 * @return bool
	 */
	public function test_nginx_config() {
		global $app;

		if (is_callable($this->test_nginx_callback)) {
			return (bool) call_user_func($this->test_nginx_callback);
		}

		$output = array();
		$exit_code = 0;
		@exec(escapeshellarg($this->nginx_binary) . ' -t 2>&1', $output, $exit_code);

		if ($exit_code !== 0) {
			$app->log('nginx -t failed: ' . implode(' | ', $output), LOGLEVEL_WARN);
			return false;
		}

		return true;
	}

	/**
	 * Reload Nginx safely after configuration validation.
	 *
	 * @return bool
	 */
	public function reload_nginx() {
		global $app;

		if (is_callable($this->reload_nginx_callback)) {
			return (bool) call_user_func($this->reload_nginx_callback);
		}

		$output = array();
		$exit_code = 0;

		if (is_executable('/bin/systemctl') || is_executable('/usr/bin/systemctl')) {
			@exec('systemctl reload nginx 2>&1', $output, $exit_code);
		} elseif (is_executable('/usr/sbin/service')) {
			@exec('service nginx reload 2>&1', $output, $exit_code);
		} else {
			@exec(escapeshellarg($this->nginx_binary) . ' -s reload 2>&1', $output, $exit_code);
		}

		if ($exit_code !== 0) {
			$app->log('Nginx reload failed: ' . implode(' | ', $output), LOGLEVEL_WARN);
			return false;
		}

		$app->log('Nginx reloaded successfully', LOGLEVEL_DEBUG);
		return true;
	}

	/**
	 * Create an absolute or relative symlink safely without spawning shell commands.
	 *
	 * @param string $target
	 * @param string $link
	 * @param bool   $relative
	 * @return bool
	 */
	public function create_symlink($target, $link, $relative = false) {
		if ($relative) {
			return $this->create_relative_link($target, $link);
		}

		if (is_link($link) || file_exists($link)) {
			if (is_link($link) && @readlink($link) === $target) {
				return true;
			}
			@unlink($link);
		}

		return @symlink($target, $link);
	}

	/**
	 * Create a relative symlink from $link pointing to $target.
	 *
	 * @param string $target
	 * @param string $link
	 * @return bool
	 */
	public function create_relative_link($target, $link) {
		$real_target = realpath($target);
		$real_link_dir = realpath(dirname($link));

		if ($real_target === false || $real_link_dir === false) {
			return false;
		}

		$target_parts = explode('/', ltrim($real_target, '/'));
		$dir_parts = ($real_link_dir === '/') ? array() : explode('/', ltrim($real_link_dir, '/'));

		$common = 0;
		$max_common = min(count($target_parts), count($dir_parts));
		while ($common < $max_common && $target_parts[$common] === $dir_parts[$common]) {
			$common++;
		}

		$up_count = count($dir_parts) - $common;
		$rel_parts = array_merge(
			array_fill(0, $up_count, '..'),
			array_slice($target_parts, $common)
		);
		$relative_target = implode('/', $rel_parts);
		if ($relative_target === '') {
			return false;
		}

		if (is_link($link) || file_exists($link)) {
			@unlink($link);
		}

		return @symlink($relative_target, $link);
	}

	/**
	 * Compute ISPConfig SEO redirect parameters for a domain or alias record.
	 *
	 * Supports all 6 ISPConfig seo_redirect modes.
	 *
	 * @param array  $web
	 * @param string $prefix
	 * @param mixed  $force_subdomain
	 * @return array
	 */
	public function get_seo_redirects($web, $prefix = '', $force_subdomain = false) {
		$seo_redirects = array();
		$domain = trim((string) ($web['domain'] ?? ''));
		$seo_redirect = (string) ($web['seo_redirect'] ?? '');
		$subdomain = (string) ($web['subdomain'] ?? '');

		if ($domain === '' || $seo_redirect === '') {
			return $seo_redirects;
		}

		if (substr($domain, 0, 2) === '*.') {
			$domain = substr($domain, 2);
			$subdomain = '*';
		}

		$quoted_domain = str_replace('.', '\.', $domain);

		if (($subdomain === 'www' || $subdomain === '*') && $force_subdomain !== 'www') {
			if ($seo_redirect === 'non_www_to_www') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = $domain;
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = 'www.' . $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '=';
			} elseif ($seo_redirect === '*_domain_tld_to_www_domain_tld') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = '^(' . $quoted_domain . '|((?:\w+(?:-\w+)*\.)*)((?!www\.)\w+(?:-\w+)*)(\.' . $quoted_domain . '))$';
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = 'www.' . $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '~*';
			} elseif ($seo_redirect === '*_to_www_domain_tld') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = 'www.' . $domain;
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = 'www.' . $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '!=';
			}
		}

		if ($force_subdomain !== 'none') {
			if ($seo_redirect === 'www_to_non_www') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = 'www.' . $domain;
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '=';
			} elseif ($seo_redirect === '*_domain_tld_to_domain_tld') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = '^(.+)\.' . $quoted_domain . '$';
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '~*';
			} elseif ($seo_redirect === '*_to_domain_tld') {
				$seo_redirects[$prefix . 'seo_redirect_origin_domain'] = $domain;
				$seo_redirects[$prefix . 'seo_redirect_target_domain'] = $domain;
				$seo_redirects[$prefix . 'seo_redirect_operator'] = '!=';
			}
		}

		return $seo_redirects;
	}

}
