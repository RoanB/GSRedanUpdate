<?php
/**
 * Skeleton configuration
 */

return [
	// Where skeleton can find various parts of your application
	'application_path' => dirname(__FILE__) . '/../app/',
	'asset_paths' => [
		dirname(__FILE__) . '/../lib/external/packages/bower-asset/',
		dirname(__FILE__) . '/../lib/external/packages/npm-asset/',
		dirname(__FILE__) . '/../lib/external/packages',
	],
	'tmp_path' => dirname(__FILE__) . '/../tmp/',
	'tmp_dir' => dirname(__FILE__) . '/../tmp/',
	'lib_dir' => dirname(__FILE__) . '/../lib/',
	'file_path' => dirname(__FILE__) . '/../store/file/',

	// Static media (app/front/media + lib/external/packages assets) is
	// served by Front_Media_Http from handler.php, with per-type cache
	// lifetimes and webp/avif/woff2 MIME types. The framework's own
	// detector (\Skeleton\Core\Http\Media) stamps everything with a
	// 30-minute expiry and answers images with application/octet-stream,
	// which the Lighthouse cache-lifetime and image audits penalise. Turn
	// its detection off here: handler.php catches every media request
	// earlier so the framework detector never runs.
	'detect_media' => false,

	// The From address for mail the site sends on its own behalf (the
	// contact form's copies). Not a secret: it lives here (versioned) and
	// can be overridden per environment in the gitignored environment.php.
	// The contact mail falls back to the contact_email setting when this
	// is empty.
	'email_noreply' => 'noreply@gsredan.be',
];