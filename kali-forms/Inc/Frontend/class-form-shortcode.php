<?php

namespace KaliForms\Inc\Frontend;

use KaliForms\Inc\Backend\Sanitizers;
use KaliForms\Inc\Backend\Translations;
use KaliForms\Inc\Utils;
use KaliForms\Inc\Utils\General_Placeholders_Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Form_Shortcode {

	/**
	 * Metahelper trait
	 */
	use Utils\MetaHelper;

	/**
	 * Grid helper trait
	 */
	use Utils\GridHelper;

	/**
	 * Fields helper
	 */
	use Utils\FieldsHelper;

	/**
	 * Plugin slug
	 *
	 * @var string
	 */
	protected $slug = 'kaliforms';
	/**
	 * Post id
	 *
	 * @var [id]
	 */
	public $id;
	/**
	 * Post
	 *
	 * @var [post]
	 */
	public $post;
	/**
	 * Fields array
	 *
	 * @var array
	 */
	public $fields = array();
	/**
	 * Rows
	 *
	 * @var array
	 */
	protected $rows = array();
	/**
	 * Actual HTML being outputted
	 *
	 * @var string
	 */
	public $html = '';
	/**
	 * Load recaptcha ?
	 *
	 * @var boolean
	 */
	public $load_grecaptcha = false;
	/**
	 * Load turnstile ?
	 *
	 * @var boolean
	 */
	public $load_turnstile = false;
	/**
	 * Load bootstrap css
	 *
	 * @var bool
	 */
	public $disable_bootstrap = false;
	/**
	 * Load file pond if needed ( file upload )
	 *
	 * @var boolean
	 */
	public $load_filepond = false;
	/**
	 * Payment method
	 *
	 * @var [type]
	 */
	public $payment_method = array();
	/**
	 * $args sent from the shortcode
	 *
	 * @var array
	 */
	protected $args = array();

	/**
	 * Creates an instance of the form shortcode
	 *
	 * @param [Array] $args
	 */
	public function __construct( $args ) {
		if ( ! isset( $args['id'] ) ) {
			return $this->display_error( esc_html__( 'The shortcode does not provide an id for the form', 'kali-forms' ) );
		}

		$this->post = get_post( $args['id'] );
		if ( $this->post === null ) {
			return $this->display_error( esc_html__( 'There is no form associated with this id. Make sure you copied it correctly', 'kali-forms' ) );
		}
		if ( $this->post->post_status !== 'publish' ) {
			return $this->display_error( esc_html__( 'This form is not published.', 'kali-forms' ) );
		}

		$this->disable_bootstrap = $this->get( 'disable_bootstrap_grid', '0' ) === '1';
		$raw_fields              = $this->get( 'field_components', '[]' );
		$fields                  = Sanitizers::decode_json_meta( $raw_fields, false );
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}
		if ( empty( $fields ) && Sanitizers::is_meaningful_json_meta( $raw_fields ) ) {
			return $this->display_error( esc_html__( 'This form appears to be corrupted and cannot be displayed.', 'kali-forms' ) );
		}

		$this->payment_method = array(
			'field'     => '',
			'providers' => array(),
		);

		if ( $this->get( 'turnstile_enabled', '0' ) === '1' ) {
			$this->load_turnstile = true;
		}

		foreach ( $fields as $field ) {
			if ( ! is_object( $field ) || ! isset( $field->id, $field->internalId ) ) {
				continue;
			}
			if ( $field->id === 'grecaptcha' ) {
				$this->load_grecaptcha = true;
			}
			if ( $field->id === 'fileUpload' ) {
				$this->load_filepond = true;
			}

			if ( $field->id === 'paymentMethod' ) {
				$this->payment_method['field'] = $field->internalId;
			}

			if ( isset( $field->properties->name ) && isset( $args[ $field->properties->name ] ) ) {
				$field->properties->default = $args[ $field->properties->name ];
				$val                        = $field->properties->default;
				if ( substr( $val, 0, 1 ) === '{' && substr( $val, -1 ) === '}' ) {
					$val                        = substr( $val, 1, -1 );
					$field->properties->default = $this->shortcode_value( $val );
				}
			}

			if ( in_array( $field->id, array( 'paypal', 'stripe' ) ) ) {
				$this->payment_method['providers'][] = array(
					'internalId' => $field->internalId,
					'label'      => $field->label,
				);
			}

			$this->fields[ $field->internalId ] = $field;
		}

		$this->prepare_data();
		$this->load_scripts_and_styles();
		$this->load_bootstrap_grid_if_needed();
		$this->load_grecaptcha_if_needed();
		$this->load_turnstile_if_needed();
		apply_filters( $this->slug . '_form_shortcode_init', $this );
		$form       = new Form( $args['id'], $this->rows, $this->get_form_info() );
		$this->html = $form->render_fields();
		$this->localize_frontend_object();
		Form_Render_Tokens::ensure_footer_hooks( array( $this, 'localize_frontend_object' ) );
	}

	/**
	 * Grabs form info from the database
	 *
	 * @return void
	 */
	public function get_form_info() {
		return apply_filters(
			$this->slug . '_shortcode_form_info',
			array(
				'form_id'                         => $this->post->ID,
				'honeypot'                        => $this->get( 'honeypot', '0' ),
				'required_field_mark'             => $this->get( 'required_field_mark', '' ),
				'global_error_message'            => $this->get( 'global_error_message', '' ),
				'multiple_selections_separator'   => $this->get( 'multiple_selections_separator', ',' ),
				'remove_captcha_for_logged_users' => $this->get( 'remove_captcha_for_logged_users', '0' ),
				'hide_form_name'                  => $this->get( 'hide_form_name', '0' ),
				'save_ip_address'                 => $this->get( 'save_ip_address', '0' ),
				'css_id'                          => $this->get( 'css_id', '' ),
				'css_class'                       => $this->get( 'css_class', '' ),
				'form_name'                       => get_the_title( $this->post ),
				'google_site_key'                 => $this->get( 'google_site_key', '' ),
				'google_secret_key'               => $this->get( 'google_secret_key', '' ),
				'currency'                        => $this->get( 'currency', '' ),
				'form_style'                      => $this->get( 'selected_form_style', 'theme' ),
				'form_action'                     => $this->get( 'form_action', '' ),
				'form_method'                     => $this->get( 'form_method', '' ),
				'payment_method'                  => $this->payment_method,
				'turnstile_enabled'               => $this->load_turnstile,
				'turnstile_site_key'              => $this->get( 'turnstile_site_key', '' ),
			)
		);
	}

	/**
	 * Check if is elementor preview
	 *
	 * @return void
	 */
	public function _check_if_elementor_preview() {
		if ( empty( $_GET ) ) {
			return false;
		}

		if ( isset( $_GET['action'] ) && $_GET['action'] === 'elementor' ) {
			return true;
		}
	}

	/**
	 * Loads scripts and styles needed for the form
	 *
	 * @return void
	 */
	public function load_scripts_and_styles() {
		// phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- reCAPTCHA must load from Google.
		wp_register_script(
			'kali-grecaptcha',
			'https://www.google.com/recaptcha/api.js',
			array(),
			KALIFORMS_VERSION,
			true
		);
		$args = array( 'onload' => 'onloadTurnstileCallback' );
		// phpcs:disable PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Turnstile must load from Cloudflare.
		wp_register_script(
			'kali-turnstile',
			add_query_arg( $args, 'https://challenges.cloudflare.com/turnstile/v0/api.js' ),
			array(),
			KALIFORMS_VERSION,
			true
		);
		// phpcs:enable PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent
		wp_register_script(
			'kaliforms-filepond',
			KALIFORMS_URL . 'assets/frontend/js/filepond.js',
			array( 'wp-i18n' ),
			KALIFORMS_VERSION
		);
		wp_register_script(
			'kaliforms-exports',
			KALIFORMS_URL . 'assets/frontend/js/kaliExports.js',
			array(),
			KALIFORMS_VERSION
		);
		$deps = array( 'wp-i18n', 'kaliforms-exports' );
		if ( $this->load_filepond ) {
			$deps[] = 'kaliforms-filepond';
		}

		if ( ! isset( $GLOBALS['wp_scripts']->registered['kaliforms-frontend'] ) ) {
			wp_enqueue_script(
				'kaliforms-frontend',
				KALIFORMS_URL . 'assets/frontend/js/frontend.js',
				$deps,
				KALIFORMS_VERSION,
				true
			);
		}

		if ( isset( $GLOBALS['wp_scripts']->registered['kaliforms-frontend'] ) ) {
			$loadedDeps = $GLOBALS['wp_scripts']->registered['kaliforms-frontend']->deps;

			if ( ! serialize( $loadedDeps ) !== serialize( $deps ) ) {
				wp_deregister_script( 'kaliforms-frontend' );
				wp_enqueue_script(
					'kaliforms-frontend',
					KALIFORMS_URL . 'assets/frontend/js/frontend.js',
					$deps,
					KALIFORMS_VERSION,
					true
				);
			}
		}

		wp_enqueue_style(
			'kaliforms-frontend',
			KALIFORMS_URL . 'assets/frontend/css/frontend.css',
			false,
			KALIFORMS_VERSION
		);

		$this->localize_frontend_object();
		wp_localize_script(
			'kaliforms-filepond',
			'KaliFormsFilePondObject',
			array(
				'ajaxurl' => esc_url( admin_url( 'admin-ajax.php' ) ),
			)
		);

		wp_set_script_translations( 'kaliforms-frontend', 'kali-forms', KALIFORMS_BASE . 'languages' );

		do_action( $this->slug . '_after_load_script_function', $this );
	}

	/**
	 * Build and localize the frontend script object, including render tokens.
	 *
	 * Must run after Form::render_fields() so tokens issued for this request
	 * are present. Safe to call again from the footer before scripts print.
	 *
	 * @return void
	 */
	public function localize_frontend_object() {
		if ( ! wp_script_is( 'kaliforms-frontend', 'registered' ) && ! wp_script_is( 'kaliforms-frontend', 'enqueued' ) ) {
			return;
		}

		wp_localize_script(
			'kaliforms-frontend',
			'KaliFormsObject',
			$this->get_frontend_script_data()
		);
	}

	/**
	 * Frontend script data shared with KaliFormsObject.
	 *
	 * @return array
	 */
	protected function get_frontend_script_data() {
		return array(
			'ajaxurl'        => esc_url( admin_url( 'admin-ajax.php' ) ),
			'frontendUrl'    => esc_url( get_bloginfo( 'url' ) ),
			'translations'   => ( new Translations() )->translations['frontend'],
			'ajax_nonce'     => wp_create_nonce( $this->slug . '_nonce' ),
			'restUrl'        => get_rest_url( null, 'kaliforms/v1/processor' ),
			'restNonce'      => wp_create_nonce( 'wp_rest' ),
			'akismetEnabled' => esc_js( $this->get( 'akismet', '0' ) ),
			'renderTokens'   => Form_Render_Tokens::all(),
		);
	}

	public function load_bootstrap_grid_if_needed() {
		if ( ! $this->disable_bootstrap ) {
			wp_enqueue_style(
				'bootstrap-v4-grid',
				KALIFORMS_URL . 'assets/frontend/vendor/bootstrap-grid.min.css',
				false,
				KALIFORMS_VERSION
			);
		}
	}

	/**
	 * Loads recaptcha if needed
	 *
	 * @return void
	 */
	public function load_grecaptcha_if_needed() {
		if ( $this->load_grecaptcha ) {
			wp_enqueue_script( 'kali-grecaptcha' );
		}
	}

	/**
	 * Loads turnstile if needed
	 *
	 * @return void
	 */
	public function load_turnstile_if_needed() {
		if ( $this->load_turnstile ) {
			wp_enqueue_script( 'kali-turnstile' );
		}
	}
	/**
	 * Displays an error in the frontend
	 *
	 */
	public function display_error( $err ) {
		$this->html = $err;
	}

	/**
	 * Prepares data so we can use it
	 *
	 * @return void
	 */
	public function prepare_data() {
		$grid = Sanitizers::decode_json_meta( $this->get( 'grid', '[]' ), false );
		if ( ! is_array( $grid ) ) {
			$grid = array();
		}
		$this->walk_array( $grid );
	}

	/**
	 * Undocumented function
	 *
	 * @param [type] $val
	 *
	 * @return void
	 */
	public function shortcode_value( $val ) {
		$str = '';

		if (
			in_array(
				$val,
				array(
					'user_email',
					'first_name',
					'last_name',
					'user_login',
					'user_nicename',
					'user_url',
					'display_name',
				)
			)
			&& is_user_logged_in()
		) {
			$user = wp_get_current_user();
			switch ( $val ) {
				case 'user_email':
					$str = $user->get( 'user_email' );
					break;
				case 'first_name':
					$str = $user->get( 'first_name' );
					break;
				case 'last_name':
					$str = $user->get( 'last_name' );
					break;
				case 'user_login':
					$str = $user->get( 'user_login' );
					break;
				case 'user_nicename':
					$str = $user->get( 'user_nicename' );
					break;
				case 'user_url';
					$str = $user->get( 'user_url' );
					break;
				case 'display_name':
					$str = $user->get( 'display_name' );
					break;
				default:
					$str = '';
					break;
			}
		}

		if (
			in_array(
				$val,
				array(
					'entryCounter',
					'formName',
					'thisPermalink',
					'ip_address',
					'ipAddress',
				)
			)
		) {
			switch ( $val ) {
				case 'entryCounter':
					$str = General_Placeholders_Helper::count_form_entries( $this->post->ID );
					break;
				case 'formName':
					$str = get_the_title( $this->post );
					break;
				case 'thisPermalink':
					$str = esc_url( get_permalink() );
					break;
				case 'ip_address':
				case 'ipAddress':
					$str = $this->get_user_ip_addr();
					break;
				default:
					$str = '';
					break;
			}
		}

		return $str;
	}

	/**
	 * Get user ip address
	 *
	 * @return string
	 */
	public function get_user_ip_addr() {
		$ipaddress = '';
		if ( getenv( 'HTTP_CLIENT_IP' ) ) {
			$ipaddress = getenv( 'HTTP_CLIENT_IP' );
		} elseif ( getenv( 'HTTP_X_FORWARDED_FOR' ) ) {
			$ipaddress = getenv( 'HTTP_X_FORWARDED_FOR' );
		} elseif ( getenv( 'HTTP_X_FORWARDED' ) ) {
			$ipaddress = getenv( 'HTTP_X_FORWARDED' );
		} elseif ( getenv( 'HTTP_FORWARDED_FOR' ) ) {
			$ipaddress = getenv( 'HTTP_FORWARDED_FOR' );
		} elseif ( getenv( 'HTTP_FORWARDED' ) ) {
			$ipaddress = getenv( 'HTTP_FORWARDED' );
		} elseif ( getenv( 'REMOTE_ADDR' ) ) {
			$ipaddress = getenv( 'REMOTE_ADDR' );
		} else {
			$ipaddress = 'UNKNOWN';
		}

		return $ipaddress;
	}
}
