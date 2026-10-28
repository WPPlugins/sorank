<?php
/**
 * Admin page template for the Sorank menu.
 *
 * Expected locals :
 *   bool        $connected            Whether the site is paired with Sorank.
 *   array|null  $info                 ['email', 'site_url', 'connected_at'] when connected.
 *   string|null $notice               Flash message to render above the card.
 *   string      $notice_kind          'success' | 'error' | 'warning'.
 *   string      $connect_url          Nonce-protected URL for the Connect form action.
 *   string      $disconnect_url       Nonce-protected URL for the Disconnect form action.
 *   string      $settings_url         Nonce-protected URL for the Settings form action.
 *   bool        $theme_builder_compat Current value of the Theme Builder compat option.
 *   bool        $single_post_template_detected Whether a Theme Builder "Single Post" template applies to posts.
 *   string      $plugin_version       Plugin version string.
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap">
    <h1><?php esc_html_e('Sorank Connection', 'sorank'); ?></h1>

    <?php if (!empty($notice)) : ?>
        <div class="notice notice-<?php echo esc_attr($notice_kind); ?> is-dismissible">
            <p><?php echo esc_html($notice); ?></p>
        </div>
    <?php endif; ?>

    <div class="card" style="max-width: 640px; padding: 24px;">
        <?php if ($connected && is_array($info)) : ?>
            <h2 style="margin-top: 0;">
                <span class="dashicons dashicons-yes-alt" style="color: #46b450;"></span>
                <?php esc_html_e('Connected to Sorank', 'sorank'); ?>
            </h2>

            <p>
                <strong><?php esc_html_e('Account:', 'sorank'); ?></strong>
                <?php echo esc_html($info['email']); ?>
            </p>
            <p>
                <strong><?php esc_html_e('Site URL:', 'sorank'); ?></strong>
                <?php echo esc_html($info['site_url']); ?>
            </p>
            <?php if (!empty($info['connected_at'])) : ?>
                <p>
                    <strong><?php esc_html_e('Connected at:', 'sorank'); ?></strong>
                    <?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $info['connected_at'])); ?>
                </p>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url($disconnect_url); ?>" style="margin-top: 16px;">
                <input type="hidden" name="sorank_action" value="disconnect" />
                <?php wp_nonce_field(Sorank_Admin_Page::NONCE_DISCONNECT); ?>
                <?php submit_button(__('Disconnect', 'sorank'), 'delete', 'submit', false); ?>
            </form>

        <?php else : ?>
            <h2 style="margin-top: 0;"><?php esc_html_e('Connect this site to Sorank', 'sorank'); ?></h2>
            <p>
                <?php esc_html_e(
                    'Clicking Connect sends you to Sorank to authorize this WordPress site. After authorization, Sorank can publish articles here on your behalf.',
                    'sorank'
                ); ?>
            </p>
            <p>
                <?php esc_html_e(
                    'No password is shared : the connection uses a one-time code and an encrypted token stored on this site only.',
                    'sorank'
                ); ?>
            </p>

            <form method="post" action="<?php echo esc_url($connect_url); ?>">
                <input type="hidden" name="sorank_action" value="connect" />
                <?php wp_nonce_field(Sorank_Admin_Page::NONCE_CONNECT); ?>
                <?php submit_button(__('Connect to Sorank', 'sorank'), 'primary', 'submit', false); ?>
            </form>
        <?php endif; ?>

        <p style="margin-top: 24px; color: #6c6c6c; font-size: 12px;">
            <?php
            /* translators: %s is the plugin version number (e.g. "2.0.2"). */
            echo esc_html(sprintf(__('Plugin version %s', 'sorank'), $plugin_version));
            ?>
        </p>
    </div>

    <div class="card" style="max-width: 640px; padding: 24px; margin-top: 24px;">
        <h2 style="margin-top: 0;"><?php esc_html_e('Publishing settings', 'sorank'); ?></h2>

        <form method="post" action="<?php echo esc_url($settings_url); ?>">
            <input type="hidden" name="sorank_action" value="save_settings" />
            <?php wp_nonce_field(Sorank_Admin_Page::NONCE_SETTINGS); ?>

            <p style="margin-top: 0;">
                <label>
                    <input
                        type="checkbox"
                        name="sorank_theme_builder_compat"
                        value="1"
                        <?php checked($theme_builder_compat, true); ?>
                    />
                    <strong><?php esc_html_e('Elementor Theme Builder compatibility', 'sorank'); ?></strong>
                </label>
            </p>
            <p style="color: #6c6c6c; margin-left: 24px; margin-top: 4px;">
                <?php esc_html_e(
                    'Enable this option if you use Elementor Pro Theme Builder with a "Single Post" template. Articles published by Sorank will be saved as standard WordPress posts so your Single Post template applies. Leave unchecked if you rely on Sorank to render the article content with Elementor.',
                    'sorank'
                ); ?>
            </p>
            <?php if ($single_post_template_detected) : ?>
                <p style="margin-left: 24px; margin-top: 4px;">
                    <strong><?php esc_html_e('Enabled automatically: an Elementor "Single Post" template was detected on this site.', 'sorank'); ?></strong>
                </p>
            <?php endif; ?>

            <?php submit_button(__('Save settings', 'sorank'), 'primary', 'submit', false); ?>
        </form>
    </div>
</div>
