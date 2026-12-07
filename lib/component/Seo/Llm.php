<?php

declare(strict_types=1);

/**
 * Seo_Llm
 *
 * Builds the /llms.txt document (llmstxt.org): a short, markdown-shaped map
 * of the site for a language model that wants to know what else exists. It
 * complements the sitemap, which is for search engines: the sitemap lists
 * every language variant of every page, while llms.txt tells a model, in
 * prose, who the club is and which page answers which question.
 *
 * Written in English on purpose: the file is consumed by machines, and a
 * model can arrive from any of the three site languages. The links point at
 * the unprefixed canonical pages; the language-prefixed mirrors are
 * explained in the prose.
 *
 * The page list is Seo_Sitemap::get_pages() — one source of truth for "which
 * public pages exist right now". The Rally page therefore appears and
 * disappears together with the rally_enabled setting, exactly as it does in
 * the sitemap. Adding a public page means adding it there and giving it its
 * link text in self::PAGES.
 *
 * Like robots.txt and the sitemap, the document is generated, not committed:
 * the links come from Http_Base_Url and the contact data from the setting
 * store, so the file cannot drift from the site it describes.
 *
 * Served as /llms.txt, the filename of the standard, and as /llm.txt, the
 * name it was originally requested under — one document, two addresses. See
 * app/front/event/Media.php.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Seo_Llm {
	/**
	 * The link text and one-line description of every public page
	 *
	 * The keys are the paths of Seo_Sitemap::get_pages() ('' is the
	 * homepage). A page listed here but absent from the sitemap at the
	 * moment — the Rally page while the rally is switched off — is simply
	 * not rendered.
	 *
	 * @var array $pages
	 */
	const PAGES = [
		'' => [
			'Home',
			'the club in brief, the activities — training, the youth'
				. ' programme, camps — and the contact form with a map.',
		],
		'about' => [
			'The club',
			'what GS Redan stands for, the weekly schedule, the youth'
				. ' programme, the camps and every practical answer about'
				. ' joining.',
		],
		'rallye' => [
			'Rally',
			'the international rope rally of the club, held every three to'
				. ' four years: what it is, the programme (still provisional),'
				. ' registration and the venue.',
		],
		'legal' => [
			'Legal & privacy',
			'the publisher (Groupe Spéléo du Redan ASBL, company number'
				. ' 0474.156.883), privacy, cookies and photo credits.',
		],
	];

	/**
	 * Build the llms.txt document
	 *
	 * @access public
	 * @return string $llms_txt
	 */
	public static function get_txt(): string {
		$base_url = Http_Base_Url::get();
		$sitemap_pages = Seo_Sitemap::get_pages();
		$has_rally = in_array('rallye', $sitemap_pages, true);

		$lines = [];
		$lines[] = '# GS Redan';
		$lines[] = '';
		$lines[] = '> Groupe Spéléo du Redan (GS Redan) is one of the largest caving'
			. ' clubs in Belgium, based in Brussels. Its training hall lies in'
			. ' the basement of the Koekelberg Basilica.';
		$lines[] = '';
		$lines[] = 'Caving is also known as spéléo or spéléologie (French), speleologie'
			. ' (Dutch) and speleology (English): GS Redan is a club de spéléo'
			. ' / speleoclub in Brussels, Belgium.';

		// prose follows the rally_enabled setting: with the rally off the
		// site carries no rally traces at all (spec/02), and neither may
		// this file.
		if ($has_rally === true) {
			$lines[] = 'The club runs rope training on Tuesday nights (knots, SRT,'
				. ' rigging), a youth programme, camps, public openings of the'
				. ' hall, and — every three to four years — its international'
				. ' Rally. It is a non-profit association (ASBL, company number'
				. ' 0474.156.883) based in Jette, Brussels.';
		} else {
			$lines[] = 'The club runs rope training on Tuesday nights (knots, SRT,'
				. ' rigging), a youth programme, camps and public openings of'
				. ' the hall. It is a non-profit association (ASBL, company'
				. ' number 0474.156.883) based in Jette, Brussels.';
		}

		$lines[] = '';
		$lines[] = 'The site is a set of four public pages published in French'
			. ' (default), Dutch and English: every page exists as'
			. ' /{language}/{page} — /fr/about, /nl/about, /en/about — and the'
			. ' unprefixed path serves the session language, French by default.'
			. ' The members area (shared files and the club calendar) and the'
			. ' admin are password-protected and not listed here.';
		$lines[] = '';
		$lines[] = '## Pages';
		$lines[] = '';

		foreach (self::PAGES as $path => $page) {
			if (in_array($path, $sitemap_pages, true) === false) {
				continue;
			}

			$lines[] = '- [' . self::get_link_title($path) . ']('
				. self::get_page_url($base_url, $path) . '): '
				. self::get_link_description($path);
		}

		$lines[] = '';
		$lines[] = '## Contact';
		$lines[] = '';

		$email = Setting::get_by_name('contact_email');

		if ($email !== null && $email !== '') {
			$lines[] = '- [Email the club](mailto:' . $email . ')';
		}

		foreach ([ 'Facebook' => 'social_facebook', 'Instagram' => 'social_instagram' ] as $label => $setting_name) {
			$url = Setting::get_by_name($setting_name);

			if ($url !== null && $url !== '') {
				$lines[] = '- [' . $label . '](' . $url . ')';
			}
		}

		return implode("\n", $lines) . "\n";
	}

	/**
	 * Get the URL of one public page
	 *
	 * No trailing slash, the same canonical form the sitemap publishes: the
	 * router drops it, so /about is the canonical form of what the site
	 * links as /about/.
	 *
	 * @access private
	 * @param string $base_url
	 * @param string $path
	 * @return string $url
	 */
	private static function get_page_url(string $base_url, string $path): string {
		return rtrim($base_url . '/' . $path, '/');
	}

	/**
	 * Get the link title of one public page
	 *
	 * The Rally page is titled with the year of its start date, the same
	 * reading event/Module.php gives the templates ("Rally 2027"). Unset or
	 * unparsable dates render the plain "Rally", the way the navbar does
	 * with an empty rally_year.
	 *
	 * @access private
	 * @param string $path
	 * @return string $title
	 */
	private static function get_link_title(string $path): string {
		if (isset(self::PAGES[$path][0]) === false) {
			return '';
		}

		$title = self::PAGES[$path][0];

		if ($path !== 'rallye') {
			return $title;
		}

		$start = Setting::get_by_name('rally_start_date');

		if ($start === null || $start === '') {
			return $title;
		}

		try {
			$start_date = new \DateTime($start, new \DateTimeZone(Calendar_Event::DISPLAY_TIMEZONE));
		} catch (\Exception $e) {
			return $title;
		}

		return $title . ' ' . $start_date->format('Y');
	}

	/**
	 * Get the link description of one public page
	 *
	 * The Rally page gets the Brussels-wall-time date range of the edition
	 * appended, the same label the pages themselves render. When the dates
	 * are unset or unparsable, the description stands alone.
	 *
	 * @access private
	 * @param string $path
	 * @return string $description
	 */
	private static function get_link_description(string $path): string {
		if (isset(self::PAGES[$path][1]) === false) {
			return '';
		}

		$description = self::PAGES[$path][1];

		if ($path !== 'rallye') {
			return $description;
		}

		$start = (string)Setting::get_by_name('rally_start_date');
		$end = (string)Setting::get_by_name('rally_end_date');

		// An unset end reads the start as a single-day edition, the way
		// Date_Label renders "the end not set" for the templates.
		if ($end === '') {
			$end = $start;
		}

		$rally_dates = Date_Label::format_range($start, $end, 'en');

		if ($rally_dates !== '') {
			$description .= ' Next edition: ' . $rally_dates . '.';
		}

		return $description;
	}
}
