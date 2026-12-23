<?php
/**
 * Plugin discovery and GitHub request helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Discover installed plugins with a GitHub URI, keyed by their plugin file.
 *
 * @return array Plugin names, versions, repository URIs and update settings.
 */
function gu_get_github_supported_plugins() {
    if ( ! function_exists( 'get_plugins' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    $github_plugins = array();
    foreach ( get_plugins() as $plugin_file => $plugin_data ) {
        if ( empty( $plugin_data['GitHub Plugin URI'] ) ) {
            continue;
        }

        $github_plugins[ $plugin_file ] = array(
            'name'         => $plugin_data['Name'] ?? '',
            'version'      => $plugin_data['Version'] ?? '',
            'uri'          => esc_url_raw( $plugin_data['GitHub Plugin URI'] ),
            'source_type'  => ! empty( $plugin_data['GitHub Updater Source'] ) ? strtolower( sanitize_text_field( $plugin_data['GitHub Updater Source'] ) ) : 'tags',
            'subdirectory' => ! empty( $plugin_data['GitHub Plugin Subdirectory'] ) ? trim( sanitize_text_field( $plugin_data['GitHub Plugin Subdirectory'] ), '/' ) : '',
        );
    }

    return $github_plugins;
}

/**
 * Accept only HTTPS GitHub repository URLs and extract their owner and name.
 *
 * @param string $url Repository URL, optionally ending in .git.
 * @return array|false Repository metadata, or false for an invalid URL.
 */
function gu_parse_github_url( $url ) {
    $parts = wp_parse_url( $url );
    if ( ! is_array( $parts ) || strtolower( $parts['scheme'] ?? '' ) !== 'https'
        || strtolower( $parts['host'] ?? '' ) !== 'github.com'
        || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] )
        || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
        return false;
    }

    $path = trim( $parts['path'] ?? '', '/' );
    if ( str_ends_with( $path, '.git' ) ) {
        $path = substr( $path, 0, -4 );
    }
    if ( ! preg_match( '~^([A-Za-z0-9][A-Za-z0-9-]{0,38})/([A-Za-z0-9_.-]+)$~D', $path, $matches )
        || in_array( $matches[2], array( '.', '..' ), true ) ) {
        return false;
    }

    return array( 'org_name' => $matches[1], 'repo_name' => $matches[2] );
}

/**
 * Check repository ownership against the configured, case-insensitive allowlist.
 *
 * @param array $repo_meta Metadata returned by gu_parse_github_url().
 * @return bool Whether updates from this owner are allowed.
 */
function gu_is_allowed_owner( $repo_meta ) {
    $allowed = get_option( 'gu_allowed_orgs', array() );
    if ( ! is_array( $allowed ) ) {
        return false;
    }
    foreach ( $allowed as $owner ) {
        if ( is_string( $owner ) && strcasecmp( $owner, $repo_meta['org_name'] ) === 0 ) {
            return true;
        }
    }
    return false;
}

/**
 * Isolate cached metadata by plugin, repository and update source.
 *
 * @param string $plugin_slug Plugin file relative to the plugins directory.
 * @param array  $plugin_info Discovered plugin settings.
 * @return string WordPress transient key.
 */
function gu_release_cache_key( $plugin_slug, $plugin_info ) {
    return 'gu_gh_v2_' . md5( $plugin_slug . '|' . $plugin_info['uri'] . '|' . $plugin_info['source_type'] );
}

/**
 * Build GitHub API arguments with the owner's token and redirects disabled.
 *
 * @param string $owner GitHub repository owner.
 * @return array WordPress HTTP request arguments.
 */
function gu_get_github_api_args( $owner ) {
    $args = array(
        'headers' => array(
            'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
            'Accept'     => 'application/vnd.github+json',
        ),
        'timeout' => 10,
        'redirection' => 0,
    );
    $tokens = get_option( 'gu_github_owner_tokens', array() );
    $token = is_array( $tokens ) ? ( $tokens[ strtolower( $owner ) ] ?? '' ) : '';
    if ( is_string( $token ) && '' !== trim( $token ) ) {
        $args['headers']['Authorization'] = 'Bearer ' . trim( $token );
    }
    return $args;
}
