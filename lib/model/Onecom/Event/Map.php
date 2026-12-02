<?php

declare(strict_types=1);

/**
 * Onecom_Event_Map
 *
 * One row per synced event pair: the local Calendar_Event and the
 * remote .ics resource on the club's one.com calendar (spec/09). The
 * row is the sync bookkeeping — etag of the last seen remote state,
 * hash of the last pushed local state — and doubles as the deletion
 * ledger: a local delete sets calendar_event_id NULL (FK ON DELETE
 * SET NULL), which the push phase reads as "delete the remote item".
 *
 * @author Roan Buysse <roan@buysse.io>
 */

use \Skeleton\Database\Database;

class Onecom_Event_Map {
	use \Skeleton\Object\Model;
	use \Skeleton\Object\Uuid;
	use \Skeleton\Object\Get;
	use \Skeleton\Object\Save;
	use \Skeleton\Object\Delete;

	/**
	 * Map row by remote UID
	 *
	 * The remote UID is stable across one.com href reshuffles, so
	 * inbound matching goes through it.
	 *
	 * @access public
	 * @param string $remote_uid
	 * @return ?self
	 */
	public static function get_by_remote_uid(string $remote_uid): ?self {
		$id = Database::get()->get_one(
			'SELECT id FROM onecom_event_map WHERE archived IS NULL AND remote_uid = ?',
			[ $remote_uid ]
		);

		if ($id === null) {
			return null;
		}

		return self::get_by_id((int)$id);
	}

	/**
	 * Map row of a local event
	 *
	 * @access public
	 * @param int $calendar_event_id
	 * @return ?self
	 */
	public static function get_by_calendar_event_id(int $calendar_event_id): ?self {
		$id = Database::get()->get_one(
			'SELECT id FROM onecom_event_map WHERE archived IS NULL AND calendar_event_id = ?',
			[ $calendar_event_id ]
		);

		if ($id === null) {
			return null;
		}

		return self::get_by_id((int)$id);
	}

	/**
	 * Every map row (the push phase walks them all)
	 *
	 * @access public
	 * @return array self
	 */
	public static function get_all(): array {
		$ids = Database::get()->get_column(
			'SELECT id FROM onecom_event_map WHERE archived IS NULL'
		);

		return self::get_by_ids($ids);
	}
}
