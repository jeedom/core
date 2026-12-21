<?php
require_once __DIR__ . '/../../core/php/core.inc.php';
// Keep the update process started by Apache alive while applying the new configuration.
echo shell_exec('sudo cp /var/www/html/install/apache_security /etc/apache2/conf-available/security.conf && sudo a2enmod headers && sudo systemctl reload apache2');
