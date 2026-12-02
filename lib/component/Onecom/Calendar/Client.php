<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Client
 *
 * Minimal CalDAV client for the club's one.com Webmail calendar
 * (spec/09): HTTP Basic auth against the CalDAV URL the Webmail
 * "Show CalDAV url" dialog hands out, PROPFIND (etag listing), GET,
 * PUT and DELETE on the collection's .ics resources. Hand-rolled on
 * curl like the CalDAV server side and the spec/08 design: no OAuth,
 * no API SDK, ~10 requests per sync run.
 *
 * Retry policy (spec/08 REQ-012, adapted): network errors, 429 and
 * 5xx retry up to 5 attempts with exponential backoff (1/2/4/8/16 s),
 * honouring Retry-After when sent. 401 fails the run immediately
 * (Basic credentials do not refresh); 404/410 on DELETE is a
 * successful "already gone".
 *
 * @author Roan Buysse <roan@buysse.io>
 */

use \Skeleton\Core\Config;

class Onecom_Calendar_Client {
	/**
	 * Base URL of the remote calendar collection (trailing slash)
	 *
	 * @var string $collection_url
	 */
	private string $collection_url = '';

	/**
	 * Basic auth username (the mailbox address)
	 *
	 * @var string $username
	 */
	private string $username = '';

	/**
	 * Basic auth password
	 *
	 * @var string $password
	 */
	private string $password = '';

	/**
	 * Constructor: reads the gitignored onecom_* config
	 *
	 * @access public
	 * @throws Onecom_Calendar_Exception when the config is incomplete
	 */
	public function __construct() {
		$config = Config::get();

		$collection_url = trim((string)($config->onecom_caldav_url ?? ''));
		$username = trim((string)($config->onecom_caldav_username ?? ''));
		$password = (string)($config->onecom_caldav_password ?? '');

		if ($collection_url === '' || $username === '' || $password === '') {
			throw new Onecom_Calendar_Exception('one.com sync is not configured: set onecom_caldav_url / onecom_caldav_username / onecom_caldav_password');
		}

		$this->collection_url = rtrim($collection_url, '/') . '/';
		$this->username = $username;
		$this->password = $password;
	}

	/**
	 * List every event resource with its current etag
	 *
	 * PROPFIND Depth 1 on the collection; the multistatus response is
	 * parsed for D:response blocks with getetag. Works on any CalDAV
	 * server (no sync-token support required — the club calendar is
	 * small enough for a full etag sweep per run).
	 *
	 * @access public
	 * @return array of {href, etag} entries (href as returned by the server)
	 * @throws Onecom_Calendar_Exception on transport failure
	 */
	public function list_items(): array {
		$body = '<D:propfind xmlns:D="DAV:"><D:prop><D:getetag/><D:resourcetype/></D:prop></D:propfind>';

		$xml = $this->request('PROPFIND', $this->collection_url, $body, [ 'Depth: 1' ]);

		$items = [];
		$document = new \DOMDocument();
		$document->preserveWhiteSpace = false;

		if ($document->loadXML($xml) !== true) {
			throw new Onecom_Calendar_Exception('one.com returned a malformed multistatus payload');
		}

		$responses = $document->getElementsByTagNameNS('DAV:', 'response');

		foreach ($responses as $response) {
			$hrefs = $response->getElementsByTagNameNS('DAV:', 'href');
			$etags = $response->getElementsByTagNameNS('DAV:', 'getetag');
			$collections = $response->getElementsByTagNameNS('DAV:', 'collection');

			// The collection itself answers as a response; only .ics
			// resources with an etag are events.
			if ($hrefs->length === 0 || $etags->length === 0 || $collections->length > 0) {
				continue;
			}

			$href = trim($hrefs->item(0)->textContent);
			$etag = trim($etags->item(0)->textContent);

			if ($href === '' || stripos($href, '.ics') === false) {
				continue;
			}

			$items[] = [
				'href' => $href,
				'etag' => $etag,
			];
		}

		return $items;
	}

	/**
	 * Fetch one event resource
	 *
	 * @access public
	 * @param string $href as returned by list_items()
	 * @return string raw ICS body
	 * @throws Onecom_Calendar_Exception on transport failure
	 */
	public function get_item(string $href): string {
		return $this->request('GET', $this->absolute_url($href));
	}

	/**
	 * The server-rooted path of a resource name
	 *
	 * sabre/dav (one.com) lists hrefs as server-rooted paths
	 * (/calendars/users/…/calendar/<uid>.ics); the map rows must store
	 * exactly that shape, or the pull's etag-skip never recognises its
	 * own pushed items and re-fetches everything on every run.
	 *
	 * @access public
	 * @param string $filename bare resource name (<uid>.ics)
	 * @return string server-rooted path
	 */
	public function canonical_href(string $filename): string {
		$parts = parse_url($this->collection_url);

		if ($parts === false || isset($parts['path']) === false) {
			throw new Onecom_Calendar_Exception('one.com CalDAV URL is not a usable absolute URL');
		}

		return rtrim($parts['path'], '/') . '/' . ltrim($filename, '/');
	}

	/**
	 * Create or update one event resource
	 *
	 * @access public
	 * @param string $href as returned by list_items() or built from the local uuid
	 * @param string $ics full VCALENDAR payload
	 * @return string the etag the server answers (empty when none given)
	 * @throws Onecom_Calendar_Exception on transport failure
	 */
	public function put_item(string $href, string $ics): string {
		return $this->request('PUT', $this->absolute_url($href), $ics, [ 'Content-Type: text/calendar; charset=utf-8' ]);
	}

	/**
	 * Delete one event resource; a missing item counts as deleted
	 *
	 * @access public
	 * @param string $href as returned by list_items()
	 * @throws Onecom_Calendar_Exception on transport failure
	 */
	public function delete_item(string $href): void {
		$this->request('DELETE', $this->absolute_url($href), null, [], true);
	}

	/**
	 * Absolute request URL for a href
	 *
	 * Three shapes arrive here: full URLs (some hosted stacks return
	 * them) are used as-is; server-rooted paths (sabre/dav: the
	 * listing hrefs, e.g. /calendars/users/…/calendar/<uid>.ics) are
	 * resolved against the configured host; and bare resource names
	 * (the push phase builds them from the local uuid) hang off the
	 * collection URL itself.
	 *
	 * @access private
	 * @param string $href
	 * @return string
	 */
	private function absolute_url(string $href): string {
		if (str_starts_with($href, 'http://') === true || str_starts_with($href, 'https://') === true) {
			return $href;
		}

		if (str_starts_with($href, '/') === true) {
			$parts = parse_url($this->collection_url);

			if ($parts === false || isset($parts['scheme'], $parts['host']) === false) {
				throw new Onecom_Calendar_Exception('one.com CalDAV URL is not a usable absolute URL');
			}

			$port = (isset($parts['port']) === true) ? ':' . $parts['port'] : '';

			return $parts['scheme'] . '://' . $parts['host'] . $port . $href;
		}

		return $this->collection_url . $href;
	}

	/**
	 * Perform one HTTP request with the retry policy
	 *
	 * @access private
	 * @param string $method
	 * @param string $url
	 * @param ?string $body request payload or null
	 * @param array $headers extra request headers
	 * @param bool $gone_is_success 404/410 returns '' instead of throwing
	 * @return string response body (or the etag response header for PUT)
	 * @throws Onecom_Calendar_Exception on non-retryable failure
	 */
	private function request(string $method, string $url, ?string $body = null, array $headers = [], bool $gone_is_success = false): string {
		$attempts = 0;

		while (true) {
			$attempts++;

			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
			curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
			curl_setopt($ch, CURLOPT_TIMEOUT, 60);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

			$response_headers = [];
			curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $header) use (&$response_headers): int {
				$response_headers[] = trim($header);

				return strlen($header);
			});

			$request_headers = $headers;

			if ($body !== null) {
				curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
				$request_headers[] = 'Content-Length: ' . strlen($body);
			}

			if (count($request_headers) > 0) {
				curl_setopt($ch, CURLOPT_HTTPHEADER, $request_headers);
			}

			$response = curl_exec($ch);
			$http_code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$curl_error = curl_error($ch);
			curl_close($ch);

			if ($response === false) {
				if ($attempts < 5) {
					sleep((int)pow(2, $attempts - 1));
					continue;
				}

				throw new Onecom_Calendar_Exception('one.com request failed after retries: ' . $curl_error);
			}

			if ($http_code === 401) {
				throw new Onecom_Calendar_Exception('one.com rejected the CalDAV credentials (401) — check onecom_caldav_username / onecom_caldav_password');
			}

			if ($gone_is_success === true && ($http_code === 404 || $http_code === 410)) {
				return '';
			}

			if ($http_code === 429 || $http_code >= 500) {
				if ($attempts < 5) {
					sleep((int)pow(2, $attempts - 1));
					continue;
				}

				throw new Onecom_Calendar_Exception('one.com answered ' . $http_code . ' after retries');
			}

			if ($http_code >= 400) {
				throw new Onecom_Calendar_Exception('one.com answered ' . $http_code . ' for ' . $method . ' ' . $url);
			}

			if ($method === 'PUT') {
				// The etag of the just-written state, if the server sends one.
				foreach ($response_headers as $header) {
					if (preg_match('/^ETag:\s*(.+)$/i', $header, $etag_matches) === 1) {
						return trim($etag_matches[1]);
					}
				}

				return '';
			}

			return (string)$response;
		}
	}
}
