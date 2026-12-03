<?php
/**
 * Plugin Name:       Sorank
 * Description:       Official Sorank connector for WordPress. One-click pairing with your Sorank account, secure REST API for article publishing and category sync. Replaces Application Passwords.
 * Version:           2.6.4
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Sorank
 * Author URI:        https://www.sorank.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sorank
 *
 * @package Sorank
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SORANK_VERSION', '2.6.4' );
define( 'SORANK_FILE', __FILE__ );
define( 'SORANK_DIR', plugin_dir_path( __FILE__ ) );
define( 'SORANK_URL', plugin_dir_url( __FILE__ ) );
define( 'SORANK_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Production build: both URLs point to https://app.sorank.com.
 *
 * SORANK_API_BASE_URL : used for server-to-server calls (wp_remote_post
 *                       from the WP host to Sorank).
 * SORANK_BROWSER_URL  : used for the browser redirect to the Sorank
 *                       authorize page. Falls back to SORANK_API_BASE_URL
 *                       when not defined.
 *
 * Site owners can override either constant in wp-config.php to point at
 * a self-hosted Sorank instance or a staging environment.
 */
if ( ! defined( 'SORANK_API_BASE_URL' ) ) {
	define( 'SORANK_API_BASE_URL', 'https://app.sorank.com' );
}
if ( ! defined( 'SORANK_BROWSER_URL' ) ) {
	define( 'SORANK_BROWSER_URL', 'https://app.sorank.com' );
}

require_once SORANK_DIR . 'includes/class-sorank-encryption.php';
require_once SORANK_DIR . 'includes/class-sorank-token-store.php';
require_once SORANK_DIR . 'includes/class-sorank-pairing.php';
require_once SORANK_DIR . 'includes/class-sorank-elementor-data.php';
require_once SORANK_DIR . 'includes/class-sorank-publication-registry.php';
require_once SORANK_DIR . 'includes/class-sorank-polylang.php';
require_once SORANK_DIR . 'includes/class-sorank-media-cleanup.php';
require_once SORANK_DIR . 'includes/class-sorank-fatal-error-report.php';
require_once SORANK_DIR . 'includes/class-sorank-publisher.php';
require_once SORANK_DIR . 'includes/class-sorank-seo-meta.php';
require_once SORANK_DIR . 'includes/class-sorank-article-editor.php';
require_once SORANK_DIR . 'includes/class-sorank-indexnow.php';
require_once SORANK_DIR . 'includes/class-sorank-rest-controller.php';
require_once SORANK_DIR . 'includes/class-sorank-admin-page.php';

register_activation_hook( __FILE__, [ 'Sorank_Publication_Registry', 'maybe_install' ] );
add_action( 'plugins_loaded', [ 'Sorank_Publication_Registry', 'maybe_install' ], 10 );

/**
 * Add a "Settings" action link next to Deactivate on the Plugins screen so
 * admins can reach the Sorank page without hunting for it in the sidebar.
 *
 * @param array<string> $links Plugin action links.
 * @return array<string>
 */
function sorank_plugin_action_links( $links ) {
	if ( ! is_array( $links ) ) {
		$links = array();
	}

	$settings_url  = admin_url( 'admin.php?page=' . Sorank_Admin_Page::PAGE_SLUG );
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $settings_url ),
		esc_html__( 'Settings', 'sorank' )
	);

	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . SORANK_BASENAME, 'sorank_plugin_action_links' );

/**
 * Wire up the Sorank pairing, REST controller and admin page.
 */
function sorank_bootstrap() {
	static $booted = false;
	if ( $booted ) {
		return;
	}
	$booted = true;

	$encryption     = new Sorank_Encryption();
	$token_store    = new Sorank_Token_Store( $encryption );
	$pairing        = new Sorank_Pairing( $token_store );
	$elementor_data = new Sorank_Elementor_Data();
	$seo_meta       = new Sorank_Seo_Meta();
	$media_cleanup  = new Sorank_Media_Cleanup();
	$publisher      = new Sorank_Publisher( $elementor_data, null, $seo_meta, null, $media_cleanup );
	$editor         = new Sorank_Article_Editor( $publisher, $elementor_data, $seo_meta );

	$indexnow = new Sorank_IndexNow();

	$rest  = new Sorank_REST_Controller( $token_store, $publisher, $editor, $seo_meta, $indexnow );
	$admin = new Sorank_Admin_Page( $token_store, $pairing, $elementor_data );

	$indexnow->register_hooks();
	$rest->register_hooks();
	$admin->register_hooks();
	$seo_meta->register_front_hooks();
	$media_cleanup->register_hooks();
	add_action( 'admin_init', array( $publisher, 'maybe_repair_generated_documents' ) );
}
add_action( 'plugins_loaded', 'sorank_bootstrap', 20 );

/**
 * Register SEO meta fields for REST API write access.
 *
 * Kept for backward compatibility with any third-party tool that still
 * publishes via /wp-json/wp/v2/posts. Sorank's own publishing path
 * (/wp-json/sorank/v1/articles) writes these fields explicitly.
 */
function sorank_register_seo_rest_meta() {
	$meta_fields = array(
		// Yoast SEO.
		'_yoast_wpseo_metadesc'   => 'SEO meta description (Yoast)',
		'_yoast_wpseo_focuskw'    => 'Focus keyword (Yoast)',
		'_yoast_wpseo_title'      => 'SEO title (Yoast)',
		// Rank Math.
		'rank_math_description'   => 'SEO meta description (Rank Math)',
		'rank_math_focus_keyword' => 'Focus keyword (Rank Math)',
		'rank_math_title'         => 'SEO title (Rank Math)',
	);

	$post_types = array( 'post', 'page' );

	foreach ( $post_types as $post_type ) {
		foreach ( $meta_fields as $meta_key => $description ) {
			register_post_meta(
				$post_type,
				$meta_key,
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
					'description'       => $description,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}
}
add_action( 'init', 'sorank_register_seo_rest_meta' );

/**
 * Constrain Sorank table wrappers on themes that use content-max-width layouts
 * (OceanWP and similar).
 */
function sorank_constrain_table_wrappers() {
	if ( ! is_singular( 'post' ) ) {
		return;
	}

	$content_width = get_theme_mod( 'ocean_blog_single_content_width', '700' );
	if ( ! $content_width || '0' === $content_width ) {
		return;
	}

	$w   = intval( $content_width );
	$css = '.single-post.content-max-width .entry-content .sorank-table-wrap,'
		. '.single-post.content-max-width .entry-content .resume'
		. '{max-width:' . $w . 'px;margin-left:auto;margin-right:auto}';

	if ( wp_style_is( 'oceanwp-style', 'enqueued' ) || wp_style_is( 'oceanwp-style', 'registered' ) ) {
		wp_add_inline_style( 'oceanwp-style', $css );
	}
}
add_action( 'wp_enqueue_scripts', 'sorank_constrain_table_wrappers', 20 );

/**
 * Bound the article body images Sorank publishes as native image blocks, on
 * the site and in the block editor: core/image has no attribute for it.
 */
function sorank_body_image_styles() {
	wp_register_style( 'sorank-body-image', false, array(), SORANK_VERSION );
	wp_enqueue_style( 'sorank-body-image' );
	wp_add_inline_style(
		'sorank-body-image',
		'.wp-block-image.sorank-body-image img{display:block;width:auto;height:auto;max-width:100%;max-width:min(100%,800px);max-height:520px;margin:0 auto;object-fit:contain}'
	);
}
add_action( 'enqueue_block_assets', 'sorank_body_image_styles' );

/**
 * Ensure Elementor compatibility for posts created via the /wp/v2/ REST API
 * (third-party tools). Sorank's own publisher sets these meta fields
 * explicitly in Sorank_Publisher.
 *
 * We build a real Elementor document from post_content so Elementor renders
 * the post properly (images visible, theme typography applied).
 *
 * @param WP_Post         $post     Inserted or updated post object.
 * @param WP_REST_Request $request  Request object.
 * @param bool            $creating True when creating a post, false when updating.
 */
function sorank_ensure_elementor_compat( $post, $request, $creating ) {
	if ( ! $creating ) {
		return;
	}

	if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
		return;
	}

	if ( get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
		return;
	}

	$content = isset( $post->post_content ) ? (string) $post->post_content : '';
	if ( '' === $content ) {
		return;
	}

	$generator = new Sorank_Elementor_Data();

	if ( ! $generator->theme_builder_compat() ) {
		$json = $generator->build_for_html( $content );

		update_post_meta( $post->ID, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post->ID, '_elementor_data', wp_slash( $json ) );
		update_post_meta( $post->ID, '_elementor_version', $generator->current_version() );
		update_post_meta( $post->ID, '_elementor_template_type', 'wp-post' );
	}

	update_post_meta( $post->ID, '_wp_page_template', 'default' );
}
add_action( 'rest_after_insert_post', 'sorank_ensure_elementor_compat', 10, 3 );

/**
 * Prevent themes from switching to "page builder" layout on posts that have
 * Elementor metadata but no actual Elementor content.
 *
 * @param array<string> $classes Body class names.
 * @return array<string>
 */
function sorank_fix_elementor_body_classes( $classes ) {
	if ( ! is_singular( 'post' ) ) {
		return $classes;
	}

	if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
		return $classes;
	}

	$post_id        = get_the_ID();
	$elementor_data = get_post_meta( $post_id, '_elementor_data', true );

	if ( ! empty( $elementor_data ) && '[]' !== $elementor_data ) {
		return $classes;
	}

	$remove = array(
		'elementor-page',
		'elementor-page-' . $post_id,
		'ast-page-builder-template',
	);

	return array_diff( $classes, $remove );
}
add_filter( 'body_class', 'sorank_fix_elementor_body_classes', 999 );

/**
 * Drop the stored rewrite rules on deactivation so the IndexNow key file rule
 * disappears with the plugin; WordPress rebuilds them on the next request.
 */
function sorank_deactivate() {
	delete_option( 'rewrite_rules' );
	wp_clear_scheduled_hook( Sorank_Media_Cleanup::CRON_HOOK );
	wp_unschedule_hook( Sorank_Media_Cleanup::CRON_HOOK_WRITE );
}
register_deactivation_hook( __FILE__, 'sorank_deactivate' );
