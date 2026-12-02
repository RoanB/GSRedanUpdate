<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Sync
 *
 * The single state row of the one.com sync engine (spec/09): the last
 * run stamp and the last failure message. Run exclusion itself is the
 * MySQL named lock (Onecom_Calendar_Sync_Engine::LOCK_NAME), which a
 * killed cron run drops with its connection — no lock columns here.
 * Created lazily on the first sync run; there is never more than
 * row id 1.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

use \Skeleton\Database\Database;

class Onecom_Calendar_Sync {
	use \Skeleton\Object\Model;
	use \Skeleton\Object\Uuid;
	use \Skeleton\Object\Get;
	use \Skeleton\Object\Save;
	use \Skeleton\Object\Delete;

	/**
	 * The one state row, created on first use
	 *
	 * @access public
	 * @return self
	 */
	public static function get_state(): self {
		$id = Database::get()->get_one(
			'SELECT id FROM onecom_calendar_sync WHERE archived IS NULL ORDER BY id ASC LIMIT 1'
		);

		if ($id !== null) {
			return self::get_by_id((int)$id);
		}

		$state = new self();
		$state->last_run_at = null;
		$state->last_error = null;
		$state->save();

		return $state;
	}
}
