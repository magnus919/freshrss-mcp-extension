<?php
declare(strict_types=1);

/**
 * Per-account durable state for MCP Events. SQLite is optional for the extension,
 * but required when events are enabled. It is independent of FreshRSS's database.
 */
final class FreshMcp_EventStore {
	private PDO $db;

	public function __construct(string $path) {
		$old = umask(0077);
		try {
			if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
				throw new RuntimeException('Could not create MCP event storage.');
			}
			$this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			if (!chmod($path, 0600)) {
				throw new RuntimeException('Could not protect MCP event storage.');
			}
			$this->db->exec('PRAGMA busy_timeout=2000; PRAGMA foreign_keys=ON;');
			$this->db->exec('CREATE TABLE IF NOT EXISTS subscriptions (
				id TEXT PRIMARY KEY, auth TEXT NOT NULL, url TEXT NOT NULL, secret TEXT NOT NULL,
				args TEXT NOT NULL, created REAL NOT NULL, expires INTEGER NOT NULL
			); CREATE TABLE IF NOT EXISTS candidates (
				id TEXT PRIMARY KEY, created REAL NOT NULL, checked INTEGER NOT NULL DEFAULT 0
			); CREATE TABLE IF NOT EXISTS outbox (
				id TEXT PRIMARY KEY, subscription TEXT NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
				body TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
				due INTEGER NOT NULL, lease INTEGER NOT NULL DEFAULT 0
			); CREATE INDEX IF NOT EXISTS outbox_due ON outbox(due, lease);
			CREATE TABLE IF NOT EXISTS emitted (
				id TEXT PRIMARY KEY, subscription TEXT NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
				created INTEGER NOT NULL
			); CREATE INDEX IF NOT EXISTS emitted_created ON emitted(created);');
		} finally {
			umask($old);
		}
	}

	private function execute(string $sql, array $args = []): PDOStatement {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($args);
		return $stmt;
	}

	private function atomic(callable $callback): mixed {
		$this->db->exec('BEGIN IMMEDIATE');
		try {
			$result = $callback();
			$this->db->exec('COMMIT');
			return $result;
		} catch (Throwable $e) {
			$this->db->exec('ROLLBACK');
			throw $e;
		}
	}

	/** Discard expired subscriptions and those whose account credential changed. */
	public function prune(string $auth, int $now): void {
		$this->execute('DELETE FROM subscriptions WHERE expires <= ? OR auth <> ?', [$now, $auth]);
		// A pre-insert candidate can remain absent if the import was rolled back.
		$this->execute('DELETE FROM candidates WHERE created < ?', [$now - 86400]);
		$this->execute('DELETE FROM emitted WHERE created < ?', [$now - 604800]);
	}

	/** The caller has already authenticated and verified the callback. */
	public function subscribe(string $id, string $auth, string $url, string $secret, string $args, int $expires): void {
		$this->atomic(function () use ($id, $auth, $url, $secret, $args, $expires): void {
			$now = time();
			$this->prune($auth, $now);
			$count = (int) $this->execute('SELECT COUNT(*) FROM subscriptions WHERE id <> ?', [$id])->fetchColumn();
			if ($count >= 32) {
				throw new RuntimeException('Too many event subscriptions for this account.');
			}
			$this->execute('INSERT INTO subscriptions(id, auth, url, secret, args, created, expires)
				VALUES(?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET
				auth=excluded.auth, secret=excluded.secret, expires=excluded.expires',
				[$id, $auth, $url, $secret, $args, microtime(true), $expires]);
		});
	}

	public function unsubscribe(string $id): void {
		$this->execute('DELETE FROM subscriptions WHERE id=?', [$id]);
	}

	/** Pre-insert only records the entry key, never an outgoing event. */
	public function candidate(string $id, string $auth): void {
		$this->atomic(function () use ($id, $auth): void {
			$this->prune($auth, time());
			$this->execute('INSERT OR IGNORE INTO candidates(id, created)
				SELECT ?, ? WHERE EXISTS (SELECT 1 FROM subscriptions)', [$id, microtime(true)]);
		});
	}

	/** Recheck the actual article outside FreshRSS's import transaction. */
	public function promote(callable $readCommitted, string $auth, int $now): void {
		$this->atomic(function () use ($readCommitted, $auth, $now): void {
			$this->prune($auth, $now);
			$candidates = $this->execute('SELECT id,created FROM candidates ORDER BY checked,created,id LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
			foreach ($candidates as $candidate) {
				$data = $readCommitted($candidate['id']);
				if ($data === null) {
					$this->execute('UPDATE candidates SET checked=? WHERE id=?', [$now, $candidate['id']]);
					continue;
				}
				// An entry staged before a subscription started is not a notification for it.
				$subscriptions = $this->execute('SELECT id,args FROM subscriptions WHERE created <= ?', [$candidate['created']])->fetchAll(PDO::FETCH_ASSOC);
				foreach ($subscriptions as $sub) {
					$args = json_decode($sub['args'], true, 8, JSON_THROW_ON_ERROR);
					if ((isset($args['feed_id']) && $args['feed_id'] !== $data['feed_id'])
						|| (isset($args['category_id']) && $args['category_id'] !== $data['category_id'])) {
						continue;
					}
					$id = 'evt_' . hash('sha256', $sub['id'] . ':' . $candidate['id']);
					$inserted = $this->execute('INSERT OR IGNORE INTO emitted(id,subscription,created) VALUES(?,?,?)', [$id, $sub['id'], $now]);
					if ($inserted->rowCount() === 0) continue;
					$body = json_encode([
						'eventId' => $id, 'name' => FreshMcp_Events::NAME,
						'timestamp' => gmdate(DATE_ATOM, (int) $candidate['created']), 'data' => $data, 'cursor' => null,
					], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
					$this->execute('INSERT OR IGNORE INTO outbox(id,subscription,body,due) VALUES(?,?,?,?)',
						[$id, $sub['id'], $body, $now]);
				}
				$this->execute('DELETE FROM candidates WHERE id=?', [$candidate['id']]);
			}
		});
	}

	/** Claim one due event. A process crash leaves a short lease, not lost data. */
	public function claim(string $auth, int $now): ?array {
		return $this->atomic(function () use ($auth, $now): ?array {
			$this->prune($auth, $now);
			$row = $this->execute('SELECT o.*,s.url,s.secret,s.auth FROM outbox o
				JOIN subscriptions s ON s.id=o.subscription WHERE o.due<=? AND o.lease<=?
				ORDER BY o.due,o.id LIMIT 1', [$now, $now])->fetch(PDO::FETCH_ASSOC);
			if ($row === false) {
				return null;
			}
			$this->execute('UPDATE outbox SET lease=? WHERE id=?', [$now + 60, $row['id']]);
			return $row;
		});
	}

	/** A deleted/revoked subscription must not be sent from an old claim. */
	public function current(string $id, string $auth, int $now): bool {
		return (bool) $this->execute('SELECT 1 FROM subscriptions WHERE id=? AND auth=? AND expires>?',
			[$id, $auth, $now])->fetchColumn();
	}

	/** Record response without exposing callback details or response body. */
	public function finish(array $row, int $status, int $now): void {
		$this->atomic(function () use ($row, $status, $now): void {
			if ($status === 410) {
				$this->unsubscribe($row['subscription']);
				return;
			}
			$attempts = (int) $row['attempts'] + 1;
			$transient = $status === 0 || $status === 429 || $status >= 500;
			if (!$transient || $attempts >= 8) {
				$this->execute('DELETE FROM outbox WHERE id=?', [$row['id']]);
				return;
			}
			$delay = min(3600, 60 * (2 ** ($attempts - 1)));
			$this->execute('UPDATE outbox SET attempts=?,due=?,lease=0 WHERE id=?',
				[$attempts, $now + $delay, $row['id']]);
		});
	}
}
