<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Translator
 *
 * Field mapping between the local Calendar_Event storage shape and the
 * remote ICS payloads (spec/09, the CalDAV mirror of the spec/08
 * section 4.4 rules):
 *
 * - local stores UTC datetimes; timed events use Z-suffixed ICS
 *   values, all-day events date-only values;
 * - all-day DTEND on the wire is EXCLUSIVE (RFC 5545): the local
 *   inclusive ends_at goes out as ends_at + 1 day and comes back as
 *   DTEND - 1 day, round-trip stable. (The public ICS feed in
 *   spec/07 writes the inclusive date as-is — the feed is a display
 *   artefact, the sync is a state mirror, hence the difference.)
 * - a remote single-day all-day event carries no DTEND: local ends_at
 *   stays NULL;
 * - UID = the local row uuid outbound; inbound UIDs fold onto row
 *   uuids through Calendar_Ics::uid_to_uuid();
 * - LAST-MODIFIED is emitted outbound (some clients display it) but
 *   never trusted for conflict resolution — the engine compares etags.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Onecom_Calendar_Translator {
	/**
	 * Full VCALENDAR payload for one local event
	 *
	 * Timed events go out as `DTSTART;TZID=Europe/Brussels` with a
	 * VTIMEZONE block, NOT as bare Z-suffixed UTC: one.com's Webmail
	 * renders Z times one hour late (verified 2026-12-02: our
	 * `18:30Z` event displayed as 20:30 while the identical mirror
	 * items with explicit TZIDs displayed correctly), and an explicit
	 * zone is the more interoperable ICS form anyway. The storage is
	 * still UTC; only the wire shape changes. All-day events keep
	 * their date-only values (timezone-less by definition).
	 *
	 * @access public
	 * @param \Calendar_Event $event
	 * @return string ICS text
	 */
	public static function local_to_ics(\Calendar_Event $event): string {
		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//GS Redan//Members calendar 1.0//EN',
			'CALSCALE:GREGORIAN',
			self::vtimezone(),
			'BEGIN:VEVENT',
			'UID:' . $event->uuid,
		];

		if ((int)$event->all_day === 1) {
			$lines[] = 'DTSTART;VALUE=DATE:' . (new \DateTime((string)$event->starts_at))->format('Ymd');

			if ((string)$event->ends_at !== '' && $event->ends_at !== null) {
				// Inclusive local end → exclusive wire end (+1 day).
				$end = new \DateTime((string)$event->ends_at);
				$end->modify('+1 day');
				$lines[] = 'DTEND;VALUE=DATE:' . $end->format('Ymd');
			}
		} else {
			$lines[] = 'DTSTART;TZID=Europe/Brussels:' . self::brussels_local((string)$event->starts_at);

			if ((string)$event->ends_at !== '' && $event->ends_at !== null) {
				$lines[] = 'DTEND;TZID=Europe/Brussels:' . self::brussels_local((string)$event->ends_at);
			}
		}

		$lines[] = 'SUMMARY:' . self::escape_text((string)$event->title);

		if ((string)$event->location !== '' && $event->location !== null) {
			$lines[] = 'LOCATION:' . self::escape_text((string)$event->location);
		}

		if ((string)$event->description !== '' && $event->description !== null) {
			$lines[] = 'DESCRIPTION:' . self::escape_text((string)$event->description);
		}

		$stamp = new \DateTime('now', new \DateTimeZone('UTC'));
		$lines[] = 'DTSTAMP:' . $stamp->format('Ymd\THis\Z');

		if ((string)($event->updated ?? '') !== '') {
			$modified = new \DateTime((string)$event->updated, new \DateTimeZone('UTC'));
			$lines[] = 'LAST-MODIFIED:' . $modified->format('Ymd\THis\Z');
		}

		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		return implode("\r\n", $lines) . "\r\n";
	}

	/**
	 * Map one parsed remote VEVENT onto local field values
	 *
	 * @access public
	 * @param array $parsed one block from Calendar_Ics::parse_events()
	 * @return ?array {title, description, location, starts_at, ends_at, all_day} — null when the block has no usable start
	 */
	public static function remote_to_fields(array $parsed): ?array {
		if (isset($parsed['dtstart']) !== true) {
			return null;
		}

		$all_day = (int)($parsed['dtstart_all_day'] ?? 0);

		$fields = [
			'title' => ($parsed['summary'] ?? '') !== '' ? (string)$parsed['summary'] : 'Event',
			'description' => (string)($parsed['description'] ?? ''),
			'location' => (string)($parsed['location'] ?? ''),
			'starts_at' => \Calendar_Ics::date_to_storage([
				'value' => $parsed['dtstart'],
				'all_day' => $all_day,
			]),
			'ends_at' => null,
			'all_day' => $all_day,
		];

		if (isset($parsed['dtend']) === true) {
			if ($all_day === 1) {
				// Exclusive wire end → inclusive local end (-1 day).
				if (preg_match('/^[0-9]{8}$/', (string)$parsed['dtend']) === 1) {
					$end = \DateTime::createFromFormat('Ymd', (string)$parsed['dtend']);

					if ($end !== false) {
						$end_day = $end->format('Ymd');

						// DTEND == DTSTART means a zero-day span on the wire:
						// treat it as a single-day event (local ends_at NULL).
						if ($end_day !== (string)$parsed['dtstart']) {
							$end->modify('-1 day');
							$fields['ends_at'] = $end->format('Y-m-d') . ' 00:00:00';
						}
					}
				}
			} else {
				$fields['ends_at'] = \Calendar_Ics::date_to_storage([
					'value' => $parsed['dtend'],
					'all_day' => 0,
				]);
			}
		}

		return $fields;
	}

	/**
	 * Content digest of the mapped field values
	 *
	 * The push phase compares this against last_pushed_hash to detect
	 * local drift; the pull phase stores it after applying remote
	 * changes so its own writes echo back as no-ops.
	 *
	 * @access public
	 * @param array $fields as produced by remote_to_fields()
	 * @return string
	 */
	public static function fields_hash(array $fields): string {
		return md5(implode('|', [
			(string)($fields['title'] ?? ''),
			(string)($fields['description'] ?? ''),
			(string)($fields['location'] ?? ''),
			(string)($fields['starts_at'] ?? ''),
			(string)($fields['ends_at'] ?? ''),
			(string)($fields['all_day'] ?? ''),
		]));
	}

	/**
	 * Format a stored UTC datetime as Brussels local ICS time
	 *
	 * @access private
	 * @param string $datetime UTC datetime string (stored in UTC)
	 * @return string
	 */
	private static function brussels_local(string $datetime): string {
		$date = new \DateTime($datetime, new \DateTimeZone('UTC'));
		$date->setTimezone(new \DateTimeZone(\Calendar_Event::DISPLAY_TIMEZONE));

		return $date->format('Ymd\THis');
	}

	/**
	 * The VTIMEZONE block for the club's display timezone
	 *
	 * Same shape one.com's own server emits for Europe/Brussels.
	 *
	 * @access private
	 * @return string
	 */
	private static function vtimezone(): string {
		return implode("\r\n", [
			'BEGIN:VTIMEZONE',
			'TZID:Europe/Brussels',
			'BEGIN:DAYLIGHT',
			'TZOFFSETFROM:+0100',
			'TZOFFSETTO:+0200',
			'TZNAME:CEST',
			'DTSTART:19700329T020000',
			'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
			'END:DAYLIGHT',
			'BEGIN:STANDARD',
			'TZOFFSETFROM:+0200',
			'TZOFFSETTO:+0100',
			'TZNAME:CET',
			'DTSTART:19701025T030000',
			'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
			'END:STANDARD',
			'END:VTIMEZONE',
		]);
	}

	/**
	 * Escape an ICS text value (comma, semicolon, backslash, newlines)
	 *
	 * @access private
	 * @param string $value
	 * @return string
	 */
	private static function escape_text(string $value): string {
		$value = str_replace('\\', '\\\\', $value);
		$value = str_replace([ "\r\n", "\n", "\r" ], "\\n", $value);
		$value = str_replace([ ';', ',' ], [ '\;', '\,' ], $value);

		return $value;
	}
}
