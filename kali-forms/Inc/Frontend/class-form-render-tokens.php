<?php

namespace KaliForms\Inc\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-render tokens that identify forms this request created.
 *
 * The list is passed to the frontend via wp_localize_script so post HTML
 * cannot mint a trusted form container.
 */
class Form_Render_Tokens {

	/**
	 * Tokens issued during the current request.
	 *
	 * @var string[]
	 */
	private static $tokens = array();

	/**
	 * Whether the footer localize hooks have been registered.
	 *
	 * @var bool
	 */
	private static $hooks_registered = false;

	/**
	 * Issue a new token and append it to the request list.
	 *
	 * @return string
	 */
	public static function issue() {
		$token = self::generate();
		self::$tokens[] = $token;

		return $token;
	}

	/**
	 * Return all tokens issued in this request.
	 *
	 * @return string[]
	 */
	public static function all() {
		return self::$tokens;
	}

	/**
	 * Generate a hard-to-guess token string.
	 *
	 * @return string
	 */
	private static function generate() {
		if ( function_exists( 'random_bytes' ) ) {
			try {
				return bin2hex( random_bytes( 16 ) );
			} catch ( \Exception $e ) {
				// Fall through to the next source.
			}
		}

		if ( function_exists( 'openssl_random_pseudo_bytes' ) ) {
			$bytes = openssl_random_pseudo_bytes( 16 );
			if ( false !== $bytes ) {
				return bin2hex( $bytes );
			}
		}

		return wp_generate_password( 32, false, false );
	}

	/**
	 * Ensure footer hooks re-localize tokens before scripts print.
	 *
	 * @param callable $callback Localization callback.
	 * @return void
	 */
	public static function ensure_footer_hooks( $callback ) {
		if ( self::$hooks_registered ) {
			return;
		}

		self::$hooks_registered = true;
		add_action( 'wp_footer', $callback, 9 );
		add_action( 'admin_footer', $callback, 9 );
	}
}
