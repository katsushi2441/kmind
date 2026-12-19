<?php
declare(strict_types=1);
// 自分専用URLは購入件数に加えず、招待を閉じても読める。
define('MIND_BOOT', 1);
define('MIND_DATA', $argv[1]);
require dirname(__DIR__) . '/mind/inc/lib.php';
require dirname(__DIR__) . '/mind/inc/admin.php';
mind_book_save('test-owner', '所有者テスト', 1100, 'public', null, null, null, 1, false);
$owner = mind_api_dispatch(['action' => 'owner', 'book' => 'test-owner', 'name' => '所有者']);
$reader = mind_reader_by_id($owner['id']);
$invite = mind_reader_create('test-owner', 'invite', '招待', '', '');
$draft = ['is_draft' => 1, 'label' => '下書き'];
$final = ['is_draft' => 0, 'label' => '完成版'];
assert($owner['ok'] && $reader['kind'] === 'owner');
assert(mind_access($reader, $draft)['ok']);
assert(mind_access($reader, $final)['ok']);
assert(!mind_access($invite, $draft)['ok']);
assert(mind_reader_by_token('test-owner', str_repeat('0', 40)) === null);
assert((int)mind_db()->query('SELECT COUNT(*) FROM purchases')->fetchColumn() === 0);
assert(mind_left_at_price(mind_book('test-owner')) === 1);
$reader['revoked'] = 1;
assert(!mind_access($reader, $draft)['ok']);
echo "owner access checks passed\n";
