<?php
declare(strict_types=1);
require __DIR__ . '/../xExtension-MCP/src/EventStore.php';
require __DIR__ . '/../xExtension-MCP/src/EventWebhook.php';
require __DIR__ . '/../xExtension-MCP/src/Events.php';
require __DIR__ . '/../xExtension-MCP/src/ProtocolError.php';

function check(bool $condition, string $description): void {
	if (!$condition) throw new RuntimeException($description);
	echo "PASS {$description}\n";
}
$dir = sys_get_temp_dir() . '/mcp-events-test-' . bin2hex(random_bytes(8));
$path = $dir . '/alice.sqlite';
$auth = 'account-credential-fingerprint';
$now = time();
$key = str_repeat('k', 32);
$secret = 'whsec_' . base64_encode($key);
$store = new FreshMcp_EventStore($path);
$store->subscribe('sub_all', $auth, 'https://receiver.example.com/', $secret, '{}', $now + 600);
$store->subscribe('sub_feed', $auth, 'https://receiver.example.com/', $secret, '{"feed_id":2}', $now + 600);
$store->subscribe('sub_cat', $auth, 'https://receiver.example.com/', $secret, '{"category_id":8}', $now + 600);
$store->candidate('100', $auth);
$store->candidate('100', $auth);
$store->promote(fn($id) => null, $auth, $now);
check($store->claim($auth, $now) === null, 'uncommitted article is not sent');
$article = ['article_id'=>'100', 'feed_id'=>2, 'category_id'=>7, 'title'=>'Synthetic entry'];
$store->promote(fn($id) => $article, $auth, $now);
unset($store);
$store = new FreshMcp_EventStore($path);
$first = $store->claim($auth, $now);
check($first !== null, 'outbox persists across reopen');
$event = json_decode($first['body'], true, 32, JSON_THROW_ON_ERROR);
check($event['name'] === 'article.created' && $event['data'] === $article && $event['eventId'] === $first['id'], 'event catalogue and payload ID agree');
check(!array_key_exists('content', $event['data']), 'no article body in push');
$second = $store->claim($auth, $now);
check($second !== null && $second['subscription'] !== $first['subscription'], 'feed filter matches and second subscription is independent');
check($store->claim($auth, $now) === null, 'category filter excludes unmatched event; no duplicate candidate');
$store->finish($first, 503, $now);
$store->finish($second, 200, $now);
check($store->claim($auth, $now + 59) === null, 'retry is delayed');
$retry = $store->claim($auth, $now + 60);
check($retry !== null && $retry['id'] === $first['id'] && $retry['body'] === $first['body'], 'retry preserves event ID and exact bytes');
$store->finish($retry, 410, $now + 60);
check(!$store->current($retry['subscription'], $auth, $now + 61), '410 removes subscription');
$store->unsubscribe($second['subscription']);
$store->candidate('101', $auth);
$store->promote(fn($id) => ['article_id'=>$id,'feed_id'=>2,'category_id'=>7,'title'=>'Another'], $auth, $now+61);
check($store->claim($auth, $now+61) === null, 'unsubscribe prevents later delivery');
$store->subscribe('sub_seen', $auth, 'https://receiver.example.com/', $secret, '{}', $now + 600);
$store->candidate('duplicate', $auth);
$store->promote(fn($id) => ['article_id'=>$id,'feed_id'=>2,'category_id'=>7,'title'=>'Repeat'], $auth, $now+62);
$seen = $store->claim($auth, $now+62);
$store->finish($seen, 200, $now+62);
$store->candidate('duplicate', $auth);
$store->promote(fn($id) => ['article_id'=>$id,'feed_id'=>2,'category_id'=>7,'title'=>'Repeat'], $auth, $now+63);
check($store->claim($auth, $now+63) === null, 'delivered entry not requeued');
$store->unsubscribe('sub_seen');
$store->subscribe('sub_revoke', $auth, 'https://receiver.example.com/', $secret, '{}', $now + 600);
$store->candidate('102', $auth);
$store->promote(fn($id) => ['article_id'=>$id,'feed_id'=>2,'category_id'=>7,'title'=>'Another'], $auth, $now+61);
check($store->claim('changed-credential', $now+61) === null, 'credential change invalidates queued delivery');
check((new FreshMcp_EventStore($dir . '/bob.sqlite'))->claim($auth, $now+61) === null, 'different account store has no entries');
$headers = FreshMcp_EventWebhook::headers('evt_test', 'sub_test', $key, '{}', 123);
check(in_array('webhook-signature: v1,' . base64_encode(hash_hmac('sha256', 'evt_test.123.{}', $key, true)), $headers, true), 'standard webhook body signed exactly');
check(FreshMcp_EventWebhook::key($secret) === $key && FreshMcp_EventWebhook::key('whsec_' . base64_encode('short')) === null, 'secret prefix and size validated');
try {
	FreshMcp_EventWebhook::send('http://receiver.example.com/', $headers, '{}');
	throw new RuntimeException('insecure URL accepted');
} catch (InvalidArgumentException) {
	check(true, 'non-HTTPS refused before transport');
}
FreshMcp_EventWebhook::verify('https://receiver.example.com/', 'sub_test', $key, function ($url, $headers, $body) {
	$payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
	check($payload['type'] === 'verification' && strlen($payload['challenge']) === 48, 'verification challenge has unique random bytes');
	return [200, json_encode(['challenge'=>$payload['challenge']], JSON_THROW_ON_ERROR)];
});
try {
	FreshMcp_EventWebhook::verify('https://receiver.example.com/', 'sub_test', $key, fn() => [200,'{"challenge":"wrong"}']);
	throw new RuntimeException('incorrect challenge accepted');
} catch (FreshMcp_ProtocolError $error) {
	check($error->getCode() === -32015, 'wrong callback challenge refused');
}
unset($store);
foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
rmdir($dir);
