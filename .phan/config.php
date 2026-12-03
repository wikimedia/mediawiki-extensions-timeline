<?php

$cfg = require __DIR__ . '/../vendor/mediawiki/mediawiki-phan-config/src/config.php';

$cfg['autoload_internal_extension_signatures'] = [
	// ExcimerTimer, for the time limit of a render
	'excimer' => $IP . '/.phan/internal_stubs/excimer.phan_php',
];

return $cfg;
