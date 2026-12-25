<?php
declare(strict_types=1);

/** Optional MCP event catalogue and subscription lifecycle. No feed writes. */
final class FreshMcp_Events {
	public const NAME = 'article.created';

	public static function available(): bool {
		return getenv('FRESHRSS_MCP_EVENTS_ENABLED') === '1'
			&& trim((string) getenv('FRESHRSS_MCP_EVENTS_CALLBACK_HOSTS')) !== ''
			&& defined('Minz_HookType::FeedsAfterActualize')
			&& extension_loaded('pdo_sqlite') && extension_loaded('curl');
	}

	public static function capabilities(): array {
		return self::available() ? ['events' => new stdClass()] : [];
	}

	public static function catalogue(): array {
		return ['events' => [[
			'name' => self::NAME,
			'description' => 'A newly committed article in this FreshRSS account. Optionally filter to a feed or category.',
			'delivery' => ['webhook'],
			'inputSchema' => ['type' => 'object', 'properties' => [
				'feed_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'FreshRSS feed ID from list_feeds.'],
				'category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'FreshRSS category ID from list_feeds.'],
			], 'additionalProperties' => false],
			'payloadSchema' => ['type' => 'object', 'properties' => [
				'article_id' => ['type' => 'string'], 'feed_id' => ['type' => 'integer'],
				'category_id' => ['type' => 'integer'], 'title' => ['type' => 'string'],
			], 'required' => ['article_id', 'feed_id', 'category_id', 'title'], 'additionalProperties' => false],
		]]];
	}

	private static function path(): string {
		$user = Minz_User::name();
		if (!is_string($user) || $user === Minz_User::INTERNAL_USER
			|| FreshRSS_user_Controller::checkUsername($user) !== true) {
			throw new RuntimeException('No account context for event storage.');
		}
		return USERS_PATH . '/' . $user . '/extensions/MCP/events.sqlite';
	}

	private static function auth(): ?string {
		$conf = FreshRSS_Context::userConf();
		if (!$conf->enabled || !FreshRSS_Context::systemConf()->api_enabled || (string) $conf->apiPasswordHash === '') {
			return null;
		}
		return hash_hmac('sha256', (string) $conf->apiPasswordHash, FreshRSS_Context::systemConf()->salt);
	}

	/** Stable canonical arguments; never silently broaden an invalid filter. */
	public static function args(array $params, bool $checkExists): array {
		if (($params['name'] ?? null) !== self::NAME) {
			throw FreshMcp_ProtocolError::invalidParams('Unknown event.');
		}
		$args = FreshMcp_Http::object($params['arguments'] ?? []) ?? throw FreshMcp_ProtocolError::invalidParams('arguments must be an object.');
		foreach ($args as $name => $value) {
			if (!in_array($name, ['feed_id', 'category_id'], true) || !is_int($value) || $value <= 0) {
				throw FreshMcp_ProtocolError::invalidParams('Expected a positive integer feed_id or category_id.');
			}
		}
		if (count($args) > 1) {
			throw FreshMcp_ProtocolError::invalidParams('Give feed_id or category_id, not both.');
		}
		if ($checkExists && isset($args['feed_id']) && !FreshRSS_Factory::createFeedDao()->searchById($args['feed_id'])) {
			throw FreshMcp_ProtocolError::invalidParams('Feed not found in this account.');
		}
		if ($checkExists && isset($args['category_id']) && !FreshRSS_Factory::createCategoryDao()->searchById($args['category_id'])) {
			throw FreshMcp_ProtocolError::invalidParams('Category not found in this account.');
		}
		ksort($args);
		return $args;
	}

	private static function id(string $url, string $args): string {
		return 'sub_' . hash_hmac('sha256', json_encode([Minz_User::name(), self::NAME, $url, $args], JSON_THROW_ON_ERROR),
			FreshRSS_Context::systemConf()->salt);
	}

	public static function subscription(array $params, bool $remove): array|stdClass {
		$args = json_encode((object) self::args($params, !$remove), JSON_THROW_ON_ERROR);
		$delivery = FreshMcp_Http::object($params['delivery'] ?? null);
		$url = $delivery['url'] ?? null;
		if (($delivery['mode'] ?? null) !== 'webhook' || !is_string($url) || $url === '' || strlen($url) > 2048) {
			throw FreshMcp_ProtocolError::invalidParams('Expected a webhook URL.');
		}
		$id = self::id($url, $args);
		$auth = self::auth();
		if ($auth === null) throw FreshMcp_ProtocolError::invalidParams('Event access is not enabled for this account.');
		if ($remove) {
			if (is_file(self::path())) (new FreshMcp_EventStore(self::path()))->unsubscribe($id);
			return new stdClass();
		}
		if (($params['cursor'] ?? null) !== null) {
			throw FreshMcp_ProtocolError::invalidParams('This event does not support replay.');
		}
		$ttl = $params['ttlMs'] ?? 86400000;
		if (!is_int($ttl) || $ttl < 0) {
			throw FreshMcp_ProtocolError::invalidParams('ttlMs must be a nonnegative integer or null.');
		}
		// Finite subscriptions always refresh; do not promise an infinite subscription.
		$lifetime = max(60, (int) ceil(min($ttl, 86400000) / 1000));
		$secret = $delivery['secret'] ?? null;
		$key = is_string($secret) ? FreshMcp_EventWebhook::key($secret) : null;
		if ($key === null) {
			throw FreshMcp_ProtocolError::invalidParams('Invalid webhook signing secret.');
		}
		FreshMcp_EventWebhook::verify($url, $id, $key);
		$expires = time() + $lifetime;
		(new FreshMcp_EventStore(self::path()))->subscribe($id, $auth, $url, $secret, $args, $expires);
		return ['id' => $id, 'refreshBefore' => gmdate(DATE_ATOM, $expires), 'cursor' => null, 'truncated' => false];
	}

	/** Preserve FreshRSS's input entry unchanged, including on a storage failure. */
	public static function beforeInsert(FreshRSS_Entry $entry): FreshRSS_Entry {
		try {
			if (!self::available() || $entry->isUpdated() !== false || !is_file(self::path())) return $entry;
			$auth = self::auth();
			if ($auth !== null) (new FreshMcp_EventStore(self::path()))->candidate($entry->id(), $auth);
		} catch (Throwable) {
			Minz_Log::warning('MCP event staging failed; the article import was not interrupted.');
		}
		return $entry;
	}

	/** FreshRSS 1.31.1 calls this after its committed refresh, even with no new entries. */
	public static function afterRefresh(array $feeds, int $newArticles): void {
		try {
			if (!self::available() || !is_file(self::path())) return;
			$auth = self::auth();
			if ($auth === null) return;
			$store = new FreshMcp_EventStore(self::path());
			$entryDao = FreshRSS_Factory::createEntryDao();
			$feedDao = FreshRSS_Factory::createFeedDao();
			$store->promote(function (string $id) use ($entryDao, $feedDao): ?array {
				$entry = $entryDao->searchById($id);
				if (!$entry) return null;
				$feed = $feedDao->searchById($entry->feedId());
				if (!$feed) return null;
				return ['article_id' => $entry->id(), 'feed_id' => $entry->feedId(), 'category_id' => $feed->categoryId(),
					'title' => mb_substr($entry->title(), 0, 1000)];
			}, $auth, time());

			// Never hold a database transaction over the network. Limit work per refresh.
			$deadline = microtime(true) + 4.0;
			for ($i = 0; $i < 20 && microtime(true) < $deadline; ++$i) {
				$row = $store->claim($auth, time());
				if ($row === null) break;
				if (!$store->current($row['subscription'], $auth, time())) continue;
				$key = FreshMcp_EventWebhook::key($row['secret']);
				if ($key === null) {
					$store->finish($row, 400, time());
					continue;
				}
				try {
					[$status] = FreshMcp_EventWebhook::send($row['url'], FreshMcp_EventWebhook::headers(
						$row['id'], $row['subscription'], $key, $row['body'], time()), $row['body']);
				} catch (InvalidArgumentException) {
					$status = 400;
				}
				$store->finish($row, $status, time());
			}
		} catch (Throwable) {
			Minz_Log::warning('MCP event refresh processing failed; FreshRSS refresh remains independent.');
		}
	}
}
