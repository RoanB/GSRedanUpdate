<?php

declare(strict_types=1);

/**
 * Event
 *
 * Serves the generated plain-text documents from the application instead of
 * from the media folder: /robots.txt, /ai.txt (and /.well-known/ai.txt),
 * /llms.txt (and /llm.txt) and /humans.txt — each one built by its Seo_
 * component (Seo_Robots, Seo_Ai, Seo_Llm, Seo_Humans).
 *
 * Why this is here: the media detector runs before the router
 * (Application\Web::run) and claims every request whose extension it knows.
 * "txt" is a known extension (the "doc" filetype), so /robots.txt is looked
 * up as app/front/media/doc/robots.txt and, when that file does not exist,
 * the core Media event throws Not\Found, which Application\Web turns into a
 * 404 before routing ever happens. A module route cannot serve a .txt path.
 *
 * So the miss is intercepted here. Two details worth keeping:
 *
 * - The path match is case-insensitive on purpose. The detector looks up
 *   the exact basename (/AI.txt searches app/front/media/doc/AI.txt), so an
 *   uppercase request misses the folder and lands in this event; the
 *   comparison then sends /AI.txt to the same document as /ai.txt. HTTP
 *   paths are case-sensitive, but one document served under every casing is
 *   friendlier than a 404 for a capitalised spelling — the ai.txt request
 *   arrived here as /AI.txt in the first place.
 * - If a real app/front/media/doc/<name>.txt is ever committed, the media
 *   detector finds it and serves it before this event is reached — the
 *   static file wins, which is the obvious outcome (and why no .txt is
 *   committed there: the documents must stay generated, see spec/02).
 *
 * @author Roan Buysse <roan@buysse.io>
 */

namespace App\Front\Event;

class Media extends \Skeleton\Core\Application\Event\Media {
	/**
	 * Media not found
	 *
	 * @access public
	 */
	public function not_found(): void {
		$path = strtolower((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));

		switch ($path) {
			case '/robots.txt':
				$text = \Seo_Robots::get_txt();
				break;
			case '/ai.txt':
			case '/.well-known/ai.txt':
				$text = \Seo_Ai::get_txt();
				break;
			case '/llms.txt':
			case '/llm.txt':
				$text = \Seo_Llm::get_txt();
				break;
			case '/humans.txt':
				$text = \Seo_Humans::get_txt();
				break;
			default:
				parent::not_found();

				return;
		}

		$this->serve_txt($text);
	}

	/**
	 * Serve a generated plain-text document
	 *
	 * The headers are the robots.txt ones (spec/02): a generated document
	 * must never be cached against the session cookie PHP attaches to the
	 * response, and a crawler fetches these documents a few times a month
	 * anyway.
	 *
	 * @access private
	 * @param string $text
	 */
	private function serve_txt(string $text): void {
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');

		echo $text;
		exit;
	}
}
