<?php
require_once __DIR__ . '/../../core/php/core.inc.php';

// Migration: install packages for Debian 13 compatibility
// The updater only echoes the last line of stdout. Keep lock waits and APT errors visible.
$apt = escapeshellarg(__DIR__ . '/../../resources/apt_wait.sh');
passthru(system::getCmdSudo() . 'env DEBIAN_FRONTEND=noninteractive /bin/bash ' . $apt . ' "${JEEDOM_APT_BUDGET:-}" install -y chrony espeak-ng libcurl4 plocate >&2', $status);
if ($status !== 0) {
	fwrite(STDERR, "***ERROR*** Package installation failed (exit code $status).\n");
	exit($status);
}
// Kept disabled on purpose: a pre-migration backup restore may still reference these packages
// shell_exec(system::getCmdSudo() . 'apt-get -y remove ntp ntpdate espeak mbrola libcurl3-gnutls locate 2>/dev/null');
