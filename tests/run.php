<?php

/** Standalone regression tests with minimal WordPress and filesystem doubles. */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

/** Retain error messages for assertions without loading WordPress. */
class WP_Error {
    private $message;
    /** Store the message; these tests do not inspect the error code. */
    public function __construct( $code, $message ) { $this->message = $message; }
    /** Return the message exposed by the WordPress error interface. */
    public function get_error_message() { return $this->message; }
}

$GLOBALS['filters'] = array();
$GLOBALS['options'] = array( 'gu_allowed_orgs' => array( 'owner' ), 'gu_github_api_token' => 'test-token' );
$GLOBALS['transients'] = array();
$GLOBALS['plugins'] = array(
    'plugin/plugin.php' => array(
        'Name' => 'Plugin',
        'Version' => '1.0.0',
        'GitHub Plugin URI' => 'https://github.com/owner/repo',
        'GitHub Updater Source' => 'tags',
    ),
);
$GLOBALS['requests'] = array();
$GLOBALS['responses'] = array();

/** Record registered callbacks so tests can inspect their hook names. */
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['filters'][ $hook ][] = $callback; }
/** Return the installed plugin fixtures. */
function get_plugins() { return $GLOBALS['plugins']; }
/** Leave fixture URLs unchanged; URL validation is exercised by the updater. */
function esc_url_raw( $value ) { return $value; }
/** Escape HTML in plugin-detail fixtures. */
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
/** Approximate text sanitization for the fixture headers. */
function sanitize_text_field( $value ) { return trim( $value ); }
/** Parse fixture URLs with PHP's URL parser. */
function wp_parse_url( $url ) { return parse_url( $url ); }
/** Read an option from the in-memory fixture store. */
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
/** Use a fixed WordPress version in request headers. */
function get_bloginfo( $key ) { return '6.8'; }
/** Read cached metadata without simulating expiration. */
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
/** Cache metadata in memory; expiration is not simulated. */
function set_transient( $key, $value, $expiration ) { $GLOBALS['transients'][ $key ] = $value; }
/** Recognize errors produced by the test double. */
function is_wp_error( $value ) { return $value instanceof WP_Error; }
/** Consume a queued HTTP response and emulate streamed downloads. */
function wp_safe_remote_get( $url, $args ) {
    $GLOBALS['requests'][] = array( $url, $args );
    if ( empty( $GLOBALS['responses'] ) ) {
        throw new RuntimeException( 'Unexpected HTTP request: ' . $url );
    }
    $response = array_shift( $GLOBALS['responses'] );
    if ( ! empty( $args['stream'] ) ) {
        file_put_contents( $args['filename'], $response['body'] ?? '' );
    }
    return $response;
}
/** Extract the response status from a queued fixture. */
function wp_remote_retrieve_response_code( $response ) { return $response['status']; }
/** Extract the response body from a queued fixture. */
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
/** Extract a response header from a queued fixture. */
function wp_remote_retrieve_header( $response, $name ) { return $response['headers'][ $name ] ?? ''; }
/** Create a real temporary file for download and header tests. */
function wp_tempnam( $filename ) { return tempnam( sys_get_temp_dir(), 'gu-test-' ); }
/** Remove a temporary file created by the test double. */
function wp_delete_file( $filename ) { unlink( $filename ); }
/** Normalize fixture paths to one trailing slash. */
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
/** Normalize fixture paths without trailing slashes. */
function untrailingslashit( $path ) { return rtrim( $path, '/\\' ); }
/** Generate distinct staging suffixes during this test run. */
function wp_unique_id() { static $id = 0; return (string) ++$id; }
/** Read the plugin header fields used by archive validation. */
function get_plugin_data( $file, $markup, $translate ) {
    $contents = file_get_contents( $file );
    $data = array();
    foreach ( array( 'Name' => 'Plugin Name', 'Version' => 'Version', 'RequiresWP' => 'Requires at least', 'RequiresPHP' => 'Requires PHP' ) as $key => $header ) {
        preg_match( '/^\s*\*?\s*' . preg_quote( $header, '/' ) . ':\s*(.*)$/m', $contents, $matches );
        $data[ $key ] = $matches[1] ?? '';
    }
    return $data;
}
/** Compare plugin requirements with the fixture WordPress version. */
function is_wp_version_compatible( $version ) { return '' === $version || version_compare( '6.8', $version, '>=' ); }
/** Compare plugin requirements with the PHP running the tests. */
function is_php_version_compatible( $version ) { return '' === $version || version_compare( PHP_VERSION, $version, '>=' ); }

require dirname( __DIR__ ) . '/includes/functions.php';
require dirname( __DIR__ ) . '/includes/class-df-transient-handler.php';
require dirname( __DIR__ ) . '/includes/class-df-zip-handler.php';

/** Fail immediately with context when a regression assertion is false. */
function check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

/** Model the filesystem operations used while selecting an archive source. */
class TestFilesystem {
    public $paths;
    public $contents = "<?php\n/*\n * Plugin Name: Plugin\n * Version: 1.10.0\n */";
    /** Initialize the path-to-type fixture map. */
    public function __construct( $paths ) { $this->paths = $paths; }
    /** Check whether the normalized fixture path exists. */
    public function exists( $path ) { return isset( $this->paths[ untrailingslashit( $path ) ] ); }
    /** Check whether the fixture path represents a directory. */
    public function is_dir( $path ) { return 'dir' === ( $this->paths[ untrailingslashit( $path ) ] ?? null ); }
    /** Check whether the fixture path represents a file. */
    public function is_file( $path ) { return 'file' === ( $this->paths[ untrailingslashit( $path ) ] ?? null ); }
    /** Return shared fixture contents for an existing file. */
    public function get_contents( $path ) { return $this->is_file( $path ) ? $this->contents : false; }
    /** Add a directory to the in-memory fixture map. */
    public function mkdir( $path ) { $this->paths[ untrailingslashit( $path ) ] = 'dir'; return true; }
    /** List immediate fixture children in WordPress's directory-list shape. */
    public function dirlist( $path, $include_hidden ) {
        $prefix = trailingslashit( $path );
        $files = array();
        foreach ( $this->paths as $name => $type ) {
            if ( str_starts_with( $name, $prefix ) && ! str_contains( substr( $name, strlen( $prefix ) ), '/' ) ) {
                $files[] = array( 'name' => substr( $name, strlen( $prefix ) ) );
            }
        }
        return $files;
    }
    /** Move a fixture path and its descendants without overwriting a destination. */
    public function move( $from, $to ) {
        $from = untrailingslashit( $from );
        $to = untrailingslashit( $to );
        if ( ! $this->exists( $from ) || $this->exists( $to ) ) {
            return false;
        }
        foreach ( $this->paths as $path => $type ) {
            if ( $path === $from || str_starts_with( $path, $from . '/' ) ) {
                $this->paths[ $to . substr( $path, strlen( $from ) ) ] = $type;
                unset( $this->paths[ $path ] );
            }
        }
        return true;
    }
}

check( ! isset( $GLOBALS['filters']['http_request_args'] ), 'Credentials must not be added to unrelated HTTP requests.' );
check( gu_parse_github_url( 'https://github.com/owner/repo.git' )['repo_name'] === 'repo', 'Valid repository rejected.' );
foreach ( array( 'http://github.com/owner/repo', 'https://github.com.evil.example/owner/repo', 'https://evil.example/owner/repo', 'https://github.com/owner/repo/extra', 'https://github.com/owner/repo?x=1', 'https://user@github.com/owner/repo' ) as $url ) {
    check( false === gu_parse_github_url( $url ), 'Invalid repository accepted: ' . $url );
}

$info = gu_get_github_supported_plugins()['plugin/plugin.php'];
$GLOBALS['responses'][] = array( 'status' => 200, 'body' => '[{"name":"v1.2.0"},{"name":"v1.10.0"},{"name":"not-a-version"}]' );
$release = gu_get_release_data( 'plugin/plugin.php', $info );
check( 'v1.10.0' === $release->tag_name, 'Tag versions were not compared correctly.' );
check( str_ends_with( $GLOBALS['requests'][0][0], '/tags?per_page=100&page=1' ), 'Tag source did not use the tags endpoint.' );
check( gu_get_release_data( 'plugin/plugin.php', $info ) === $release && 1 === count( $GLOBALS['requests'] ), 'Metadata was not cached.' );
check( str_ends_with( gu_get_package_url( 'plugin/plugin.php', $info, $release ), '/zipball/v1.10.0' ), 'Incorrect tag archive URL.' );
$tags = array_fill( 0, 100, array( 'name' => 'v1.0.0' ) );
$GLOBALS['responses'][] = array( 'status' => 200, 'body' => json_encode( $tags ) );
$GLOBALS['responses'][] = array( 'status' => 200, 'body' => '[{"name":"v3.0.0"}]' );
check( 'v3.0.0' === gu_get_release_data( 'other/plugin.php', $info )->tag_name, 'Later tag pages were not checked.' );
$GLOBALS['responses'][] = array( 'status' => 403 );
$failed = gu_get_release_data( 'restricted/plugin.php', $info );
$request_count = count( $GLOBALS['requests'] );
check( is_wp_error( $failed ) && gu_get_release_data( 'restricted/plugin.php', $info ) === $failed
    && $request_count === count( $GLOBALS['requests'] ), 'GitHub errors must be surfaced and cached.' );

$release_info = $info;
$release_info['source_type'] = 'release';
$GLOBALS['responses'][] = array( 'status' => 200, 'body' => '{"tag_name":"v2.0.0","assets":[]}' );
check( 'v2.0.0' === gu_get_release_data( 'plugin/plugin.php', $release_info )->tag_name, 'Release metadata was not read.' );
check( str_ends_with( end( $GLOBALS['requests'] )[0], '/releases/latest' ), 'Release source did not use the release endpoint.' );
$release_assets = (object) array( 'tag_name' => 'v2.0.0', 'assets' => array(
    (object) array( 'name' => 'unrelated.zip', 'id' => 11 ),
    (object) array( 'name' => 'plugin.zip', 'id' => 12 ),
) );
check( str_ends_with( gu_get_package_url( 'plugin/plugin.php', $release_info, $release_assets ), '/releases/assets/12' ), 'Preferred release asset was not selected.' );
$release_assets->assets = array( (object) array( 'name' => 'a.zip', 'id' => 1 ), (object) array( 'name' => 'b.zip', 'id' => 2 ) );
check( is_wp_error( gu_get_package_url( 'plugin/plugin.php', $release_info, $release_assets ) ), 'Ambiguous assets must fail.' );
$release_assets->assets = array();
check( is_wp_error( gu_get_package_url( 'plugin/plugin.php', $release_info, $release_assets ) ), 'Missing assets must not fall back to source.' );

$transient = (object) array( 'checked' => array( 'plugin/plugin.php' => '1.10.0' ), 'response' => array( 'plugin/plugin.php' => 'other-provider' ), 'no_update' => array() );
$transient = gu_github_release_updater( $transient );
check( 'other-provider' === $transient->response['plugin/plugin.php'], 'An existing provider update was removed.' );
$transient->checked['plugin/plugin.php'] = '1.0.0';
$transient = gu_github_release_updater( $transient );
check( '1.10.0' === $transient->response['plugin/plugin.php']->new_version, 'New GitHub update was not offered.' );
check( ! isset( $transient->response['plugin/plugin.php']->tested ), 'Unverified compatibility must not be asserted.' );
$details = gu_inject_plugin_details( false, 'plugin_information', (object) array( 'slug' => 'plugin' ) );
check( '1.10.0' === $details->version && ! isset( $details->tested ) && ! empty( $details->external ), 'Plugin details used invalid or fabricated metadata.' );
$transient->response['plugin/plugin.php'] = (object) array( 'new_version' => '3.0.0' );
check( '3.0.0' === gu_github_release_updater( $transient )->response['plugin/plugin.php']->new_version, 'A newer provider update was replaced.' );
$GLOBALS['options']['gu_allowed_orgs'] = array();
$transient->response = array();
check( empty( gu_github_release_updater( $transient )->response ), 'Updates must honor owner authorization.' );
$GLOBALS['options']['gu_allowed_orgs'] = array( 'owner' );

$package = gu_get_package_url( 'plugin/plugin.php', $info, $release );
$upgrader = new stdClass();
$extra = array( 'plugin' => 'plugin/plugin.php' );
$GLOBALS['requests'] = array();
$GLOBALS['responses'] = array(
    array( 'status' => 302, 'headers' => array( 'location' => 'https://codeload.github.com/owner/repo/zip' ) ),
    array( 'status' => 200, 'body' => 'archive-data' ),
);
$file = gu_download_github_package( false, $package, $upgrader, $extra );
check( is_string( $file ) && 'archive-data' === file_get_contents( $file ), 'Package download failed.' );
check( 'Bearer test-token' === $GLOBALS['requests'][0][1]['headers']['Authorization'], 'API request missing token.' );
check( ! isset( $GLOBALS['requests'][1][1]['headers']['Authorization'] ), 'Token was forwarded to a redirect.' );
check( 0 === $GLOBALS['requests'][0][1]['redirection'] && 0 === $GLOBALS['requests'][1][1]['redirection'], 'Automatic redirects must remain disabled.' );
wp_delete_file( $file );

$GLOBALS['requests'] = array();
$GLOBALS['responses'] = array( array( 'status' => 302, 'headers' => array( 'location' => 'https://github.com.evil.example/file' ) ) );
check( is_wp_error( gu_download_github_package( false, $package, $upgrader, $extra ) ), 'Unsafe redirect was accepted.' );
check( 1 === count( $GLOBALS['requests'] ), 'Unsafe redirect was requested.' );
check( false === gu_download_github_package( false, 'https://downloads.example/plugin.zip', $upgrader, $extra ), 'Unrelated package must remain with WordPress.' );

$GLOBALS['plugins']['plugin/plugin.php']['GitHub Plugin Subdirectory'] = 'nested/build';
$GLOBALS['wp_filesystem'] = new TestFilesystem( array(
    '/tmp/extract/plugin' => 'dir',
    '/tmp/extract/plugin/nested' => 'dir',
    '/tmp/extract/plugin/nested/build' => 'dir',
    '/tmp/extract/plugin/nested/build/plugin.php' => 'file',
) );
$GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ]['plugin/plugin.php'] = '1.10.0';
$source = gu_upgrader_source_selection( '/tmp/extract/plugin/', '/tmp/extract/', $upgrader, $extra );
check( '/tmp/extract/plugin/' === $source && $GLOBALS['wp_filesystem']->is_file( '/tmp/extract/plugin/plugin.php' ), 'Subdirectory was not safely moved when source matched destination.' );

$GLOBALS['plugins']['plugin/plugin.php']['GitHub Plugin Subdirectory'] = '../outside';
$GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ]['plugin/plugin.php'] = '1.10.0';
check( is_wp_error( gu_upgrader_source_selection( '/tmp/extract/plugin/', '/tmp/extract/', $upgrader, $extra ) ), 'Traversal subdirectory was accepted.' );
$GLOBALS['plugins']['plugin/plugin.php']['GitHub Plugin Subdirectory'] = 'missing';
$GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ]['plugin/plugin.php'] = '1.10.0';
check( is_wp_error( gu_upgrader_source_selection( '/tmp/extract/plugin/', '/tmp/extract/', $upgrader, $extra ) ), 'Missing subdirectory must fail.' );
check( '/tmp/extract/plugin/' === gu_upgrader_source_selection( '/tmp/extract/plugin/', '/tmp/extract/', $upgrader, $extra ), 'Unrelated upgrades must not be modified.' );
$GLOBALS['plugins']['plugin/plugin.php']['GitHub Plugin Subdirectory'] = '';
$GLOBALS['wp_filesystem']->contents = "<?php\n/*\n * Plugin Name: Plugin\n * Version: 1.10.0\n * Requires at least: 99.0\n */";
$GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ]['plugin/plugin.php'] = '1.10.0';
check( is_wp_error( gu_upgrader_source_selection( '/tmp/extract/plugin/', '/tmp/extract/', $upgrader, $extra ) ), 'Incompatible plugin requirements must fail before installation.' );

$GLOBALS['wp_filesystem'] = new TestFilesystem( array(
    '/tmp/extract' => 'dir',
    '/tmp/extract/plugin.php' => 'file',
    '/tmp/extract/includes' => 'dir',
    '/tmp/extract/includes/code.php' => 'file',
) );
$GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ]['plugin/plugin.php'] = '1.10.0';
$source = gu_upgrader_source_selection( '/tmp/extract/', '/tmp/extract/', $upgrader, $extra );
check( '/tmp/extract/plugin/' === $source && $GLOBALS['wp_filesystem']->is_file( '/tmp/extract/plugin/plugin.php' )
    && $GLOBALS['wp_filesystem']->is_file( '/tmp/extract/plugin/includes/code.php' ), 'Flat archives must be placed in the plugin directory.' );

echo "All regression checks passed.\n";
