<?php

namespace KaliForms\Inc\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep visitor form uploads out of anonymous media REST and attachment pages.
 *
 * New uploads are created private with empty content. Existing attachments that
 * carry kaliforms_file_id are migrated once, and public reads are denied until
 * that migration finishes.
 */
class Form_Upload_Visibility {

	/**
	 * Meta key stamped on every Kali Forms visitor upload.
	 *
	 * @var string
	 */
	const FILE_ID_META = 'kaliforms_file_id';

	/**
	 * Option set when every existing form upload has been made private.
	 *
	 * @var string
	 */
	const MIGRATION_OPTION = 'kaliforms_form_uploads_private_v1';

	/**
	 * Attachments to migrate per request.
	 *
	 * @var int
	 */
	const MIGRATION_BATCH = 50;

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_migrate_existing_uploads' ), 28 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'filter_rest_attachment_query' ), 10, 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'deny_rest_media_item' ), 10, 3 );
		add_filter( 'rest_prepare_attachment', array( __CLASS__, 'prepare_attachment_response' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'block_attachment_page' ) );
	}

	/**
	 * Whether the current user may list or open form-upload attachments.
	 *
	 * @return bool
	 */
	public static function current_user_can_view() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Whether an attachment was uploaded through a Kali Forms file field.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	public static function is_form_upload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return false;
		}

		return metadata_exists( 'post', $attachment_id, self::FILE_ID_META );
	}

	/**
	 * One-time upgrade: make existing form uploads private and empty of caption content.
	 *
	 * @return void
	 */
	public static function maybe_migrate_existing_uploads() {
		if ( get_option( self::MIGRATION_OPTION ) ) {
			return;
		}

		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm
					ON pm.post_id = p.ID
					AND pm.meta_key = %s
				WHERE p.post_type = 'attachment'
				AND (
					p.post_status <> 'private'
					OR p.post_content <> ''
					OR p.post_excerpt <> ''
				)
				ORDER BY p.ID ASC
				LIMIT %d",
				self::FILE_ID_META,
				self::MIGRATION_BATCH
			)
		);

		if ( empty( $ids ) ) {
			update_option( self::MIGRATION_OPTION, '1', false );
			return;
		}

		foreach ( $ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! $attachment_id ) {
				continue;
			}

			$result = wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_status'  => 'private',
					'post_content' => '',
					'post_excerpt' => '',
				),
				true
			);

			if ( is_wp_error( $result ) || ! $result ) {
				continue;
			}

			$post = get_post( $attachment_id );
			if (
				! $post
				|| $post->post_status !== 'private'
				|| $post->post_content !== ''
				|| $post->post_excerpt !== ''
			) {
				continue;
			}
		}
	}

	/**
	 * Hide form uploads from the anonymous media collection.
	 *
	 * @param array            $args    WP_Query args for the media request.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public static function filter_rest_attachment_query( $args, $request ) {
		unset( $request );

		if ( self::current_user_can_view() ) {
			return $args;
		}

		if ( ! is_array( $args ) ) {
			$args = array();
		}

		if ( empty( $args['meta_query'] ) || ! is_array( $args['meta_query'] ) ) {
			$args['meta_query'] = array();
		}

		$args['meta_query'][] = array(
			'key'     => self::FILE_ID_META,
			'compare' => 'NOT EXISTS',
		);

		return $args;
	}

	/**
	 * Deny anonymous GET of a single form-upload media item.
	 *
	 * @param mixed             $result  Response to replace the requested one.
	 * @param \WP_REST_Server   $server  REST server.
	 * @param \WP_REST_Request  $request Request.
	 * @return mixed
	 */
	public static function deny_rest_media_item( $result, $server, $request ) {
		unset( $server );

		if ( null !== $result ) {
			return $result;
		}

		if ( self::current_user_can_view() ) {
			return $result;
		}

		if ( ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		if ( ! preg_match( '#^/wp/v2/media/(\d+)(?:/|$)#', $request->get_route(), $matches ) ) {
			return $result;
		}

		$attachment_id = absint( $matches[1] );
		if ( ! self::is_form_upload( $attachment_id ) ) {
			return $result;
		}

		return new \WP_Error(
			'rest_forbidden',
			esc_html__( 'Sorry, you are not allowed to view this media item.', 'kali-forms' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Blank description and caption for form uploads when a non-admin still gets a prepared response.
	 *
	 * @param \WP_REST_Response $response Response object.
	 * @param \WP_Post          $post     Attachment post.
	 * @param \WP_REST_Request  $request  Request object.
	 * @return \WP_REST_Response
	 */
	public static function prepare_attachment_response( $response, $post, $request ) {
		unset( $request );

		if ( self::current_user_can_view() ) {
			return $response;
		}

		if ( ! $post instanceof \WP_Post || ! self::is_form_upload( $post->ID ) ) {
			return $response;
		}

		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$data['description'] = array(
			'raw'      => '',
			'rendered' => '',
		);
		$data['caption']     = array(
			'raw'      => '',
			'rendered' => '',
		);

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Send a 404 for the public attachment page of a form upload.
	 *
	 * @return void
	 */
	public static function block_attachment_page() {
		if ( self::current_user_can_view() ) {
			return;
		}

		if ( ! is_attachment() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post || empty( $post->ID ) || ! self::is_form_upload( $post->ID ) ) {
			return;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		include get_query_template( '404' );
		exit;
	}
}
