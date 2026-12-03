<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

/**
 * Meta for WooCommerce.
 */

namespace WooCommerce\Facebook\Framework\Utilities;

use WooCommerce\Facebook\Integrations\WPML;

defined( 'ABSPATH' ) || exit;

/**
 * SkyVerge WordPress Async Request class
 *
 * Based on the incredible work by deliciousbrains - most of the code is from
 * here: https://github.com/A5hleyRich/wp-background-processing
 *
 * Forked & namespaced to prevent dependency conflicts and to facilitate
 * further customizations.
 *
 * Use SV_WP_Async_Request::set_data() to set request data, instead of ::data().
 *
 * @since 4.4.0
 */
abstract class AsyncRequest {


	/** @var string request prefix */
	protected $prefix = 'wp';

	/** @var string request action name */
	protected $action = 'async_request';

	/** @var string request identifier */
	protected $identifier;

	/** @var array request data */
	protected $data = [];

	/** @var string query arg that carries the dispatch token */
	const DISPATCH_TOKEN_QUERY_ARG = 'token';

	/** @var int seconds a dispatch token stays valid; the loopback request normally arrives within a second */
	const DISPATCH_TOKEN_TTL = 120;

	/**
	 * Initiate a new async request
	 *
	 * @since 4.4.0
	 */
	public function __construct() {
		$this->identifier = $this->prefix . '_' . $this->action;

		add_action( 'wp_ajax_' . $this->identifier, array( $this, 'maybe_handle' ) );
		add_action( 'wp_ajax_nopriv_' . $this->identifier, array( $this, 'maybe_handle' ) );
	}


	/**
	 * Set data used during the async request
	 *
	 * @since 4.4.0
	 * @param array $data
	 * @return AsyncRequest
	 */
	public function set_data( $data ) {
		$this->data = $data;

		return $this;
	}


	/**
	 * Dispatch the async request
	 *
	 * @since 4.4.0
	 * @return array|\WP_Error
	 */
	public function dispatch() {

		$url  = add_query_arg( $this->get_query_args(), $this->get_query_url() );
		$args = $this->get_request_args();

		return wp_safe_remote_get( esc_url( $url, null, 'db' ), $args );
	}


	/**
	 * Get query args
	 *
	 * @since 4.4.0
	 * @return array
	 */
	protected function get_query_args() {

		// Check if a child class has defined this property for custom query args
		if ( property_exists( $this, 'query_args' ) ) {
			// Dynamic property; not defined in the parent class, and not a true lint error
			// phpcs:ignore 
			return $this->query_args;
		}

		return array(
			'action'                       => $this->identifier,
			self::DISPATCH_TOKEN_QUERY_ARG => $this->create_dispatch_token(),
			// Polylang treats admin-ajax requests as frontend ones, narrowing term and post queries to a language,
			// unless they carry this argument. With it, Polylang handles the request as an admin one, which for a
			// logged-out user means no language filter, as in WP-Cron. Ignored when Polylang is not active.
			'pll_ajax_backend'             => 1,
		);
	}


	/**
	 * Creates a short-lived signed token that authenticates an async request.
	 *
	 * The token is its expiry time and an HMAC of that time and this request's identifier, keyed with the site's
	 * secret nonce salt from wp-config.php (or generated into the site's database when wp-config.php defines none),
	 * so nothing has to be stored and the plugin's public source code is of no help forging one. Unlike a nonce, it is
	 * not bound to a user or to cookies, and it expires within minutes instead of a day, so a token copied from an
	 * access log is soon worthless. It can be replayed until it expires, which at most processes jobs that are already
	 * queued, one process at a time.
	 *
	 * @since 3.7.10
	 * @return string
	 */
	protected function create_dispatch_token() {
		$expires = time() + self::DISPATCH_TOKEN_TTL;

		return $expires . '-' . $this->sign_dispatch_token( $expires );
	}


	/**
	 * Verifies the dispatch token of the current request.
	 *
	 * @since 3.7.10
	 * @return bool True if the request carries a valid, unexpired token
	 */
	protected function verify_dispatch_token() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The token is the request's authentication; its format is validated below.
		$token = isset( $_REQUEST[ self::DISPATCH_TOKEN_QUERY_ARG ] ) ? wp_unslash( $_REQUEST[ self::DISPATCH_TOKEN_QUERY_ARG ] ) : '';

		if ( ! is_string( $token ) || ! preg_match( '/^(\d{1,12})-([0-9a-f]{64})\z/', $token, $matches ) ) {
			return false;
		}

		$expires = (int) $matches[1];

		if ( $expires < time() ) {
			return false;
		}

		return hash_equals( $this->sign_dispatch_token( $expires ), $matches[2] );
	}


	/**
	 * Signs a dispatch token's expiry time.
	 *
	 * @since 3.7.10
	 * @param int $expires expiry timestamp
	 * @return string hex-encoded HMAC-SHA256
	 */
	protected function sign_dispatch_token( $expires ) {
		return hash_hmac( 'sha256', "async_request_dispatch|{$this->identifier}|{$expires}", wp_salt( 'nonce' ) );
	}


	/**
	 * Get query URL
	 *
	 * With a domain or subdomain per language, WPML and Polylang point admin-ajax.php at the current language's
	 * domain on storefront requests, and the async request would then build site URLs, such as product image URLs,
	 * on that domain while running in the default language. The URL is therefore built in the default language, as
	 * on a default-language storefront page. Nothing is switched without a multilingual plugin.
	 *
	 * @since 4.4.0
	 * @return string
	 */
	protected function get_query_url() {

		// Check if a child class has defined this property for a custom URL
		if ( property_exists( $this, 'query_url' ) ) {
			// Dynamic property; not defined in the parent class, and not a true lint error
			// phpcs:ignore 
			return $this->query_url;
		}

		return WPML::run_in_language(
			apply_filters( 'wpml_default_language', null ),
			static function () {
				return admin_url( 'admin-ajax.php' );
			}
		);
	}


	/**
	 * Get request args
	 *
	 * The dispatching request's cookies are not forwarded, so every async request runs as a logged-out user with no
	 * session, whatever dispatched it: wp-admin, a storefront checkout, the REST API, WP-Cron or WP-CLI. Forwarding
	 * them made the work depend on who triggered it, such as the WPML language an admin had selected or the tax
	 * address of the shopper whose checkout changed the stock, and sent an admin's login cookies along.
	 *
	 * In 4.6.3 renamed from get_post_args to get_request_args
	 *
	 * @since 4.4.0
	 * @return array
	 */
	protected function get_request_args() {

		// Check if a child class has defined this property for custom request args
		if ( property_exists( $this, 'request_args' ) ) {
			// Dynamic property; not defined in the parent class, and not a true lint error
			// phpcs:ignore 
			return $this->request_args;
		}

		return array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'body'      => $this->data,
			'cookies'   => array(),
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		);
	}


	/**
	 * Maybe handle
	 *
	 * Check for a valid dispatch token and pass to handler.
	 *
	 * @since 4.4.0
	 */
	public function maybe_handle() {
		if ( ! $this->verify_dispatch_token() ) {
			wp_die( -1, 403 );
		}

		$this->handle();

		wp_die();
	}


	/**
	 * Handle
	 *
	 * Override this method to perform any actions required
	 * during the async request.
	 *
	 * @since 4.4.0
	 */
	abstract protected function handle();
}
