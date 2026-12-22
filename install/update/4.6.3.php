<?php
require_once __DIR__ . '/../../core/php/core.inc.php';

// Migration: install packages for Debian 13 compatibility
// The 4.6 updater only echoes the last line of stdout. Keep lock waits and APT errors visible.
// "run" holds the APT daily lock for both steps. The lists may be too old for the mirror,
// but a broken third-party source must not prevent the installation.
$apt = escapeshellarg(__DIR__ . '/../../resources/apt_wait.sh');
$script = '/bin/bash "$1" "$JEEDOM_APT_BUDGET" update || { status=$?; [ "$status" -eq 75 ] && exit 75; echo "apt-get update failed (exit code $status), installing anyway." >&2; }; '
	. 'exec /bin/bash "$1" "$JEEDOM_APT_BUDGET" install -y chrony espeak-ng libcurl4 plocate';
passthru(system::getCmdSudo() . 'env DEBIAN_FRONTEND=noninteractive JEEDOM_APT_BUDGET="${JEEDOM_APT_BUDGET:-}" /bin/bash ' . $apt . ' run -c ' . escapeshellarg($script) . ' apt_wait ' . $apt . ' >&2', $status);
if ($status !== 0) {
	fwrite(STDERR, "***ERROR*** Package installation failed (exit code $status).\n");
	exit($status);
}
// Kept disabled on purpose: a pre-migration backup restore may still reference these packages
// shell_exec(system::getCmdSudo() . 'apt-get -y remove ntp ntpdate espeak mbrola libcurl3-gnutls locate 2>/dev/null');
