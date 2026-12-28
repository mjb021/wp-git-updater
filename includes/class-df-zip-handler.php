<?php
/**
 * Select the plugin directory within GitHub update archives.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'upgrader_source_selection', 'gu_upgrader_source_selection', 10, 4 );

/**
 * Validate and select the installed plugin's directory in a GitHub archive.
 *
 * Only downloads marked by gu_download_github_package() are modified. The
 * selected plugin's version must match the update and its requirements must
 * be compatible with the current site.
 *
 * @param string|WP_Error $source        Extracted archive source or prior error.
 * @param string          $remote_source WordPress's archive working directory.
 * @param object          $upgrader      Current WordPress upgrader.
 * @param array           $hook_extra    Upgrade context, including the plugin file.
 * @return string|WP_Error Selected source directory or validation error.
 */
function gu_upgrader_source_selection( $source, $remote_source, $upgrader, $hook_extra ) {
    global $wp_filesystem;

    if ( is_wp_error( $source ) || ! is_object( $upgrader ) || empty( $hook_extra['plugin'] ) ) {
        return $source;
    }
    $slug = $hook_extra['plugin'];
    $id = spl_object_id( $upgrader );
    if ( ! isset( $GLOBALS['gu_managed_downloads'][ $id ][ $slug ] ) ) {
        return $source;
    }
    $expected_version = $GLOBALS['gu_managed_downloads'][ $id ][ $slug ];
    unset( $GLOBALS['gu_managed_downloads'][ $id ][ $slug ] );

    $plugins = gu_get_github_supported_plugins();
    if ( ! isset( $plugins[ $slug ] ) ) {
        return new WP_Error( 'gu_missing_plugin', 'The plugin being updated could not be found.' );
    }
    $dirname = dirname( $slug );
    if ( '.' === $dirname || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $dirname ) || '..' === $dirname ) {
        return new WP_Error( 'gu_invalid_plugin_path', 'GitHub updates require a plugin installed in its own directory.' );
    }
    $subdirectory = $plugins[ $slug ]['subdirectory'];
    if ( '' !== $subdirectory ) {
        foreach ( explode( '/', $subdirectory ) as $part ) {
            if ( ! preg_match( '/^[A-Za-z0-9._-]+$/D', $part ) || '.' === $part || '..' === $part ) {
                return new WP_Error( 'gu_invalid_subdirectory', 'The configured plugin subdirectory is invalid.' );
            }
        }
    }

    $source = trailingslashit( $source );
    $destination = trailingslashit( $remote_source ) . $dirname;
    $selected = $source . ( '' === $subdirectory ? '' : $subdirectory . '/' );
    $archive_root = basename( untrailingslashit( $source ) );
    if ( '' !== $subdirectory && ! $wp_filesystem->is_dir( $selected )
        && untrailingslashit( dirname( untrailingslashit( $source ) ) ) === untrailingslashit( $remote_source )
        && ( $subdirectory === $archive_root || str_starts_with( $subdirectory, $archive_root . '/' ) ) ) {
        $archive_entries = $wp_filesystem->dirlist( $remote_source, true );
        if ( is_array( $archive_entries ) && 1 === count( $archive_entries )
            && $archive_root === reset( $archive_entries )['name'] ) {
            // WordPress already selected the archive's single top-level directory.
            $subdirectory = ltrim( substr( $subdirectory, strlen( $archive_root ) ), '/' );
            $selected = $source . ( '' === $subdirectory ? '' : $subdirectory . '/' );
        }
    }
    if ( ! $wp_filesystem->is_dir( $selected ) ) {
        return new WP_Error( 'gu_missing_subdirectory', 'The configured plugin subdirectory was not found in the archive.' );
    }
    if ( ! $wp_filesystem->is_file( $selected . basename( $slug ) ) ) {
        return new WP_Error( 'gu_missing_plugin_file', 'The archive does not contain the installed plugin file in the selected directory.' );
    }
    // Copy the header locally because the WordPress filesystem may be remote.
    $contents = $wp_filesystem->get_contents( $selected . basename( $slug ) );
    $header_file = wp_tempnam( 'gu-plugin-header.php' );
    if ( false === $contents || ! $header_file ) {
        if ( $header_file ) {
            wp_delete_file( $header_file );
        }
        return new WP_Error( 'gu_plugin_header', 'Could not read the downloaded plugin header.' );
    }
    $written = file_put_contents( $header_file, substr( $contents, 0, 8192 ) );
    if ( false === $written ) {
        wp_delete_file( $header_file );
        return new WP_Error( 'gu_plugin_header', 'Could not inspect the downloaded plugin header.' );
    }
    $headers = get_plugin_data( $header_file, false, false );
    wp_delete_file( $header_file );
    if ( empty( $headers['Name'] ) || ! isset( $headers['Version'] ) || '' === $headers['Version']
        || 0 !== version_compare( $headers['Version'], $expected_version ) ) {
        return new WP_Error( 'gu_plugin_header', 'The downloaded plugin name or version does not match the update.' );
    }
    if ( ! is_wp_version_compatible( $headers['RequiresWP'] ) || ! is_php_version_compatible( $headers['RequiresPHP'] ) ) {
        return new WP_Error( 'gu_incompatible_plugin', 'The downloaded plugin requires a different WordPress or PHP version.' );
    }

    if ( untrailingslashit( $selected ) === untrailingslashit( $destination ) ) {
        return trailingslashit( $destination );
    }
    // A flat archive needs a plugin directory inside the working directory.
    if ( untrailingslashit( $source ) === untrailingslashit( $remote_source ) && '' === $subdirectory ) {
        $files = $wp_filesystem->dirlist( $source, true );
        if ( false === $files || $wp_filesystem->exists( $destination ) || ! $wp_filesystem->mkdir( $destination ) ) {
            return new WP_Error( 'gu_move_failed', 'Could not prepare the extracted plugin directory.' );
        }
        foreach ( $files as $file ) {
            if ( ! $wp_filesystem->move( $source . $file['name'], trailingslashit( $destination ) . $file['name'] ) ) {
                return new WP_Error( 'gu_move_failed', 'Could not prepare the extracted plugin directory.' );
            }
        }
        return trailingslashit( $destination );
    }
    if ( untrailingslashit( $source ) === untrailingslashit( $destination ) ) {
        if ( '' === $subdirectory ) {
            return $source;
        }
        // Move the archive aside before placing its nested directory at the same path.
        $staging = trailingslashit( $remote_source ) . 'gu-staging-' . wp_unique_id();
        if ( $wp_filesystem->exists( $staging ) || ! $wp_filesystem->move( $source, $staging ) ) {
            return new WP_Error( 'gu_move_failed', 'Could not stage the extracted plugin directory.' );
        }
        $selected = trailingslashit( $staging ) . $subdirectory . '/';
    } elseif ( $wp_filesystem->exists( $destination ) ) {
        return new WP_Error( 'gu_destination_exists', 'The plugin archive contains a conflicting destination directory.' );
    }

    if ( ! $wp_filesystem->move( $selected, $destination ) ) {
        return new WP_Error( 'gu_move_failed', 'Could not prepare the extracted plugin directory.' );
    }
    return trailingslashit( $destination );
}
