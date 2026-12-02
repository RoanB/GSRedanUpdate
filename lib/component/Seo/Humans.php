<?php

declare(strict_types=1);

/**
 * Seo_Humans
 *
 * Builds the /humans.txt document (humanstxt.org): the credit file of the
 * humans.txt initiative — who made the site and what it is built on. The
 * machines get /robots.txt, /ai.txt and /llms.txt; this one is for the
 * people who open the page source and keep scrolling.
 *
 * Generated rather than committed for the same reason as the other Seo
 * documents: the Site URL line comes from Http_Base_Url and the contact
 * line from the setting store, so the file cannot drift away from the site
 * it describes.
 *
 * Bilingual on purpose (FR first, EN kept): this is the only one of the
 * four documents written for actual humans — club members and curious
 * people who open the source and keep scrolling — and the club's own
 * language is French. The structure keys (the TEAM, THANKS and SITE
 * markers), the technical SITE lines and the project names stay in
 * English: they are humanstxt convention and not translatable. The three
 * machine documents stay English-only, for two reasons recorded in
 * spec/02: their tokens ARE the format, and they are served by the Media
 * event before routing, where no session language exists and a crawler
 * carries none anyway.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Seo_Humans {
	/**
	 * Build the humans.txt document
	 *
	 * No "Last update" line on purpose: the pages are static templates, no
	 * row tracks when the site last changed, and a made-up date is worse
	 * than none — the same reasoning that keeps <lastmod> out of the
	 * sitemap.
	 *
	 * @access public
	 * @return string $humans_txt
	 */
	public static function get_txt(): string {
		$base_url = Http_Base_Url::get();
		$email = Setting::get_by_name('contact_email');

		$lines = [];
		$lines[] = '/* TEAM */';
		$lines[] = '';
		$lines[] = "\t" . 'Éditeur: Groupe Spéléo du Redan ASBL';
		$lines[] = "\t" . 'Contenu et photos: les membres du club';
		$lines[] = "\t" . 'Lieu: Jette, Bruxelles, Belgique';
		$lines[] = '';
		$lines[] = "\t" . 'Publisher: Groupe Spéléo du Redan ASBL';
		$lines[] = "\t" . 'Content & photos: the club members';
		$lines[] = "\t" . 'Location: Jette, Brussels, Belgium';
		$lines[] = '';
		$lines[] = "\t" . 'Site build: Roan Buysse';
		$lines[] = "\t" . 'Contact: roan [at] buysse [dot] io';
		$lines[] = '';
		$lines[] = '/* THANKS */';
		$lines[] = '';
		$lines[] = "\t" . 'Start Bootstrap — le thème Grayscale dont le design'
			. ' public est issu';
		$lines[] = "\t" . 'Start Bootstrap — the Grayscale theme the public design'
			. ' grew from';
		$lines[] = "\t" . 'Christophe Gosiau, Gerry Demaret, David Vandemaele — le'
			. ' squelette tigron/skeleton sur lequel ce site tourne';
		$lines[] = "\t" . 'Christophe Gosiau, Gerry Demaret, David Vandemaele — the'
			. ' tigron/skeleton framework this site runs on';
		$lines[] = "\t" . 'Twig, Bootstrap, Tabler, Leaflet, OpenStreetMap, Google'
			. ' Fonts et Tabler Icons — les briques libres dont le site est'
			. ' fait';
		$lines[] = "\t" . 'Twig, Bootstrap, Tabler, Leaflet, OpenStreetMap, Google'
			. ' Fonts and Tabler Icons — the open parts the site stands on';
		$lines[] = '';
		$lines[] = '/* SITE */';
		$lines[] = '';
		$lines[] = "\t" . 'Site Name: GS Redan — Groupe Spéléo du Redan';
		$lines[] = "\t" . 'Site URL: ' . $base_url;

		if ($email !== null && $email !== '') {
			$lines[] = "\t" . 'Contact: ' . $email;
		}

		$lines[] = "\t" . 'Languages: Français, Nederlands, English';
		$lines[] = "\t" . 'Doctype: HTML5';
		$lines[] = "\t" . 'Standards: HTML5, CSS, UTF-8';
		$lines[] = "\t" . 'Components: PHP 8.5, MySQL, Twig, Bootstrap 5, Tabler,'
			. ' Leaflet, OpenStreetMap, po-based translations';

		return implode("\n", $lines) . "\n";
	}
}
