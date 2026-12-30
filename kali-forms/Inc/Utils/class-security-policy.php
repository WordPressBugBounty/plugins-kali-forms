<?php

namespace KaliForms\Inc\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure security decisions used by builder payloads, REST, and email sending.
 *
 * Methods avoid WordPress globals so they can be regression-tested without a boot.
 */
class Security_Policy {

	/**
	 * Whether a field property key is a single safe HTML/data attribute token.
	 *
	 * Rejects spaces, equals signs, slashes, and other characters that break
	 * out of `data-{name}="..."` when the key is used as an attribute name.
	 *
	 * @param mixed $key Property name from field_components.
	 * @return bool
	 */
	public static function is_safe_field_property_key( $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			return false;
		}

		return (bool) preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/', $key );
	}

	/**
	 * Neutralise shortcode delimiters in already-escaped HTML attribute text.
	 *
	 * WordPress runs do_shortcode() on the_content after dynamic blocks render,
	 * including inside attribute values. Decimal entities such as &#91; are
	 * restored to live brackets at the end of that pass. Hex entities keep the
	 * delimiters inert through later shortcode passes while the browser still
	 * shows the literal brackets.
	 *
	 * Callers must pass a string that has already been escaped (e.g. esc_attr()).
	 *
	 * @param mixed $value Escaped attribute value.
	 * @return string Encoded string, or unchanged non-string input.
	 */
	public static function encode_shortcode_brackets( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$value = str_replace(
			array( '&#91;', '&#93;', '&#091;', '&#093;' ),
			array( '[', ']', '[', ']' ),
			$value
		);

		return str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), $value );
	}

	/**
	 * Builder/REST flag for whether Akismet is configured.
	 *
	 * Never returns the raw wordpress_api_key value.
	 *
	 * @param mixed $raw_key Option value from wordpress_api_key.
	 * @return string '1' when configured, '0' otherwise.
	 */
	public static function akismet_key_flag( $raw_key ) {
		if ( ! is_scalar( $raw_key ) ) {
			return '0';
		}

		$key = trim( (string) $raw_key );
		if ( $key === '' || $key === '0' ) {
			return '0';
		}

		return '1';
	}

	/**
	 * Whether a forms REST item request may proceed for the given post.
	 *
	 * @param string|null $post_type          Post type of the requested ID, or null when missing.
	 * @param string      $expected_post_type Required post type (kaliforms_forms).
	 * @param int|null    $post_author        Author user ID, or null when missing.
	 * @param int         $current_user_id    Current user ID.
	 * @param bool        $is_admin           Whether the user has manage_options.
	 * @return string 'ok', 'not_found', or 'forbidden'.
	 */
	public static function form_item_access_result( $post_type, $expected_post_type, $post_author, $current_user_id, $is_admin ) {
		if ( null === $post_type || (string) $post_type !== (string) $expected_post_type ) {
			return 'not_found';
		}

		if ( $is_admin ) {
			return 'ok';
		}

		if ( (int) $post_author === (int) $current_user_id && (int) $current_user_id > 0 ) {
			return 'ok';
		}

		return 'forbidden';
	}

	/**
	 * Whether an attachment URL may appear as an image in a notification or thank-you message.
	 *
	 * Public media without kaliforms_file_id is allowed (admin-placed template media).
	 * Private attachments, or any attachment that carries kaliforms_file_id, are allowed
	 * only when they belong to this submission.
	 *
	 * @param string $post_status            Attachment post_status.
	 * @param bool   $has_kaliforms_file_id  Whether the attachment carries kaliforms_file_id meta.
	 * @param bool   $belongs_to_submission  Whether the ID is from this submission's uploads.
	 * @return bool
	 */
	public static function is_email_image_attachment_allowed( $post_status, $has_kaliforms_file_id, $belongs_to_submission ) {
		$is_private_or_form_upload = ( (string) $post_status === 'private' ) || (bool) $has_kaliforms_file_id;
		if ( ! $is_private_or_form_upload ) {
			return true;
		}

		return (bool) $belongs_to_submission;
	}

	/**
	 * Choice data for an image-radio value when it is one of that field's image ids.
	 *
	 * @param mixed $field Field configuration object.
	 * @param mixed $value Submitted value.
	 * @return array|null
	 */
	public static function allowed_image_radio_choice( $field, $value ) {
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return null;
		}
		if ( ! is_object( $field ) || ! isset( $field->choices ) ) {
			return null;
		}

		$choices = $field->choices;
		if ( ! is_array( $choices ) && ! $choices instanceof \Traversable ) {
			return null;
		}

		foreach ( $choices as $choice ) {
			if ( ! is_object( $choice ) || ! isset( $choice->image ) || ! is_object( $choice->image ) || ! isset( $choice->image->id ) ) {
				continue;
			}
			if ( (string) $choice->image->id !== (string) $value ) {
				continue;
			}

			return array(
				'label'   => isset( $choice->label ) ? $choice->label : '',
				'caption' => isset( $choice->caption ) ? $choice->caption : '',
			);
		}

		return null;
	}

	/**
	 * Empty image-radio placeholder tokens for a field.
	 *
	 * @param string $field_name Field name.
	 * @return array
	 */
	public static function empty_image_radio_placeholders( $field_name ) {
		$field_name = (string) $field_name;

		return array(
			'{' . $field_name . ':title}'   => '',
			'{' . $field_name . ':image}'   => '',
			'{' . $field_name . ':id}'      => '',
			'{' . $field_name . ':url}'     => '',
			'{' . $field_name . ':label}'   => '',
			'{' . $field_name . ':caption}' => '',
			'{' . $field_name . ':anchor}'  => '',
		);
	}

	/**
	 * Whether a media-library attachment ID may be attached to a form notification.
	 *
	 * Allowed when the file was uploaded through this form's fileUpload/digitalSignature
	 * field, or when the form author can edit the attachment.
	 *
	 * @param int         $form_id               Current form ID.
	 * @param mixed       $attachment_form_id    kaliforms_form_id meta on the attachment.
	 * @param mixed       $attachment_field_name kaliforms_field_name meta on the attachment.
	 * @param array       $field_type_map        Field name => type for the current form.
	 * @param bool        $can_edit_attachment   Whether the form author can edit_post the attachment.
	 * @return bool
	 */
	public static function is_media_attachment_allowed( $form_id, $attachment_form_id, $attachment_field_name, array $field_type_map, $can_edit_attachment ) {
		$form_id = (int) $form_id;
		if ( $form_id > 0
			&& (string) $attachment_form_id === (string) $form_id
			&& is_string( $attachment_field_name )
			&& $attachment_field_name !== ''
			&& isset( $field_type_map[ $attachment_field_name ] )
		) {
			$type = $field_type_map[ $attachment_field_name ];
			if ( $type === 'fileUpload' || $type === 'digitalSignature' ) {
				return true;
			}
		}

		return (bool) $can_edit_attachment;
	}

	/**
	 * Whether a resolved filesystem path stays under the uploads base directory.
	 *
	 * @param string $file           Absolute path from get_attached_file().
	 * @param string $uploads_basedir Uploads basedir.
	 * @return bool
	 */
	public static function is_path_inside_uploads( $file, $uploads_basedir ) {
		if ( ! is_string( $file ) || $file === '' || ! is_string( $uploads_basedir ) || $uploads_basedir === '' ) {
			return false;
		}

		$file_real    = realpath( $file );
		$uploads_real = realpath( $uploads_basedir );
		if ( false === $file_real || false === $uploads_real ) {
			// Fall back to prefix match when realpath fails (missing file in tests).
			$file_norm    = self::normalize_path( $file );
			$uploads_norm = rtrim( self::normalize_path( $uploads_basedir ), '/' ) . '/';
			return strpos( $file_norm, $uploads_norm ) === 0 || $file_norm === rtrim( $uploads_norm, '/' );
		}

		$file_norm    = self::normalize_path( $file_real );
		$uploads_norm = rtrim( self::normalize_path( $uploads_real ), '/' ) . '/';

		return strpos( $file_norm, $uploads_norm ) === 0 || $file_norm === rtrim( $uploads_norm, '/' );
	}

	/**
	 * Normalize a filesystem path without requiring WordPress.
	 *
	 * @param string $path
	 * @return string
	 */
	private static function normalize_path( $path ) {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}

		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '#/+#', '/', $path );
		return $path;
	}

	/**
	 * Keep From only when it matches a site-controlled address; otherwise fall back.
	 *
	 * When the rejected From is a valid email, it is moved into Reply-To.
	 *
	 * @param string   $from_email      Substituted fromEmail value.
	 * @param string   $reply_to        Substituted replyTo value (comma-separated allowed).
	 * @param string[] $allowed_emails  Site-controlled addresses (admin, SMTP, return path).
	 * @param string[] $allowed_domains Domains that may appear after @ (site host, admin domain).
	 * @param string   $fallback_from   Address to use when From is rejected.
	 * @return array{fromEmail:string,replyTo:string}
	 */
	public static function constrain_from_email( $from_email, $reply_to, array $allowed_emails, array $allowed_domains, $fallback_from ) {
		$from_email    = is_string( $from_email ) ? trim( $from_email ) : '';
		$reply_to      = is_string( $reply_to ) ? trim( $reply_to ) : '';
		$fallback_from = is_string( $fallback_from ) ? trim( $fallback_from ) : '';

		$allowed_lookup = array();
		foreach ( $allowed_emails as $email ) {
			$email = strtolower( trim( (string) $email ) );
			if ( $email !== '' && self::is_valid_email( $email ) ) {
				$allowed_lookup[ $email ] = true;
			}
		}

		$domain_lookup = array();
		foreach ( $allowed_domains as $domain ) {
			$domain = strtolower( trim( (string) $domain ) );
			if ( $domain !== '' ) {
				$domain_lookup[ $domain ] = true;
			}
		}

		if ( self::is_allowed_from_address( $from_email, $allowed_lookup, $domain_lookup ) ) {
			return array(
				'fromEmail' => $from_email,
				'replyTo'   => $reply_to,
			);
		}

		$new_reply = $reply_to;
		if ( self::is_valid_email( $from_email ) ) {
			$new_reply = self::append_reply_to( $reply_to, $from_email );
		}

		$safe_from = self::is_valid_email( $fallback_from ) ? $fallback_from : '';

		return array(
			'fromEmail' => $safe_from,
			'replyTo'   => $new_reply,
		);
	}

	/**
	 * @param string $email
	 * @param array  $allowed_lookup Lowercased email => true.
	 * @param array  $domain_lookup  Lowercased domain => true.
	 * @return bool
	 */
	private static function is_allowed_from_address( $email, array $allowed_lookup, array $domain_lookup ) {
		if ( ! self::is_valid_email( $email ) ) {
			return false;
		}

		$lower = strtolower( $email );
		if ( isset( $allowed_lookup[ $lower ] ) ) {
			return true;
		}

		$at = strrpos( $lower, '@' );
		if ( false === $at ) {
			return false;
		}

		$domain = substr( $lower, $at + 1 );
		return isset( $domain_lookup[ $domain ] );
	}

	/**
	 * @param string $reply_to Existing Reply-To list.
	 * @param string $email    Address to append when missing.
	 * @return string
	 */
	private static function append_reply_to( $reply_to, $email ) {
		$parts = array_filter( array_map( 'trim', explode( ',', (string) $reply_to ) ) );
		foreach ( $parts as $part ) {
			if ( strtolower( $part ) === strtolower( $email ) ) {
				return implode( ',', $parts );
			}
		}
		$parts[] = $email;
		return implode( ',', $parts );
	}

	/**
	 * Lightweight email shape check that works without WordPress is_email().
	 *
	 * @param string $email
	 * @return bool
	 */
	public static function is_valid_email( $email ) {
		if ( ! is_string( $email ) || $email === '' ) {
			return false;
		}

		if ( function_exists( 'is_email' ) ) {
			return (bool) is_email( $email );
		}

		return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * Host portion of a URL or email, lowercased, without www.
	 *
	 * @param string $value URL, host, or email.
	 * @return string
	 */
	public static function extract_domain( $value ) {
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return '';
		}

		if ( strpos( $value, '@' ) !== false ) {
			$parts = explode( '@', $value );
			$host  = strtolower( end( $parts ) );
		} elseif ( preg_match( '#^https?://#i', $value ) ) {
			$host = strtolower( (string) parse_url( $value, PHP_URL_HOST ) );
		} else {
			$host = strtolower( $value );
		}

		if ( strpos( $host, 'www.' ) === 0 ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}
}
