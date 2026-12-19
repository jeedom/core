<?php
// The Core and its sessions may be unavailable until the database has been imported.
header('Cache-Control: no-store');
$restoreLog = null;
$token = $_COOKIE['jeedom_restore'] ?? '';
if (is_string($token) && $token !== '' && ($handle = @fopen(__DIR__ . '/log/restore', 'rb'))) {
    $header = fgets($handle, 128);
    if ($header && preg_match('/^\[RESTORE ([a-f0-9]{64}) ([0-9]+)\]$/', $header, $match)
        && $match[2] > time() && hash_equals($match[1], hash('sha256', $token))) {
        $stat = fstat($handle);
        fseek($handle, max(strlen($header), $stat['size'] - 65536));
        $restoreLog = stream_get_contents($handle);
    }
    fclose($handle);
}

if ($restoreLog !== null && time() - $stat['mtime'] > 10) {
    // An interrupted process may never write its final marker.
    require_once __DIR__ . '/core/class/system.class.php';
    if (!system::ps('install/restore.php', 'sudo')) {
        if (time() - $stat['mtime'] > 300) {
            $restoreLog = null;
        } elseif (!preg_match('/^\[END RESTORE (SUCCESS|ERROR)\]$/m', $restoreLog)) {
            $restoreLog .= "\n[END RESTORE ERROR]\n";
        }
    }
}

if (isset($_GET['status'])) {
    header('Content-Type: application/json');
    if ($restoreLog === null) {
        http_response_code(403);
        exit;
    }
    echo json_encode(['state' => 'ok', 'result' => array_reverse(explode("\n", $restoreLog))], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restauration du Système / System Restoration</title>
    <style>
        body, html {
            height: 100%;
            margin: 0;
            font-family: Arial, sans-serif;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #f0f0f0;
            flex-direction: column;
        }

        .container {
            text-align: center;
            margin-bottom: 20px;
        }

        .message {
            font-size: 24px;
            margin-top: 20px;
        }

        .image-container {
            width: 100px;
            height: 100px;
            margin: 0 auto;
            animation: spin 10s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .logs {
            width: 100%;
            height: 70%;
            background: #ffffff;
            border: 1px solid #ccc;
            overflow-y: auto;
            padding: 10px;
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
            font-family: monospace;
            font-size: 14px;
        }

        .log-entry {
            margin: 5px 0;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="image-container">
            <img src="core/img/LoadingIndicator-512.png" alt="Restoration Image" width=100>
        </div>
        <div class="message" id="message"></div>
        <div class="message"><?php echo date('Y-m-d H:i:s') ?></div>
    </div>
    <?php if ($restoreLog !== null) { ?>
        <pre class="logs" id="logs"><?= htmlspecialchars($restoreLog, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></pre>
    <?php } ?>
    <script>
        function getBrowserLanguage() {
            return (navigator.language || navigator.userLanguage).toLowerCase();
        }
        function displayMessage() {
            const messageElement = document.getElementById('message');
            const browserLanguage = getBrowserLanguage();

            const messages = {
                'fr': 'Le système est actuellement en cours de restauration...',
                'en': 'The system is currently being restored...'
            };

            if (browserLanguage.startsWith('fr')) {
                messageElement.textContent = messages['fr'];
            } else {
                messageElement.textContent = messages['en'];
            }
        }
        document.addEventListener('DOMContentLoaded', () => {
            displayMessage();
            const element = document.getElementById('logs');
            if (element) element.scrollTop = element.scrollHeight;
            window.setTimeout(function() {
                window.location.reload();
            }, 10000);
        });
        
    </script>
</body>
</html>
