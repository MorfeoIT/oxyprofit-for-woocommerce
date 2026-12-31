<?php
/**
 * Updates for a plugin that is not on WordPress.org.
 *
 * GENERATED FILE. Do not edit it here: the original is kept with the Oxysoft
 * sites (strumenti/aggiornatore-plugin/self-update.php.modello) and every free
 * plugin of the family carries a copy that differs only in its namespace and
 * in the four values below. Change the original and run the generator, or the
 * seven copies drift apart without anybody noticing.
 *
 * How it works, what it sends and how to switch it off are written below the
 * guard: a tool that looks for the guard reads only the first lines of a file.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\SelfUpdate;

defined( 'ABSPATH' ) || exit;

/*
 * ## What it does
 *
 * WordPress asks WordPress.org whether the installed plugins have a newer
 * version. This plugin is not there, so the answer would be "no" for ever.
 * The `Update URI` header in the main file tells WordPress to ask the product
 * site instead, through the `update_plugins_{hostname}` filter it has had
 * since 5.8, and to leave this plugin out of what it asks WordPress.org: a
 * stranger registering the same name in the directory can no longer hand a
 * site their plugin as our update.
 *
 * The product site publishes one small JSON file next to each package. It is
 * written from the package itself, so the two cannot disagree.
 *
 * ## What it sends
 *
 * A request for that JSON file, and nothing about the site: WordPress would
 * put the site's address in the User-Agent, so the request carries one of its
 * own with the plugin's name and version only.
 *
 * ## Switching it off
 *
 * A site that wants no request at all to the product site adds one line to
 * wp-config.php:
 *
 *     define( 'OXYWP_DISABLE_UPDATE_CHECKS', true );
 *
 * It covers every plugin of the family, and from then on new versions are
 * installed by hand.
 *
 * ## Why the download is taken over
 *
 * The package is compared with the SHA-256 the product site published before
 * WordPress unpacks it. Between the server and a site there can be a proxy, a
 * cache holding the previous file, or a connection that truncates: a package
 * that arrived half-way, unpacked into `wp-content`, is a broken site with no
 * message saying why.
 *
 * ## WordPress.org
 *
 * The directory does not allow a plugin to update from anywhere else. The
 * build for the directory leaves this file and the `Update URI` header out;
 * the main file loads it only when it is there.
 */

/**
 * The plugin's directory name, and the name of its package on the product site.
 */
const SLUG = 'oxyprofit-for-woocommerce';

/**
 * The plugin's main file, next to this one.
 */
const MAIN_FILE = 'oxyprofit-for-woocommerce.php';

/**
 * The host named by the `Update URI` header: WordPress builds the hook from it.
 */
const HOST = 'oxywp.com';

/**
 * Where the product site says which version is current.
 */
const MANIFEST = 'https://oxywp.com/downloads/oxyprofit-for-woocommerce.json';

/**
 * How long an answer is kept: twelve hours.
 *
 * WordPress itself asks twice a day; this only spares the product site the
 * repeated questions of a screen that is reloaded.
 */
const KEEP = 43200;

/**
 * How long "the product site did not answer" is kept: one hour.
 */
const KEEP_FAILURE = 3600;

/**
 * The most a manifest may weigh: 256 KB.
 *
 * A real one is two or three. The ceiling is there so that a server answering
 * with something else, however large, cannot make a site run out of memory
 * while it checks for updates.
 */
const MAX_BYTES = 262144;

/**
 * Hook up.
 *
 * @return void
 */
function register(): void {
	// One switch for the whole family, read here and not through a filter: a
	// filter added by a theme would arrive after this file has been loaded.
	if ( defined( 'OXYWP_DISABLE_UPDATE_CHECKS' ) && OXYWP_DISABLE_UPDATE_CHECKS ) {
		return;
	}

	add_filter( 'update_plugins_' . HOST, __NAMESPACE__ . '\\offer', 10, 3 );
	add_filter( 'plugins_api', __NAMESPACE__ . '\\details', 10, 3 );
	add_filter( 'upgrader_pre_download', __NAMESPACE__ . '\\download', 10, 4 );

	// After an update the kept answer may describe the version just replaced.
	add_action( 'upgrader_process_complete', __NAMESPACE__ . '\\forget', 10, 0 );
}

/**
 * This plugin as WordPress names it: `directory/file.php`.
 *
 * @return string
 */
function plugin_file(): string {
	return plugin_basename( __DIR__ . '/' . MAIN_FILE );
}

/**
 * The address of the manifest.
 *
 * Filterable so that a test site can point at a manifest of its own. Anything
 * that is not an https address falls back to the real one.
 *
 * @return string
 */
function manifest_url(): string {
	/**
	 * Filters the address this plugin asks for its current version.
	 *
	 * @param string $url The address of the JSON manifest.
	 */
	$url = apply_filters( 'oxyprofit_self_update_manifest', MANIFEST );

	if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) ) {
		return MANIFEST;
	}

	return $url;
}

/**
 * The version installed, read from the main file's header.
 *
 * @return string
 */
function installed_version(): string {
	$data = get_file_data( __DIR__ . '/' . MAIN_FILE, array( 'Version' => 'Version' ) );

	return isset( $data['Version'] ) ? (string) $data['Version'] : '';
}

/**
 * What the product site says, or null when it says nothing usable.
 *
 * @param bool $fresh Ask again even if an answer is being kept.
 * @return array<string, string>|null
 */
function manifest( bool $fresh = false ): ?array {
	$kept = get_transient( 'oxyprofit_self_update' );

	if ( ! $fresh && is_array( $kept ) && isset( $kept['url'] ) && manifest_url() === $kept['url'] ) {
		return isset( $kept['data'] ) && is_array( $kept['data'] ) ? $kept['data'] : null;
	}

	$data = fetch( manifest_url() );

	// "No answer" is kept too, for a shorter time, or a product site that is
	// down would be asked again on every pass.
	set_transient(
		'oxyprofit_self_update',
		array(
			'url'  => manifest_url(),
			'data' => $data,
		),
		null === $data ? KEEP_FAILURE : KEEP
	);

	return $data;
}

/**
 * How this plugin signs what it asks the product site.
 *
 * WordPress's own User-Agent carries the site's address. Neither the question
 * "is there a newer version" nor the download of the package has any reason to
 * say which site is asking: the plugin's name and its version are enough.
 *
 * @return string
 */
function user_agent(): string {
	return 'OxyWP-Updater/1 (' . SLUG . '/' . installed_version() . ')';
}

/**
 * Ask the product site.
 *
 * @param string $url The address of the manifest.
 * @return array<string, string>|null
 */
function fetch( string $url ): ?array {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'             => 10,
			// No more than a manifest can be. What is cut off is no longer JSON,
			// and reads as no answer.
			'limit_response_size' => MAX_BYTES,
			'redirection'         => 3,
			'user-agent'          => user_agent(),
			'headers'             => array( 'Accept' => 'application/json' ),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	return validate( json_decode( (string) wp_remote_retrieve_body( $response ), true ), $url );
}

/**
 * Keep only a manifest that can be trusted to describe this plugin.
 *
 * A page that is not the manifest — an error page, a bot check, a manifest of
 * another plugin — must read as "no answer", never as an update.
 *
 * @param mixed  $data What the product site returned, decoded.
 * @param string $url  The address it was asked at.
 * @return array<string, string>|null
 */
function validate( $data, string $url ): ?array {
	if ( ! is_array( $data ) || ! isset( $data['slug'] ) || SLUG !== $data['slug'] ) {
		return null;
	}

	$version = isset( $data['version'] ) && is_string( $data['version'] ) ? $data['version'] : '';
	$package = isset( $data['package'] ) && is_string( $data['package'] ) ? $data['package'] : '';
	$sha256  = isset( $data['sha256'] ) && is_string( $data['sha256'] ) ? strtolower( $data['sha256'] ) : '';

	if ( ! is_version( $version ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
		return null;
	}

	// The package must come from where the manifest came from, over https. A
	// manifest that sends the download somewhere else is not ours.
	$from = wp_parse_url( $url, PHP_URL_HOST );
	$to   = wp_parse_url( $package, PHP_URL_HOST );

	if ( 0 !== strpos( $package, 'https://' ) || ! is_string( $from ) || $from !== $to ) {
		return null;
	}

	$clean = array(
		'version' => $version,
		'package' => $package,
		'sha256'  => $sha256,
	);

	foreach ( array( 'requires', 'requires_php', 'tested' ) as $key ) {
		$clean[ $key ] = isset( $data[ $key ] ) && is_string( $data[ $key ] ) && is_version( $data[ $key ] ) ? $data[ $key ] : '';
	}

	foreach ( array( 'name', 'homepage', 'released', 'changelog' ) as $key ) {
		$clean[ $key ] = isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	return $clean;
}

/**
 * Whether a string is a version number and nothing else.
 *
 * @param string $value The string.
 * @return bool
 */
function is_version( string $value ): bool {
	return 1 === preg_match( '/^\d+(\.\d+){0,3}$/', $value );
}

/**
 * Tell WordPress which version the product site has.
 *
 * WordPress compares it with the installed one itself, and files the answer
 * under "update available" or "up to date".
 *
 * @param mixed  $update      What another callback already answered, or false.
 * @param mixed  $plugin_data The plugin's headers.
 * @param string $plugin_file The plugin being asked about.
 * @return mixed
 */
function offer( $update, $plugin_data, $plugin_file ) {
	unset( $plugin_data );

	// The hook is shared by every plugin whose `Update URI` names this host.
	if ( plugin_file() !== $plugin_file ) {
		return $update;
	}

	$new = manifest();

	if ( null === $new ) {
		return $update;
	}

	return array(
		'slug'         => SLUG,
		'version'      => $new['version'],
		'url'          => '' !== $new['homepage'] ? $new['homepage'] : 'https://oxywp.com/plugins/' . SLUG . '/',
		'package'      => $new['package'],
		'tested'       => $new['tested'],
		'requires'     => $new['requires'],
		// Without this WordPress has nothing to compare the site's PHP with.
		'requires_php' => $new['requires_php'],
	);
}

/**
 * The card behind "View details".
 *
 * @param mixed  $result What WordPress would have shown.
 * @param string $action The action asked for.
 * @param mixed  $args   The arguments.
 * @return mixed
 */
function details( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || SLUG !== $args->slug ) {
		return $result;
	}

	$new = manifest();

	if ( null === $new ) {
		return $result;
	}

	$data = get_file_data( __DIR__ . '/' . MAIN_FILE, array( 'Name' => 'Plugin Name' ) );
	$name = '' !== $new['name'] ? $new['name'] : (string) $data['Name'];
	$home = '' !== $new['homepage'] ? $new['homepage'] : 'https://oxywp.com/plugins/' . SLUG . '/';

	return (object) array(
		'name'          => $name,
		'slug'          => SLUG,
		'version'       => $new['version'],
		'author'        => '<a href="https://oxysoft.it/">Oxysoft</a>',
		'homepage'      => $home,
		'requires'      => $new['requires'],
		'tested'        => $new['tested'],
		'requires_php'  => $new['requires_php'],
		'last_updated'  => $new['released'],
		'download_link' => $new['package'],
		'sections'      => array(
			'changelog' => wp_kses_post( $new['changelog'] ),
		),
	);
}

/**
 * Download the package and check it before WordPress unpacks it.
 *
 * Steps in only when this plugin is the one being updated: any other package
 * passes straight through.
 *
 * @param mixed $reply      What WordPress would pass on (false = download it yourself).
 * @param mixed $package    The package address.
 * @param mixed $upgrader   Who is upgrading.
 * @param mixed $hook_extra What is being upgraded.
 * @return mixed The downloaded file's path, a WP_Error, or what was passed in.
 */
function download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
	unset( $upgrader );

	if ( false !== $reply || ! is_string( $package ) ) {
		return $reply;
	}

	if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || plugin_file() !== $hook_extra['plugin'] ) {
		return $reply;
	}

	// Asked again now: the answer that was kept can name a package that has
	// been replaced since, and its checksum would no longer match.
	$new = manifest( true );

	if ( null === $new ) {
		return new \WP_Error(
			'oxyprofit_self_update_unverified',
			__( 'The update could not be checked against the published checksum, so it was not installed. Try again later.', 'oxyprofit-for-woocommerce' )
		);
	}

	// download_url() takes no arguments of its own, and WordPress would sign the
	// request with the site's address. The header is replaced for this one
	// address, and the filter is gone as soon as the download returns.
	$package = $new['package'];
	$quiet   = static function ( array $args, string $url ) use ( $package ): array {
		if ( $url === $package ) {
			$args['user-agent'] = user_agent();
		}

		return $args;
	};

	add_filter( 'http_request_args', $quiet, 10, 2 );

	$file = download_url( $package, 300 );

	remove_filter( 'http_request_args', $quiet, 10 );

	if ( is_wp_error( $file ) ) {
		return $file;
	}

	$actual = hash_file( 'sha256', $file );

	if ( ! is_string( $actual ) || ! hash_equals( $new['sha256'], $actual ) ) {
		// The wrong file does not stay around: WordPress's temporary directory
		// does not empty itself in useful time.
		wp_delete_file( $file );

		return new \WP_Error(
			'oxyprofit_self_update_checksum',
			__( 'The update package does not match its published checksum, so it was not installed. Try again later; if it happens again, download the plugin from oxywp.com.', 'oxyprofit-for-woocommerce' )
		);
	}

	return $file;
}

/**
 * Throw the kept answer away.
 *
 * @return void
 */
function forget(): void {
	delete_transient( 'oxyprofit_self_update' );
}
