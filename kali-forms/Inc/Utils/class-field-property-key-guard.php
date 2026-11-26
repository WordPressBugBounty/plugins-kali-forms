<?php

namespace KaliForms\Inc\Utils;

use KaliForms\Inc\Backend\Sanitizers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Strip stored field property keys that are not safe HTML/data attribute tokens.
 *
 * Complements Click_Action_Guard (JS handlers). This guard only removes keys that
 * break out of attribute names via spaces, equals signs, or similar characters.
 */
class Field_Property_Key_Guard {

	/**
	 * Option set when every form has been checked for unsafe property keys.
	 *
	 * @var string
	 */
	const MIGRATION_OPTION = 'kaliforms_unsafe_field_property_keys_migrated';

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_migrate_unsafe_property_keys' ), 29 );
	}

	/**
	 * One-time cleanup: drop field property keys that are not a single safe token.
	 *
	 * @return void
	 */
	public static function maybe_migrate_unsafe_property_keys() {
		if ( get_option( self::MIGRATION_OPTION ) ) {
			return;
		}

		$forms = get_posts(
			array(
				'post_type'              => 'kaliforms_forms',
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		foreach ( $forms as $form_id ) {
			self::migrate_form( (int) $form_id );
		}

		update_option( self::MIGRATION_OPTION, '1', false );
	}

	/**
	 * Remove unsafe property keys from one form's field_components meta.
	 *
	 * @param int $form_id Form post ID.
	 * @return void
	 */
	private static function migrate_form( $form_id ) {
		$form_id = absint( $form_id );
		if ( ! $form_id ) {
			return;
		}

		$raw    = get_post_meta( $form_id, 'kaliforms_field_components', true );
		$fields = Sanitizers::decode_json_meta( $raw, false );
		if ( ! is_array( $fields ) ) {
			return;
		}

		$changed = false;
		foreach ( $fields as $index => $field ) {
			$did_change       = false;
			$fields[ $index ] = self::strip_unsafe_keys_from_component( $field, $did_change );
			if ( $did_change ) {
				$changed = true;
			}
		}

		if ( ! $changed ) {
			return;
		}

		update_post_meta( $form_id, 'kaliforms_field_components', Sanitizers::encode_json_meta_for_storage( $fields ) );
	}

	/**
	 * Drop unsafe keys from a single field component's properties.
	 *
	 * @param mixed $component  Field component object or array.
	 * @param bool  $changed    Set true when a key is removed.
	 * @return mixed
	 */
	private static function strip_unsafe_keys_from_component( $component, &$changed = false ) {
		if ( is_object( $component ) && isset( $component->properties ) && is_object( $component->properties ) ) {
			foreach ( array_keys( get_object_vars( $component->properties ) ) as $key ) {
				if ( Security_Policy::is_safe_field_property_key( $key ) ) {
					continue;
				}
				unset( $component->properties->{$key} );
				$changed = true;
			}
			return $component;
		}

		if ( is_array( $component ) && isset( $component['properties'] ) && is_array( $component['properties'] ) ) {
			foreach ( array_keys( $component['properties'] ) as $key ) {
				if ( Security_Policy::is_safe_field_property_key( $key ) ) {
					continue;
				}
				unset( $component['properties'][ $key ] );
				$changed = true;
			}
		}

		return $component;
	}
}
