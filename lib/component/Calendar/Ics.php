<?php

declare(strict_types=1);

/**
 * Calendar_Ics
 *
 * Shared ICS/VEVENT parsing helpers (RFC 5545 subset the club calendar
 * needs): splitting a payload into VEVENT blocks, reading its scalar
 * fields, folding UIDs onto row uuids and migrating ICS dates into the
 * UTC storage shape. Extracted from the CalDAV module (spec/07) so the
 * one.com sync engine (spec/09) reads remote payloads with the exact
 * same semantics Thunderbird PUTs already pass through.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Calendar_Ics {
	/**
	 * Parse a VCALENDAR payload into one array per VEVENT
	 *
	 * A PUT/report payload can carry ONE event (per-resource put) or a
	 * client's whole local cache (one VEVENT per item). Every block maps
	 * onto the fields the local model stores; RRULE presence is flagged
	 * (recurring events are out of scope for every consumer of this
	 * parser, spec/08 + spec/09 v1).
	 *
	 * @access public
	 * @param string $body raw ICS text
	 * @return array of event arrays (uid, summary, description, location, dtstart, dtstart_all_day, dtend, rrule)
	 */
	public static function parse_events(string $body): array {
		// Unfold (RFC 5545: continuation lines start with a space/tab).
		$body = preg_replace('/\r\n[\t ]/', '', $body);

		$blocks = [];
		preg_match_all('/BEGIN:VEVENT(.+?)END:VEVENT/s', $body, $matches);

		foreach ($matches[1] as $block) {
			$data = [];
			$matchers = [
				'uid' => '/UID:(.+?)[\r\n]/i',
				'summary' => '/SUMMARY:(.+?)[\r\n]/i',
				'description' => '/DESCRIPTION:(.+?)[\r\n]/i',
				'location' => '/LOCATION:(.+?)[\r\n]/i',
				'rrule' => '/RRULE[^:\r\n]*:(.+?)[\r\n]/i',
			];

			foreach ($matchers as $key => $pattern) {
				if (preg_match($pattern, $block, $matches) === 1) {
					$data[$key] = trim($matches[1]);
				}
			}

			if (isset($data['summary']) === true) {
				$data['summary'] = str_replace('\,', ',', str_replace('\;', ';', $data['summary']));
				$data['summary'] = str_replace('\n', "\n", $data['summary']);
				$data['summary'] = str_replace('\\\\', '\\', $data['summary']);
			}

			$dtstart = self::parse_datetime($block, 'DTSTART');
			if ($dtstart !== null) {
				$data['dtstart'] = $dtstart['value'];
				$data['dtstart_all_day'] = $dtstart['all_day'];
			}

			$dtend = self::parse_datetime($block, 'DTEND');
			if ($dtend !== null) {
				$data['dtend'] = $dtend['value'];
			}

			if (empty($data['uid']) === true) {
				continue;
			}

			$blocks[] = $data;
		}

		return $blocks;
	}

	/**
	 * Parse a DTSTART/DTEND line into helpers
	 *
	 * Floating values are interpreted in THEIR OWN TZID when one is
	 * present (one.com materializes Google events as
	 * `;TZID=Europe/Brussels:…`, but any zone is possible), falling
	 * back to the club's display timezone — a bare `TZID=…` was
	 * previously read as Brussels regardless of the named zone, which
	 * shifted non-Brussels events by their UTC offset.
	 *
	 * @access public
	 * @param string $body the VEVENT block
	 * @param string $name DTSTART or DTEND
	 * @return ?array {value, all_day}
	 */
	public static function parse_datetime(string $body, string $name): ?array {
		if (preg_match('/' . $name . '(?:;VALUE=DATE|;TZID=(?<tzid>[^:;]*))?:(?<value>[0-9a-zA-Z]+)(?:\.[0-9]+)?[Z]?\r/i', $body, $matches) !== 1) {
			return null;
		}

		$raw = $matches['value'];
		$all_day = (strpos($body, ';VALUE=DATE') !== false);

		if (strlen($raw) === 16) {
			// UTC: 20260917T164500Z style with Z
			try {
				$datetime = \DateTime::createFromFormat('Ymd\THis\Z', $raw, new \DateTimeZone('UTC'));

				return [ 'value' => $datetime->format('Y-m-d H:i:s'), 'all_day' => 0 ];
			} catch (\Exception $e) {
				return null;
			}
		}

		if (strlen($raw) === 15) {
			// Floating local time: interpret it in its own TZID, falling
			// back to the club's display timezone.
			$tzid = trim($matches['tzid'], "\" \t");

			if ($tzid === '') {
				$tzid = \Calendar_Event::DISPLAY_TIMEZONE;
			}

			try {
				$date = \DateTime::createFromFormat('Ymd\THis', $raw, new \DateTimeZone($tzid));
				$date->setTimezone(new \DateTimeZone('UTC'));

				return [ 'value' => $date->format('Y-m-d H:i:s'), 'all_day' => 0 ];
			} catch (\Exception $e) {
				return null;
			}
		}

		if (strlen($raw) === 8) {
			return [ 'value' => $raw, 'all_day' => 1 ];
		}

		return null;
	}

	/**
	 * Migrate a parsed DTSTART/DTEND value into the UTC storage shape
	 *
	 * @access public
	 * @param array $entry {value, all_day}
	 * @return string datetime (or date-only padded with midnight) for storage
	 */
	public static function date_to_storage(array $entry): string {
		$value = (string)$entry['value'];
		$all_day = (int)($entry['all_day'] ?? 0);

		if ($all_day === 1 && preg_match('/^[0-9]{8}$/', $value) === 1) {
			// Date-only: interpreted as Brussels-local midnight.
			$year = (int)substr($value, 0, 4);
			$month = (int)substr($value, 4, 2);
			$day = (int)substr($value, 6, 2);

			return sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day);
		}

		return $value;
	}

	/**
	 * Map an ICS UID onto the resource / row uuid
	 *
	 * The UID doubles as the resource name, so the mapping must be stable:
	 * a client that edits an event re-sends the same UID and must land on
	 * the same row. RFC 5545 UIDs are not necessarily UUIDs (one.com's
	 * connector generates arbitrary local ids, Thunderbird mostly uses
	 * real UUIDs), so a non-UUID UID is folded into a UUID-shaped hash of
	 * itself: same UID → same uuid on every sync, updates upsert on the
	 * same row, no mapping table needed. Real UUIDs pass through
	 * unchanged (the historical behaviour).
	 *
	 * @access public
	 * @param string $uid
	 * @return string
	 */
	public static function uid_to_uuid(string $uid): string {
		if (preg_match('/^[0-9a-fA-F-]{36}$/', $uid) === 1) {
			return strtolower($uid);
		}

		$hash = md5($uid);

		return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-'
			. substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
	}

	/**
	 * Format a stored UTC datetime as an ICS Z-suffixed timestamp
	 *
	 * @access public
	 * @param string $datetime UTC datetime string (stored in UTC)
	 * @return string
	 */
	public static function format_utc(string $datetime): string {
		return (new \DateTime($datetime, new \DateTimeZone('UTC')))->format('Ymd\THis\Z');
	}
}
