<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Sync_Engine
 *
 * Two-way sync between the club calendar database (master, spec/09)
 * and the club's one.com Webmail calendar over CalDAV. Per run, under
 * a lock: PULL remote changes (etag sweep, apply changed/new/deleted
 * items), then PUSH local changes (drifted/hidden/deleted events).
 *
 * The algorithm mirrors spec/08's run contract:
 * - lock: one runner at a time, a 10-minute steal window recovers
 *   locks from killed cron runs;
 * - pull: an etag that differs from the map row's remote_etag (or a
 *   uid without a map row) is fetched and applied; an item that
 *   vanished from the listing deletes the local row;
 * - push: hash drift against last_pushed_hash (or a missing map row
 *   for a visible event) writes the event; a map row whose local event
 *   is gone (FK SET NULL) or hidden deletes the remote item;
 * - echo suppression: applying remote changes stamps
 *   last_pushed_hash, so the pull's own writes never push back;
 * - conflicts (both sides changed since the last run): remote wins
 *   and is counted — the club calendar's remote side is the board's
 *   daily driver, a local edit made in the same window loses.
 *
 * v1 limitations (inherited from spec/08): recurring events are not
 * modelled — a remote RRULE block is skipped and logged per item;
 * interrupted-push duplicate window accepted.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

use \Skeleton\Database\Database;

class Onecom_Calendar_Sync_Engine {
	/**
	 * Named database lock: one runner at a time
	 *
	 * @var string LOCK_NAME
	 */
	const LOCK_NAME = 'onecom_calendar_sync';

	/**
	 * Run one sync cycle (pull, then push) and return the counters
	 *
	 * @access public
	 * @return array {status, pulled, created, updated, deleted_remote, deleted_local, pushed, conflicts, failures}
	 * @throws Onecom_Calendar_Exception on configuration or transport failure
	 */
	public function run(): array {
		// Configuration gate first: an unconfigured sync answers a clean
		// "not configured" error even before the schema exists.
		$client = new \Onecom_Calendar_Client();

		$state = \Onecom_Calendar_Sync::get_state();

		// MySQL named lock: atomic, and a killed cron run drops it with
		// the connection — no stale-lock steal window needed.
		try {
			Database::get()->get_lock(self::LOCK_NAME, 0);
		} catch (\Skeleton\Database\Exception\Query $e) {
			return [ 'status' => 'skipped', 'pulled' => 0, 'created' => 0, 'updated' => 0, 'deleted_remote' => 0, 'deleted_local' => 0, 'pushed' => 0, 'conflicts' => 0, 'failures' => 0 ];
		}

		$last_run_at = (string)($state->last_run_at ?? '');

		try {
			$counters = [
				'status' => 'ok',
				'pulled' => 0,
				'created' => 0,
				'updated' => 0,
				'deleted_remote' => 0,
				'deleted_local' => 0,
				'pushed' => 0,
				'conflicts' => 0,
				'failures' => 0,
			];

			$this->pull($client, $counters);
			$this->push($client, $counters, $last_run_at);

			$state->last_run_at = date('Y-m-d H:i:s');
			$state->last_error = null;
			$state->save();

			$this->log($counters);

			return $counters;
		} catch (\Onecom_Calendar_Exception $e) {
			$state->last_run_at = date('Y-m-d H:i:s');
			$state->last_error = $e->getMessage();
			$state->save();

			$this->log_error($e->getMessage());

			throw $e;
		} finally {
			Database::get()->release_lock(self::LOCK_NAME);
		}
	}

	/**
	 * PULL: apply remote changes into the local database
	 *
	 * @access private
	 * @param \Onecom_Calendar_Client $client
	 * @param array &$counters
	 */
	private function pull(\Onecom_Calendar_Client $client, array &$counters): void {
		$items = $client->list_items();

		$seen_uids = [];

		// Index the map rows ONCE: the per-item cheap-skip compares
		// against this map instead of re-hydrating every row for every
		// listing item (the O(n²) shape that made a run cost ~46k
		// queries and ~50 s).
		$pinned = [];
		$maps_by_uid = [];

		foreach (\Onecom_Event_Map::get_all() as $map_row) {
			$pinned[(string)$map_row->remote_etag . '|' . (string)$map_row->remote_href] = $map_row;
			$maps_by_uid[(string)$map_row->remote_uid] = $map_row;
		}

		foreach ($items as $item) {
			// Which uid an item carries is only knowable from its
			// payload; fetch when the etag moved or nothing maps yet.
			$etag = (string)$item['etag'];
			$href = (string)$item['href'];

			// Cheap skip: when a map row pins this exact etag AND href,
			// nothing moved.
			$map_by_href = $pinned[$etag . '|' . $href] ?? null;

			if ($map_by_href !== null) {
				// The uid is already pinned on the map row.
				$seen_uids[] = (string)$map_by_href->remote_uid;
				continue;
			}

			$body = $client->get_item($href);
			$events = \Calendar_Ics::parse_events($body);

			foreach ($events as $parsed) {
				$uid = (string)$parsed['uid'];
				$seen_uids[] = $uid;

				// v1: recurring events are not modelled locally (spec/08
				// scope): skip and log per item.
				if (isset($parsed['rrule']) === true) {
					$counters['failures']++;
					$this->log_line('skip recurring_not_supported_v1 uid=' . $uid);
					continue;
				}

				$map = $maps_by_uid[$uid] ?? null;

				if ($map === null) {
					$uuid = \Calendar_Ics::uid_to_uuid($uid);

					// Self-heal: the uid may be a locally created event
					// whose map row was lost — re-pin it instead of
					// importing a duplicate.
					try {
						$existing = \Calendar_Event::get_by_uuid($uuid);
					} catch (\Exception $e) {
						$existing = null;
					}

					if ($existing !== null) {
						$map = new \Onecom_Event_Map();
						$map->calendar_event_id = (int)$existing->id;
						$map->remote_uid = $uid;
						$map->remote_href = $href;
						$map->remote_etag = $etag;
						$map->save();
						continue;
					}

					$fields = \Onecom_Calendar_Translator::remote_to_fields($parsed);

					if ($fields === null) {
						$counters['failures']++;
						$this->log_line('skip unusable payload uid=' . $uid);
						continue;
					}

					$event = new \Calendar_Event();
					$event->uuid = $uuid;
					$event->title = (string)$fields['title'];
					$event->description = (string)$fields['description'];
					$event->location = (string)$fields['location'];
					$event->starts_at = (string)$fields['starts_at'];
					$event->ends_at = $fields['ends_at'];
					$event->all_day = (int)$fields['all_day'];
					$event->visible = 1;
					$event->sync_source = 'onecom';
					$event->save();

					$map = new \Onecom_Event_Map();
					$map->calendar_event_id = (int)$event->id;
					$map->remote_uid = $uid;
					$map->remote_href = $href;
					$map->remote_etag = $etag;
					$map->last_pushed_hash = \Onecom_Calendar_Translator::fields_hash($fields);
					$map->save();

					$counters['created']++;
					$counters['pulled']++;
					continue;
				}

				// Known pair: an unchanged etag means no fetch happened
				// at all; here the body was fetched, so the remote state
				// moved — apply it.
				$event = null;
				try {
					if ($map->calendar_event_id !== null) {
						$event = \Calendar_Event::get_by_id((int)$map->calendar_event_id);
					}
				} catch (\Exception $e) {
					$event = null;
				}

				if ($event === null) {
					// The local row was deleted between runs and the
					// remote edit arrived meanwhile: the deletion push
					// will settle this href; do not resurrect the event.
					$counters['failures']++;
					$this->log_line('skip remote edit of locally deleted uid=' . $uid);
					continue;
				}

				$fields = \Onecom_Calendar_Translator::remote_to_fields($parsed);

				if ($fields === null) {
					$counters['failures']++;
					$this->log_line('skip unusable payload uid=' . $uid);
					continue;
				}

				// Conflict: the local row also drifted since the last
				// run (its pushed hash no longer matches its own state).
				// Remote wins (spec/09): the board's daily driver.
				$local_hash = \Onecom_Calendar_Translator::fields_hash([
					'title' => (string)$event->title,
					'description' => (string)$event->description,
					'location' => (string)$event->location,
					'starts_at' => (string)$event->starts_at,
					'ends_at' => $event->ends_at === null ? '' : (string)$event->ends_at,
					'all_day' => (int)$event->all_day,
				]);

				if ($local_hash !== (string)($map->last_pushed_hash ?? '')) {
					$counters['conflicts']++;
					$this->log_line('conflict remote-wins uid=' . $uid);
				}

				$event->title = (string)$fields['title'];
				$event->description = (string)$fields['description'];
				$event->location = (string)$fields['location'];
				$event->starts_at = (string)$fields['starts_at'];
				$event->ends_at = $fields['ends_at'];
				$event->all_day = (int)$fields['all_day'];
				$event->sync_source = 'onecom';
				$event->save();

				$map->remote_href = $href;
				$map->remote_etag = $etag;
				$map->last_pushed_hash = \Onecom_Calendar_Translator::fields_hash($fields);
				$map->save();

				$counters['updated']++;
				$counters['pulled']++;
			}
		}

		// Deletions: a mapped uid that vanished from the listing was
		// deleted on the remote side.
		foreach (\Onecom_Event_Map::get_all() as $map_row) {
			if ($map_row->calendar_event_id === null) {
				continue;
			}

			if (in_array((string)$map_row->remote_uid, $seen_uids, true) === true) {
				continue;
			}

			try {
				$event = \Calendar_Event::get_by_id((int)$map_row->calendar_event_id);
			} catch (\Exception $e) {
				continue;
			}

			$event->delete();
			$map_row->delete();

			$counters['deleted_local']++;
			$this->log_line('pull deleted local uid=' . $map_row->remote_uid);
		}
	}

	/**
	 * PUSH: write local changes to the remote calendar
	 *
	 * @access private
	 * @param \Onecom_Calendar_Client $client
	 * @param array &$counters
	 * @param string $last_run_at stamp of the previous run (conflict info)
	 */
	private function push(\Onecom_Calendar_Client $client, array &$counters, string $last_run_at): void {
		// 1. Map rows whose local event is gone (FK SET NULL) or hidden:
		//    delete the remote item and drop the row.
		foreach (\Onecom_Event_Map::get_all() as $map_row) {
			if ($map_row->calendar_event_id === null) {
				$client->delete_item((string)$map_row->remote_href);
				$map_row->delete();
				$counters['deleted_remote']++;
				$this->log_line('push deleted remote uid=' . $map_row->remote_uid);
				continue;
			}

			try {
				$event = \Calendar_Event::get_by_id((int)$map_row->calendar_event_id);
			} catch (\Exception $e) {
				continue;
			}

			if ((int)$event->visible === 1) {
				continue;
			}

			// Hidden = not published anywhere, so it must not live on the
			// remote calendar either (spec/08 semantics).
			$client->delete_item((string)$map_row->remote_href);
			$map_row->delete();
			$counters['deleted_remote']++;
			$this->log_line('push deleted remote (hidden) uid=' . $map_row->remote_uid);
		}

		// 2. Every visible event without a map row is pushed as new;
		//    a map row with hash drift is pushed as an update.
		foreach (\Calendar_Event::get_all_ordered() as $event) {
			if ((int)$event->visible !== 1) {
				continue;
			}

			$map = \Onecom_Event_Map::get_by_calendar_event_id((int)$event->id);

			$local_hash = \Onecom_Calendar_Translator::fields_hash([
				'title' => (string)$event->title,
				'description' => (string)$event->description,
				'location' => (string)$event->location,
				'starts_at' => (string)$event->starts_at,
				'ends_at' => $event->ends_at === null ? '' : (string)$event->ends_at,
				'all_day' => (int)$event->all_day,
			]);

			if ($map !== null && (string)($map->last_pushed_hash ?? '') === $local_hash) {
				continue;
			}

			// New items are pushed under their canonical (server-rooted)
			// href so the map row matches the shape the listing returns;
			// existing pairs keep the href the server listed them under.
			$href = ($map !== null) ? (string)$map->remote_href : $client->canonical_href($event->uuid . '.ics');
			$etag = $client->put_item($href, \Onecom_Calendar_Translator::local_to_ics($event));

			if ($map === null) {
				$map = new \Onecom_Event_Map();
				$map->calendar_event_id = (int)$event->id;
				$map->remote_uid = (string)$event->uuid;
				$map->remote_href = $href;
			}

			$map->remote_etag = ($etag !== '') ? $etag : $map->remote_etag;
			$map->last_pushed_hash = $local_hash;
			$map->save();

			$counters['pushed']++;
			$this->log_line('pushed uid=' . $event->uuid);
		}
	}

	/**
	 * Append one run summary to the sync log
	 *
	 * @access private
	 * @param array $counters
	 */
	private function log(array $counters): void {
		$this->log_line('run ' . json_encode($counters));
	}

	/**
	 * Log an error line
	 *
	 * @access private
	 * @param string $message
	 */
	private function log_error(string $message): void {
		$this->log_line('error ' . $message);
	}

	/**
	 * Append one line to tmp/log/onecom-sync.log
	 *
	 * @access private
	 * @param string $line
	 */
	private function log_line(string $line): void {
		// lib/component/Onecom/Calendar/Sync → five levels up is the
		// project root that owns tmp/log.
		$directory = dirname(__DIR__, 5) . '/tmp/log';

		if (is_dir($directory) === false) {
			return;
		}

		file_put_contents($directory . '/onecom-sync.log', '[' . date('c') . '] ' . $line . "\n", FILE_APPEND);
	}
}
