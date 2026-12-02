/**
 * theme.js
 *
 * Colour theme switch for every area of the site (public, admin, members,
 * login). Shared by all four layouts because the choice must follow the
 * visitor across them: it is stored once in localStorage under
 * "gsredan-theme" as one of "auto", "light" or "dark" (default "auto"),
 * and "auto" follows the operating system's prefers-color-scheme live.
 *
 * The theme itself is applied before first paint by a small inline script
 * in every layout <head>: it sets data-bs-theme on <html> (the attribute
 * Bootstrap 5.3 and Tabler 1.4 both theme from). This file only adds the
 * bottom-right toggle that changes the stored choice.
 *
 * The toggle markup and its styles are injected here rather than living in
 * the layouts and stylesheets: the widget is useless without JavaScript
 * anyway (no-JS visitors keep the default auto theme from the head script),
 * and one copy here serves the two design systems at once — the custom
 * public design (styles.css, inlined) and the Tabler chrome (base.css) —
 * without a second stylesheet to keep in sync.
 *
 * The visible labels cannot be hardcoded: the i18n extractor does not scan
 * JS files, so every layout renders them onto <html> as data-theme-*
 * attributes ({% trans %} in the twig) and they are read back here, English
 * fallbacks included for a missing attribute.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

'use strict';

(function () {
	/**
	 * Storage key shared by the head script and this file
	 *
	 * @var string
	 */
	var STORAGE_KEY = 'gsredan-theme';

	/**
	 * Theme colour per resolved theme, for the browser UI (meta theme-color)
	 *
	 * @var Object
	 */
	var THEME_COLORS = {
		light: '#FFC233',
		dark: '#1E1712',
	};

	/**
	 * Read the stored choice
	 *
	 * @return string
	 */
	function read_choice() {
		try {
			var stored = window.localStorage.getItem(STORAGE_KEY);

			if (stored === 'light' || stored === 'dark') {
				return stored;
			}
		} catch (e) {
			// Private browsing may refuse storage: fall through to auto.
		}

		return 'auto';
	}

	/**
	 * Store the choice
	 *
	 * @param string choice
	 */
	function write_choice(choice) {
		try {
			window.localStorage.setItem(STORAGE_KEY, choice);
		} catch (e) {
			// Storage unavailable: the choice still applies for this page view.
		}
	}

	/**
	 * Resolve a choice to a concrete theme
	 *
	 * @param string choice
	 * @return string
	 */
	function resolve(choice) {
		if (choice === 'dark') {
			return 'dark';
		}

		if (choice === 'light') {
			return 'light';
		}

		return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
	}

	/**
	 * Apply a choice: attribute, the choice marker for the toggle state and
	 * the browser UI colour. The head script has already set the initial
	 * attribute; this keeps it right on every change, including a live
	 * prefers-color-scheme flip while the choice is auto.
	 *
	 * @param string choice
	 */
	function apply(choice) {
		var theme = resolve(choice);

		document.documentElement.setAttribute('data-theme-choice', choice);
		document.documentElement.setAttribute('data-bs-theme', theme);

		var meta = document.querySelector('meta[name="theme-color"]');

		if (meta !== null) {
			meta.setAttribute('content', THEME_COLORS[theme]);
		}
	}

	/**
	 * Translated label of a toggle option
	 *
	 * @param string name
	 * @param string fallback
	 * @return string
	 */
	function label(name, fallback) {
		var value = document.documentElement.getAttribute('data-theme-' + name);

		if (value !== null && value !== '') {
			return value;
		}

		return fallback;
	}

	/**
	 * Inline SVG icon for a toggle option
	 *
	 * Tabler-style 24x24 stroke icons, drawn inline so the widget stays
	 * self-contained (no icon font, no sprite).
	 *
	 * @param string name
	 * @return string
	 */
	function icon(name) {
		if (name === 'light') {
			// Sun: disc plus eight rays.
			return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 12m-4 0a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/><path d="M12 3l0 2"/><path d="M12 19l0 2"/><path d="M3 12l2 0"/><path d="M19 12l2 0"/><path d="M5.6 5.6l1.4 1.4"/><path d="M17 17l1.4 1.4"/><path d="M5.6 18.4l1.4 -1.4"/><path d="M17 7l1.4 -1.4"/></svg>';
		}

		if (name === 'dark') {
			// Moon.
			return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3c.132 0 .263 0 .393 0a7.5 7.5 0 0 0 7.92 12.446a9 9 0 1 1 -8.313 -12.454z"/></svg>';
		}

		// Auto: contrast circle, one half filled.
		return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor" stroke-width="0"/></svg>';
	}

	/**
	 * Widget stylesheet
	 *
	 * Self-contained palette (brown pill, yellow active) that reads as part
	 * of both design systems without importing either one's tokens.
	 *
	 * @return string
	 */
	function css() {
		return '.theme-toggle{position:fixed;right:1rem;bottom:1rem;z-index:1080;display:inline-flex;gap:.15rem;padding:.25rem;background:rgba(46,32,25,.92);border-radius:999px;box-shadow:0 .25rem .75rem rgba(0,0,0,.35);backdrop-filter:blur(4px)}'
			+ '.theme-toggle button{display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .65rem;border:0;background:transparent;color:rgba(255,249,239,.75);border-radius:999px;cursor:pointer;font:inherit;font-size:.78rem;font-weight:800;line-height:1}'
			+ '.theme-toggle button:hover{color:#fff}'
			+ '.theme-toggle button[aria-pressed="true"]{background:#FFC233;color:#3E2B21}'
			+ '.theme-toggle button:focus-visible{outline:2px solid #FFC233;outline-offset:1px}'
			+ '@media (max-width:420px){.theme-toggle button span{display:none}.theme-toggle button{padding:.45rem .55rem}}'
			+ '@media (prefers-reduced-motion: reduce){.theme-toggle *{transition:none}}';
	}

	/**
	 * Build and wire the toggle
	 */
	function build_toggle() {
		var style = document.createElement('style');
		style.textContent = css();
		document.head.appendChild(style);

		var options = [
			{ choice: 'auto', name: 'auto', fallback: 'Auto' },
			{ choice: 'light', name: 'light', fallback: 'Light' },
			{ choice: 'dark', name: 'dark', fallback: 'Dark' },
		];

		var group = document.createElement('div');
		group.setAttribute('class', 'theme-toggle');
		group.setAttribute('role', 'radiogroup');
		group.setAttribute('aria-label', label('title', 'Colour theme'));

		var choice = read_choice();

		options.forEach(function (option) {
			var active = choice === option.choice;
			var option_label = label(option.name, option.fallback);
			var button = document.createElement('button');
			button.setAttribute('type', 'button');
			button.setAttribute('class', 'theme-toggle-' + option.name);
			button.setAttribute('role', 'radio');
			button.setAttribute('aria-pressed', active ? 'true' : 'false');
			button.setAttribute('aria-checked', active ? 'true' : 'false');
			button.setAttribute('title', option_label);
			button.innerHTML = icon(option.name) + '<span>' + option_label + '</span>';

			button.addEventListener('click', function () {
				choice = option.choice;
				write_choice(choice);
				apply(choice);

				group.querySelectorAll('button').forEach(function (sibling) {
					var active = sibling === button;
					sibling.setAttribute('aria-pressed', active ? 'true' : 'false');
					sibling.setAttribute('aria-checked', active ? 'true' : 'false');
				});
			});

			group.appendChild(button);
		});

		document.body.appendChild(group);

		// Auto follows the OS theme live: a flip while the choice is auto
		// re-applies without a click.
		var media = window.matchMedia('(prefers-color-scheme: dark)');

		var on_system_change = function () {
			if (read_choice() === 'auto') {
				apply('auto');
			}
		};

		if (typeof media.addEventListener === 'function') {
			media.addEventListener('change', on_system_change);
		} else if (typeof media.addListener === 'function') {
			media.addListener(on_system_change);
		}
	}

	window.addEventListener('DOMContentLoaded', function () {
		// Sync the browser UI colour with the theme the head script already
		// applied: apply() also writes the meta theme-color, which the head
		// script does not touch.
		apply(read_choice());

		build_toggle();
	});
}());
