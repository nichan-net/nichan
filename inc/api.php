<?php
/*
 *  Copyright (c) 2010-2013 Tinyboard Development Group
 */

defined('TINYBOARD') or exit;

/**
 * Class for generating json API compatible with 4chan API
 */
class Api {
	function __construct(){
		global $config;
		/**
		 * Translation from local fields to fields in 4chan-style API
		 */
		$this->config = $config;

		$this->postFields = array(
			'id' => 'no',
			'thread' => 'resto',
			'subject' => 'sub',
			'body' => 'com',
			'email' => 'email',
			'name' => 'name',
			'trip' => 'trip',
			'capcode' => 'capcode',
			'time' => 'time',
			'omitted' => 'omitted_posts',
			'omitted_images' => 'omitted_images',
			'replies' => 'replies',
			'images' => 'images',
			'sticky' => 'sticky',
			'locked' => 'locked',
			'cycle' => 'cyclical',
			'bump' => 'last_modified',
			'embed' => 'embed',
		);

		$this->threadsPageFields = array(
			'id' => 'no',
			'bump' => 'last_modified'
		);

		$this->fileFields = array(
			'thumbheight' => 'tn_h',
			'thumbwidth' => 'tn_w',
			'height' => 'h',
			'width' => 'w',
			'size' => 'fsize',
		);

		if (isset($config['api']['extra_fields']) && gettype($config['api']['extra_fields']) == 'array'){
			$this->postFields = array_merge($this->postFields, $config['api']['extra_fields']);
		}
	}

	private static $ints = array(
		'no' => 1,
		'resto' => 1,
		'time' => 1,
		'tn_w' => 1,
		'tn_h' => 1,
		'w' => 1,
		'h' => 1,
		'fsize' => 1,
		'omitted_posts' => 1,
		'omitted_images' => 1,
		'replies' => 1,
		'images' => 1,
		'sticky' => 1,
		'locked' => 1,
		'last_modified' => 1
	);

	private function translateFields($fields, $object, &$apiPost) {
		foreach ($fields as $local => $translated) {
			if (!isset($object->$local))
				continue;

			$toInt = isset(self::$ints[$translated]);
			$val = $object->$local;
			if ($val !== null && $val !== '') {
				$apiPost[$translated] = $toInt ? (int) $val : $val;
			}

		}
	}

	private function translateFile($file, $post, &$apiPost) {
		global $board;
		$this->translateFields($this->fileFields, $file, $apiPost);
		// nichan: where the file and its thumbnail are, from the site's root (the thumbnail's type is not always the file's)
		if ($file->file === 'deleted') {
			$apiPost['filedeleted'] = 1;
			$actor = $file->deleted_by ?? null;
			if ($actor === 'mod' || $actor === 'user') {
				$apiPost['deleted_by'] = $actor;
				$apiPost['thumb_path'] = nichan_deleted_file_image($actor, $this->config)['src'];
			}
			return;
		}
		$apiPost['file_path'] = nichan_media_url($this->config['root'] . $board['dir'] . $this->config['dir']['img'], $file->file);
		if (isset($file->thumb) && $file->thumb === 'spoiler')
			$apiPost['spoiler'] = 1;
		elseif (isset($file->thumb) && $file->thumb !== '' && $file->thumb !== 'file')
			$apiPost['thumb_path'] = nichan_media_url($this->config['root'] . $board['dir'] . $this->config['dir']['thumb'], $file->thumb);
		elseif (isset($file->thumb) && $file->thumb === 'file') {
			// no thumbnail of its own (an archive, an app): the picture of its type, as on the site
			$icon = nichan_file_icon($file->file, $this->config);
			$apiPost['thumb_path'] = $icon['url'];
			$apiPost['tn_w'] = $icon['width'];
			$apiPost['tn_h'] = $icon['height'];
			$apiPost['file_icon'] = 1;
		}
		$apiPost['filename'] = @substr($file->name, 0, strrpos($file->name, '.'));
		$dotPos = strrpos($file->file, '.');
		$apiPost['ext'] = substr($file->file, $dotPos);
		$apiPost['tim'] = substr($file->file, 0, $dotPos);
		if (isset ($file->hash) && $file->hash) {
			$apiPost['md5'] = base64_encode(hex2bin($file->hash));
		}
		else if (isset ($post->filehash) && $post->filehash) {
			$apiPost['md5'] = base64_encode(hex2bin($post->filehash));
		}
	}

	public function translatePost($post, $threadsPage = false) {
		global $config, $board;
		$apiPost = array();
		$fields = $threadsPage ? $this->threadsPageFields : $this->postFields;
		$this->translateFields($fields, $post, $apiPost);

		if (isset($config['poster_ids']) && $config['poster_ids']) $apiPost['id'] = poster_id($post->ip, $post->thread, $board['uri']);
		if ($threadsPage) return $apiPost;
		$modifiers = $post->modifiers ?? (isset($post->body_nomarkup) ? extract_modifiers($post->body_nomarkup) : array());
		$apiPost['fate_text'] = nichan_fate_text($modifiers['nichan fate'] ?? null, $this->config['locale']);
		if (empty($post->thread) && ($deadOrigin = nichan_dead_origin($board['uri'], $post->id, $modifiers)))
			$apiPost['dead_origin'] = $deadOrigin;

		// Handle country field
		if (isset($post->body_nomarkup) && $this->config['country_flags']) {
			if (isset($modifiers['flag']) && isset($modifiers['flag alt']) && preg_match('/^[a-z]{2}$/', $modifiers['flag'])) {
				$country = strtoupper($modifiers['flag']);
				if ($country) {
					$apiPost['country'] = $country;
					$apiPost['country_name'] = $modifiers['flag alt'];
				}
			}
		}

		// nichan: every flag (chosen, the country, a region of Ukraine; API.md says where its picture is)
		if (isset($post->body_nomarkup)) {
			if (!empty($modifiers['flag']) && preg_match('/^[a-z0-9_,-]+$/i', $modifiers['flag'])) {
				$apiPost['flag'] = $modifiers['flag'];
				if (isset($modifiers['flag alt']) && $modifiers['flag alt'] !== '')
					$apiPost['flag_name'] = $modifiers['flag alt'];
			}
		}

		if ($config['slugify'] && !$post->thread) {
			$apiPost['semantic_url'] = $post->slug;
		}

		// Handle files
		// Note: 4chan only supports one file, so only the first file is taken into account for 4chan-compatible API.
		if (isset($post->files) && $post->files && !$threadsPage) {
			if (!empty($post->files[0]->file))
				$this->translateFile($post->files[0], $post, $apiPost);
			if (sizeof($post->files) > 1) {
				$extra_files = array();
				foreach ($post->files as $i => $f) {
					if ($i == 0 || empty($f->file)) continue;
				
					$extra_file = array();
					$this->translateFile($f, $post, $extra_file);

					$extra_files[] = $extra_file;
				}
				$apiPost['extra_files'] = $extra_files;
			}
		}

		return $apiPost;
	}

	function translateThread(Thread $thread, $threadsPage = false) {
		$apiPosts = array();
		$op = $this->translatePost($thread, $threadsPage);
		if (!$threadsPage) $op['resto'] = 0;
		$apiPosts['posts'][] = $op;

		foreach ($thread->posts as $p) {
			$apiPosts['posts'][] = $this->translatePost($p, $threadsPage);
		}

		return $apiPosts;
	}

	function translatePage(array $threads) {
		$apiPage = array();
		foreach ($threads as $thread) {
			$apiPage['threads'][] = $this->translateThread($thread);
		}
		return $apiPage;
	}

	function translateCatalogPage(array $threads, $threadsPage = false) {
		$apiPage = array();
		foreach ($threads as $thread) {
			$op = $this->translatePost($thread, $threadsPage);
			if (!$threadsPage) $op['resto'] = 0;
			$apiPage['threads'][] = $op;
		}
		return $apiPage;
	}

	function translateCatalog($catalog, $threadsPage = false) {
		$apiCatalog = array();
		foreach ($catalog as $page => $threads) {
			$apiPage = $this->translateCatalogPage($threads, $threadsPage);
			$apiPage['page'] = $page;
			$apiCatalog[] = $apiPage;
		}

		return $apiCatalog;
	}
}
