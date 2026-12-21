<?php
require_once __DIR__ . '/../../core/php/core.inc.php';

// Reload without stopping the updater started by Apache, including on systems without systemd.
$sudo = system::getCmdSudo();
$source = escapeshellarg(__DIR__ . '/../apache_security');
passthru($sudo . "cp $source /etc/apache2/conf-available/security.conf && " . $sudo . 'a2enmod headers && ' . $sudo . 'service apache2 reload', $status);
if ($status !== 0) {
	fwrite(STDERR, "***ERROR*** Apache configuration failed (exit code $status).\n");
	exit($status);
}
