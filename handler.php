<?php
/**
 * Initialize the application
 *
 * @author Christophe Gosiau <christophe@tigron.be>
 * @author Gerry Demaret <gerry@tigron.be>
 * @author David Vandemaele <david@tigron.be>
 */
require_once 'lib/base/Bootstrap.php';
Bootstrap::boot();

/**
 * Drop a trailing slash from the requested path
 *
 * The router matches whole path segments and does not ignore empty ones:
 * Handler::Run() rebuilds the path it routes on by joining the REQUEST_URI
 * segments between two slashes, so `/en/` arrives as the segments `en` and
 * ``, matches no route, and has no module to fall back on either
 * (\App\Front\Module\En does not exist). Every language-prefixed URL with a
 * trailing slash is therefore a 404, which also kills the whole `/xx/...`
 * tree (`/en/members/` included).
 *
 * The slash is not something the browser only adds by accident: Apache adds
 * it by itself (DirectorySlash) the moment the webroot holds a directory for
 * that path, and a hand-typed URL does it just as easily. Normalising it here,
 * before the framework reads REQUEST_URI, is what makes every route
 * slash-tolerant. Templates read the same REQUEST_URI to build the language
 * switcher, so they build their links from the normalised path as well.
 *
 * The root path keeps its slash, and the query string is carried over
 * untouched.
 */
$request_uri = (string)($_SERVER['REQUEST_URI'] ?? '');
$request_path = (string)parse_url($request_uri, PHP_URL_PATH);

if ($request_path !== '' && $request_path !== '/' && substr($request_path, -1) === '/') {
	$request_query = (string)parse_url($request_uri, PHP_URL_QUERY);
	$_SERVER['REQUEST_URI'] = rtrim($request_path, '/') . ($request_query === '' ? '' : '?' . $request_query);
}

/**
 * Repair members links that use & before the first query parameter
 *
 * The shared members links circulate as /fr/members&access=... (and the
 * /, /en/ and /nl/ variants): the & should start the query string, but
 * PHP only parses what follows a ?, so $_GET stays empty and the router
 * sees the path segment `members&access=...`, which matches no route and
 * 404s. Everything from the first &access= onwards is real query string:
 * move it back behind a ? and repopulate $_GET, which PHP built from the
 * (empty) original query string. Only the path is inspected here — a
 * well-formed /members?access=... URL never reaches this branch, because
 * parse_url() keeps its query string out of the path.
 */
$access_position = strpos($request_path, '&access=');

if ($access_position !== false) {
	$request_query = substr($request_path, $access_position + 1);
	$_SERVER['REQUEST_URI'] = substr($request_path, 0, $access_position) . '?' . $request_query;
	$_SERVER['QUERY_STRING'] = $request_query;
	parse_str($request_query, $_GET);
}

/**
 * Serve static media before the framework does
 *
 * Front_Media_Http answers every request for a file that exists under
 * app/front/media or the asset packages: images, css, javascript and
 * fonts, with long-lived cache headers (one year immutable for the
 * versioned styles/scripts/fonts, 30 days for images) and correct
 * MIME types for webp, avif and the woff fonts. The framework's own
 * media detector would stamp everything with a 30-minute expiry and a
 * bare Cache-Control, which is what Lighthouse's "Use efficient cache
 * lifetimes" insight ticks (179 KiB re-downloaded on every visit an
 * hour later) — so its detection stays off (config/core.php,
 * detect_media => false) and this early exit replaces it. Serving here
 * also happens before Session::start(), so static responses never
 * carry the session cookie.
 *
 * First the application must be detected, like Handler::run() does
 * below: the media path lookup resolves against the current application
 * (media_path per app). The detection is idempotent, so Handler::run()
 * repeating it is fine.
 *
 * A known extension with no file on disk (and not one of the generated
 * documents the app's media event produces) returns false and the
 * request continues to the normal page flow: routing, then the 404
 * page.
 */
if (isset($_SERVER['HTTP_X_FORWARDED_HOST'])) {
	$hostname_elements = explode(',', $_SERVER['HTTP_X_FORWARDED_HOST']);
	$hostname = trim(end($hostname_elements));
} elseif (isset($_SERVER['HTTP_HOST'])) {
	$hostname = $_SERVER['HTTP_HOST'];
} elseif (isset($_SERVER['SERVER_NAME'])) {
	$hostname = $_SERVER['SERVER_NAME'];
} else {
	$hostname = '';
}
$hostname = preg_replace('/:\d+$/', '', $hostname);

try {
	\Skeleton\Core\Application::detect($hostname, $request_path);
} catch (\Skeleton\Core\Exception_Unknown_Application $e) {
	// No application matched (unknown host): Handler::run() below turns
	// that into its application 404, as before.
}

if (Front_Media_Http::detect($request_path)) {
	exit;
}

\Skeleton\Core\Http\Handler::Run();
