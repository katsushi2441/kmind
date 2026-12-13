<?php
// SMTP の送り方の確かめ: php tests/smtp_check.php <kv_config.php の場所>
define('MIND_BOOT', true);
define('MIND_KV_CONFIG', $argv[1]);
$_SERVER['SERVER_NAME'] = 'localhost';
require __DIR__ . '/../mind/inc/lib.php';
var_dump(mind_send_mail('buyer@example.com', '【ご購入】試験', "本文の試験です\nURL", 'X-Direct Kurage Mind', 'info@exdirect.net', 'info@exdirect.net'));
