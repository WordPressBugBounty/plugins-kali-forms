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
 * that migration finishes. Files stored before the dedicated directory existed
 * are denied at their old public URLs and then moved onto the same rule.
 */
class Form_Upload_Visibility {

	/**
	 * Meta key stamped on every Kali Forms visitor upload.
	 *
	 * @var string
	 */
	const FILE_ID_META = 'kaliforms_file_id';

	/**
	 * Meta key for a form upload kept off public uploads URLs when encryption cannot run.
	 *
	 * @var string
	 */
	const PRIVATE_PATH_META = 'kaliforms_private_upload_path';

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
	 * Directory name under uploads for new visitor files.
	 *
	 * @var string
	 */
	const STORAGE_DIR = 'kaliforms_uploads';

	/**
	 * Suffix that keeps stored bytes off the public attachment URL path.
	 *
	 * @var string
	 */
	const PROTECTED_SUFFIX = '.kfprotected';

	/**
	 * Header written in front of encrypted visitor bytes.
	 *
	 * @var string
	 */
	const STORAGE_MAGIC = "KFENC1\n";

	/**
	 * Option that stores the upload encryption secret.
	 *
	 * @var string
	 */
	const STORAGE_KEY_OPTION = 'kaliforms_form_upload_storage_key';

	/**
	 * HMAC length appended to encrypted files.
	 *
	 * @var int
	 */
	const STORAGE_MAC_LENGTH = 32;

	/**
	 * Temporary plaintext paths created for mail attachments.
	 *
	 * @var array
	 */
	private static $decoded_temps = array();

	/**
	 * Option set when every existing form upload lives in the dedicated directory.
	 *
	 * @var string
	 */
	const RELOCATION_OPTION = 'kaliforms_form_uploads_relocated_v1';

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public static function init() {
		self::ensure_protected_directory();
		self::maybe_relocate_existing_uploads();
		add_action( 'init', array( __CLASS__, 'maybe_migrate_existing_uploads' ), 28 );
		add_action( 'init', array( __CLASS__, 'ensure_protected_directory' ), 29 );
		add_action( 'init', array( __CLASS__, 'maybe_relocate_existing_uploads' ), 30 );
		add_action( 'init', array( __CLASS__, 'maybe_deny_direct_request' ), 1 );
		add_filter( 'get_attached_file', array( __CLASS__, 'filter_attached_file' ), 10, 2 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'filter_rest_attachment_query' ), 10, 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'deny_rest_media_item' ), 10, 3 );
		add_filter( 'rest_prepare_attachment', array( __CLASS__, 'prepare_attachment_response' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'block_attachment_page' ) );
		add_action( 'wp_ajax_kaliforms_download_form_upload', array( __CLASS__, 'download_form_upload' ) );
		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'filter_attachment_url' ), 10, 2 );
	}

	/**
	 * Authorized download URL for a form upload.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function download_url( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return '';
		}

		return add_query_arg(
			array(
				'action'        => 'kaliforms_download_form_upload',
				'attachment_id' => $attachment_id,
				'nonce'         => wp_create_nonce( 'kaliforms_download_form_upload_' . $attachment_id ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Keep form-upload file URLs off public responses.
	 *
	 * Administrators receive the authorized download path used by Form Entries.
	 *
	 * @param string $url           Attachment URL.
	 * @param int    $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function filter_attachment_url( $url, $attachment_id ) {
		if ( ! self::is_form_upload( $attachment_id ) ) {
			return $url;
		}

		if ( self::current_user_can_view() ) {
			return self::download_url( $attachment_id );
		}

		return '';
	}

	/**
	 * Stream a form upload to a user who can manage the site.
	 *
	 * @return void
	 */
	public static function download_form_upload() {
		if ( ! self::current_user_can_view() ) {
			status_header( 403 );
			exit;
		}

		$attachment_id = isset( $_REQUEST['attachment_id'] ) ? absint( wp_unslash( $_REQUEST['attachment_id'] ) ) : 0;
		$nonce         = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		if ( ! $attachment_id || ! wp_verify_nonce( $nonce, 'kaliforms_download_form_upload_' . $attachment_id ) ) {
			status_header( 403 );
			exit;
		}

		if ( ! self::is_form_upload( $attachment_id ) ) {
			status_header( 404 );
			exit;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! file_exists( $file ) ) {
			status_header( 404 );
			exit;
		}

		$filename = sanitize_file_name( get_the_title( $attachment_id ) );
		if ( '' === $filename ) {
			$filename = 'download';
		}

		$size = self::decoded_filesize( $file );
		if ( false === $size ) {
			status_header( 404 );
			exit;
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) $size );
		self::stream_decoded_file( $file );
		exit;
	}

	/**
	 * Absolute path of the dedicated form-upload directory.
	 *
	 * @return string
	 */
	public static function storage_basedir() {
		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( '' === $basedir ) {
			return '';
		}

		return trailingslashit( $basedir ) . self::STORAGE_DIR;
	}

	/**
	 * Public URL of the dedicated form-upload directory.
	 *
	 * @return string
	 */
	public static function storage_baseurl() {
		$uploads = wp_upload_dir();
		$baseurl = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
		if ( '' === $baseurl ) {
			return '';
		}

		return trailingslashit( $baseurl ) . self::STORAGE_DIR;
	}

	/**
	 * Point the current upload at the dedicated form-upload directory.
	 *
	 * @param array $dirs Upload directory data.
	 * @return array
	 */
	public static function filter_form_upload_dir( $dirs ) {
		if ( ! is_array( $dirs ) ) {
			return $dirs;
		}

		$subdir         = '/' . self::STORAGE_DIR;
		$dirs['subdir'] = $subdir;
		if ( ! empty( $dirs['basedir'] ) ) {
			$dirs['path'] = trailingslashit( $dirs['basedir'] ) . self::STORAGE_DIR;
		}
		if ( ! empty( $dirs['baseurl'] ) ) {
			$dirs['url'] = trailingslashit( $dirs['baseurl'] ) . self::STORAGE_DIR;
		}

		return $dirs;
	}

	/**
	 * Create the form-upload directory and close public listing and downloads.
	 *
	 * @return void
	 */
	public static function ensure_protected_directory() {
		$dir = self::storage_basedir();
		if ( '' === $dir ) {
			return;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			self::write_local_file( $index, "<?php\n// Silence is golden.\n" );
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules  = "# Kali Forms visitor uploads\n";
			$rules .= "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			$rules .= "Options -Indexes\n";
			self::write_local_file( $htaccess, $rules );
		}

		$web_config = trailingslashit( $dir ) . 'web.config';
		if ( ! file_exists( $web_config ) ) {
			$config  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
			$config .= "<configuration>\n<system.webServer>\n";
			$config .= "<authorization>\n<deny users=\"*\" />\n</authorization>\n";
			$config .= "</system.webServer>\n</configuration>\n";
			self::write_local_file( $web_config, $config );
		}
	}

	/**
	 * Deny an unauthenticated request that reached WordPress for a form-upload URL.
	 *
	 * Static file servers still need the directory deny rules. This covers
	 * requests that are routed through WordPress.
	 *
	 * @return void
	 */
	public static function maybe_deny_direct_request() {
		if ( self::current_user_can_view() ) {
			return;
		}

		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$request_path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		if ( ! is_string( $request_path ) || '' === $request_path ) {
			return;
		}

		$request_path = untrailingslashit( $request_path );

		$baseurl      = self::storage_baseurl();
		$storage_path = '' !== $baseurl ? wp_parse_url( $baseurl, PHP_URL_PATH ) : '';
		if ( is_string( $storage_path ) && '' !== $storage_path ) {
			$storage_path = untrailingslashit( $storage_path );
			if ( $storage_path === $request_path || 0 === strpos( $request_path, $storage_path . '/' ) ) {
				status_header( 403 );
				nocache_headers();
				exit;
			}
		}

		$relative = self::uploads_relative_request_path( $request_path );
		if ( '' === $relative ) {
			return;
		}

		if ( ! self::form_upload_id_for_relative_path( $relative ) ) {
			return;
		}

		status_header( 403 );
		nocache_headers();
		exit;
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
	 * Build a stored filename that is not the visitor's original name.
	 *
	 * @param string $original_name Original or current filename.
	 * @return string
	 */
	public static function unguessable_filename( $original_name ) {
		$original_name = sanitize_file_name( (string) $original_name );
		$extension     = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );
		$token         = wp_generate_password( 32, false, false );
		if ( '' === $extension ) {
			return $token;
		}

		return $token . '.' . $extension;
	}

	/**
	 * Move existing form uploads into the dedicated directory.
	 *
	 * Anonymous requests for the old public URL are denied before this runs.
	 * If a file cannot yet be moved, it is renamed in place so the original
	 * filename URL no longer serves it.
	 *
	 * @return void
	 */
	public static function maybe_relocate_existing_uploads() {
		if ( get_option( self::RELOCATION_OPTION ) ) {
			self::protect_existing_form_uploads();
			return;
		}

		self::ensure_protected_directory();

		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => self::FILE_ID_META,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $ids ) || ! is_array( $ids ) ) {
			update_option( self::RELOCATION_OPTION, '1', false );
			return;
		}

		$pending = false;
		foreach ( $ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! $attachment_id ) {
				continue;
			}

			if ( self::is_relocated_attachment( $attachment_id ) && self::form_upload_is_protected( $attachment_id ) ) {
				continue;
			}

			if ( self::is_relocated_attachment( $attachment_id ) ) {
				if ( ! self::protect_form_upload( $attachment_id ) ) {
					self::quarantine_unprotected_form_upload( $attachment_id );
					$pending = true;
				}
				continue;
			}

			if ( ! self::relocate_form_upload( $attachment_id ) ) {
				$pending = true;
			}
		}

		if ( ! $pending ) {
			update_option( self::RELOCATION_OPTION, '1', false );
		}
	}

	/**
	 * Relative uploads path for the current request, if it targets uploads.
	 *
	 * @param string $request_path Request path.
	 * @return string
	 */
	private static function uploads_relative_request_path( $request_path ) {
		$uploads      = wp_upload_dir();
		$baseurl      = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
		$uploads_path = '' !== $baseurl ? wp_parse_url( $baseurl, PHP_URL_PATH ) : '';
		if ( ! is_string( $uploads_path ) || '' === $uploads_path ) {
			return '';
		}

		$request_path = untrailingslashit( rawurldecode( (string) $request_path ) );
		$uploads_path = untrailingslashit( $uploads_path );
		if ( 0 !== strpos( $request_path, $uploads_path . '/' ) ) {
			return '';
		}

		return ltrim( substr( $request_path, strlen( $uploads_path ) ), '/' );
	}

	/**
	 * Form-upload attachment ID for a relative uploads path.
	 *
	 * @param string $relative Relative path under uploads.
	 * @return int
	 */
	private static function form_upload_id_for_relative_path( $relative ) {
		$relative = ltrim( str_replace( '\\', '/', (string) $relative ), '/' );
		if ( '' === $relative ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => '_wp_attached_file',
						'value' => $relative,
					),
				),
			)
		);

		if ( ! empty( $ids ) && self::is_form_upload( $ids[0] ) ) {
			return absint( $ids[0] );
		}

		return self::form_upload_id_for_derivative_path( $relative );
	}

	/**
	 * Form-upload attachment ID when the request targets a generated size.
	 *
	 * @param string $relative Relative path under uploads.
	 * @return int
	 */
	private static function form_upload_id_for_derivative_path( $relative ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => self::FILE_ID_META,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return 0;
		}

		foreach ( $ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! $attachment_id ) {
				continue;
			}

			$paths = self::attachment_relative_paths( $attachment_id );
			if ( in_array( $relative, $paths, true ) ) {
				return $attachment_id;
			}
		}

		return 0;
	}

	/**
	 * Relative upload paths that belong to an attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array
	 */
	private static function attachment_relative_paths( $attachment_id ) {
		$paths    = array();
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		if ( '' !== $relative ) {
			$paths[] = $relative;
		}

		if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
			return $paths;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $metadata ) || ! is_array( $metadata ) ) {
			return $paths;
		}

		$directory = dirname( $relative );
		if ( '.' === $directory ) {
			$directory = '';
		}

		if ( ! empty( $metadata['original_image'] ) ) {
			$paths[] = self::join_relative_path( $directory, $metadata['original_image'] );
		}

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$paths[] = self::join_relative_path( $directory, $size['file'] );
			}
		}

		return array_values( array_unique( array_filter( $paths ) ) );
	}

	/**
	 * Join a uploads directory and filename into a relative path.
	 *
	 * @param string $directory Relative directory.
	 * @param string $filename  Filename.
	 * @return string
	 */
	private static function join_relative_path( $directory, $filename ) {
		$filename = ltrim( str_replace( '\\', '/', (string) $filename ), '/' );
		if ( '' === $filename ) {
			return '';
		}
		if ( '' === $directory ) {
			return $filename;
		}

		return trailingslashit( $directory ) . $filename;
	}

	/**
	 * Whether the attachment already lives in the dedicated directory.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	private static function is_relocated_attachment( $attachment_id ) {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );

		return 0 === strpos( $relative, self::STORAGE_DIR . '/' );
	}

	/**
	 * Move one existing form upload onto the dedicated storage rule.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True when the file is in the dedicated directory or gone.
	 */
	private static function relocate_form_upload( $attachment_id ) {
		$old_path     = get_attached_file( $attachment_id );
		$old_relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$title        = get_the_title( $attachment_id );
		$source_name  = '' !== $title ? $title : wp_basename( $old_relative );
		$new_name     = self::unique_storage_filename( $source_name );
		$dest_dir     = self::storage_basedir();
		if ( '' === $dest_dir ) {
			return false;
		}

		$dest_path = trailingslashit( $dest_dir ) . $new_name . self::PROTECTED_SUFFIX;

		if ( ! is_string( $old_path ) || '' === $old_path || ! file_exists( $old_path ) ) {
			$public_old = self::public_attached_path( $attachment_id );
			if ( '' !== $public_old && file_exists( $public_old ) ) {
				$old_path = $public_old;
			} else {
				if ( ! self::protect_form_upload( $attachment_id ) ) {
					self::quarantine_unprotected_form_upload( $attachment_id );
				}
				return self::form_upload_is_protected( $attachment_id ) && ( self::is_relocated_attachment( $attachment_id ) || self::private_attached_path( $attachment_id ) || ! is_string( $old_path ) || '' === $old_path || ! file_exists( $old_path ) );
			}
		}

		$moved = self::move_file( $old_path, $dest_path );
		if ( ! $moved ) {
			self::hide_legacy_file_in_place( $attachment_id, $old_path );
			return false;
		}

		$public_old = self::public_attached_path( $attachment_id );
		if ( '' !== $public_old && $old_path !== $public_old && file_exists( $public_old ) ) {
			wp_delete_file( $public_old );
		}

		$new_relative = self::STORAGE_DIR . '/' . $new_name;
		self::update_attached_relative_path( $attachment_id, $new_relative );
		self::relocate_attachment_derivatives( $attachment_id, $old_path, $new_name );
		self::encode_file_in_place( $dest_path );
		if ( ! self::protect_form_upload( $attachment_id ) ) {
			self::quarantine_unprotected_form_upload( $attachment_id );
			return false;
		}

		$post = get_post( $attachment_id );
		if ( $post && 'private' !== $post->post_status ) {
			wp_update_post(
				array(
					'ID'          => $attachment_id,
					'post_status' => 'private',
				)
			);
		}

		return self::is_relocated_attachment( $attachment_id ) && self::form_upload_is_protected( $attachment_id );
	}

	/**
	 * Pick an unused unguessable filename in the dedicated directory.
	 *
	 * @param string $original_name Original filename.
	 * @return string
	 */
	private static function unique_storage_filename( $original_name ) {
		$dir  = self::storage_basedir();
		$name = self::unguessable_filename( $original_name );
		if ( '' === $dir ) {
			return $name;
		}

		$tries = 0;
		while ( ( file_exists( trailingslashit( $dir ) . $name ) || file_exists( trailingslashit( $dir ) . $name . self::PROTECTED_SUFFIX ) ) && $tries < 5 ) {
			$name = self::unguessable_filename( $original_name );
			$tries++;
		}

		return $name;
	}

	/**
	 * Rename a legacy file in place so the original filename URL stops working.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $old_path      Current absolute path.
	 * @return bool
	 */
	private static function hide_legacy_file_in_place( $attachment_id, $old_path ) {
		if ( ! is_string( $old_path ) || '' === $old_path || ! file_exists( $old_path ) ) {
			return false;
		}

		$dest_dir = self::storage_basedir();
		if ( '' !== $dest_dir ) {
			self::ensure_protected_directory();
			$new_name  = self::unique_storage_filename( wp_basename( $old_path ) );
			$dest_path = trailingslashit( $dest_dir ) . $new_name . self::PROTECTED_SUFFIX;
			if ( self::move_file( $old_path, $dest_path ) ) {
				self::update_attached_relative_path( $attachment_id, self::STORAGE_DIR . '/' . $new_name );
				if ( ! self::encode_file_in_place( $dest_path ) ) {
					self::quarantine_unprotected_form_upload( $attachment_id );
					return false;
				}
				return true;
			}
		}

		if ( self::PROTECTED_SUFFIX === substr( $old_path, -strlen( self::PROTECTED_SUFFIX ) ) ) {
			$old_path = substr( $old_path, 0, -strlen( self::PROTECTED_SUFFIX ) ) . self::PROTECTED_SUFFIX;
		} elseif ( file_exists( $old_path . self::PROTECTED_SUFFIX ) ) {
			$old_path = $old_path . self::PROTECTED_SUFFIX;
		}

		$source_name    = wp_basename( $old_path );
		$source_name    = preg_replace( '/' . preg_quote( self::PROTECTED_SUFFIX, '/' ) . '$/', '', $source_name );
		$new_name       = self::unguessable_filename( $source_name );
		$protected_path = trailingslashit( dirname( $old_path ) ) . $new_name . self::PROTECTED_SUFFIX;
		if ( $protected_path !== $old_path && ! self::move_file( $old_path, $protected_path ) ) {
			return false;
		}

		self::update_attached_relative_path( $attachment_id, self::relative_upload_path( trailingslashit( dirname( $protected_path ) ) . $new_name ) );
		if ( ! self::encode_file_in_place( $protected_path ) ) {
			self::quarantine_unprotected_form_upload( $attachment_id );
			return false;
		}

		return true;
	}

	/**
	 * Move generated sizes and the original image next to the relocated file.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $old_path      Previous absolute path.
	 * @param string $new_name      New stored filename.
	 * @return void
	 */
	private static function relocate_attachment_derivatives( $attachment_id, $old_path, $new_name ) {
		if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
			return;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $metadata ) || ! is_array( $metadata ) ) {
			return;
		}

		if ( is_string( $old_path ) && self::PROTECTED_SUFFIX === substr( $old_path, -strlen( self::PROTECTED_SUFFIX ) ) ) {
			$old_path = substr( $old_path, 0, -strlen( self::PROTECTED_SUFFIX ) );
		}
		$old_dir  = is_string( $old_path ) && '' !== $old_path ? dirname( $old_path ) : '';
		$dest_dir = self::storage_basedir();
		$stem     = pathinfo( $new_name, PATHINFO_FILENAME );

		if ( '' !== $old_dir && '' !== $dest_dir && ! empty( $metadata['original_image'] ) ) {
			$original_old = trailingslashit( $old_dir ) . $metadata['original_image'];
			$original_ext = strtolower( pathinfo( $metadata['original_image'], PATHINFO_EXTENSION ) );
			$original_new  = $stem . '-original' . ( '' !== $original_ext ? '.' . $original_ext : '' );
			$original_dest = trailingslashit( $dest_dir ) . $original_new . self::PROTECTED_SUFFIX;
			if ( file_exists( $original_old ) ) {
				self::move_file( $original_old, $original_dest );
			} elseif ( file_exists( $original_old . self::PROTECTED_SUFFIX ) ) {
				self::move_file( $original_old . self::PROTECTED_SUFFIX, $original_dest );
			}
			if ( file_exists( $original_dest ) ) {
				self::encode_file_in_place( $original_dest );
			}
			$metadata['original_image'] = $original_new;
		}

		if ( '' !== $old_dir && '' !== $dest_dir && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size_name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$size_old = trailingslashit( $old_dir ) . $size['file'];
				$size_ext = strtolower( pathinfo( $size['file'], PATHINFO_EXTENSION ) );
				$size_new  = $stem . '-' . sanitize_file_name( (string) $size_name ) . ( '' !== $size_ext ? '.' . $size_ext : '' );
				$size_dest = trailingslashit( $dest_dir ) . $size_new . self::PROTECTED_SUFFIX;
				if ( file_exists( $size_old ) ) {
					self::move_file( $size_old, $size_dest );
				} elseif ( file_exists( $size_old . self::PROTECTED_SUFFIX ) ) {
					self::move_file( $size_old . self::PROTECTED_SUFFIX, $size_dest );
				}
				if ( file_exists( $size_dest ) ) {
					self::encode_file_in_place( $size_dest );
				}
				$metadata['sizes'][ $size_name ]['file'] = $size_new;
			}
		}

		$metadata['file'] = self::STORAGE_DIR . '/' . $new_name;
		wp_update_attachment_metadata( $attachment_id, $metadata );
	}

	/**
	 * Store the attached-file path relative to uploads.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $relative      Relative path.
	 * @return void
	 */
	private static function update_attached_relative_path( $attachment_id, $relative ) {
		$relative = ltrim( str_replace( '\\', '/', (string) $relative ), '/' );
		if ( function_exists( 'update_attached_file' ) ) {
			update_attached_file( $attachment_id, $relative );
			return;
		}

		update_post_meta( $attachment_id, '_wp_attached_file', $relative );
	}

	/**
	 * Absolute path converted to a uploads-relative path.
	 *
	 * @param string $absolute Absolute filesystem path.
	 * @return string
	 */
	private static function relative_upload_path( $absolute ) {
		$uploads  = wp_upload_dir();
		$basedir  = isset( $uploads['basedir'] ) ? untrailingslashit( str_replace( '\\', '/', $uploads['basedir'] ) ) : '';
		$absolute = str_replace( '\\', '/', (string) $absolute );
		if ( '' === $basedir || 0 !== strpos( $absolute, $basedir . '/' ) ) {
			return '';
		}

		return ltrim( substr( $absolute, strlen( $basedir ) ), '/' );
	}

	/**
	 * Move a file, falling back to copy-and-delete.
	 *
	 * @param string $from Source path.
	 * @param string $to   Destination path.
	 * @return bool
	 */
	private static function move_file( $from, $to ) {
		if ( ! is_string( $from ) || ! is_string( $to ) || '' === $from || '' === $to ) {
			return false;
		}

		$dest_dir = dirname( $to );
		if ( ! wp_mkdir_p( $dest_dir ) ) {
			return false;
		}

		$filesystem = self::filesystem();
		if ( $filesystem && $filesystem->move( $from, $to, true ) && file_exists( $to ) ) {
			return true;
		}

		if ( $filesystem && $filesystem->copy( $from, $to, true ) && file_exists( $to ) ) {
			if ( method_exists( $filesystem, 'delete' ) ) {
				$filesystem->delete( $from );
			} else {
				wp_delete_file( $from );
			}
			return file_exists( $to ) && ! file_exists( $from );
		}

		if ( @rename( $from, $to ) && file_exists( $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}

		if ( ! @copy( $from, $to ) || ! file_exists( $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		wp_delete_file( $from );

		return file_exists( $to ) && ! file_exists( $from );
	}

	/**
	 * WordPress filesystem instance for local protection writes.
	 *
	 * @return object|null
	 */
	private static function filesystem() {
		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				$includes = ABSPATH . 'wp-admin/includes/file.php';
				if ( file_exists( $includes ) ) {
					require_once $includes;
				}
			}
			if ( function_exists( 'WP_Filesystem' ) ) {
				WP_Filesystem();
			}
		}

		return ! empty( $wp_filesystem ) ? $wp_filesystem : null;
	}

	/**
	 * Write a local file through the WordPress filesystem API.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents File contents.
	 * @return bool
	 */
	private static function write_local_file( $path, $contents ) {
		$filesystem = self::filesystem();
		$mode       = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		if ( $filesystem && $filesystem->put_contents( $path, $contents, $mode ) ) {
			return true;
		}

		return false !== file_put_contents( $path, $contents );
	}

	/**
	 * Read a local file through the WordPress filesystem API.
	 *
	 * @param string $path Absolute path.
	 * @return string|false
	 */
	private static function read_local_file( $path ) {
		$filesystem = self::filesystem();
		if ( $filesystem && $filesystem->exists( $path ) ) {
			$contents = $filesystem->get_contents( $path );
			if ( is_string( $contents ) ) {
				return $contents;
			}
		}

		if ( ! file_exists( $path ) ) {
			return false;
		}

		return file_get_contents( $path );
	}

	/**
	 * Absolute public path stored on the attachment, without the protection suffix.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function public_attached_path( $attachment_id ) {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		if ( '' === $relative ) {
			return '';
		}

		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( '' === $basedir ) {
			return '';
		}

		return trailingslashit( $basedir ) . $relative;
	}

	/**
	 * Resolve form-upload reads to the protected on-disk file.
	 *
	 * @param string $file          Attached file path.
	 * @param int    $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function filter_attached_file( $file, $attachment_id ) {
		if ( ! self::is_form_upload( $attachment_id ) ) {
			return $file;
		}

		$private = self::private_attached_path( $attachment_id );
		if ( '' !== $private ) {
			return $private;
		}

		$public = is_string( $file ) ? $file : '';
		if ( '' === $public ) {
			$public = self::public_attached_path( $attachment_id );
		}

		if ( '' !== $public && self::PROTECTED_SUFFIX === substr( $public, -strlen( self::PROTECTED_SUFFIX ) ) ) {
			return $public;
		}

		$protected = $public . self::PROTECTED_SUFFIX;
		if ( '' !== $public && file_exists( $protected ) ) {
			return $protected;
		}

		return $file;
	}

	/**
	 * Move a stored form upload off its public URL path.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	public static function protect_form_upload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return false;
		}

		$public = self::public_attached_path( $attachment_id );
		if ( '' === $public ) {
			return false;
		}

		if ( self::PROTECTED_SUFFIX === substr( $public, -strlen( self::PROTECTED_SUFFIX ) ) ) {
			$public = substr( $public, 0, -strlen( self::PROTECTED_SUFFIX ) );
		}

		$protected = $public . self::PROTECTED_SUFFIX;
		$path      = '';
		if ( file_exists( $protected ) ) {
			$path = $protected;
		} elseif ( file_exists( $public ) ) {
			$path = $public;
		}

		if ( '' === $path ) {
			return '' !== self::private_attached_path( $attachment_id );
		}

		$encoded = self::encode_file_in_place( $path );
		$encoded = self::encode_attachment_derivatives( $attachment_id ) && $encoded;

		return $encoded && self::form_upload_is_protected( $attachment_id );
	}

	/**
	 * Whether every stored path for a form upload is encrypted or gone.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	public static function form_upload_is_protected( $attachment_id ) {
		$paths = self::form_upload_disk_paths( $attachment_id );
		foreach ( $paths as $path ) {
			if ( file_exists( $path ) && ! self::is_encoded_file( $path ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Move an existing unprotected form upload off every public uploads URL.
	 *
	 * Administrators and mail can still read the quarantined copy.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	public static function quarantine_unprotected_form_upload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return false;
		}

		$existing = self::private_attached_path( $attachment_id );
		$source   = '';
		foreach ( self::form_upload_disk_paths( $attachment_id ) as $path ) {
			if ( file_exists( $path ) && ! self::is_encoded_file( $path ) ) {
				$source = $path;
				break;
			}
		}

		if ( '' === $source ) {
			return '' !== $existing;
		}

		$dir = self::private_storage_dir();
		if ( '' === $dir || ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			self::write_local_file( $index, "<?php\n// Silence is golden.\n" );
		}

		$dest = '' !== $existing ? $existing : trailingslashit( $dir ) . $attachment_id . '-' . wp_generate_password( 20, false, false );
		if ( $source !== $dest && ! self::move_file( $source, $dest ) ) {
			return false;
		}

		update_post_meta( $attachment_id, self::PRIVATE_PATH_META, $dest );

		foreach ( self::form_upload_disk_paths( $attachment_id ) as $path ) {
			if ( $path !== $dest && file_exists( $path ) && ! self::is_encoded_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		return file_exists( $dest );
	}

	/**
	 * Directory outside the public uploads URL map for quarantined form uploads.
	 *
	 * @return string
	 */
	private static function private_storage_dir() {
		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( '' === $basedir ) {
			return '';
		}

		return trailingslashit( dirname( untrailingslashit( $basedir ) ) ) . 'kaliforms_form_upload_private';
	}

	/**
	 * Quarantined path for a form upload, if the file is still there.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	private static function private_attached_path( $attachment_id ) {
		$path = get_post_meta( $attachment_id, self::PRIVATE_PATH_META, true );
		if ( ! is_string( $path ) || '' === $path || ! file_exists( $path ) ) {
			return '';
		}

		return $path;
	}

	/**
	 * Remove plaintext visitor bytes from statically servable upload URLs.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return void
	 */
	public static function remove_unprotected_form_upload( $attachment_id ) {
		$paths = self::form_upload_disk_paths( $attachment_id );
		foreach ( $paths as $path ) {
			if ( file_exists( $path ) && ! self::is_encoded_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Absolute on-disk paths that can serve a form upload.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array
	 */
	private static function form_upload_disk_paths( $attachment_id ) {
		$paths    = array();
		$public   = self::public_attached_path( $attachment_id );
		$attached = get_attached_file( $attachment_id );

		if ( is_string( $attached ) && '' !== $attached ) {
			$paths[] = $attached;
		}
		if ( '' !== $public ) {
			$paths[] = $public;
			$paths[] = $public . self::PROTECTED_SUFFIX;
		}

		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		$uploads  = wp_upload_dir();
		$basedir  = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( '' !== $relative && '' !== $basedir ) {
			foreach ( self::attachment_relative_paths( $attachment_id ) as $rel_path ) {
				$absolute = trailingslashit( $basedir ) . $rel_path;
				$paths[]  = $absolute;
				$paths[]  = $absolute . self::PROTECTED_SUFFIX;
			}
		}

		return array_values( array_unique( array_filter( $paths ) ) );
	}

	/**
	 * Encode generated sizes so a static GET of those on-disk paths cannot return the image.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	private static function encode_attachment_derivatives( $attachment_id ) {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		$uploads  = wp_upload_dir();
		$basedir  = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( '' === $relative || '' === $basedir ) {
			return true;
		}

		$ok    = true;
		$paths = self::attachment_relative_paths( $attachment_id );
		foreach ( $paths as $path ) {
			if ( $relative === $path ) {
				continue;
			}

			$absolute  = trailingslashit( $basedir ) . $path;
			$protected = $absolute . self::PROTECTED_SUFFIX;
			if ( file_exists( $protected ) ) {
				$ok = self::encode_file_in_place( $protected ) && $ok;
			} elseif ( file_exists( $absolute ) ) {
				$ok = self::encode_file_in_place( $absolute ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * Keep already relocated files off their public URL paths.
	 *
	 * @return void
	 */
	private static function protect_existing_form_uploads() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => self::FILE_ID_META,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return;
		}

		foreach ( $ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! self::protect_form_upload( $attachment_id ) ) {
				self::quarantine_unprotected_form_upload( $attachment_id );
			}
		}
	}

	/**
	 * Encrypt visitor bytes so a static GET of the on-disk path cannot recover the file.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private static function encode_file_in_place( $path ) {
		if ( ! is_string( $path ) || '' === $path || ! file_exists( $path ) ) {
			return false;
		}

		if ( self::is_encoded_file( $path ) ) {
			return true;
		}

		if ( ! self::can_encrypt() ) {
			return false;
		}

		$tmp = $path . '.kfencoding';
		$in  = fopen( $path, 'rb' );
		$out = fopen( $tmp, 'wb' );
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
			}
			return false;
		}

		fwrite( $out, self::STORAGE_MAGIC );
		fwrite( $out, pack( 'N', 0 ) );
		$plain_size = 0;
		$ok         = true;
		while ( ! feof( $in ) ) {
			$chunk = fread( $in, 8192 );
			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}
			$plain_size += strlen( $chunk );
			$sealed      = self::encrypt_chunk( $chunk );
			if ( false === $sealed ) {
				$ok = false;
				break;
			}
			fwrite( $out, pack( 'N', strlen( $sealed['ciphertext'] ) ) );
			fwrite( $out, $sealed['iv'] );
			fwrite( $out, $sealed['ciphertext'] );
		}
		fclose( $in );

		if ( $ok ) {
			fseek( $out, strlen( self::STORAGE_MAGIC ) );
			fwrite( $out, pack( 'N', $plain_size ) );
		}
		fclose( $out );

		if ( ! $ok ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}

		$mac = self::file_hmac( $tmp, filesize( $tmp ) );
		if ( false === $mac || false === file_put_contents( $tmp, $mac, FILE_APPEND ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}

		if ( ! self::move_file( $tmp, $path ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return self::is_encoded_file( $path );
		}

		return self::is_encoded_file( $path );
	}

	/**
	 * Whether a stored file already has the encryption header.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private static function is_encoded_file( $path ) {
		if ( ! is_string( $path ) || ! file_exists( $path ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}

		$head = fread( $handle, strlen( self::STORAGE_MAGIC ) );
		fclose( $handle );

		return self::STORAGE_MAGIC === $head;
	}

	/**
	 * Whether OpenSSL can encrypt stored uploads.
	 *
	 * @return bool
	 */
	private static function can_encrypt() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) && function_exists( 'openssl_random_pseudo_bytes' );
	}

	/**
	 * Site secret used to encrypt stored visitor uploads.
	 *
	 * @return string
	 */
	private static function storage_key() {
		$key = get_option( self::STORAGE_KEY_OPTION, '' );
		if ( is_string( $key ) && '' !== $key ) {
			return $key;
		}

		$key = wp_generate_password( 64, false, false );
		update_option( self::STORAGE_KEY_OPTION, $key, false );

		return $key;
	}

	/**
	 * Binary key for AES encryption.
	 *
	 * @return string
	 */
	private static function encryption_key() {
		return hash( 'sha256', 'enc|' . self::storage_key(), true );
	}

	/**
	 * Binary key for the file HMAC.
	 *
	 * @return string
	 */
	private static function mac_key() {
		return hash( 'sha256', 'mac|' . self::storage_key(), true );
	}

	/**
	 * Encrypt one plaintext chunk.
	 *
	 * @param string $chunk Plaintext bytes.
	 * @return array|false
	 */
	private static function encrypt_chunk( $chunk ) {
		$strong = false;
		$iv     = openssl_random_pseudo_bytes( 16, $strong );
		if ( ! is_string( $iv ) || 16 !== strlen( $iv ) ) {
			return false;
		}

		$ciphertext = openssl_encrypt( $chunk, 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );
		if ( ! is_string( $ciphertext ) || '' === $ciphertext ) {
			return false;
		}

		return array(
			'iv'         => $iv,
			'ciphertext' => $ciphertext,
		);
	}

	/**
	 * Decrypt one ciphertext chunk.
	 *
	 * @param string $ciphertext Encrypted bytes.
	 * @param string $iv         Chunk IV.
	 * @return string|false
	 */
	private static function decrypt_chunk( $ciphertext, $iv ) {
		return openssl_decrypt( $ciphertext, 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );
	}

	/**
	 * HMAC of the first $length bytes of a file.
	 *
	 * @param string $path   Absolute path.
	 * @param int    $length Byte count to authenticate.
	 * @return string|false
	 */
	private static function file_hmac( $path, $length ) {
		$length = (int) $length;
		if ( $length < 1 || ! function_exists( 'hash_init' ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}

		$context   = hash_init( 'sha256', HASH_HMAC, self::mac_key() );
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			$read  = $remaining > 8192 ? 8192 : $remaining;
			$chunk = fread( $handle, $read );
			if ( ! is_string( $chunk ) || '' === $chunk ) {
				fclose( $handle );
				return false;
			}
			hash_update( $context, $chunk );
			$remaining -= strlen( $chunk );
		}
		fclose( $handle );

		if ( 0 !== $remaining ) {
			return false;
		}

		return hash_final( $context, true );
	}

	/**
	 * Whether an encrypted file has a valid HMAC.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private static function encoded_file_is_intact( $path ) {
		$size = filesize( $path );
		if ( false === $size || $size <= strlen( self::STORAGE_MAGIC ) + 4 + self::STORAGE_MAC_LENGTH ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		fseek( $handle, $size - self::STORAGE_MAC_LENGTH );
		$mac = fread( $handle, self::STORAGE_MAC_LENGTH );
		fclose( $handle );

		$expected = self::file_hmac( $path, $size - self::STORAGE_MAC_LENGTH );
		if ( ! is_string( $mac ) || ! is_string( $expected ) ) {
			return false;
		}

		return hash_equals( $expected, $mac );
	}

	/**
	 * Decoded size of a stored form upload.
	 *
	 * @param string $path Absolute path.
	 * @return int|false
	 */
	private static function decoded_filesize( $path ) {
		if ( ! is_string( $path ) || ! file_exists( $path ) ) {
			return false;
		}

		if ( ! self::is_encoded_file( $path ) ) {
			$size = filesize( $path );
			return false === $size ? false : $size;
		}

		if ( ! self::encoded_file_is_intact( $path ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		fread( $handle, strlen( self::STORAGE_MAGIC ) );
		$packed = fread( $handle, 4 );
		fclose( $handle );
		if ( ! is_string( $packed ) || 4 !== strlen( $packed ) ) {
			return false;
		}

		$size = unpack( 'N', $packed );
		return isset( $size[1] ) ? (int) $size[1] : false;
	}

	/**
	 * Read the next decrypted chunk from an encrypted file handle.
	 *
	 * @param resource $handle File handle.
	 * @param int      $limit  Last readable offset before the HMAC.
	 * @return string|false|null Null at end of payload.
	 */
	private static function read_decoded_chunk( $handle, $limit ) {
		$offset = ftell( $handle );
		if ( false === $offset || $offset >= $limit ) {
			return null;
		}

		$packed = fread( $handle, 4 );
		if ( ! is_string( $packed ) || 4 !== strlen( $packed ) ) {
			return false;
		}
		$length = unpack( 'N', $packed );
		$length = isset( $length[1] ) ? (int) $length[1] : 0;
		if ( $length < 1 ) {
			return false;
		}

		$iv = fread( $handle, 16 );
		$ciphertext = fread( $handle, $length );
		if ( ! is_string( $iv ) || 16 !== strlen( $iv ) || ! is_string( $ciphertext ) || strlen( $ciphertext ) !== $length ) {
			return false;
		}

		return self::decrypt_chunk( $ciphertext, $iv );
	}

	/**
	 * Stream a stored form upload as the original visitor bytes.
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	private static function stream_decoded_file( $path ) {
		if ( ! self::is_encoded_file( $path ) ) {
			$handle = fopen( $path, 'rb' );
			if ( ! $handle ) {
				return;
			}
			while ( ! feof( $handle ) ) {
				$chunk = fread( $handle, 8192 );
				if ( ! is_string( $chunk ) || '' === $chunk ) {
					break;
				}
				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			fclose( $handle );
			return;
		}

		if ( ! self::encoded_file_is_intact( $path ) ) {
			return;
		}

		$size   = filesize( $path );
		$handle = fopen( $path, 'rb' );
		if ( ! $handle || false === $size ) {
			if ( $handle ) {
				fclose( $handle );
			}
			return;
		}

		fread( $handle, strlen( self::STORAGE_MAGIC ) + 4 );
		$limit = $size - self::STORAGE_MAC_LENGTH;
		while ( true ) {
			$chunk = self::read_decoded_chunk( $handle, $limit );
			if ( null === $chunk ) {
				break;
			}
			if ( false === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		fclose( $handle );
	}

	/**
	 * Local path mail and other readers can use for the original visitor bytes.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function decoded_attachment_path( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! file_exists( $file ) ) {
			return is_string( $file ) ? $file : '';
		}

		if ( ! self::is_form_upload( $attachment_id ) || ! self::is_encoded_file( $file ) ) {
			return $file;
		}

		if ( ! self::encoded_file_is_intact( $file ) ) {
			return '';
		}

		$temp_dir = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir() . '/';
		$temp     = trailingslashit( $temp_dir ) . 'kaliforms-' . absint( $attachment_id ) . '-' . wp_generate_password( 12, false, false );
		$in       = fopen( $file, 'rb' );
		$out      = fopen( $temp, 'wb' );
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
			}
			return '';
		}

		$size = filesize( $file );
		fread( $in, strlen( self::STORAGE_MAGIC ) + 4 );
		$limit = false === $size ? 0 : $size - self::STORAGE_MAC_LENGTH;
		$ok    = true;
		while ( true ) {
			$chunk = self::read_decoded_chunk( $in, $limit );
			if ( null === $chunk ) {
				break;
			}
			if ( false === $chunk ) {
				$ok = false;
				break;
			}
			fwrite( $out, $chunk );
		}
		fclose( $in );
		fclose( $out );

		if ( ! $ok ) {
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
			return '';
		}

		self::$decoded_temps[] = $temp;

		return $temp;
	}

	/**
	 * Delete temporary plaintext copies created for mail attachments.
	 *
	 * @return void
	 */
	public static function cleanup_decoded_attachment_paths() {
		foreach ( self::$decoded_temps as $temp ) {
			if ( is_string( $temp ) && file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
		}

		self::$decoded_temps = array();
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
