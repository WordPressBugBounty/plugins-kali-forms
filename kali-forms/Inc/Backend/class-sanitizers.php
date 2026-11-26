<?php

namespace KaliForms\Inc\Backend;

use KaliForms\Inc\Utils\Click_Action_Guard;
use KaliForms\Inc\Utils\Security_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Sanitizers
 *
 * @package Inc\Libraries
 */
class Sanitizers {

	/**
	 * Sanitizes the input
	 *
	 * @param $input
	 *
	 * @return mixed
	 */
	public static function sanitize_datetime( $input ) {
		return is_array( $input ) ? sanitize_text_field( implode( '|', $input ) ) : sanitize_text_field( $input );
	}
	/**
	 * Sanitize the field mapper
	 *
	 * @param [type] $props
	 * @return void
	 */
	public static function sanitize_field_mapper( $props ) {
		$obj  = new \stdClass();
		$json = self::decode_json_meta( $props, false );

		if ( ! is_object( $json ) && ! is_array( $json ) ) {
			return self::encode_json_meta_for_storage( $obj );
		}

		foreach ( $json as $k => $v ) {
			// Use esc_attr for keys to ensure they're safe for HTML attributes
			$safe_key   = esc_attr( sanitize_text_field( $k ) );
			$safe_value = esc_js( sanitize_text_field( $v ) );

			$obj->{$safe_key} = $safe_value;
		}

		return self::encode_json_meta_for_storage( $obj );
	}

	/**
	 * Encode JSON for update_post_meta / add_post_meta.
	 *
	 * WordPress unslashes meta values before writing, so unicode escapes like
	 * \u0022 / \u0119 would lose their backslash unless we wp_slash first.
	 * JSON_HEX_QUOT keeps quotes as \u0022 (safe under unslash once slashed);
	 * JSON_UNESCAPED_UNICODE keeps non-ASCII as real UTF-8 in storage.
	 *
	 * @param mixed $data  Value to encode.
	 * @param int   $flags Extra json_encode flags (merged with defaults).
	 * @return string|false
	 */
	public static function encode_json_meta_for_storage( $data, $flags = 0 ) {
		$encoded = wp_json_encode( $data, $flags | JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT );
		if ( ! is_string( $encoded ) ) {
			return $encoded;
		}

		return wp_slash( $encoded );
	}
	/**
	 * Sanitize webhooks
	 *
	 * @param [type] $input
	 * @return void
	 */
	public static function sanitize_webhooks( $input ) {
		$sanitized = array();
		$json      = self::decode_json_meta( $input, false );
		if ( ! is_array( $json ) ) {
			return array();
		}

		$i = 0;
		foreach ( $json as $hook ) {
			++$i;
			$obj = new \stdClass();

			$obj->name           = empty( $hook->name ) ? __( 'WebHook', 'kali-forms' ) . ' #' . $i : sanitize_text_field( $hook->name );
			$obj->event          = sanitize_text_field( $hook->event );
			$obj->url            = esc_url( $hook->url );
			$obj->authentication = sanitize_text_field( $hook->authentication );
			$obj->method         = sanitize_text_field( $hook->method );
			$obj->format         = sanitize_text_field( $hook->format );
			$obj->headers        = array();
			$obj->body           = array();
			foreach ( $hook->headers as $header ) {
				$item        = new \stdClass();
				$item->key   = sanitize_text_field( $header->key );
				$item->value = sanitize_text_field( $header->value );

				$obj->headers[] = $item;
			}
			foreach ( $hook->body as $body ) {
				$item        = new \stdClass();
				$item->key   = sanitize_text_field( $body->key );
				$item->value = sanitize_text_field( $body->value );
				$obj->body[] = $item;
			}

			$conditions                   = new \stdClass();
			$conditions->conditionalLogic = sanitize_text_field( $hook->conditions->conditionalLogic );
			$conditions->conditions       = array();

			foreach ( $hook->conditions->conditions as $condition ) {
				$conditionObj                   = new \stdClass();
				$conditionObj->conditionalIndex = absint( $condition->conditionalIndex );
				$conditionObj->formField        = sanitize_text_field( $condition->formField );
				$conditionObj->formFieldType    = sanitize_text_field( $condition->formFieldType );
				$conditionObj->condition        = sanitize_text_field( $condition->condition );
				$conditionObj->value            = sanitize_text_field( $condition->value );

				$conditions->conditions[] = $conditionObj;
			}

			$obj->conditions = $conditions;
			$sanitized[]     = $obj;
		}

		return $sanitized;
	}
	/**
	 * Sanitizes a boolean field
	 *
	 * @param $input
	 *
	 * @return mixed
	 */
	public static function sanitize_boolean( $input ) {
		return filter_var( $input, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}
	/**
	 * Sanitize regular checkbox
	 *
	 * @param [type] $input
	 * @return void
	 */
	public static function sanitize_regular_checkbox( $input ) {
		return ( $input === 'on' || $input === '1' || $input === 1 ) ? 1 : 0;
	}
	/**
	 * Sanitize secure options for MAIL
	 *
	 * @param [type] $input
	 * @return void
	 */
	public static function sanitize_secure_options( $input ) {
		$val     = sanitize_text_field( $input );
		$allowed = array( 'None', 'SSL', 'TLS', 'STARTTLS' );

		return in_array( $val, $allowed ) ? $val : $allowed[0];
	}

	/**
	 * Sanitizes and hashes passwords
	 *
	 * @param [type] $input
	 * @return void
	 */
	public static function sanitize_and_hash_password( $input ) {
		return wp_hash_password( $input );
	}

	/**
	 * JSON post meta keys that may have been corrupted by legacy slash escaping.
	 *
	 * @var string[]
	 */
	private static $json_meta_keys = array(
		'kaliforms_field_components',
		'kaliforms_grid',
		'kaliforms_emails',
		'kaliforms_akismet_fields',
		'kaliforms_conditional_thank_you_message',
	);

	/**
	 * Prevent recursive meta repair while persisting a fixed value.
	 *
	 * @var array<string, bool>
	 */
	private static $repairing_meta = array();

	/**
	 * Register runtime hooks for JSON meta repair and wipe protection.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'get_post_metadata', array( __CLASS__, 'filter_repair_json_post_meta' ), 10, 4 );
		add_filter( 'update_post_metadata', array( __CLASS__, 'filter_prevent_json_meta_wipe' ), 10, 5 );
	}

	/**
	 * Block updates that would replace non-empty form JSON with empty JSON.
	 *
	 * @param null|bool $check      Whether to allow updating metadata.
	 * @param int       $object_id  Post ID.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value Meta value.
	 * @param mixed     $prev_value Previous value.
	 * @return null|bool
	 */
	public static function filter_prevent_json_meta_wipe( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		if ( ! in_array( $meta_key, self::$json_meta_keys, true ) ) {
			return $check;
		}

		if ( self::is_meaningful_json_meta( $meta_value ) ) {
			return $check;
		}

		if ( ! function_exists( 'get_post_type' ) || 'kaliforms_forms' !== get_post_type( $object_id ) ) {
			return $check;
		}

		$existing = function_exists( 'get_metadata_raw' )
			? get_metadata_raw( 'post', $object_id, $meta_key, true )
			: get_post_meta( $object_id, $meta_key, true );

		if ( self::is_meaningful_json_meta( $existing ) ) {
			// Short-circuit: keep existing meta, do not write empty JSON.
			return false;
		}

		return $check;
	}

	/**
	 * Optionally repair corrupted JSON post meta on read (in-memory only).
	 *
	 * @param mixed  $check      Short-circuit return value.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param bool   $single     Whether a single value was requested.
	 * @return mixed
	 */
	public static function filter_repair_json_post_meta( $check, $object_id, $meta_key, $single ) {
		if ( null !== $check || ! $single ) {
			return $check;
		}

		if ( ! in_array( $meta_key, self::$json_meta_keys, true ) ) {
			return null;
		}

		if ( ! function_exists( 'get_post_type' ) || 'kaliforms_forms' !== get_post_type( $object_id ) ) {
			return null;
		}

		$cache_key = $object_id . ':' . $meta_key;
		if ( ! empty( self::$repairing_meta[ $cache_key ] ) ) {
			return null;
		}

		self::$repairing_meta[ $cache_key ] = true;

		try {
			if ( ! function_exists( 'get_metadata_raw' ) ) {
				unset( self::$repairing_meta[ $cache_key ] );
				return null;
			}

			$raw = get_metadata_raw( 'post', $object_id, $meta_key, true );
			if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
				unset( self::$repairing_meta[ $cache_key ] );
				return null;
			}

			$repair = self::repair_json_meta_string( $raw );

			unset( self::$repairing_meta[ $cache_key ] );

			// Never persist from a read filter — a bad repair previously wiped forms
			// (e.g. "Quebec" matched as unicode "uebec"). Only return an in-memory fix.
			if ( ! is_array( $repair ) || empty( $repair['valid'] ) || empty( $repair['was_repaired'] ) ) {
				return null;
			}

			if ( empty( $repair['canonical'] ) || ! is_string( $repair['canonical'] ) ) {
				return null;
			}

			return $repair['canonical'];
		} catch ( \Exception $e ) {
			unset( self::$repairing_meta[ $cache_key ] );
			return null;
		}
	}

	/**
	 * Attempt to recover JSON from over-escaped post meta strings.
	 *
	 * @param string $value Raw meta value.
	 * @return array{valid:bool,was_repaired:bool,canonical:string,decoded:mixed}
	 */
	public static function repair_json_meta_string( $value ) {
		$failure = array(
			'valid'        => false,
			'was_repaired' => false,
			'canonical'    => '[]',
			'decoded'      => array(),
		);

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array(
				'valid'        => true,
				'was_repaired' => false,
				'canonical'    => '[]',
				'decoded'      => array(),
			);
		}

		$candidates = array( $value );
		$unslashed  = wp_unslash( $value );
		if ( $unslashed !== $value ) {
			$candidates[] = $unslashed;
		}

		foreach ( array_unique( $candidates ) as $candidate ) {
			$decoded = json_decode( $candidate, true );
			if ( JSON_ERROR_NONE !== json_last_error() ) {
				continue;
			}

			$repaired     = self::repair_corrupted_unicode_escapes( $decoded );
			$was_repaired = self::json_values_changed( $decoded, $repaired );

			return array(
				'valid'        => true,
				'was_repaired' => $was_repaired,
				'canonical'    => wp_json_encode( $repaired ),
				'decoded'      => $repaired,
			);
		}

		$repaired = self::iteratively_unescape_json_string( $value, 'wp_unslash' );
		if ( null !== $repaired ) {
			$repaired     = self::repair_corrupted_unicode_escapes( $repaired );
			$was_repaired = true;

			return array(
				'valid'        => true,
				'was_repaired' => $was_repaired,
				'canonical'    => wp_json_encode( $repaired ),
				'decoded'      => $repaired,
			);
		}

		$repaired = self::iteratively_unescape_json_string( $value, 'collapse_slashes' );
		if ( null !== $repaired ) {
			$repaired     = self::repair_corrupted_unicode_escapes( $repaired );
			$was_repaired = true;

			return array(
				'valid'        => true,
				'was_repaired' => $was_repaired,
				'canonical'    => wp_json_encode( $repaired ),
				'decoded'      => $repaired,
			);
		}

		return $failure;
	}

	/**
	 * Repair strings where JSON unicode escapes lost their backslash (e.g. Lu00e4 -> Lä).
	 *
	 * Only accepts likely legacy escapes (Latin-1 / Latin Extended-A / quotes /
	 * common punctuation). Broad matching previously corrupted real words like
	 * "Quebec" (matched "uebec" as U+EBEC).
	 *
	 * @param mixed $value Decoded JSON value.
	 * @return mixed
	 */
	public static function repair_corrupted_unicode_escapes( $value ) {
		if ( is_string( $value ) ) {
			if ( ! preg_match( '/(?<!\\\\)u(?:00[0-9a-fA-F]{2}|01[0-9a-fA-F]{2}|201[0-9a-fA-F])/', $value ) ) {
				return $value;
			}

			$repaired = preg_replace_callback(
				'/(?<!\\\\)u(00[0-9a-fA-F]{2}|01[0-9a-fA-F]{2}|201[0-9a-fA-F])/',
				static function ( $matches ) {
					$decoded = json_decode( '"\\u' . $matches[1] . '"' );
					if ( ! is_string( $decoded ) || $decoded === '' ) {
						return $matches[0];
					}

					$codepoint = self::unicode_codepoint( $decoded );
					if ( null === $codepoint || ! self::is_plausible_repaired_codepoint( $codepoint ) ) {
						return $matches[0];
					}

					return $decoded;
				},
				$value
			);

			return is_string( $repaired ) ? $repaired : $value;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::repair_corrupted_unicode_escapes( $item );
			}

			return $value;
		}

		if ( is_object( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value->{$key} = self::repair_corrupted_unicode_escapes( $item );
			}
		}

		return $value;
	}

	/**
	 * @param string $char Single UTF-8 character.
	 * @return int|null
	 */
	private static function unicode_codepoint( $char ) {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$ord = unpack( 'N', mb_convert_encoding( $char, 'UCS-4BE', 'UTF-8' ) );
			if ( is_array( $ord ) && isset( $ord[1] ) ) {
				return (int) $ord[1];
			}
		}

		$bytes = unpack( 'C*', $char );
		if ( ! is_array( $bytes ) || empty( $bytes ) ) {
			return null;
		}

		$bytes = array_values( $bytes );
		$b0    = $bytes[0];
		if ( $b0 < 0x80 ) {
			return $b0;
		}
		if ( $b0 < 0xE0 && isset( $bytes[1] ) ) {
			return ( ( $b0 & 0x1F ) << 6 ) | ( $bytes[1] & 0x3F );
		}
		if ( $b0 < 0xF0 && isset( $bytes[1], $bytes[2] ) ) {
			return ( ( $b0 & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F );
		}

		return null;
	}

	/**
	 * Whether a decoded codepoint is a plausible form-text character.
	 *
	 * @param int $codepoint
	 * @return bool
	 */
	private static function is_plausible_repaired_codepoint( $codepoint ) {
		// Straight double quote from JSON_HEX_QUOT corruption (u0022).
		if ( 0x0022 === $codepoint ) {
			return true;
		}

		// Latin-1 supplement (umlauts, ß, etc.)
		if ( $codepoint >= 0x00A0 && $codepoint <= 0x00FF ) {
			return true;
		}

		// Latin Extended-A (Polish, Czech, etc. — ę, ł, ž, …)
		if ( $codepoint >= 0x0100 && $codepoint <= 0x017F ) {
			return true;
		}

		// Common general punctuation used in captions (curly quotes, dashes)
		if ( $codepoint >= 0x2010 && $codepoint <= 0x2027 ) {
			return true;
		}

		return false;
	}

	/**
	 * @param mixed $before Original decoded JSON.
	 * @param mixed $after  Repaired decoded JSON.
	 */
	private static function json_values_changed( $before, $after ): bool {
		return wp_json_encode( $before ) !== wp_json_encode( $after );
	}

	/**
	 * Repeatedly unescape a JSON string until it decodes or stops changing.
	 *
	 * @param string $value  Raw value.
	 * @param string $method Unescape strategy.
	 * @return array|null
	 */
	private static function iteratively_unescape_json_string( $value, $method ) {
		$candidate = $value;

		for ( $i = 0; $i < 25; $i++ ) {
			$decoded = json_decode( $candidate, true );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				return $decoded;
			}

			if ( 'stripslashes' === $method ) {
				$next = stripslashes( $candidate );
			} elseif ( 'wp_unslash' === $method ) {
				$next = wp_unslash( $candidate );
			} else {
				$next = str_replace( '\\\\', '\\', $candidate );
			}

			if ( $next === $candidate ) {
				break;
			}

			$candidate = $next;
		}

		return null;
	}

	/**
	 * Decode JSON stored in post meta, tolerating legacy slash-escaping.
	 *
	 * On decode failure returns an empty array. Callers that must not wipe
	 * existing form data should check is_meaningful_json_meta() on the original
	 * input before treating an empty result as intentional.
	 *
	 * @param mixed $value   Raw meta value.
	 * @param bool  $assoc   json_decode associative flag.
	 * @param int   $depth   json_decode depth.
	 * @param int   $flags   json_decode flags.
	 * @return mixed
	 */
	public static function decode_json_meta( $value, $assoc = false, $depth = 512, $flags = 0 ) {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( is_object( $value ) ) {
			return $assoc ? (array) $value : $value;
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}

		$repair = self::repair_json_meta_string( $value );
		if ( empty( $repair['valid'] ) ) {
			return array();
		}

		$decoded = json_decode( $repair['canonical'], $assoc, $depth, $flags );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			return $decoded;
		}

		return array();
	}

	/**
	 * Whether a JSON meta string represents a meaningful (non-empty) form definition.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	public static function is_meaningful_json_meta( $value ) {
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		$trimmed = trim( $value );
		if ( '' === $trimmed || '[]' === $trimmed || '{}' === $trimmed || 'null' === $trimmed ) {
			return false;
		}

		return true;
	}

	/**
	 * Preserve the original payload when sanitization would wipe meaningful data.
	 *
	 * @param mixed  $original Original input.
	 * @param string $fallback Encoded fallback (usually "[]").
	 * @return string
	 */
	private static function preserve_or_fallback( $original, $fallback = '[]' ) {
		if ( is_string( $original ) && self::is_meaningful_json_meta( $original ) ) {
			return $original;
		}

		return $fallback;
	}

	/**
	 * @param $input
	 *
	 * @return false|string
	 */
	public static function sanitize_grid_layout( $input ) {
		$original = $input;
		$decoded  = self::decode_json_meta( $input );

		if ( ! is_array( $decoded ) ) {
			return self::preserve_or_fallback( $original );
		}

		if ( empty( $decoded ) && self::is_meaningful_json_meta( $original ) ) {
			return self::preserve_or_fallback( $original );
		}

		$sanitized = array();
		foreach ( $decoded as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$sanitized[] = Sanitizers::sanitize_grid_item( $item );
		}

		if ( empty( $sanitized ) && self::is_meaningful_json_meta( $original ) ) {
			return self::preserve_or_fallback( $original );
		}

		usort( $sanitized, array( 'KaliForms\Inc\Backend\Sanitizers', 'sort_by_row' ) );
		return self::encode_json_meta_for_storage( $sanitized );
	}
	/**
	 * Sort stuff by index
	 *
	 * @param [type] $a
	 * @param [type] $b
	 * @return void
	 */
	public static function sort_by_row( $a, $b ) {
		return strnatcmp( $a->y, $b->y );
	}

	/**
	 * @param $item
	 *
	 * @return \stdClass
	 */
	public static function sanitize_grid_item( $item ) {
		$grid_item         = new \stdClass();
		$grid_item->h      = absint( $item->h );
		$grid_item->i      = sanitize_key( $item->i );
		$grid_item->maxH   = absint( $item->maxH );
		$grid_item->minW   = absint( $item->minW );
		$grid_item->moved  = Sanitizers::sanitize_boolean( $item->moved );
		$grid_item->static = Sanitizers::sanitize_boolean( $item->static );
		$grid_item->w      = absint( $item->w );
		$grid_item->x      = absint( $item->x );
		$grid_item->y      = absint( $item->y );

		return $grid_item;
	}

	/**
	 * @param $input
	 *
	 * @return false|string
	 */
	public static function sanitize_field_components( $input ) {
		$original = $input;
		$decoded  = self::decode_json_meta( $input, false );

		// A field-component save never writes the submitted payload back.
		if ( ! is_array( $decoded ) || ( empty( $decoded ) && self::is_meaningful_json_meta( $original ) ) ) {
			return self::stored_field_components_or_empty();
		}

		$sanitized = array();
		foreach ( $decoded as $field ) {
			if ( is_array( $field ) ) {
				$field = (object) $field;
			}
			if ( ! is_object( $field ) ) {
				continue;
			}

			try {
				$sanitized[] = Sanitizers::sanitize_field_component( $field );
			} catch ( \Throwable $e ) {
				// Drop the field that cannot be sanitized. Do not restore the raw document.
				continue;
			}
		}

		if ( empty( $sanitized ) && self::is_meaningful_json_meta( $original ) ) {
			return self::stored_field_components_or_empty();
		}

		return self::encode_json_meta_for_storage( $sanitized );
	}

	/**
	 * Keep the definition already stored for the form being saved.
	 *
	 * @return string
	 */
	private static function stored_field_components_or_empty() {
		$form_id = self::form_id_from_current_save_request();
		if ( $form_id && 'kaliforms_forms' === get_post_type( $form_id ) ) {
			$stored = get_post_meta( $form_id, 'kaliforms_field_components', true );
			if ( is_string( $stored ) && '' !== $stored ) {
				return wp_slash( $stored );
			}
		}

		return self::encode_json_meta_for_storage( array() );
	}

	/**
	 * Post ID for the form save in progress, when the request carries one.
	 *
	 * @return int
	 */
	private static function form_id_from_current_save_request() {
		foreach ( array( 'post_ID', 'post_id' ) as $key ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				continue;
			}

			$id = absint( wp_unslash( $_POST[ $key ] ) );
			if ( $id ) {
				return $id;
			}
		}

		$candidates = array();
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$candidates[] = wp_unslash( $_SERVER['REQUEST_URI'] );
		}
		if ( isset( $_GET['rest_route'] ) ) {
			$candidates[] = wp_unslash( $_GET['rest_route'] );
		}

		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && preg_match( '#/kaliforms_forms/(\d+)#', $candidate, $matches ) ) {
				return absint( $matches[1] );
			}
		}

		return 0;
	}

	/**
	 * Run free-text content and captions through the post HTML policy
	 * before they are handed to the form builder.
	 *
	 * @param mixed $components Decoded field components.
	 * @return mixed
	 */
	public static function kses_loaded_field_html( $components ) {
		if ( ! is_array( $components ) ) {
			return $components;
		}

		foreach ( $components as $index => $component ) {
			$components[ $index ] = self::kses_component_html( $component );
		}

		return $components;
	}

	/**
	 * @param mixed $component Field component.
	 * @return mixed
	 */
	private static function kses_component_html( $component ) {
		if ( is_array( $component ) ) {
			$component = (object) $component;
		}
		if ( ! is_object( $component ) || empty( $component->properties ) ) {
			return $component;
		}

		$props = $component->properties;
		if ( is_array( $props ) ) {
			$props = (object) $props;
		}
		if ( ! is_object( $props ) ) {
			return $component;
		}

		foreach ( $props as $key => $value ) {
			if ( in_array( $key, array( 'content', 'caption' ), true ) && is_string( $value ) ) {
				$props->{$key} = wp_kses_post( $value );
			}

			if ( ! in_array( $key, array( 'choices', 'products' ), true ) || ( ! is_array( $value ) && ! is_object( $value ) ) ) {
				continue;
			}

			$items = array();
			foreach ( $value as $item ) {
				if ( is_array( $item ) ) {
					$item = (object) $item;
				}
				if ( is_object( $item ) ) {
					if ( isset( $item->caption ) && is_string( $item->caption ) ) {
						$item->caption = wp_kses_post( $item->caption );
					}
					if ( isset( $item->content ) && is_string( $item->content ) ) {
						$item->content = wp_kses_post( $item->content );
					}
				}
				$items[] = $item;
			}
			$props->{$key} = $items;
		}

		$component->properties = $props;
		return $component;
	}

	/**
	 * @param $item
	 *
	 * @return \stdClass
	 */
	public static function sanitize_field_component( $item ) {
		if ( is_array( $item ) ) {
			$item = (object) $item;
		}

		$fieldItem             = new \stdClass();
		$fieldItem->id         = sanitize_text_field( isset( $item->id ) ? $item->id : '' );
		$fieldItem->internalId = sanitize_key( isset( $item->internalId ) ? $item->internalId : '' );
		$fieldItem->label      = sanitize_text_field( isset( $item->label ) ? $item->label : '' );
		$properties            = isset( $item->properties ) ? $item->properties : new \stdClass();
		if ( is_array( $properties ) ) {
			$properties = (object) $properties;
		}
		if ( ! is_object( $properties ) ) {
			$properties = new \stdClass();
		}
		$fieldItem->properties = Sanitizers::sanitize_properties_object( $properties, $fieldItem->id );
		$fieldItem->constraint = ( empty( $item->constraint ) || 'none' === $item->constraint ) ? 'none' : absint( $item->constraint );
		return $fieldItem;
	}

	/**
	 * @param $item
	 *
	 * @return \stdClass
	 */
	public static function sanitize_properties_object( $item, $id ) {
		$props = new \stdClass();
		if ( is_array( $item ) ) {
			$item = (object) $item;
		}
		if ( ! is_object( $item ) ) {
			return $props;
		}

		foreach ( $item as $k => $v ) {
			if ( ! Security_Policy::is_safe_field_property_key( $k ) ) {
				continue;
			}
			if ( Click_Action_Guard::is_js_execution_property( $k ) ) {
				// onclick / on* / clickAction run as JavaScript. Escaping is not enough.
				$sanitized = Click_Action_Guard::sanitize_for_storage( $v );
				if ( 'clickAction' === $k || $sanitized !== '' ) {
					$props->{sanitize_text_field( $k )} = $sanitized;
				}
				continue;
			}
			if ( $k === 'price' ) {
				if ( ! is_scalar( $v ) ) {
					$props->{sanitize_text_field( $k )} = '';
					continue;
				}
				$props->{sanitize_text_field( $k )} = str_replace( ',', '', number_format( floatval( str_replace( ',', '.', (string) $v ) ), 2 ) );
				continue;
			}
			if ( $k === 'products' ) {
				$sanitized_data = array();
				foreach ( $v as $product ) {
					$sanitized_product = array(
						'id'    => sanitize_key( $product->id ),
						'label' => sanitize_text_field( $product->label ),
						'price' => str_replace( ',', '', number_format( floatval( str_replace( ',', '.', $product->price ) ), 2 ) ),
						'image' => Sanitizers::sanitize_object( $product->image ),
					);

					$sanitized_data[] = $sanitized_product;
				}

				$props->{sanitize_text_field( $k )} = $sanitized_data;
				continue;
			}
			if ( $id === 'imageRadio' && $k === 'choices' ) {
				$sanitized_data = array();
				foreach ( $v as $r_item ) {
					$sanitized_r_item = array(
						'label'   => sanitize_text_field( $r_item->label ),
						'caption' => sanitize_text_field( $r_item->caption ),
						'image'   => Sanitizers::sanitize_object( $r_item->image ),
					);

					$sanitized_data[] = $sanitized_r_item;
				}
				$props->{sanitize_text_field( $k )} = $sanitized_data;
				continue;
			}
			if ( $k === 'content' ) {
				$props->{sanitize_text_field( $k )} = wp_kses_post( $v );
				continue;
			}
			if ( $k === 'name' || $k === 'id' ) {
				if ( empty( $v ) ) {
					$v = $id . substr( md5( $id . wp_rand( 15, 50 ) ), 0, 3 );
				}

				$props->{sanitize_text_field( $k )} = sanitize_text_field( $v );
				continue;
			}

			$props->{sanitize_text_field( $k )} = is_string( $v )
				? sanitize_text_field( $v )
				: Sanitizers::sanitize_unknown( $v );
		}
		return $props;
	}

	/**
	 * When we're deep inside props, we dont really know what
	 * we're sanitizing so lets make sure everything is going
	 * according to plan
	 *
	 * @param [any] $value
	 * @return {*}
	 */
	public static function sanitize_unknown( $value ) {
		switch ( gettype( $value ) ) {
			case 'array':
				$value = Sanitizers::sanitize_array_with_props( $value );
				break;
			case 'boolean':
				$value = Sanitizers::sanitize_boolean( $value );
				break;
			case 'object':
				$value = Sanitizers::sanitize_object( $value );
				break;
			default:
				$value = sanitize_text_field( $value );
				break;
		}

		return $value;
	}

	/**
	 * Sanitizes the array
	 *
	 * @param [Array] $value
	 * @return array
	 */
	public static function sanitize_array_with_props( $value ) {
		$sanitized = array();

		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			$obj = new \stdClass();

			foreach ( $item as $k => $v ) {
				$safe_key   = esc_attr( sanitize_text_field( $k ) );
				$safe_value = esc_js( sanitize_text_field( $v ) );

				$obj->{$safe_key} = $safe_value;
			}

			$sanitized[] = $obj;
		}

		return $sanitized;
	}
	/**
	 * Sanitizes the object
	 *
	 * @param [stdClass] $value
	 * @return array
	 */
	public static function sanitize_object( $value ) {
		if ( ! is_object( $value ) ) {
			return false;
		}

		$obj = new \stdClass();
		foreach ( (array) $value as $k => $v ) {
			$safe_key   = esc_attr( sanitize_text_field( $k ) );
			$safe_value = esc_js( sanitize_text_field( $v ) );

			$obj->{$safe_key} = $safe_value;
		}

		return $obj;
	}

	/**
	 * Sanitizer for the email builder
	 *
	 * @param [Array] $value
	 * @return void
	 */
	public static function sanitize_email_builder( $value ) {
		$original  = $value;
		$decoded   = self::decode_json_meta( $value, false );
		$sanitized = array();

		if ( ! is_array( $decoded ) ) {
			return self::preserve_or_fallback( $original );
		}

		if ( empty( $decoded ) && self::is_meaningful_json_meta( $original ) ) {
			return self::preserve_or_fallback( $original );
		}

		foreach ( $decoded as $item ) {
			if ( is_array( $item ) ) {
				$item = (object) $item;
			}
			if ( ! is_object( $item ) ) {
				continue;
			}
			$obj = new \stdClass();
			foreach ( $item as $k => $v ) {
				if ( $k === 'emailContentType' ) {
					$obj->{sanitize_text_field( $k )} = in_array( $v, array( 'plain', 'html' ), true ) ? $v : 'html';
					continue;
				}
				if ( $k === 'emailBody' ) {
					if ( isset( $item->emailContentType ) && $item->emailContentType === 'plain' ) {
						$obj->{sanitize_text_field( $k )} = sanitize_textarea_field( $v );
						continue;
					}
					if ( isset( $item->saveAsHtml ) && $item->saveAsHtml ) {
						$obj->{sanitize_text_field( $k )} = wp_kses_post( $v );
						continue;
					}

					$obj->{sanitize_text_field( $k )} = wp_kses_post( str_replace( array( "\n", "\r" ), '', $v ) );
					continue;
				}
				if ( $k === 'emailAttachmentMediaIds' ) {
					$obj->{sanitize_text_field( $k )} = is_string( $v )
						? Sanitizers::rewrite_value_to_new_type( $v )
						: Sanitizers::sanitize_new_media_type( $v );

					continue;
				}
				$obj->{sanitize_text_field( $k )} = sanitize_text_field( $v );
			}

			$cleaned = array_filter( get_object_vars( $obj ) );
			if ( ! empty( $cleaned ) && count( $cleaned ) > 1 ) {
				$sanitized[] = $obj;
			}
		}

		if ( empty( $sanitized ) && self::is_meaningful_json_meta( $original ) ) {
			return self::preserve_or_fallback( $original );
		}

		return self::encode_json_meta_for_storage( $sanitized );
	}

	/**
	 * This function will re-write the value from the email media attachments
	 *
	 * @param [type] $val
	 * @return void
	 */
	public static function rewrite_value_to_new_type( $val ) {
		$attachments = explode( ',', $val );
		$sanitized   = array();
		foreach ( $attachments as $id ) {
			if ( empty( $id ) ) {
				continue;
			}
			if ( ! self::current_user_may_attach_media( (int) $id ) ) {
				continue;
			}
			$obj          = new \stdClass();
			$prev         = wp_get_attachment_image_src( $id, 'form-edit-image-preview' );
			$obj->id      = $id;
			$obj->fullUrl = wp_get_attachment_url( $id );
			$obj->preview = isset( $prev[0] ) ? $prev[0] : '';

			$sanitized[] = $obj;
		}

		return $sanitized;
	}

	/**
	 * Sanitize the email media attachments
	 *
	 * @param [type] $val
	 * @return void
	 */
	public static function sanitize_new_media_type( $val ) {
		$sanitized = array();
		foreach ( $val as $idx => $media ) {
			$media_id = 0;
			if ( is_object( $media ) && isset( $media->id ) ) {
				$media_id = (int) $media->id;
			} elseif ( is_array( $media ) && isset( $media['id'] ) ) {
				$media_id = (int) $media['id'];
			}

			if ( $media_id > 0 && ! self::current_user_may_attach_media( $media_id ) ) {
				continue;
			}

			$entry = new \stdClass();
			foreach ( $media as $k => $v ) {
				$entry->{$k} = sanitize_text_field( $v );
			}
			$sanitized[] = $entry;
		}

		return $sanitized;
	}

	/**
	 * Whether the current user may store this attachment on a notification.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	private static function current_user_may_attach_media( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return false;
		}

		if ( get_post_type( $attachment_id ) !== 'attachment' ) {
			return false;
		}

		$can_edit = current_user_can( 'edit_post', $attachment_id );

		return Security_Policy::is_media_attachment_allowed(
			0,
			'',
			'',
			array(),
			$can_edit
		);
	}
}
