<?php

declare(strict_types=1);

/**
 * Database migration class
 *
 * Schema for the one.com calendar two-way sync (spec/09).
 *
 * `onecom_event_map` is one row per synced event pair. The FK to
 * calendar_event is ON DELETE SET NULL on purpose: the push phase
 * reads a NULL calendar_event_id as "the local row is gone, delete the
 * remote item" — the map row must outlive the event to carry that
 * signal (the spec/08 engine skipped the FK for exactly this reason;
 * SET NULL keeps the referential integrity the project standard
 * demands without hiding the deletion).
 *
 * `onecom_calendar_sync` is the single state row (last run, last
 * error). Run exclusion is a MySQL named lock, not columns.
 *
 * `calendar_event.sync_source` marks rows created by inbound syncs
 * ('onecom'), left NULL for local/CalDAV writes (spec/08 REQ-015
 * parity).
 *
 * @author Roan Buysse <roan@buysse.io>
 */

use \Skeleton\Database\Database;

class Migration_20261202_150000_Onecom_Calendar_Sync extends \Skeleton\Database\Migration {

	/**
	 * Migrate up
	 *
	 * @access public
	 */
	public function up(): void {
		$db = Database::get();

		$db->query("
			CREATE TABLE `onecom_event_map` (
				`id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
				`uuid` varchar(36) NULL,
				`calendar_event_id` int NULL,
				`remote_uid` varchar(255) NOT NULL,
				`remote_href` varchar(255) NOT NULL,
				`remote_etag` varchar(255) NULL,
				`last_pushed_hash` varchar(64) NULL,
				`created` datetime NOT NULL,
				`updated` datetime NULL,
				`archived` datetime NULL,
				KEY `remote_uid` (`remote_uid`),
				FOREIGN KEY (`calendar_event_id`) REFERENCES `calendar_event` (`id`) ON DELETE SET NULL
			);
		");

		$db->query('ALTER TABLE `calendar_event` ADD `sync_source` varchar(32) NULL;');

		$db->query("
			CREATE TABLE `onecom_calendar_sync` (
				`id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
				`uuid` varchar(36) NULL,
				`last_run_at` datetime NULL,
				`last_error` text NULL,
				`created` datetime NOT NULL,
				`updated` datetime NULL,
				`archived` datetime NULL
			);
		");
	}

	/**
	 * Migrate down
	 *
	 * Drops the sync schema. Local events stay as they are — including
	 * the sync_source marker, which is inert without the engine.
	 *
	 * @access public
	 */
	public function down(): void {
		$db = Database::get();

		$db->query('DROP TABLE IF EXISTS `onecom_event_map`;');
		$db->query('DROP TABLE IF EXISTS `onecom_calendar_sync`;');
		$db->query('ALTER TABLE `calendar_event` DROP `sync_source`;');
	}
}
