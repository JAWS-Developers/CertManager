<?php

// phpinfo() prints environment variables, so it must sit behind the login too
require_once __DIR__ . '/../config.php';
header('Content-Type: text/html; charset=utf-8');

echo phpinfo();

if (!extension_loaded('openssl')) {
    throw new Exception('This app needs the Open SSL PHP extension.');
} else {
    echo 'Open SSL PHP extension is loaded.';
}
