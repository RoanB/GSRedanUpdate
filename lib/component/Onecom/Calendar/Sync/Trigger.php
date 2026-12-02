<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Sync_Trigger
 *
 * Kicks the one.com calendar sync from the login flows (spec/09):
 * a successful admin login or members-gate unlock fires ONE
 * fire-and-forget HTTP request at the token-protected
 * /caldav-sync endpoint and returns immediately, so the login
 * redirect never waits for the sync (~30 s). The engine's named
 * database lock makes overlapping triggers harmless — a second run
 * answers 'skipped' with zero API calls.
 *
 * The self-call goes over the public HTTPS host of the current
 * request; the socket is closed right after the request is written
 * (the sync endpoint produces no output until its final JSON, so an
 * early client disconnect cannot abort the sync work). Failures are
 * silently ignored: the external cron ping remains the primary
 * scheduler, this trigger only adds freshness around logins.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

namespace Onecom\Calendar\Sync;

use \Skeleton\Core\Config;

class Trigger {
	/**
	 * Fire one background sync (best effort, never blocks)
	 *
	 * @access public
	 */
	public static function background(): void {
		$config = Config::get();
		$token = trim((string)($config->onecom_sync_cron_token ?? ''));

		if ($token === '') {
			// Sync not configured: nothing to kick.
			return;
		}

		$host = (string)($_SERVER['HTTP_HOST'] ?? '');

		if ($host === '') {
			return;
		}

		// HTTP_HOST can carry a port (or bracketed IPv6); split it off.
		$parts = parse_url('//' . $host);

		if ($parts === false || !isset($parts['host'])) {
			return;
		}

		$hostname = (string)$parts['host'];
		$port = (int)($parts['port'] ?? 443);

		$socket = @fsockopen('ssl://' . $hostname, $port, $errno, $errstr, 2);

		if ($socket === false) {
			return;
		}

		stream_set_timeout($socket, 2);

		$request = 'GET /caldav-sync?token=' . rawurlencode($token) . " HTTP/1.1\r\n"
			. 'Host: ' . $host . "\r\n"
			. "User-Agent: GSRedan sync trigger\r\n"
			. "Connection: close\r\n\r\n";

		fwrite($socket, $request);
		fclose($socket);
	}
}
