<?php

declare(strict_types=1);

/**
 * Admin Calendar Settings
 *
 * The calendar's settings, split from the event screen (/admin/calendar):
 * the members-area access link, the shared password behind it and the
 * client subscription URLs (read-only CalDAV, editable CalDAV and the
 * one-shot ICS). The events themselves stay on /admin/calendar (spec/03).
 *
 * @author Roan Buysse <roan@buysse.io>
 */

namespace App\Front\Module\Admin\Calendar;

class Settings extends \App\Front\Module\Admin\Base {
	/**
	 * Display and process the calendar settings
	 *
	 * @access public
	 */
	public function display(): void {
		$this->template = 'admin/calendar_settings.twig';

		$template = \Skeleton\Application\Web\Template::get();

		$template->assign('server_scheme', $_SERVER['REQUEST_SCHEME'] ?? 'https');
		$template->assign('server_host', $_SERVER['HTTP_HOST'] ?? '');

		// General members-area link (files + calendar): the shared password
		// in the query unlocks the whole area, no typing required. Same plain
		// mirror as the admin file list share links (spec/07).
		$members_access_token = (string)\Setting::get_by_name('download_password');
		$template->assign('members_url', $members_access_token === '' ? '' : ($_SERVER['REQUEST_SCHEME'] ?? 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/members?access=' . rawurlencode($members_access_token));

		// The editing credentials some calendar clients require next to the
		// URL: HTTP Basic user/password, matching the CalDAV backend
		// (app/front/module/Caldav.php); defaults match the secret token in
		// the edit URL.
		$config = \Skeleton\Core\Config::get();
		$template->assign('caldav_user', $config->calendar_caldav_user ?? 'redan');
		$template->assign('caldav_password', $config->calendar_caldav_password ?? 'fD5D6A4Z');

		// Shared members password: same handling as the settings screen had.
		// A new value stores the bcrypt hash for the members gate plus the
		// plaintext mirror the share links embed (the hash cannot be read
		// back into a link).
		if (isset($_POST['download_password']) && $_POST['download_password'] !== '') {
			$download_password = (string)$_POST['download_password'];
			\Setting::set_value('download_password_hash', password_hash($download_password, PASSWORD_DEFAULT));
			\Setting::set_value('download_password', $download_password);

			$this->redirect_with_message('/admin/calendar/settings', 'saved');
		}
	}
}
