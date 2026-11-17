<?php

namespace KaliForms\Inc\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure rules for webhook placeholder merges and notification attachment IDs.
 *
 * Keeps request-controlled kf_hooks from rewriting email routing, and decides
 * which attachment IDs a notification may use before get_attached_file().
 */
class Hook_Placeholder_Policy {

	/**
	 * Placeholder key pattern: {name} or {name:modifier}.
	 *
	 * name / modifier limited to letters, numbers, underscore, hyphen.
	 */
	const WEBHOOK_KEY_PATTERN = '/^\{([A-Za-z0-9_-]+)(?::([A-Za-z0-9_-]+))?\}$/';

	/**
	 * Whether a key is a braced webhook placeholder with a safe charset.
	 *
	 * @param mixed $key Placeholder map key.
	 * @return bool
	 */
	public static function is_webhook_placeholder_key( $key ) {
		return is_string( $key ) && (bool) preg_match( self::WEBHOOK_KEY_PATTERN, $key );
	}

	/**
	 * Hook name portion of a braced placeholder key.
	 *
	 * @param string $key Placeholder key.
	 * @return string|null
	 */
	public static function webhook_name_from_key( $key ) {
		if ( ! is_string( $key ) || ! preg_match( self::WEBHOOK_KEY_PATTERN, $key, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * Sanitize a scalar webhook value for the placeholder map.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_webhook_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = (string) $value;
		if ( function_exists( 'sanitize_text_field' ) ) {
			return sanitize_text_field( $text );
		}

		return trim( strip_tags( $text ) );
	}

	/**
	 * Copy only allowlisted webhook placeholders into the existing map.
	 *
	 * Unbraced keys, unknown hook names, and nested arrays are dropped.
	 * Existing non-empty placeholders are never overwritten; empty seeds may be filled.
	 *
	 * @param array    $existing                 Current placeholder map.
	 * @param array    $hooks                    kf_hooks entries (from server filters).
	 * @param string[] $configured_webhook_names Webhook names stored on the form.
	 * @return array
	 */
	public static function merge_webhook_placeholders( array $existing, array $hooks, array $configured_webhook_names ) {
		$allowed = array();
		foreach ( $configured_webhook_names as $name ) {
			if ( is_string( $name ) && $name !== '' ) {
				$allowed[ $name ] = true;
			}
		}

		foreach ( $hooks as $key => $value ) {
			if ( ! self::is_webhook_placeholder_key( $key ) ) {
				continue;
			}

			$hook_name = self::webhook_name_from_key( $key );
			if ( null === $hook_name || ! isset( $allowed[ $hook_name ] ) ) {
				continue;
			}

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			if ( array_key_exists( $key, $existing ) && $existing[ $key ] !== '' && null !== $existing[ $key ] ) {
				continue;
			}

			$existing[ $key ] = self::sanitize_webhook_value( $value );
		}

		return $existing;
	}

	/**
	 * Attachment IDs from stored emailAttachment field names that this submission may attach.
	 *
	 * Only fileUpload and digitalSignature field names are considered.
	 * When validated_upload_ids is an array, fileUpload IDs must appear in it.
	 * digitalSignature IDs are not checked against that list.
	 *
	 * @param string   $email_attachment     Comma-separated field names from stored config.
	 * @param array    $data                 Submission data.
	 * @param array    $field_type_map       Field name => type.
	 * @param int[]|null $validated_upload_ids Token-validated IDs, or null for admin resend.
	 * @return int[]
	 */
	public static function resolve_field_attachment_ids( $email_attachment, array $data, array $field_type_map, $validated_upload_ids ) {
		$resolved = array();
		$fields   = array_filter( array_map( 'trim', explode( ',', (string) $email_attachment ) ) );

		foreach ( $fields as $field_name ) {
			if ( $field_name === '' || ! isset( $field_type_map[ $field_name ] ) ) {
				continue;
			}

			$type = $field_type_map[ $field_name ];
			if ( $type !== 'fileUpload' && $type !== 'digitalSignature' ) {
				continue;
			}

			if ( ! isset( $data[ $field_name ] ) || $data[ $field_name ] === '' ) {
				continue;
			}

			$raw = $data[ $field_name ];
			if ( is_string( $raw ) && strpos( $raw, 'data:' ) === 0 ) {
				continue;
			}

			$parts = explode( ',', (string) $raw );
			foreach ( $parts as $part ) {
				$attachment_id = (int) $part;
				if ( $attachment_id <= 0 ) {
					continue;
				}

				if (
					$type === 'fileUpload'
					&& is_array( $validated_upload_ids )
					&& ! in_array( $attachment_id, $validated_upload_ids, true )
				) {
					continue;
				}

				$resolved[] = $attachment_id;
			}
		}

		return $resolved;
	}

	/**
	 * Positive attachment IDs stored on the notification media-library setting.
	 *
	 * Accepts a comma-separated string or an array of objects/arrays with id.
	 * Does not call WordPress; the caller confirms each ID is an attachment post.
	 *
	 * @param mixed $media_ids Stored emailAttachmentMediaIds value.
	 * @return int[]
	 */
	public static function parse_media_attachment_ids( $media_ids ) {
		$ids = array();

		if ( is_array( $media_ids ) ) {
			foreach ( $media_ids as $media ) {
				if ( is_object( $media ) && isset( $media->id ) ) {
					$ids[] = (int) $media->id;
				} elseif ( is_array( $media ) && isset( $media['id'] ) ) {
					$ids[] = (int) $media['id'];
				} elseif ( is_numeric( $media ) ) {
					$ids[] = (int) $media;
				}
			}
		} else {
			$parts = array_filter( array_map( 'trim', explode( ',', (string) $media_ids ) ) );
			foreach ( $parts as $part ) {
				if ( is_numeric( $part ) ) {
					$ids[] = (int) $part;
				}
			}
		}

		$positive = array();
		foreach ( $ids as $id ) {
			if ( $id > 0 ) {
				$positive[] = $id;
			}
		}

		return $positive;
	}

	/**
	 * Filter media-library attachment IDs that this form notification may attach.
	 *
	 * @param int[] $media_ids      Candidate attachment IDs.
	 * @param int   $form_id        Current form ID.
	 * @param array $field_type_map Field name => type for the current form.
	 * @param int   $form_author_id Form author user ID (for edit_post checks).
	 * @return int[]
	 */
	public static function resolve_media_attachment_ids( array $media_ids, $form_id, array $field_type_map, $form_author_id ) {
		$allowed = array();
		$form_id = (int) $form_id;

		foreach ( $media_ids as $media_id ) {
			$media_id = (int) $media_id;
			if ( $media_id <= 0 ) {
				continue;
			}

			if ( function_exists( 'get_post_type' ) && get_post_type( $media_id ) !== 'attachment' ) {
				continue;
			}

			$attachment_form_id    = function_exists( 'get_post_meta' ) ? get_post_meta( $media_id, 'kaliforms_form_id', true ) : '';
			$attachment_field_name = function_exists( 'get_post_meta' ) ? get_post_meta( $media_id, 'kaliforms_field_name', true ) : '';
			$can_edit              = false;
			if ( function_exists( 'user_can' ) && (int) $form_author_id > 0 ) {
				$can_edit = user_can( (int) $form_author_id, 'edit_post', $media_id );
			} elseif ( function_exists( 'current_user_can' ) ) {
				$can_edit = current_user_can( 'edit_post', $media_id );
			}

			if ( ! Security_Policy::is_media_attachment_allowed(
				$form_id,
				$attachment_form_id,
				$attachment_field_name,
				$field_type_map,
				$can_edit
			) ) {
				continue;
			}

			$allowed[] = $media_id;
		}

		return $allowed;
	}
}
