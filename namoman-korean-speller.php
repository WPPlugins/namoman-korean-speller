<?php
/**
 * Plugin Name:       Namoman Korean Speller
 * Description:       A safe and smart Korean spell checking tool for Gutenberg. Preserve your HTML formatting while fixing spelling and grammar.
 * Version:           1.1.4
 * Author:            namoman
 * Author URI:        https://namoman.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       namoman-korean-speller
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'inc/api-proxy.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/admin-settings.php';

class Namoman_Korean_Speller {
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		if ( is_admin() ) {
			Namoman_Korean_Speller_Admin::init();
		}
	}

	public function enqueue_assets() {
		$this->enqueue_shared_assets( 'namoman-korean-speller-editor' );
	}

	private function enqueue_shared_assets( $handle ) {
		$asset_file = plugin_dir_path( __FILE__ ) . 'build/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$assets = include $asset_file;

		wp_enqueue_script(
			$handle,
			plugins_url( 'build/index.js', __FILE__ ),
			$assets['dependencies'],
			$assets['version'],
			true
		);

		wp_enqueue_style(
			$handle,
			plugins_url( 'build/style-index.css', __FILE__ ),
			array(),
			$assets['version']
		);
	}

	public function register_rest_routes() {
		register_rest_route( 'namoman-korean-speller/v1', '/check', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'check_spelling_callback' ),
			'permission_callback' => function() {
				return current_user_can( 'edit_posts' );
			},
		) );
	}

	public function check_spelling_callback( $request ) {
		$text   = sanitize_textarea_field( $request->get_param( 'text' ) );
		$result = Namoman_Korean_Speller_Proxy::check( $text );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array(
				'error'   => true,
				'message' => $result->get_error_message(),
			), 200 );
		}

		return new WP_REST_Response( $result, 200 );
	}
}

Namoman_Korean_Speller::get_instance();
