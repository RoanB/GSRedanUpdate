<?php

declare(strict_types=1);

/**
 * Caldav\Sync
 *
 * The token-protected trigger of the one.com calendar sync (spec/09).
 * One route, one action: GET /caldav-sync?token=<secret> runs one
 * sync cycle and answers the counters as JSON. The token lives in the
 * gitignored onecom_sync_cron_token config and is the only credential
 * an external scheduler (hosting-panel cron, cron-job.org, uptime
 * pinger) needs — the same contract as the spec/08 /gcal/sync design.
 *
 * Class placement: a submodule of the CalDAV namespace on purpose —
 * the module autoloader capitalizes only the first letter of a class
 * name (Onecom_Sync would need a file literally named
 * Onecom_sync.php), and the project's own convention for multi-word
 * modules is the subdirectory form (Members\Calendar).
 *
 * @author Roan Buysse <roan@buysse.io>
 */

namespace App\Front\Module\Caldav;

use \Skeleton\Core\Config;
use \Skeleton\Core\Http\Status;

class Sync extends \Skeleton\Application\Web\Module {
	/**
	 * No template: JSON responses
	 *
	 * @var ?string $template
	 */
	protected ?string $template = null;

	/**
	 * Serve the sync trigger
	 *
	 * @access public
	 */
	public function display(): void {
		$this->template = null;

		header('Content-Type: application/json; charset=utf-8');

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
			Status::code_405('onecom-sync', false);
			echo json_encode([ 'error' => 'GET only' ]);
			exit;
		}

		$config = Config::get();
		$expected_token = trim((string)($config->onecom_sync_cron_token ?? ''));

		if ($expected_token === '' || (string)($_GET['token'] ?? '') !== $expected_token) {
			Status::code_403('onecom-sync', false);
			echo json_encode([ 'error' => 'invalid token' ]);
			exit;
		}

		try {
			$engine = new \Onecom_Calendar_Sync_Engine();
			$counters = $engine->run();
		} catch (\Onecom_Calendar_Exception $e) {
			Status::code_503('onecom-sync', false);
			echo json_encode([ 'error' => $e->getMessage() ]);
			exit;
		}

		echo json_encode($counters);
		exit;
	}
}
