<?php
declare(strict_types=1);

/** Run only against an isolated FreshRSS 1.31.1 fixture created by events-integration.sh. */
if (getenv('FRSS_EVENT_TEST_FIXTURE') !== '1') {
	throw new RuntimeException('This integration test requires a disposable FreshRSS fixture.');
}
require '/var/www/FreshRSS/cli/_cli.php';
cliInitUser('alice');

function check(bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
	echo "PASS {$message}\n";
}
function request(string $method, array $params = [], bool $modern = false, bool $authenticated = true): array {
	$headers = ['Content-Type: application/json', 'Accept: application/json'];
	if ($authenticated) $headers[] = 'Authorization: Basic ' . base64_encode('alice:local-only-api-secret');
	if ($modern) {
		$params['_meta'] = ['io.modelcontextprotocol/protocolVersion'=>'2026-07-28', 'io.modelcontextprotocol/clientCapabilities'=>(object) []];
		$headers[] = 'MCP-Protocol-Version: 2026-07-28';
		$headers[] = 'Mcp-Method: ' . $method;
	}
	$body = json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object) $params], JSON_THROW_ON_ERROR);
	$ch = curl_init('http://127.0.0.1:8090/api/misc.php?ext=MCP');
	curl_setopt_array($ch, [CURLOPT_HTTPHEADER=>$headers, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body,
		CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5, CURLOPT_PROXY=>'']);
	$result = curl_exec($ch);
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	curl_close($ch);
	if (!is_string($result)) throw new RuntimeException('Fixture HTTP request failed.');
	if ($status === 401) return ['error'=>['code'=>401]];
	return json_decode($result, true, 32, JSON_THROW_ON_ERROR);
}
$enabled = getenv('FRESHRSS_MCP_EVENTS_ENABLED') === '1';
$legacy = request('initialize', ['protocolVersion'=>'2025-11-25','capabilities'=>(object) [],'clientInfo'=>['name'=>'fixture','version'=>'1']]);
check(isset($legacy['result']['capabilities']['tools']), 'legacy authenticated tools still available');
$tool = request('tools/call', ['name'=>'list_feeds','arguments'=>(object) []]);
check(isset($tool['result']['structuredContent']), 'existing read-only tool still callable');
$modern = request('server/discover', [], true);
check(isset($modern['result']['capabilities']['tools']), 'modern authenticated tools still available');
check(isset($modern['result']['capabilities']['events']) === $enabled, 'modern opt-in capability');
check(isset($legacy['result']['capabilities']['events']) === $enabled, 'legacy opt-in capability');
$events = request('events/list');
if (!$enabled) {
	check(($events['error']['code'] ?? null) === -32601, 'event methods unavailable by default');
	exit;
}
check(($events['result']['events'][0]['name'] ?? null) === 'article.created', 'event catalogue reachable');
$invalid = request('events/subscribe', ['name'=>'article.created','arguments'=>['feed_id'=>-1],
	'delivery'=>['mode'=>'webhook','url'=>'https://receiver.example.com/','secret'=>'whsec_' . base64_encode(str_repeat('k',32))]]);
check(($invalid['error']['code'] ?? null) === -32602, 'invalid filter refused');
$invalid = request('events/subscribe', ['name'=>'article.created','arguments'=>(object) [],
	'delivery'=>['mode'=>'webhook','url'=>'http://receiver.example.com/','secret'=>'whsec_' . base64_encode(str_repeat('k',32))]]);
check(($invalid['error']['code'] ?? null) === -32015, 'unsafe callback refused with protocol error');
$unsubscribed = request('events/unsubscribe', ['name'=>'article.created','arguments'=>(object) [],
	'delivery'=>['mode'=>'webhook','url'=>'https://receiver.example.com/']], true);
check(($unsubscribed['result']['resultType'] ?? null) === 'complete', 'modern idempotent unsubscribe returns complete result');
$invalid = request('events/list', [], false, false);
check(isset($invalid['error']) || isset($invalid['message']), 'unauthenticated event catalogue refused');

// Real scoped FreshRSS DAOs and extension hooks, no network-connected callback.
$auth = hash_hmac('sha256', (string) FreshRSS_Context::userConf()->apiPasswordHash, FreshRSS_Context::systemConf()->salt);
$path = USERS_PATH . '/alice/extensions/MCP/events.sqlite';
$store = new FreshMcp_EventStore($path);
$store->subscribe('fixture_subscription', $auth, 'https://receiver.example.com/',
	'whsec_' . base64_encode(str_repeat('k',32)), '{}', time()+600);
$feed = new FreshRSS_Feed('https://example.com/fixture.xml', false);
$feed->_categoryId(1);
$feed->_name('Fixture');
$feedId = FreshRSS_Factory::createFeedDao()->addFeedObject($feed);
check(is_int($feedId) && $feedId > 0, 'synthetic feed inserted into isolated FreshRSS');
$entry = new FreshRSS_Entry($feedId,'fixture-item','Fixture article','Fixture author','synthetic body','https://example.com/item',time());
$entry->_id(uTimeString());
$entry->_isUpdated(false);
$entryDao = FreshRSS_Factory::createEntryDao();
$entry = Minz_ExtensionManager::callHook(Minz_HookType::EntryBeforeInsert, $entry);
check($entry instanceof FreshRSS_Entry, 'before-insert hook preserves article');
$db = new PDO('sqlite:' . $path);
check((int)$db->query('SELECT COUNT(*) FROM candidates')->fetchColumn() === 1, 'registered hook stages article ID');
check((int)$db->query('SELECT COUNT(*) FROM outbox')->fetchColumn() === 0, 'no event before committed row');
check($entryDao->addEntry($entry->toArray(), false), 'fixture row committed');
Minz_ExtensionManager::callHook(Minz_HookType::FeedsAfterActualize, [$feed], 1);
$row = $db->query('SELECT * FROM outbox')->fetch(PDO::FETCH_ASSOC);
check(is_array($row), 'post-commit hook queued event durably');
$event = json_decode($row['body'], true, 32, JSON_THROW_ON_ERROR);
check($event['data']['article_id'] === $entry->id() && $event['data']['title'] === 'Fixture article', 'event references committed source article');
check($event['data']['feed_id'] === $feedId && $event['data']['category_id'] === 1, 'event uses actual FreshRSS feed/category');
$entry->_isUpdated(true);
Minz_ExtensionManager::callHook(Minz_HookType::EntryBeforeInsert, $entry);
check((int)$db->query('SELECT COUNT(*) FROM candidates')->fetchColumn() === 0, 'updated entry does not stage a new event');
