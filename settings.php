<?php
/*
 * settings.php: the visitor's own settings ("Усі налаштування"). Everything is kept in this browser
 * (localStorage); the page itself is built by js/nichan.js, this only gives it the site's header and styles.
 */
require_once 'inc/functions.php';

$config['locale'] = nichan_language($_GET['lang'] ?? null);
header('X-Robots-Tag: noindex');
echo Element('portal.html', array(
	'portal_section' => 'settings',
	'config' => $config,
	'title' => nichan_t('My settings'),
	'subtitle' => nichan_t('kept in this browser only'),
	'body' => '<div id="nichan-settings" style="max-width:820px;margin:0 auto;padding:0 8px"><noscript>' .
		nichan_t('The settings need JavaScript.') . '</noscript></div>',
));
