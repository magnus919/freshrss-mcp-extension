<?php
declare(strict_types=1);

/** Minimal Standard Webhooks delivery, with an explicit administrator allowlist. */
final class FreshMcp_EventWebhook {
	public static function key(string $secret): ?string {
		if (!str_starts_with($secret, 'whsec_')) {
			return null;
		}
		$key = base64_decode(substr($secret, 6), true);
		return is_string($key) && strlen($key) >= 24 && strlen($key) <= 64 ? $key : null;
	}

	public static function headers(string $id, string $subscription, string $key, string $body, int $time): array {
		return ['Content-Type: application/json', "webhook-id: {$id}", "webhook-timestamp: {$time}",
			'webhook-signature: v1,' . base64_encode(hash_hmac('sha256', "{$id}.{$time}.{$body}", $key, true)),
			'X-MCP-Subscription-Id: ' . $subscription];
	}

	/** Verify the receiver owns the supplied callback before activating it. */
	public static function verify(string $url, string $id, string $key, ?callable $transport = null): void {
		$challenge = bin2hex(random_bytes(24));
		$body = json_encode(['type' => 'verification', 'challenge' => $challenge], JSON_THROW_ON_ERROR);
		$transport ??= self::send(...);
		try {
			[$status, $response] = $transport($url,
				self::headers('msg_' . bin2hex(random_bytes(16)), $id, $key, $body, time()), $body);
		} catch (InvalidArgumentException) {
			throw FreshMcp_ProtocolError::callback('Callback URL refused.', 'invalid_url');
		}
		$echo = json_decode($response, true);
		if ($status < 200 || $status >= 300 || !is_string($echo['challenge'] ?? null)
			|| !hash_equals($challenge, $echo['challenge'])) {
			throw FreshMcp_ProtocolError::callback('Callback verification failed.', $status === 0 ? 'timeout' : 'challenge_failed');
		}
	}

	/** @return array{0:int,1:string} HTTP status and bounded response; zero on I/O failure. */
	public static function send(string $url, array $headers, string $body): array {
		$parts = parse_url($url);
		$host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
		$allowed = array_filter(array_map(fn($h) => strtolower(trim($h)),
			explode(',', (string) getenv('FRESHRSS_MCP_EVENTS_CALLBACK_HOSTS'))));
		if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || $host === ''
			|| !in_array($host, $allowed, true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
			|| ($parts['port'] ?? 443) !== 443 || strlen($url) > 2048
			|| !preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/D', $host)
			|| filter_var($host, FILTER_VALIDATE_IP) !== false || strlen($body) > 262144) {
			throw new InvalidArgumentException('Callback must be an allowed public HTTPS hostname.');
		}
		$addresses = gethostbynamel($host) ?: [];
		foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if (is_string($ip)) $addresses[] = $ip;
		}
		if ($addresses === []) {
			return [0, ''];
		}
		foreach ($addresses as $ip) {
			if (!FreshMcp_UrlPolicy::isPublic($ip)) {
				throw new InvalidArgumentException('Callback resolves to a non-public address.');
			}
		}
		$ip = $addresses[0];
		$resolve = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
		$ch = curl_init($url);
		if ($ch === false) return [0, ''];
		$response = '';
		try {
			if (!curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
				CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_PROXY => '', CURLOPT_RESOLVE => ["{$host}:443:{$resolve}"], CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CONNECTTIMEOUT_MS => 1500, CURLOPT_TIMEOUT_MS => 3000,
				CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$response): int {
					if (strlen($response) + strlen($chunk) > 16384) return 0;
					$response .= $chunk;
					return strlen($chunk);
				}])) {
				throw new RuntimeException('Could not configure safe webhook transport.');
			}
			$ok = curl_exec($ch);
			return [$ok === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $response];
		} finally {
			curl_close($ch);
		}
	}
}
