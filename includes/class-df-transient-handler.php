<?php
/**
 * GitHub update metadata and package downloads.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'site_transient_update_plugins', 'gu_github_release_updater' );
add_filter( 'plugins_api', 'gu_inject_plugin_details', 20, 3 );
add_filter( 'upgrader_pre_download', 'gu_download_github_package', 10, 4 );

/**
 * Normalize a version-like GitHub tag for PHP version comparisons.
 *
 * @param mixed $tag Tag name, optionally prefixed with v.
 * @return string|false Normalized version, or false for an unsupported tag.
 */
function gu_version_from_tag( $tag ) {
    if ( ! is_string( $tag ) || ! preg_match( '/^v?(\d+(?:\.\d+)*(?:[-._]?[a-zA-Z][a-zA-Z0-9._-]*)?)$/D', $tag, $matches ) ) {
        return false;
    }
    return $matches[1];
}

/**
 * Fetch and cache the latest release or highest version-like tag.
 *
 * Tag searches are limited to 50 pages; an incomplete search is an error.
 * Successful results are cached for 12 hours and errors for one hour.
 *
 * @param string $plugin_slug Plugin file relative to the plugins directory.
 * @param array  $plugin_info Discovered plugin settings.
 * @return object|WP_Error Release metadata with a tag_name, or a request error.
 */
function gu_get_release_data( $plugin_slug, $plugin_info ) {
    $repo = gu_parse_github_url( $plugin_info['uri'] );
    if ( ! $repo || ! in_array( $plugin_info['source_type'], array( 'tags', 'release' ), true ) ) {
        return new WP_Error( 'gu_invalid_repository', 'Invalid GitHub repository or update source.' );
    }

    $key = gu_release_cache_key( $plugin_slug, $plugin_info );
    $cached = get_transient( $key );
    if ( false !== $cached ) {
        return $cached;
    }

    $base = 'https://api.github.com/repos/' . $repo['org_name'] . '/' . $repo['repo_name'];
    $result = new WP_Error( 'gu_invalid_metadata', 'GitHub returned invalid or unsupported update metadata.' );
    $best_version = false;
    for ( $page = 1; $page <= 50; $page++ ) {
        $url = $base . ( 'release' === $plugin_info['source_type'] ? '/releases/latest' : '/tags?per_page=100&page=' . $page );
        $response = wp_safe_remote_get( $url, gu_get_github_api_args( $repo['org_name'] ) );
        if ( is_wp_error( $response ) ) {
            $result = new WP_Error( 'gu_github_request_failed', 'Could not contact the GitHub API.' );
            break;
        }
        if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
            $result = new WP_Error( 'gu_github_request_failed', 'GitHub API returned HTTP ' . wp_remote_retrieve_response_code( $response ) . '.' );
            break;
        }
        $data = json_decode( wp_remote_retrieve_body( $response ) );
        if ( 'release' === $plugin_info['source_type'] ) {
            if ( is_object( $data ) && false !== gu_version_from_tag( $data->tag_name ?? null ) ) {
                $result = $data;
            }
            break;
        }
        if ( ! is_array( $data ) ) {
            $result = new WP_Error( 'gu_invalid_metadata', 'GitHub returned invalid tag metadata.' );
            break;
        }
        foreach ( $data as $tag ) {
            $version = is_object( $tag ) ? gu_version_from_tag( $tag->name ?? null ) : false;
            if ( false !== $version && ( false === $best_version || version_compare( $version, $best_version, '>' ) ) ) {
                $best_version = $version;
                $result = (object) array( 'tag_name' => $tag->name );
            }
        }
        if ( count( $data ) < 100 ) {
            break;
        }
        if ( 50 === $page ) {
            $result = new WP_Error( 'gu_too_many_tags', 'The repository has too many tags to check safely.' );
        }
    }

    set_transient( $key, $result, is_wp_error( $result ) ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS );
    return $result;
}

/**
 * Build the API download URL for a tag or an unambiguous release ZIP.
 *
 * Release assets prefer the plugin directory name, then the repository name;
 * otherwise exactly one ZIP must be present.
 *
 * @param string $plugin_slug Plugin file relative to the plugins directory.
 * @param array  $plugin_info Discovered plugin settings.
 * @param object $release     Cached tag or release metadata.
 * @return string|WP_Error GitHub API package URL, or an asset selection error.
 */
function gu_get_package_url( $plugin_slug, $plugin_info, $release ) {
    $repo = gu_parse_github_url( $plugin_info['uri'] );
    if ( ! $repo || ! is_object( $release ) || false === gu_version_from_tag( $release->tag_name ?? null ) ) {
        return new WP_Error( 'gu_invalid_package', 'Invalid GitHub package metadata.' );
    }
    $base = 'https://api.github.com/repos/' . $repo['org_name'] . '/' . $repo['repo_name'];
    if ( 'tags' === $plugin_info['source_type'] ) {
        return $base . '/zipball/' . rawurlencode( $release->tag_name );
    }
    if ( 'release' !== $plugin_info['source_type'] || empty( $release->assets ) || ! is_array( $release->assets ) ) {
        return new WP_Error( 'gu_missing_asset', 'The release has no ZIP asset.' );
    }

    $zips = array();
    foreach ( $release->assets as $asset ) {
        if ( is_object( $asset ) && isset( $asset->name, $asset->id ) && is_string( $asset->name )
            && str_ends_with( strtolower( $asset->name ), '.zip' ) && ctype_digit( (string) $asset->id ) ) {
            $zips[] = $asset;
        }
    }
    $preferred = array_unique( array( strtolower( dirname( $plugin_slug ) . '.zip' ), strtolower( $repo['repo_name'] . '.zip' ) ) );
    foreach ( $preferred as $name ) {
        $matches = array_values( array_filter( $zips, static function( $asset ) use ( $name ) {
            return strtolower( $asset->name ) === $name;
        } ) );
        if ( 1 === count( $matches ) ) {
            return $base . '/releases/assets/' . $matches[0]->id;
        }
        if ( count( $matches ) > 1 ) {
            return new WP_Error( 'gu_ambiguous_asset', 'Multiple release assets match the plugin ZIP name.' );
        }
    }
    if ( 1 === count( $zips ) ) {
        return $base . '/releases/assets/' . $zips[0]->id;
    }
    return new WP_Error( 'gu_ambiguous_asset', 'Select a release containing one ZIP or a ZIP named after the plugin or repository.' );
}

/**
 * Add allowed GitHub updates to WordPress's plugin-update transient.
 *
 * An existing provider's update is retained when it is at least as recent.
 *
 * @param mixed $transient WordPress plugin-update transient.
 * @return mixed The modified transient, or the original value.
 */
function gu_github_release_updater( $transient ) {
    if ( ! is_object( $transient ) || ! isset( $transient->checked ) || ! is_array( $transient->checked ) ) {
        return $transient;
    }
    $plugins = gu_get_github_supported_plugins();
    foreach ( $transient->checked as $slug => $current_version ) {
        if ( ! isset( $plugins[ $slug ] ) ) {
            continue;
        }
        $info = $plugins[ $slug ];
        $repo = gu_parse_github_url( $info['uri'] );
        if ( ! $repo || ! gu_is_allowed_owner( $repo ) ) {
            continue;
        }
        $release = gu_get_release_data( $slug, $info );
        if ( is_wp_error( $release ) ) {
            continue;
        }
        $version = gu_version_from_tag( $release->tag_name );
        $package = gu_get_package_url( $slug, $info, $release );
        if ( is_wp_error( $package ) ) {
            continue;
        }
        $update = (object) array(
            'id'          => 'https://github.com/' . $repo['org_name'] . '/' . $repo['repo_name'],
            'slug'        => dirname( $slug ),
            'plugin'      => $slug,
            'new_version' => $version,
            'url'         => 'https://github.com/' . $repo['org_name'] . '/' . $repo['repo_name'],
            'package'     => $package,
        );
        $existing = $transient->response[ $slug ] ?? null;
        if ( version_compare( $current_version, $version, '<' )
            && ( ! is_object( $existing ) || empty( $existing->new_version ) || version_compare( $existing->new_version, $version, '<' ) ) ) {
            $transient->response[ $slug ] = $update;
            unset( $transient->no_update[ $slug ] );
        } elseif ( ! isset( $transient->response[ $slug ] ) ) {
            $transient->no_update[ $slug ] = $update;
        }
    }
    return $transient;
}

/**
 * Supply GitHub release information to the WordPress plugin-details modal.
 *
 * @param mixed  $result Existing plugin API result.
 * @param string $action Requested plugin API action.
 * @param mixed  $args   Plugin API arguments, including the plugin slug.
 * @return mixed GitHub details for an allowed plugin, or the original result.
 */
function gu_inject_plugin_details( $result, $action, $args ) {
    if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) ) {
        return $result;
    }
    foreach ( gu_get_github_supported_plugins() as $slug => $info ) {
        $repo = gu_parse_github_url( $info['uri'] );
        if ( dirname( $slug ) !== $args->slug || ! $repo || ! gu_is_allowed_owner( $repo ) ) {
            continue;
        }
        $release = gu_get_release_data( $slug, $info );
        if ( is_wp_error( $release ) ) {
            return $result;
        }
        $details = (object) array(
            'name'     => esc_html( $info['name'] ),
            'slug'     => $args->slug,
            'version'  => gu_version_from_tag( $release->tag_name ),
            'homepage' => $info['uri'],
            'external' => true,
            'sections' => array(
                'description' => sprintf( 'Managed via GitHub: %s', esc_html( $info['uri'] ) ),
                'changelog'   => ! empty( $release->body ) && is_string( $release->body ) ? nl2br( esc_html( $release->body ) ) : 'See GitHub for release details.',
            ),
        );
        return $details;
    }
    return $result;
}

/**
 * Download a verified GitHub package for the WordPress upgrader.
 *
 * Only the initial API request receives credentials. Redirects are checked
 * individually, and successful downloads are marked for archive selection.
 *
 * @param mixed  $reply      Existing pre-download result.
 * @param string $package    Requested package URL.
 * @param object $upgrader   Current WordPress upgrader.
 * @param array  $hook_extra Upgrade context, including the plugin file.
 * @return mixed Temporary file path, WP_Error, or the original result.
 */
function gu_download_github_package( $reply, $package, $upgrader, $hook_extra ) {
    if ( ! is_object( $upgrader ) || empty( $hook_extra['plugin'] ) ) {
        return $reply;
    }
    $slug = $hook_extra['plugin'];
    unset( $GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ][ $slug ] );
    if ( false !== $reply ) {
        return $reply;
    }
    $plugins = gu_get_github_supported_plugins();
    if ( ! isset( $plugins[ $slug ] ) ) {
        return $reply;
    }
    $info = $plugins[ $slug ];
    $repo = gu_parse_github_url( $info['uri'] );
    if ( ! $repo || ! gu_is_allowed_owner( $repo ) ) {
        return $reply;
    }
    $base = 'https://api.github.com/repos/' . $repo['org_name'] . '/' . $repo['repo_name'] . '/';
    if ( ! is_string( $package ) || ! str_starts_with( $package, $base ) ) {
        return $reply;
    }
    $release = gu_get_release_data( $slug, $info );
    if ( is_wp_error( $release ) ) {
        return $release;
    }
    $expected = gu_get_package_url( $slug, $info, $release );
    if ( is_wp_error( $expected ) ) {
        return $expected;
    }
    if ( $package !== $expected ) {
        return new WP_Error( 'gu_stale_package', 'The GitHub update has changed. Refresh updates and try again.' );
    }

    $file = wp_tempnam( 'gu-package.zip' );
    if ( ! $file ) {
        return new WP_Error( 'gu_temp_file', 'Could not create a temporary download file.' );
    }
    $url = $package;
    $hosts = array( 'api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' );
    for ( $redirects = 0; $redirects <= 5; $redirects++ ) {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || strtolower( $parts['scheme'] ?? '' ) !== 'https'
            || ! in_array( strtolower( $parts['host'] ?? '' ), $hosts, true )
            || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
            wp_delete_file( $file );
            return new WP_Error( 'gu_unsafe_redirect', 'GitHub returned an unsafe download URL.' );
        }
        // Never forward the API token to a redirect destination.
        $args = 0 === $redirects ? gu_get_github_api_args( $repo['org_name'] ) : array( 'headers' => array( 'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) ) );
        $args['headers']['Accept'] = 'application/octet-stream';
        $args['timeout'] = 300;
        $args['redirection'] = 0;
        $args['stream'] = true;
        $args['filename'] = $file;
        $response = wp_safe_remote_get( $url, $args );
        if ( is_wp_error( $response ) ) {
            wp_delete_file( $file );
            return new WP_Error( 'gu_download_failed', 'GitHub package download failed: ' . $response->get_error_message() );
        }
        $status = wp_remote_retrieve_response_code( $response );
        if ( 200 === $status && filesize( $file ) > 0 ) {
            $GLOBALS['gu_managed_downloads'][ spl_object_id( $upgrader ) ][ $slug ] = gu_version_from_tag( $release->tag_name );
            return $file;
        }
        if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) && $redirects < 5 ) {
            $url = wp_remote_retrieve_header( $response, 'location' );
            continue;
        }
        wp_delete_file( $file );
        return new WP_Error( 'gu_download_failed', 'GitHub package download returned HTTP ' . $status . '.' );
    }
    wp_delete_file( $file );
    return new WP_Error( 'gu_download_failed', 'Too many GitHub download redirects.' );
}
