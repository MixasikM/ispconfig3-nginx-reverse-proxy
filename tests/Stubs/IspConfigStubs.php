<?php

if (!defined('LOGLEVEL_DEBUG')) {
	define('LOGLEVEL_DEBUG', 0);
}
if (!defined('LOGLEVEL_WARN')) {
	define('LOGLEVEL_WARN', 1);
}
if (!defined('LOGLEVEL_ERROR')) {
	define('LOGLEVEL_ERROR', 2);
}

/**
 * Lightweight ISPConfig template engine stub supporting:
 * - <tmpl_var name='...'> and {tmpl_var name='...'}
 * - <tmpl_if name='...' [op='=='|'!='|'>'|'>='|'<' value='...' format='version']>
 * - <tmpl_else> / </tmpl_else>
 * - <tmpl_loop name='...'> ... </tmpl_loop>
 * - <tmpl_hook name='...'>
 */
class tpl {

	/** @var string */
	public static $template_dir = '';

	/** @var string */
	private $template_content = '';

	/** @var array */
	private $vars = array();

	/** @var array */
	private $loops = array();

	/**
	 * Load a template by filename from configured template directory.
	 *
	 * @param string $filename
	 */
	public function newTemplate($filename) {
		$path = rtrim(self::$template_dir, '/') . '/' . ltrim($filename, '/');
		if (!is_file($path)) {
			throw new RuntimeException('Template not found: ' . $path);
		}
		$this->template_content = (string) file_get_contents($path);
	}

	/**
	 * Assign one variable or an associative array of variables.
	 *
	 * @param string|array $name
	 * @param mixed        $value
	 */
	public function setVar($name, $value = '') {
		if (is_array($name)) {
			foreach ($name as $k => $v) {
				$this->vars[$k] = $v;
			}
			return;
		}
		$this->vars[$name] = $value;
	}

	/**
	 * Assign a template loop array.
	 *
	 * @param string $name
	 * @param array  $rows
	 */
	public function setLoop($name, $rows) {
		$this->loops[$name] = is_array($rows) ? $rows : array();
	}

	/**
	 * Render and return the processed template.
	 *
	 * @return string
	 */
	public function grab() {
		$tokens = $this->tokenize($this->template_content);
		$pos = 0;
		$context = array(
			'vars' => $this->vars,
			'loops' => $this->loops,
		);
		return $this->renderNodes($tokens, $pos, $context);
	}

	/**
	 * Tokenize template tags and raw text segments.
	 *
	 * @param string $content
	 * @return array
	 */
	private function tokenize($content) {
		$pattern = '/(<\/?tmpl_(?:if|else|loop|var|hook)\b[^>]*>|\{tmpl_var\b[^}]*\})/i';
		$parts = preg_split($pattern, $content, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
		$tokens = array();

		foreach ($parts as $part) {
			if (preg_match('/^<(tmpl_if|tmpl_loop|tmpl_var|tmpl_hook)\b([^>]*)>$/i', $part, $m)) {
				$tokens[] = array(
					'type' => strtolower($m[1]),
					'attrs' => $this->parseAttrs($m[2]),
				);
			} elseif (preg_match('/^<\/?(tmpl_else)\b[^>]*>$/i', $part)) {
				$tokens[] = array('type' => 'tmpl_else');
			} elseif (preg_match('/^<\/(tmpl_if|tmpl_loop)>$/i', $part, $m)) {
				$tokens[] = array('type' => 'end_' . strtolower($m[1]));
			} elseif (preg_match('/^\{tmpl_var\b([^}]*)\}$/i', $part, $m)) {
				$tokens[] = array(
					'type' => 'tmpl_var',
					'attrs' => $this->parseAttrs($m[1]),
				);
			} else {
				$tokens[] = array(
					'type' => 'text',
					'value' => $part,
				);
			}
		}

		return $tokens;
	}

	/**
	 * Parse HTML-style tag attributes.
	 *
	 * @param string $attr_str
	 * @return array
	 */
	private function parseAttrs($attr_str) {
		$attrs = array();
		if (preg_match_all('/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $attr_str, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$attrs[strtolower($m[1])] = isset($m[3]) && $m[2] === '' ? $m[3] : $m[2];
			}
		}
		return $attrs;
	}

	/**
	 * Recursively render tokens until a matching closing boundary or end of input.
	 *
	 * @param array $tokens
	 * @param int   $pos
	 * @param array $context
	 * @param array $stop_types
	 * @return string
	 */
	private function renderNodes($tokens, &$pos, $context, $stop_types = array()) {
		$out = '';
		$count = count($tokens);

		while ($pos < $count) {
			$tok = $tokens[$pos];
			if (in_array($tok['type'], $stop_types, true)) {
				return $out;
			}

			$pos++;
			switch ($tok['type']) {
				case 'text':
					$out .= $tok['value'];
					break;

				case 'tmpl_hook':
					// Hooks are empty in standalone template rendering.
					break;

				case 'tmpl_var':
					$name = $tok['attrs']['name'] ?? '';
					if ($name !== '' && array_key_exists($name, $context['vars'])) {
						$out .= (string) $context['vars'][$name];
					}
					break;

				case 'tmpl_if':
					$cond = $this->evalCondition($tok['attrs'], $context['vars']);
					$true_branch = $this->renderNodes($tokens, $pos, $context, array('tmpl_else', 'end_tmpl_if'));
					$false_branch = '';
					if ($pos < $count && $tokens[$pos]['type'] === 'tmpl_else') {
						$pos++;
						$false_branch = $this->renderNodes($tokens, $pos, $context, array('end_tmpl_if'));
					}
					if ($pos < $count && $tokens[$pos]['type'] === 'end_tmpl_if') {
						$pos++;
					}
					$out .= $cond ? $true_branch : $false_branch;
					break;

				case 'tmpl_loop':
					$loop_name = $tok['attrs']['name'] ?? '';
					$body_start = $pos;
					$this->skipUntilLoopEnd($tokens, $pos);
					$body_end = $pos - 1;
					$rows = $this->resolveLoop($loop_name, $context);
					foreach ($rows as $row) {
						$child_vars = $context['vars'];
						$child_loops = $context['loops'];
						if (is_array($row)) {
							foreach ($row as $k => $v) {
								if (is_array($v)) {
									$child_loops[$k] = $v;
								} else {
									$child_vars[$k] = $v;
								}
							}
						}
						$sub_pos = $body_start;
						$sub_tokens = array_slice($tokens, 0, $body_end);
						$out .= $this->renderNodes($sub_tokens, $sub_pos, array(
							'vars' => $child_vars,
							'loops' => $child_loops,
						));
					}
					break;
			}
		}

		return $out;
	}

	/**
	 * Advance $pos past the matching </tmpl_loop>.
	 *
	 * @param array $tokens
	 * @param int   $pos
	 */
	private function skipUntilLoopEnd($tokens, &$pos) {
		$depth = 1;
		$count = count($tokens);
		while ($pos < $count && $depth > 0) {
			$type = $tokens[$pos]['type'];
			if ($type === 'tmpl_loop') {
				$depth++;
			} elseif ($type === 'end_tmpl_loop') {
				$depth--;
			}
			$pos++;
		}
	}

	/**
	 * Resolve a loop array from current loop scope or top-level loops.
	 *
	 * @param string $name
	 * @param array  $context
	 * @return array
	 */
	private function resolveLoop($name, $context) {
		if (isset($context['loops'][$name]) && is_array($context['loops'][$name])) {
			return $context['loops'][$name];
		}
		return array();
	}

	/**
	 * Evaluate <tmpl_if> condition matching ISPConfig's tpl engine semantics.
	 *
	 * @param array $attrs
	 * @param array $vars
	 * @return bool
	 */
	private function evalCondition($attrs, $vars) {
		$name = $attrs['name'] ?? '';
		$val = array_key_exists($name, $vars) ? $vars[$name] : null;

		if (!isset($attrs['op'])) {
			return !empty($val);
		}

		$op = $attrs['op'];
		$target = $attrs['value'] ?? '';
		$is_version = (($attrs['format'] ?? '') === 'version');

		if ($is_version) {
			$left = (string) ($val ?? '0');
			return version_compare($left, (string) $target, $op);
		}

		switch ($op) {
			case '==':
				return (string) $val === (string) $target;
			case '!=':
				return (string) $val !== (string) $target;
			case '>':
				return $val > $target;
			case '>=':
				return $val >= $target;
			case '<':
				return $val < $target;
			case '<=':
				return $val <= $target;
			default:
				return !empty($val);
		}
	}

}

class IspConfigFakeSystem {

	public function file_put_contents($file, $content) {
		$dir = dirname($file);
		if (!is_dir($dir)) {
			mkdir($dir, 0755, true);
		}
		return file_put_contents($file, $content);
	}

	public function unlink($file) {
		if (is_link($file) || file_exists($file)) {
			return @unlink($file);
		}
		return true;
	}

	public function copy($src, $dst) {
		return copy($src, $dst);
	}

	public function rename($src, $dst) {
		return rename($src, $dst);
	}

}

class IspConfigFakeDb {

	/** @var array */
	public $one_records = array();

	/** @var array */
	public $all_records = array();

	/** @var array */
	public $queries = array();

	public function queryOneRecord($sql) {
		$this->queries[] = $sql;
		foreach ($this->one_records as $pattern => $row) {
			if (strpos($sql, $pattern) !== false) {
				return $row;
			}
		}
		return false;
	}

	public function queryAllRecords($sql) {
		$this->queries[] = $sql;
		foreach ($this->all_records as $pattern => $rows) {
			if (strpos($sql, $pattern) !== false) {
				return $rows;
			}
		}
		return array();
	}

}

class IspConfigFakeGetConf {

	/** @var array */
	public $server_config = array();

	public function get_server_config($server_id, $section = '') {
		if ($section !== '') {
			return $this->server_config[$section] ?? array();
		}
		return $this->server_config;
	}

}

class IspConfigFakePlugins {

	/** @var array */
	public $events = array();

	public function registerEvent($event, $plugin, $method) {
		$this->events[] = array($event, $plugin, $method);
	}

}

class IspConfigFakeApp {

	/** @var IspConfigFakeSystem */
	public $system;

	/** @var IspConfigFakeDb */
	public $db;

	/** @var IspConfigFakeDb */
	public $dbmaster;

	/** @var IspConfigFakeGetConf */
	public $getconf;

	/** @var IspConfigFakePlugins */
	public $plugins;

	/** @var array */
	public $logs = array();

	public function __construct() {
		$this->system = new IspConfigFakeSystem();
		$this->db = new IspConfigFakeDb();
		$this->dbmaster = new IspConfigFakeDb();
		$this->getconf = new IspConfigFakeGetConf();
		$this->plugins = new IspConfigFakePlugins();
	}

	public function uses($module) {
		// No-op in test harness
	}

	public function load($module) {
		// No-op in test harness
	}

	public function log($msg, $level = LOGLEVEL_DEBUG) {
		$this->logs[] = array('level' => $level, 'msg' => $msg);
	}

}
