<?php

/*
 *  Copyright (c) 2010-2013 Tinyboard Development Group
 */

defined('TINYBOARD') or exit;

class Cache {
	private static $cache;
	private static function driver() {
		global $config;
		$driver = $config['cache']['enabled'];
		if ($driver === 'apcu' && (!function_exists('apcu_enabled') || !apcu_enabled())) {
			return 'fs';
		}
		return $driver;
	}
	public static function apcuPrefix() {
		global $config;
		return 'nichan:' . hash('sha256', __DIR__ . "\0" . ($config['cache']['prefix'] ?? '')) . ':';
	}
	public static function init() {
		global $config;
		
		switch (self::driver()) {
			case 'memcached':
				self::$cache = new Memcached();
				self::$cache->addServers($config['cache']['memcached']);
				break;
			case 'redis':
				self::$cache = new Redis();
				self::$cache->connect($config['cache']['redis'][0], $config['cache']['redis'][1]);
				if ($config['cache']['redis'][2]) {
					self::$cache->auth($config['cache']['redis'][2]);
				}
				self::$cache->select($config['cache']['redis'][3]) or die('cache select failure');
				break;
			case 'php':
				self::$cache = array();
				break;
		}
	}
	public static function get($key) {
		global $config, $debug;
		
		$key = $config['cache']['prefix'] . $key;
		
		$data = false;
		switch (self::driver()) {
			case 'memcached':
				if (!self::$cache)
					self::init();
				$data = self::$cache->get($key);
				break;
			case 'apcu':
				$ok = false;
				$val = apcu_fetch(self::apcuPrefix() . $key, $ok);
				$data = $ok ? $val : false;
				break;
			case 'apc':
				$data = apc_fetch($key);
				break;
			case 'xcache':
				$data = xcache_get($key);
				break;
			case 'php':
				$data = isset(self::$cache[$key]) ? self::$cache[$key] : false;
				break;
			case 'fs':
				$key = str_replace('/', '::', $key);
				$key = str_replace("\0", '', $key);
				$path = 'tmp/cache/' . $key;
				if (!is_file($path)) {
					$data = false;
				}
				else {
					$raw = @file_get_contents($path);
					$decoded = $raw !== false ? json_decode($raw, true) : null;
					if ($decoded === null && $raw !== 'null') {
						$data = false;
					} elseif (is_array($decoded) && isset($decoded['__e']) && array_key_exists('__v', $decoded) && count($decoded) === 2) {
						if ($decoded['__e'] > 0 && $decoded['__e'] < time()) {
							$data = false;
						} else {
							$data = $decoded['__v'];
						}
					} else {
						$data = $decoded;
					}
				}
				break;
			case 'redis':
				if (!self::$cache)
					self::init();
				$data = json_decode(self::$cache->get($key), true);
				break;
		}
		
		if ($config['debug'])
			$debug['cached'][] = $key . ($data === false ? ' (miss)' : ' (hit)');
		
		return $data;
	}
	public static function set($key, $value, $expires = false) {
		global $config, $debug;
		
		$key = $config['cache']['prefix'] . $key;
		
		if (!$expires)
			$expires = $config['cache']['timeout'];
		
		switch (self::driver()) {
			case 'memcached':
				if (!self::$cache)
					self::init();
				self::$cache->set($key, $value, $expires);
				break;
			case 'redis':
				if (!self::$cache)
					self::init();
				self::$cache->setex($key, $expires, json_encode($value));
				break;
			case 'apcu':
				apcu_store(self::apcuPrefix() . $key, $value, (int)$expires);
				break;
			case 'apc':
				apc_store($key, $value, $expires);
				break;
			case 'xcache':
				xcache_set($key, $value, $expires);
				break;
			case 'fs':
				$key = str_replace('/', '::', $key);
				$key = str_replace("\0", '', $key);
				$path = 'tmp/cache/' . $key;
				$payload = json_encode(array('__e' => $expires > 0 ? time() + (int)$expires : 0, '__v' => $value));
				if ($payload !== false) {
					$tmp = $path . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
					if (@file_put_contents($tmp, $payload) !== false && @rename($tmp, $path)) {
						// written atomically
					} else {
						@unlink($tmp);
						@file_put_contents($path, $payload, LOCK_EX);
					}
				}
				break;
			case 'php':
				self::$cache[$key] = $value;
				break;
		}
		
		if ($config['debug'])
			$debug['cached'][] = $key . ' (set)';
	}
	public static function delete($key) {
		global $config, $debug;

		if (strpos($key, 'board_') === 0 && isset($GLOBALS['_nichan_board_info_cache'])) {
			unset($GLOBALS['_nichan_board_info_cache'][substr($key, 6)]);
		}
		
		$key = $config['cache']['prefix'] . $key;
		
		switch (self::driver()) {
			case 'memcached':
			case 'redis':
				if (!self::$cache)
					self::init();
				self::$cache->delete($key);
				break;
			case 'apcu':
				apcu_delete(self::apcuPrefix() . $key);
				break;
			case 'apc':
				apc_delete($key);
				break;
			case 'xcache':
				xcache_unset($key);
				break;
			case 'fs':
				$key = str_replace('/', '::', $key);
				$key = str_replace("\0", '', $key);
				@unlink('tmp/cache/'.$key);
				break;
			case 'php':
				unset(self::$cache[$key]);
				break;
		}
		
		if ($config['debug'])
			$debug['cached'][] = $key . ' (deleted)';
	}
	public static function flush() {
		global $config;

		$GLOBALS['_nichan_board_info_cache'] = array();
		
		switch (self::driver()) {
			case 'memcached':
				if (!self::$cache)
					self::init();
				return self::$cache->flush();
			case 'apcu':
				return apcu_delete(new APCUIterator('~^' . self::apcuPrefix() . '~', APC_ITER_KEY));
			case 'apc':
				return apc_clear_cache('user');
			case 'php':
				self::$cache = array();
				break;
			case 'fs':
				$files = glob('tmp/cache/*');
				if (is_array($files)) {
					foreach ($files as $file) {
						if (is_file($file))
							@unlink($file);
					}
				}
				break;
			case 'redis':
				if (!self::$cache)
					self::init();
				return self::$cache->flushDB();
		}
		
		return false;
	}
}

