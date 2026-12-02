<?php

declare(strict_types=1);

/**
 * Front_Media_Http
 *
 * App-owned serving of static media: images, css, javascript, fonts.
 *
 * The framework's own detector (\Skeleton\Core\Http\Media) stamps every
 * file with `Expires: now + 30 minutes` and a bare `Cache-Control: public`
 * without a max-age, and answers every image with application/octet-stream.
 * That kills Lighthouse's "Use efficient cache lifetimes" insight (179 KiB
 * of re-downloads on every page view an hour later) and sends the LCP
 * image with the wrong MIME type.
 *
 * Why a copy instead of a subclass: the framework class keeps its whole
 * pipeline private (serve_cache, serve_content, get_path), so nothing on
 * it can be overridden without rewriting it anyway. Why the copy lives in
 * lib/base: lib/external/packages is the composer vendor-dir, so edits
 * there would be lost on the next composer update.
 *
 * Activation (two halves, both required):
 * - config/core.php sets 'detect_media' => false, which makes
 *   \Skeleton\Application\Web::run() skip the framework detector.
 * - handler.php calls Front_Media_Http::detect() right after
 *   Bootstrap::boot(), before session start: media keeps being served
 *   without touching $_SESSION (a Set-Cookie on a cacheable image would
 *   poison it), exactly like the framework detector did.
 *
 * Delta's against the framework behaviour:
 * - Cache lifetime per file type: styles, scripts and fonts are versioned
 *   by URL (?v= on the css/js references, versioned directory under the
 *   assets for fullcalendar/tabler) and get one year + immutable; images
 *   have stable names an admin might swap in place, so they get 30 days.
 *   Everything is head and shoulders above the old 30 minutes.
 * - MIME types for webp, avif, woff and woff2 were unknown to the
 *   framework map and landed on application/octet-stream.
 * - Requests containing ".." are refused: the framework's pathinfo
 *   resolution joins dot segments blindly, which lets a crafted URL read
 *   any whitelisted extension outside the media folders.
 * - A known extension with no file on disk still goes through the app's
 *   media event (the generated /robots.txt family lives there), but a
 *   thrown Media\Not\Found returns false here so handler.php falls
 *   through to the normal 404 page instead of 500-ing uncaught.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Front_Media_Http {
	/**
	 * File types by media subfolder
	 *
	 * Copied from \Skeleton\Core\Http\Media. Additions: avif falls under
	 * image, the font map gains real font/woff2 MIME handling below.
	 *
	 * @var array<string, array<string>> $filetypes
	 * @access private
	 */
	private static array $filetypes = [
		'doc' => [
			'pdf',
			'txt',
		],
		'font' => [
			'woff',
			'woff2',
			'ttf',
			'otf',
			'eot',
		],
		'image' => [
			'gif',
			'jpg',
			'jpeg',
			'png',
			'ico',
			'svg',
			'webp',
			'avif',
		],
		'javascript' => [
			'js',
		],
		'css' => [
			'css',
			'map',
		],
		'tools' => [
			'html',
			'htm',
		],
		'video' => [
			'mp4',
			'mkv',
		],
		'audio' => [
			'mp3',
			'wav',
			'm4a',
			'ogg',
			'flac',
		],
	];

	/**
	 * Cache lifetime per file type, in seconds
	 *
	 * css/javascript/font: one year, immutable — every URL that reaches
	 * this server for these types is versioned (the ?v= bumpers on
	 * styles.css/base.js/main.js, the bootstrap.bundle.min.js filename,
	 * the fullcalendar and tabler version directories in the asset
	 * packages). When a file's content changes, its reference changes.
	 *
	 * Everything else (images above all): 30 days. The photos live under
	 * stable names; if a file is swapped in place the content is back
	 * after a month without a rename.
	 *
	 * @var array<string, int> $cache_lifetimes
	 * @access private
	 */
	private static array $cache_lifetimes = [
		'css' => 31536000,
		'javascript' => 31536000,
		'font' => 31536000,
		'default' => 2592000,
	];

	/**
	 * Request URI
	 *
	 * @access private
	 */
	private ?string $request_uri = null;

	/**
	 * Resolved path
	 *
	 * @access private
	 */
	private ?string $path = null;

	/**
	 * File mtime
	 *
	 * @access private
	 */
	private ?int $mtime = null;

	/**
	 * Constructor
	 *
	 * @access public
	 * @param string $request_uri
	 */
	public function __construct(string $request_uri) {
		$this->request_uri = $request_uri;
	}

	/**
	 * Serve the media if the request is one
	 *
	 * True means the request left this process (served or handled by the
	 * media event). False means the request is not media at all, or is a
	 * request for media that does not exist: in both cases handler.php
	 * continues to the normal page flow (routing, 404 page).
	 *
	 * @access public
	 * @param string $request_uri
	 * @return bool
	 */
	public static function detect(string $request_uri): bool {
		// Don't bother looking up /
		if ($request_uri === '/') {
			return false;
		}

		// Dot segments would let the path below escape the media folders,
		// so they are always a no for this server.
		if (str_contains($request_uri, '..')) {
			return false;
		}

		$request = pathinfo($request_uri);

		if (!isset($request['extension'])) {
			return false;
		}

		$known_extension = false;

		foreach (self::$filetypes as $extensions) {
			if (in_array(strtolower($request['extension']), $extensions)) {
				$known_extension = true;
			}
		}

		if ($known_extension === false) {
			return false;
		}

		$media = new self($request_uri);

		if ($media->get_path() === null) {
			// Known extension, no file: let the app's media event answer
			// (the generated /robots.txt family is produced there), and
			// fall through to the 404 page when it does not claim the
			// request either.
			try {
				$application = \Skeleton\Core\Application::get();
				$application->call_event('media', 'not_found');
				exit;
			} catch (\Skeleton\Core\Exception\Media\Not\Found $e) {
				return false;
			}
		}

		$media->serve();

		return true;
	}

	/**
	 * Serve the resolved file
	 *
	 * @access public
	 * @return void
	 */
	public function serve(): void {
		// Send the Etag before potentially replying with 304
		header('Etag: ' . crc32((string)$this->get_mtime()) . '-' . sha1($this->get_path()));
		$this->http_if_modified();
		$this->serve_cache();
		$this->serve_content();
		exit;
	}

	/**
	 * Send cache headers
	 *
	 * @access private
	 * @return void
	 */
	private function serve_cache(): void {
		$lifetime = self::$cache_lifetimes['default'];

		$pathinfo = pathinfo($this->request_uri);
		foreach (self::$filetypes as $filetype => $extensions) {
			if (in_array(strtolower($pathinfo['extension']), $extensions) && isset(self::$cache_lifetimes[$filetype])) {
				$lifetime = self::$cache_lifetimes[$filetype];
			}
		}

		$cache_control = 'public, max-age=' . $lifetime;
		if ($lifetime >= 31536000) {
			$cache_control .= ', immutable';
		}

		header('Cache-Control: ' . $cache_control);
		header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $lifetime) . ' GMT');
	}

	/**
	 * Resolve the request URI to a file on disk
	 *
	 * The lookup mirrors \Skeleton\Core\Http\Media::get_path(): the
	 * application's media_path (app/front/media: /styles.css lives in
	 * media/css/styles.css, /logo.webp in media/image/logo.webp) and then
	 * the global asset paths (lib/external/packages for the /tabler--core
	 * and /fullcalendar mounts).
	 *
	 * @access private
	 * @return ?string Null when no file matches
	 */
	private function get_path(): ?string {
		if ($this->path === null) {
			$pathinfo = pathinfo($this->request_uri);
			$filepaths = [];

			$application = \Skeleton\Core\Application::get();

			// Add the media_path from the current application
			if (isset($application->media_path)) {
				foreach (self::$filetypes as $filetype => $extensions) {
					if (!in_array(strtolower($pathinfo['extension']), $extensions)) {
						continue;
					}
					$filepaths[] = $application->media_path . '/' . $filetype . '/' . $pathinfo['dirname'] . '/' . $pathinfo['basename'];
				}
			}

			// Add the global asset paths
			$config = \Skeleton\Core\Config::get();

			if (isset($config->asset_paths) && is_array($config->asset_paths)) {
				foreach ($config->asset_paths as $asset_path) {
					$filepaths[] = $asset_path . '/' . $pathinfo['dirname'] . '/' . $pathinfo['basename'];
				}
			}

			// Search for the file in order provided in $filepaths
			foreach ($filepaths as $filepath) {
				if (is_file($filepath) === true) {
					$this->path = $filepath;
				}
			}
		}

		return $this->path;
	}

	/**
	 * Handle HTTP_IF_MODIFIED
	 *
	 * @access private
	 * @return void
	 */
	private function http_if_modified(): void {
		if (!isset($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
			return;
		}

		if ($_SERVER['HTTP_IF_MODIFIED_SINCE'] === gmdate('D, d M Y H:i:s', $this->get_mtime()) . ' GMT') {
			header('Expires: ');
			\Skeleton\Core\Http\Status::code_304();
		}
	}

	/**
	 * Output the file
	 *
	 * Byte ranges supported, like the framework serves them.
	 *
	 * @access private
	 * @return void
	 */
	private function serve_content(): void {
		$filename = $this->get_path();
		$filesize = filesize($filename);
		$mimetype = $this->get_mime_type();

		// open the file for reading in binary mode
		$file = fopen($filename, 'rb');

		// reset the pointer to make sure we're at the beginning
		fseek($file, 0, SEEK_SET);

		$ranges = $this->get_http_range();

		if ($ranges !== null && count($ranges)) {
			if (count($ranges) > 1) {
				// more than one range is requested; multipart
				$this->serve_content_multipart($file, $ranges, $filesize, $mimetype);
				fclose($file);

				return;
			}

			// a single range is requested
			$range = $ranges[0];
			$first = 0;
			$last = 0;
			$this->serve_content_set_range($range, $filesize, $first, $last);

			http_response_code(206);
			header('Accept-Ranges: bytes');
			header('Content-Length: ' . ($last - $first + 1));
			header('Content-Range: bytes ' . $first . '-' . $last . '/' . $filesize);
			header('Content-Type: ' . $mimetype);

			fseek($file, $first);
			$this->serve_content_buffered_read($file, $last - $first + 1);
		} else {
			// no byteserving
			header('Accept-Ranges: bytes');
			header('Content-Length: ' . $filesize);
			header('Content-Type: ' . $mimetype);

			fseek($file, 0);
			$this->serve_content_buffered_read($file, $filesize);
		}

		fclose($file);
	}

	/**
	 * Output multiple byte ranges as a multipart message
	 *
	 * @access private
	 * @param resource $file
	 * @param array<string> $ranges
	 * @param int $filesize
	 * @param string $mimetype
	 * @return void
	 */
	private function serve_content_multipart($file, array $ranges, int $filesize, string $mimetype): void {
		$boundary = bin2hex(random_bytes(48));

		http_response_code(206);
		header('Accept-Ranges: bytes');

		// compute content length
		$content_length = 0;
		foreach ($ranges as $range) {
			$first = 0;
			$last = 0;
			$this->serve_content_set_range($range, $filesize, $first, $last);
			$content_length += strlen("\r\n--" . $boundary . "\r\n");
			$content_length += strlen('Content-Type: ' . $mimetype . "\r\n");
			$content_length += strlen('Content-Range: bytes ' . $first . '-' . $last . '/' . $filesize . "\r\n\r\n");
			$content_length += $last - $first + 1;
		}

		$content_length += strlen("\r\n--" . $boundary . "--\r\n");

		// output headers
		header('Content-Length: ' . $content_length);

		// see http://httpd.apache.org/docs/misc/known_client_problems.html
		// and https://docs.oracle.com/cd/B14098_01/web.1012/q20206/misc/known_client_problems.html
		// for a discussion on x-byteranges vs. byteranges
		header('Content-Type: multipart/x-byteranges; boundary=' . $boundary);

		// output the content
		foreach ($ranges as $range) {
			$first = 0;
			$last = 0;
			$this->serve_content_set_range($range, $filesize, $first, $last);
			echo "\r\n--" . $boundary . "\r\n";
			echo 'Content-Type: ' . $mimetype . "\r\n";
			echo 'Content-Range: bytes ' . $first . '-' . $last . '/' . $filesize . "\r\n\r\n";
			fseek($file, $first);
			$this->serve_content_buffered_read($file, $last - $first + 1);
		}

		echo "\r\n--" . $boundary . "--\r\n";
	}

	/**
	 * Sets the first and last bytes of a range
	 *
	 * $range='0-499', $filesize=1000 => first=0, last=499
	 * $range='500-'   , $filesize=1000 => first=500, last=999
	 * $range='-200'   , $filesize=1000 => first=800, last=999
	 *
	 * @access private
	 * @param string $range
	 * @param int $filesize
	 * @param int $first
	 * @param int $last
	 * @return void
	 */
	private function serve_content_set_range(string $range, int $filesize, int &$first, int &$last): void {
		// $range in the correct format by earlier validation
		[$first, $last] = explode('-', $range);

		if ($first === '') {
			// suffix byte range: gets last n bytes
			$suffix = (int)$last;
			$last = $filesize - 1;
			$first = $filesize - $suffix;

			if ($first < 0) {
				$first = 0;
			}
		} elseif ($last === '' || (int)$last > $filesize - 1) {
			$first = (int)$first;
			$last = $filesize - 1;
		} else {
			$first = (int)$first;
			$last = (int)$last;
		}

		if ($first > $last) {
			// unsatisfiable range
			http_response_code(416);
			header('Content-Range: */' . $filesize);
			exit;
		}
	}

	/**
	 * Outputs up to $bytes from the file $file to standard output
	 *
	 * @access private
	 * @param resource $file
	 * @param int $bytes
	 * @return void
	 */
	private function serve_content_buffered_read($file, int $bytes, int $buffer_size = 1024): void {
		$bytes_left = $bytes;

		while ($bytes_left > 0 && !feof($file)) {
			$bytes_to_read = min($buffer_size, $bytes_left);
			$bytes_left -= $bytes_to_read;
			$contents = fread($file, $bytes_to_read);
			echo $contents;
			flush();
		}
	}

	/**
	 * Check for an HTTP range request, return ranges if found
	 *
	 * @access private
	 * @return ?array<string> Null when not a range request
	 */
	private function get_http_range(): ?array {
		if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !isset($_SERVER['HTTP_RANGE'])) {
			return null;
		}

		// "bytes" is currently the only supported unit
		//
		// https://www.rfc-editor.org/rfc/rfc9110.html#section-14.1
		// https://www.iana.org/assignments/http-parameters/http-parameters.xhtml#range-units
		$range_regex = '/^bytes=((\d+-|\d+-\d+|-\d+)(, ?(\d+-|\d+-\d+|-\d+))*)$/';
		$match = preg_match($range_regex, $_SERVER['HTTP_RANGE'] ?? '', $matches);

		// Range header does not match the range format, do not fail but just
		// treat this as a non-range request
		if ($match === false || $match === 0) {
			return null;
		}

		return explode(',', str_replace(' ', '', $matches[1]));
	}

	/**
	 * Get the modified time of the media
	 *
	 * @access private
	 * @return int
	 */
	private function get_mtime(): int {
		if ($this->mtime === null) {
			clearstatcache(true, $this->get_path());
			$this->mtime = filemtime($this->get_path());
		}

		return $this->mtime;
	}

	/**
	 * Get the mime type of a file
	 *
	 * The framework map answered webp and woff2 with
	 * application/octet-stream; avif never existed in it.
	 *
	 * @access private
	 * @return string
	 */
	private function get_mime_type(): string {
		$pathinfo = pathinfo($this->request_uri);
		$extension = strtolower($pathinfo['extension']);

		return match ($extension) {
			'htm', 'html' => 'text/html',
			'css', 'map' => 'text/css',
			'ico' => 'image/x-icon',
			'js', 'mjs' => 'text/javascript',
			'png' => 'image/png',
			'gif' => 'image/gif',
			'jpg', 'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			'svg' => 'image/svg+xml',
			'woff2' => 'font/woff2',
			'woff' => 'font/woff',
			'ttf' => 'font/ttf',
			'otf' => 'font/otf',
			'pdf' => 'application/pdf',
			'txt' => 'text/plain',
			'mp4', 'mkv' => 'video/' . $extension,
			'mp3' => 'audio/mpeg',
			'wav' => 'audio/wav',
			'm4a' => 'audio/mp4',
			'ogg' => 'audio/ogg',
			'flac' => 'audio/flac',
			default => 'application/octet-stream',
		};
	}
}
