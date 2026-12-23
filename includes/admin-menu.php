<?php
/**
 * Admin Settings Menu and UI Configuration for Git Updater Core.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_menu', 'gu_git_updater_create_menu' );
add_action( 'admin_init', 'gu_git_updater_register_settings' );
add_action( 'admin_init', 'gu_git_updater_handle_cache_flush' );
add_action( 'admin_post_gu_manage_legacy_token', 'gu_git_updater_manage_legacy_token' );
add_action( 'update_option_gu_github_owner_tokens', 'gu_git_updater_clear_cache', 10, 0 );
add_action( 'add_option_gu_github_owner_tokens', 'gu_git_updater_clear_cache', 10, 0 );
add_action( 'update_option_gu_allowed_orgs', 'gu_git_updater_clear_cache', 10, 0 );
add_action( 'add_option_gu_allowed_orgs', 'gu_git_updater_clear_cache', 10, 0 );

/** Register the updater settings page for users who can manage options. */
function gu_git_updater_create_menu() {
    add_options_page(
        'GitHub Updater Settings',     
        'GitHub Updater',              
        'manage_options',              
        'git-updater-settings',     
        'gu_git_updater_settings_page' 
    );
}

/** Register owner tokens and the owner allowlist with the WordPress Settings API. */
function gu_git_updater_register_settings() {
    register_setting( 'gu-git-updater-group', 'gu_github_owner_tokens', [
        'type'              => 'array',
        'sanitize_callback' => 'gu_sanitize_owner_tokens',
        'default'           => [],
    ] );

    register_setting( 'gu-git-updater-group', 'gu_allowed_orgs', [
        'type'              => 'array',
        'sanitize_callback' => 'gu_sanitize_orgs_array',
        'default'           => [],
    ] );
}

/**
 * Sanitize submitted owner names before storing the allowlist.
 *
 * @param mixed $input Submitted settings value.
 * @return array Sanitized owner names, or an empty array for invalid input.
 */
function gu_sanitize_orgs_array( $input ) {
    if ( ! is_array( $input ) ) {
        return [];
    }
    return array_map( 'sanitize_text_field', $input );
}

/**
 * Apply owner-token changes without exposing or erasing untouched tokens.
 *
 * Blank inputs keep existing tokens; the separate remove checkbox deletes one.
 *
 * @param mixed $input Submitted owner-to-token values.
 * @return mixed Updated token map, or invalid stored data unchanged.
 */
function gu_sanitize_owner_tokens( $input ) {
    $tokens = get_option( 'gu_github_owner_tokens', [] );
    if ( ! is_array( $tokens ) ) {
        add_settings_error( 'gu_github_owner_tokens', 'gu_invalid_tokens', 'Saved owner tokens are invalid and could not be changed.' );
        return $tokens;
    }
    if ( null === $input ) {
        $input = [];
    }
    $remove = isset( $_POST['gu_remove_owner_tokens'] ) ? wp_unslash( $_POST['gu_remove_owner_tokens'] ) : [];
    if ( ! is_array( $input ) || ! is_array( $remove ) ) {
        add_settings_error( 'gu_github_owner_tokens', 'gu_invalid_tokens', 'Owner token settings are invalid and could not be changed.' );
        return $tokens;
    }

    foreach ( array_unique( array_merge( array_keys( $input ), array_keys( $remove ) ) ) as $owner ) {
        $owner = (string) $owner;
        $repo = gu_parse_github_url( 'https://github.com/' . $owner . '/repo' );
        if ( ! $repo || strcasecmp( $repo['org_name'], $owner ) !== 0 ) {
            add_settings_error( 'gu_github_owner_tokens', 'gu_invalid_owner', 'An owner token could not be saved because its owner name is invalid.' );
            continue;
        }
        $key = strtolower( $owner );
        $token = $input[ $owner ] ?? '';
        $should_remove = isset( $remove[ $owner ] ) && '1' === $remove[ $owner ];
        if ( ! is_string( $token ) || ( isset( $remove[ $owner ] ) && ! $should_remove ) ) {
            add_settings_error( 'gu_github_owner_tokens', 'gu_invalid_token', 'An owner token change was invalid and was not saved.' );
            continue;
        }
        $token = trim( $token );
        if ( '' !== $token && ( preg_match( '/\s/', $token ) || sanitize_text_field( $token ) !== $token ) ) {
            add_settings_error( 'gu_github_owner_tokens', 'gu_invalid_token', 'An owner token contains invalid characters and was not saved.' );
            continue;
        }
        if ( $should_remove && '' !== $token ) {
            add_settings_error( 'gu_github_owner_tokens', 'gu_conflicting_token', 'Enter a new token or remove the existing token, not both.' );
            continue;
        }
        if ( $should_remove ) {
            unset( $tokens[ $key ] );
        } elseif ( '' !== $token ) {
            $tokens[ $key ] = $token;
        }
    }
    return $tokens;
}

/**
 * Assign the inactive shared token to one discovered owner, without overwriting.
 *
 * @param string $owner GitHub owner selected by an administrator.
 * @return true|WP_Error Whether the token was transferred and the old copy removed.
 */
function gu_git_updater_transfer_legacy_token( $owner ) {
    $found = false;
    foreach ( gu_get_github_supported_plugins() as $plugin ) {
        $repo = gu_parse_github_url( $plugin['uri'] );
        if ( $repo && strcasecmp( $repo['org_name'], $owner ) === 0 ) {
            $found = true;
            break;
        }
    }
    if ( ! $found ) {
        return new WP_Error( 'gu_invalid_owner', 'Select a detected GitHub owner for the old token.' );
    }
    $legacy = get_option( 'gu_github_api_token' );
    $tokens = get_option( 'gu_github_owner_tokens', [] );
    if ( ! is_string( $legacy ) || '' === trim( $legacy ) || ! is_array( $tokens ) ) {
        return new WP_Error( 'gu_invalid_tokens', 'The old token or owner token settings are unavailable.' );
    }
    $key = strtolower( $owner );
    if ( isset( $tokens[ $key ] ) && '' !== $tokens[ $key ] ) {
        return new WP_Error( 'gu_existing_token', 'This owner already has a token. Remove it before assigning the old token.' );
    }
    $tokens[ $key ] = trim( $legacy );
    update_option( 'gu_github_owner_tokens', $tokens );
    $saved = get_option( 'gu_github_owner_tokens', [] );
    if ( ! is_array( $saved ) || ( $saved[ $key ] ?? null ) !== $tokens[ $key ] ) {
        return new WP_Error( 'gu_token_save_failed', 'The old token could not be assigned; it has not been deleted.' );
    }
    if ( ! delete_option( 'gu_github_api_token' ) && false !== get_option( 'gu_github_api_token' ) ) {
        return new WP_Error( 'gu_token_delete_failed', 'The token was assigned, but its old shared copy could not be deleted.' );
    }
    return true;
}

/** Handle explicit assignment or deletion of an inactive legacy token. */
function gu_git_updater_manage_legacy_token() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to manage GitHub tokens.' ) );
    }
    check_admin_referer( 'gu_manage_legacy_token' );
    $action = isset( $_POST['gu_legacy_action'] ) ? sanitize_text_field( wp_unslash( $_POST['gu_legacy_action'] ) ) : '';
    if ( 'assign' === $action ) {
        $owner = isset( $_POST['gu_legacy_owner'] ) ? sanitize_text_field( wp_unslash( $_POST['gu_legacy_owner'] ) ) : '';
        $result = gu_git_updater_transfer_legacy_token( $owner );
        if ( is_wp_error( $result ) ) {
            wp_die( esc_html( $result->get_error_message() ) );
        }
    } elseif ( 'delete' === $action ) {
        if ( ! delete_option( 'gu_github_api_token' ) && false !== get_option( 'gu_github_api_token' ) ) {
            wp_die( esc_html__( 'The old shared token could not be deleted.' ) );
        }
    } else {
        wp_die( esc_html__( 'Invalid token action.' ) );
    }
    wp_safe_redirect( add_query_arg( array( 'page' => 'git-updater-settings', 'legacy_token' => $action ), admin_url( 'options-general.php' ) ) );
    exit;
}

/** Invalidate GitHub metadata and WordPress's update transient after changes. */
function gu_git_updater_clear_cache() {
    foreach ( gu_get_github_supported_plugins() as $slug => $info ) {
        delete_transient( gu_release_cache_key( $slug, $info ) );
        delete_transient( 'gu_gh_release_' . md5( $slug ) );
    }
    delete_site_transient( 'update_plugins' );
}

/** Authorize a manual cache refresh and return to the settings page. */
function gu_git_updater_handle_cache_flush() {
    if ( ! isset( $_GET['page'] ) || 'git-updater-settings' !== $_GET['page'] ) {
        return;
    }
    if ( isset( $_GET['action'] ) && 'flush_cache' === $_GET['action'] ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to clear the update cache.' ) );
        }
        check_admin_referer( 'gu_flush_cache_action', 'gu_nonce' );

        gu_git_updater_clear_cache();
        wp_safe_redirect( add_query_arg( array( 'page' => 'git-updater-settings', 'cache_flushed' => '1' ), admin_url( 'options-general.php' ) ) );
        exit;
    }
}
/** Render updater settings, discovered owners and cached plugin status. */
function gu_git_updater_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $monitored = gu_get_github_supported_plugins();
    $available_orgs = [];

    if ( ! empty( $monitored ) ) {
        foreach ( $monitored as $slug => $data ) {
            $repo_meta = gu_parse_github_url( $data['uri'] );
            if ( $repo_meta && ! empty( $repo_meta['org_name'] ) ) {
                $lower_org = strtolower( $repo_meta['org_name'] );
                $available_orgs[ $lower_org ] = $repo_meta['org_name'];
            }
        }
    }

    $saved_orgs = get_option( 'gu_allowed_orgs', [] );
    if ( ! is_array( $saved_orgs ) ) {
        $saved_orgs = [];
    }
    $saved_tokens = get_option( 'gu_github_owner_tokens', [] );
    $invalid_tokens = ! is_array( $saved_tokens );
    if ( $invalid_tokens ) {
        $saved_tokens = [];
    }
    $token_orgs = $available_orgs;
    foreach ( $saved_tokens as $owner => $token ) {
        $owner = (string) $owner;
        $repo = gu_parse_github_url( 'https://github.com/' . $owner . '/repo' );
        if ( $repo && strcasecmp( $repo['org_name'], $owner ) === 0 ) {
            $token_orgs[ strtolower( $owner ) ] = $available_orgs[ strtolower( $owner ) ] ?? $owner;
        }
    }
    $legacy = get_option( 'gu_github_api_token' );
    $has_legacy = is_string( $legacy ) && '' !== trim( $legacy );
    ?>
    <div class="wrap">
        <h1>GitHub Updater Settings</h1>

        <?php if ( isset( $_GET['cache_flushed'] ) && '1' === $_GET['cache_flushed'] ) : ?>
            <div class="notice notice-success is-dismissible">
                <p>GitHub update cache cleared. WordPress will check for updates again.</p>
            </div>
        <?php endif; ?>
        <?php if ( isset( $_GET['legacy_token'] ) && in_array( $_GET['legacy_token'], array( 'assign', 'delete' ), true ) ) : ?>
            <div class="notice notice-success is-dismissible">
                <p>The old shared token was processed successfully.</p>
            </div>
        <?php endif; ?>
        <?php if ( $invalid_tokens ) : ?>
            <div class="notice notice-error">
                <p>Saved owner tokens are invalid and cannot be changed until the option is repaired.</p>
            </div>
        <?php endif; ?>

        <form method="post" action="options.php" style="margin-bottom: 20px;">
            <?php settings_fields( 'gu-git-updater-group' ); ?>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">GitHub Tokens (PATs)</th>
                        <td>
                            <?php if ( ! empty( $token_orgs ) ) : ?>
                                <fieldset>
                                    <?php foreach ( $token_orgs as $lower_org => $original_org ) :
                                        $configured = isset( $saved_tokens[ $lower_org ] ) && is_string( $saved_tokens[ $lower_org ] ) && '' !== trim( $saved_tokens[ $lower_org ] );
                                        ?>
                                        <div style="margin-bottom: 12px;">
                                            <label for="gu_token_<?php echo esc_attr( $lower_org ); ?>"><strong><?php echo esc_html( $original_org ); ?></strong></label>
                                            <span><?php echo $configured ? '(token configured)' : '(no token)'; ?></span><br />
                                            <input type="password" id="gu_token_<?php echo esc_attr( $lower_org ); ?>" name="gu_github_owner_tokens[<?php echo esc_attr( $lower_org ); ?>]" value="" class="regular-text" autocomplete="new-password" />
                                            <?php if ( $configured ) : ?>
                                                <label>
                                                    <input type="checkbox" name="gu_remove_owner_tokens[<?php echo esc_attr( $lower_org ); ?>]" value="1" />
                                                    Remove token
                                                </label>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </fieldset>
                                <p class="description">Leave a field blank to keep its token. Owners without a token use anonymous GitHub requests.</p>
                            <?php else : ?>
                                <p class="description">Install a plugin with a GitHub Plugin URI to configure its owner's token.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Allowed GitHub Owners</th>
                        <td>
                            <?php if ( ! empty( $available_orgs ) ) : ?>
                                <fieldset>
                                    <?php foreach ( $available_orgs as $lower_org => $original_org ) : 
                                        $is_checked = in_array( $lower_org, array_map( 'strtolower', $saved_orgs ), true );
                                        ?>
                                        <label style="display: block; margin-bottom: 6px;">
                                            <input type="checkbox" name="gu_allowed_orgs[]" value="<?php echo esc_attr( $original_org ); ?>" <?php checked( $is_checked ); ?> />
                                            <?php echo esc_html( $original_org ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>
                            <?php else : ?>
                                <p class="description" style="color: #dc3232;">No plugins with a GitHub Plugin URI header detected.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
            <?php submit_button( 'Save Settings', 'primary', 'submit', false ); ?>
            <?php 
            $refresh_url = wp_nonce_url( add_query_arg( array( 'page' => 'git-updater-settings', 'action' => 'flush_cache' ), admin_url( 'options-general.php' ) ), 'gu_flush_cache_action', 'gu_nonce' );
            ?>
            <a href="<?php echo esc_url( $refresh_url ); ?>" class="button button-secondary" style="margin-left: 10px; vertical-align: middle;">Refresh Updates</a>
        </form>

        <?php if ( $has_legacy ) : ?>
            <div class="notice notice-warning">
                <p>The previous shared token is inactive. Assign it to one detected owner or delete it; private repositories need an owner-specific token.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'gu_manage_legacy_token' ); ?>
                    <input type="hidden" name="action" value="gu_manage_legacy_token" />
                    <label for="gu_legacy_owner">Owner for the previous token</label>
                    <select id="gu_legacy_owner" name="gu_legacy_owner">
                        <option value="">Select an owner</option>
                        <?php foreach ( $available_orgs as $lower_org => $original_org ) : ?>
                            <option value="<?php echo esc_attr( $lower_org ); ?>"><?php echo esc_html( $original_org ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="button" name="gu_legacy_action" value="assign">Assign previous token</button>
                    <button type="submit" class="button" name="gu_legacy_action" value="delete">Delete previous token</button>
                </form>
            </div>
        <?php endif; ?>

        <h2>Monitored Git Plugins</h2>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Current Version</th>
                    <th>Strategy</th>
                    <th>Subdirectory</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ( ! empty( $monitored ) ) : 
                    foreach ( $monitored as $slug => $data ) : 
                        $repo_meta = gu_parse_github_url( $data['uri'] );
                        $owner = $repo_meta ? strtolower( $repo_meta['org_name'] ) : '';
                        $is_allowed = in_array( $owner, array_map( 'strtolower', $saved_orgs ), true );
                        $cached = get_transient( gu_release_cache_key( $slug, $data ) );
                        $error = null;
                        if ( ! $repo_meta || ! in_array( $data['source_type'], array( 'tags', 'release' ), true ) ) {
                            $error = 'Invalid GitHub repository or update source.';
                        } elseif ( $is_allowed && is_wp_error( $cached ) ) {
                            $error = $cached->get_error_message();
                        } elseif ( $is_allowed && false !== $cached ) {
                            $package = gu_get_package_url( $slug, $data, $cached );
                            if ( is_wp_error( $package ) ) {
                                $error = $package->get_error_message();
                            }
                        }
                        ?>
                        <tr>
                            <td><strong><?php echo esc_html( $data['name'] ); ?></strong></td>
                            <td><?php echo esc_html( $data['version'] ); ?></td>
                            <td><mark style="background:#e4e4e4; padding:2px 6px; border-radius:3px; font-size:11px;"><?php echo esc_html( strtoupper( $data['source_type'] ) ); ?></mark></td>
                            <td><?php echo ! empty( $data['subdirectory'] ) ? '<code>' . esc_html( $data['subdirectory'] ) . '</code>' : '<em>(Root)</em>'; ?></td>
                            <td>
                                <?php if ( $error ) : ?>
                                    <span style="color: #b32d2e;"><?php echo esc_html( $error ); ?></span>
                                <?php elseif ( $is_allowed ) : ?>
                                    <span style="color: #46b450; font-weight: bold;">Active</span>
                                <?php else : ?>
                                    <span style="color: #999;">Ignored</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach;
                else : ?>
                    <tr><td colspan="5">No active plugins found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}
