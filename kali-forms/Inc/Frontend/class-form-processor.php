<?php

namespace KaliForms\Inc\Frontend;

use KaliForms\Inc\Backend\Sanitizers;
use KaliForms\Inc\Utils\Akismet;
use KaliForms\Inc\Utils\Digital_Signature_Helper;
use KaliForms\Inc\Utils\Emailer;
use KaliForms\Inc\Utils\FileManager;
use KaliForms\Inc\Utils\GeneralPlaceholders;
use KaliForms\Inc\Utils\Hook_Placeholder_Policy;
use KaliForms\Inc\Utils\Paypal_Order_Verifier;
use KaliForms\Inc\Utils\Security_Policy;
use KaliForms\Inc\Utils\UserPlaceholders;
use KaliForms\Inc\Utils\MetaHelper;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Form processor class
 *
 * @todo
 *  1. Separate concerns into smaller classes (easier to maintain)
 *  2. Move payment stuff to the plugin
 *  3. Create a form process hook/filter logic so we dont have to edit this class anymore (concern separation 1.).
 */
class Form_Processor {

	/**
	 * We need the meta helper class to get values from the post
	 */
	use MetaHelper;
	use FileManager;

	/**
	 * Form data ( custom post type kaliforms )
	 *
	 * @var [WP_Post]
	 */
	public $post = null;

	/**
	 * Data that we get from $_POST ( what's sent from the frontend )
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * Did we save the submission in the database?
	 *
	 * @var boolean
	 */
	public $saved = false;

	/**
	 * Easier to replace variables
	 *
	 * @var array
	 */
	public $placeholdered_data = array();

	/**
	 * Field type map
	 *
	 * @var array
	 */
	public $field_type_map = array();

	/**
	 * Advanced field type map
	 *
	 * @var array
	 */
	public $advanced_field_map = array();

	/**
	 * Plugin slug
	 *
	 * @var string
	 */
	public $slug = 'kaliforms';

	public $multiple_selection_separator;
	public $spoofer = array();

	/**
	 * Signature field values as posted, before a before-process callback rewrites them.
	 *
	 * @var array
	 */
	private $posted_signature_values = array();

	/**
	 * Attachment IDs created for signature fields during this submission.
	 *
	 * @var array
	 */
	private $created_signature_ids = array();
	/**
	 * Class constructor
	 */
	public function __construct() {
		add_action( 'wp_ajax_kaliforms_form_process', array( $this, 'form_process' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_form_process', array( $this, 'form_process' ) );

		add_action( 'wp_ajax_kaliforms_preflight', array( $this, 'preflight' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_preflight', array( $this, 'preflight' ) );

		add_action( 'wp_ajax_kaliforms_form_verify_recaptcha', array( $this, 'verify_recaptcha' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_form_verify_recaptcha', array( $this, 'verify_recaptcha' ) );

		add_action( 'wp_ajax_kaliforms_form_verify_turnstile', array( $this, 'verify_turnstile' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_form_verify_turnstile', array( $this, 'verify_turnstile' ) );

		add_action( 'wp_ajax_kaliforms_form_upload_file', array( $this, 'upload_file' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_form_upload_file', array( $this, 'upload_file' ) );

		add_action( 'wp_ajax_kaliforms_form_delete_uploaded_file', array( $this, 'delete_file' ) );
		add_action( 'wp_ajax_nopriv_kaliforms_form_delete_uploaded_file', array( $this, 'delete_file' ) );
	}

	/**
	 * Preflight request
	 *
	 * This should handle everything that a has to check before the actual process
	 *
	 * For example : spam requests
	 *
	 * @return void
	 */
	public function preflight() {
		/**
		 * Runs the checks needed for the form preflight ( we dont need placeholders atm )
		 */
		$this->run_form_process_checks( false );

		$data   = stripslashes_deep( $_POST['data'] );
		$checks = array(
			'akismet' => $this->get( 'akismet', '' ) && get_option( 'wordpress_api_key', '' ),
		);

		$checks = array_filter( $checks );

		foreach ( $checks as $id => $check ) {
			switch ( $id ) {
				case 'akismet':
					$akismet       = new Akismet( get_option( 'wordpress_api_key', '' ), $data, json_decode( $this->get( 'akismet_fields', '[]' ), false, 512, JSON_HEX_QUOT ) );
					$akismet_check = $akismet->check();
					$checks[ $id ] = $akismet_check['response'];
					break;
				default:
					$checks[ $id ] = false;
					break;
			}
		}

		$this->send_json_response( $checks );
	}

	/**
	 * Ajax handler
	 */
	public function form_process() {
		/**
		 * Runs the checks needed for the form to process
		 */
		$this->run_form_process_checks( true );
		$this->capture_posted_signature_values();
		/**
		 * Run a filter after $_POST data has been checked and sanitized
		 */
		$this->data = apply_filters( $this->slug . '_before_form_process', $this->data );
		$this->record_created_signature_attachments();
		/**
		 * Runs an action as well
		 */
		do_action(
			$this->slug . '_before_form_process_action',
			array(
				'data'         => $this->data,
				'placeholders' => $this->placeholdered_data,
			)
		);

		if ( isset( $this->data['admin_external_change'] ) && $this->data['admin_external_change'] ) {
			/**
			 * If we change something in before process, update placeholders
			 */
			$this->check_if_placeholders_changed();
		}

		if ( isset( $this->data['admin_stop_execution'] ) && $this->data['admin_stop_execution'] ) {
			/**
			 * Return a response to the frontend.
			 * Stop metadata here was added by a before-process callback; inbound copies were removed.
			 */
			$this->send_json_response(
				array(
					'status'            => 'ok',
					'thank_you_message' => '',
					'terminated'        => true,
					'terminated_reason' => isset( $this->data['admin_stop_reason'] ) ? $this->data['admin_stop_reason'] : '',
					'error_bag'         => isset( $this->data['error_bag'] ) ? $this->data['error_bag'] : array(),
					'redirect_url'      => esc_url( $this->get( 'redirect_url', '' ) ),
					'redirect_timeout'  => absint( $this->get( 'redirect_timeout', 5 ) ),
					'form_data'         => $this->response_form_data( false ),
				)
			);
		}

		$this->verify_required_paypal_payment();

		/**
		 * Only if we have that particular addon
		 */
		$this->_save_data();
		$this->data['kali_submission_id'] = $this->saved;

		$this->merge_allowlisted_webhook_placeholders();

		/**
		 * Handle file uploads
		 */
		do_action(
			$this->slug . '_before_form_notification_send_action',
			array(
				'data'         => $this->data,
				'placeholders' => $this->placeholdered_data,
			)
		);

		/**
		 * Send emails
		 */
		$emailer                          = new Emailer( $this->post->ID, $this->data, $this->placeholdered_data );
		$emailer->field_type_map          = $this->field_type_map;
		$emailer->validated_upload_ids    = array_map( 'absint', array_keys( $this->spoofer ) );
		$emailer->created_signature_ids   = $this->created_signature_ids;
		$emailer->send();
		/**
		 * Run a filter after form has been processed ( Emails were sent )
		 */
		$this->data = apply_filters( $this->slug . '_after_form_process', $this->data );
		/**
		 * Runs an action as well
		 */
		do_action(
			$this->slug . '_after_form_process_action',
			array(
				'data'         => $this->data,
				'placeholders' => $this->placeholdered_data,
			)
		);

		$this->merge_allowlisted_webhook_placeholders();

		$response = array(
			'status'              => 'ok',
			'thank_you_message'   => $this->get( 'show_thank_you_message', '0' ) ? $this->get_thank_you_message() : '',
			'scroll_to_thank_you' => $this->get( 'scroll_to_thank_you', '0' ),
			'redirect_url'        => esc_url( $this->get( 'redirect_url', '' ) ),
			'redirect_timeout'    => absint( $this->get( 'redirect_timeout', 5 ) ),
			'reset'               => $this->get( 'reset_form_after_submit', '0' ),
			'form_data'           => $this->response_form_data( true ),
		);

		if ( isset( $this->data['admin_stop_execution'] ) && $this->data['admin_stop_execution'] ) {
			$response['terminated']        = true;
			$response['terminated_reason'] = isset( $this->data['admin_stop_reason'] ) ? $this->data['admin_stop_reason'] : '';
			$response['error_bag']         = isset( $this->data['error_bag'] ) ? $this->data['error_bag'] : array();
		}
		/**
		 * Return a response to the frontend
		 */
		$this->send_json_response( $response );
	}

	/**
	 * Checks if we have any changes in our data
	 *
	 * @return void
	 */
	public function check_if_placeholders_changed() {
		// 1.6.3 fix - the checkbox "string" value was overwritten with the "source of truth"
		if ( $this->post !== null && empty( $this->field_type_map ) ) {
			$prepared_maps            = $this->setup_field_map();
			$this->field_type_map     = $prepared_maps['map'];
			$this->advanced_field_map = $prepared_maps['advanced'];
		}

		foreach ( $this->data as $key => $value ) {
			if ( ! array_key_exists( $key, $this->field_type_map ) ) {
				continue;
			}

			// Reserved internal placeholders must never be overwritten by field POST data.
			if ( $this->is_reserved_placeholder_field( $key ) ) {
				continue;
			}

			$type = 'textbox';
			if ( ! empty( $this->field_type_map[ $key ] ) ) {
				$type = $this->field_type_map[ $key ];
			}

			$this->_run_placeholder_switch( $type, $key, $value );
		}

		$this->set_submitter_ip_placeholders( $this->data );

		// admin_external_change / media spoofing can re-run this after the initial restore.
		$this->restore_internal_callable_placeholders();
	}

	/**
	 * Runs checks and formats the data as needed
	 *
	 * @return void
	 */
	public function run_form_process_checks( $placeholder_process ) {
		if ( empty( $_POST['data'] ) ) {
			return $this->display_error( esc_html__( 'There is no post data', 'kali-forms' ) );
		}
		if ( ! isset( $_POST['data']['nonce'] ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['data']['nonce'] ) ), 'kaliforms_nonce' ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}

		if ( empty( $_POST['data']['formId'] ) ) {
			return $this->display_error( esc_html__( 'Form didn`t send a form id, are we sure it is correct?', 'kali-forms' ) );
		}

		$this->post = get_post( absint( wp_unslash( $_POST['data']['formId'] ) ) );
		if ( $this->post === null ) {
			return $this->display_error( esc_html__( 'There is no form associated with this id. Make sure you copied it correctly', 'kali-forms' ) );
		}

		if ( $this->post->post_type !== 'kaliforms_forms' || $this->post->post_status !== 'publish' ) {
			return $this->display_error( esc_html__( 'It seems that the form is no longer available', 'kali-forms' ) );
		}

		$this->multiple_selection_separator = $this->get( 'multiple_selections_separator', ',' );

		if ( $placeholder_process ) {
			$this->verify_required_captcha_tokens();
			$this->_handle_media_upload_spoofing();
			$this->data = $this->prepare_post_data( stripslashes_deep( $_POST['data'] ) );
		}
	}

	/**
	 * Whether captcha checks are skipped for the current visitor (matches frontend behaviour for reCAPTCHA field).
	 *
	 * @return bool
	 */
	private function captcha_skipped_for_logged_user() {
		return $this->get( 'remove_captcha_for_logged_users', '0' ) === '1' && is_user_logged_in();
	}

	/**
	 * When the form contains a PayPal field, require a captured order and
	 * re-check amount, currency and payee against the PayPal Orders API.
	 *
	 * @return void
	 */
	private function verify_required_paypal_payment() {
		if ( apply_filters( $this->slug . '_skip_server_paypal_verification', false, $this->post ) ) {
			return;
		}

		if ( ! $this->paypal_payment_required_for_submission() ) {
			return;
		}

		$order_id = $this->get_posted_paypal_order_id();
		if ( $order_id === '' ) {
			return $this->display_error( esc_html__( 'A completed PayPal payment is required before this form can be submitted.', 'kali-forms' ) );
		}

		$result = Paypal_Order_Verifier::verify_captured_order( $this->post->ID, $order_id, $this->data, true );
		if ( is_wp_error( $result ) ) {
			return $this->display_error( $result->get_error_message() );
		}
	}

	/**
	 * Whether this submission must include a verified PayPal capture.
	 *
	 * @return bool
	 */
	private function paypal_payment_required_for_submission() {
		if ( ! $this->form_has_field_type( 'paypal' ) ) {
			return false;
		}

		$has_alternative = $this->form_has_field_type( 'stripe' ) || $this->form_has_field_type( 'wireTransfer' );
		if ( ! $has_alternative ) {
			return true;
		}

		$provider = '';
		if ( isset( $this->data['payments'] ) && is_array( $this->data['payments'] ) && ! empty( $this->data['payments']['provider'] ) ) {
			$provider = sanitize_text_field( (string) $this->data['payments']['provider'] );
		}

		if ( $provider === 'paypal' ) {
			return true;
		}

		if ( in_array( strtolower( $provider ), array( 'stripe', 'stripeiban', 'wiretransfer' ), true ) ) {
			return false;
		}

		$chosen = strtolower( $this->get_submitted_payment_method_choice() );
		if ( in_array( $chosen, array( 'stripe', 'stripeiban', 'wiretransfer' ), true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Payment-method chooser value from radio/dropdown fields.
	 *
	 * @return string
	 */
	private function get_submitted_payment_method_choice() {
		$known = array( 'paypal', 'stripe', 'stripeiban', 'wireTransfer', 'wiretransfer' );
		foreach ( $this->field_type_map as $name => $type ) {
			if ( ! in_array( $type, array( 'radio', 'dropdown' ), true ) || ! isset( $this->data[ $name ] ) ) {
				continue;
			}

			$value = $this->data[ $name ];
			if ( is_array( $value ) ) {
				$value = reset( $value );
			}
			if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
				continue;
			}

			if ( in_array( (string) $value, $known, true ) ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * PayPal order ID posted by the frontend after capture.
	 *
	 * @return string
	 */
	private function get_posted_paypal_order_id() {
		if ( ! isset( $this->data['payments'] ) || ! is_array( $this->data['payments'] ) ) {
			return '';
		}

		if ( empty( $this->data['payments']['payment_id'] ) ) {
			return '';
		}

		return Paypal_Order_Verifier::sanitize_order_id( $this->data['payments']['payment_id'] );
	}

	/**
	 * Form definition includes a field of the given builder type.
	 *
	 * @param string $field_id Builder field id (paypal, stripe, grecaptcha, ...).
	 * @return bool
	 */
	private function form_has_field_type( $field_id ) {
		$fields = Sanitizers::decode_json_meta(
			$this->get( 'field_components', '[]' ),
			false
		);
		if ( ! is_array( $fields ) ) {
			return false;
		}
		foreach ( $fields as $field ) {
			if ( isset( $field->id ) && $field->id === $field_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Form definition includes a reCAPTCHA field.
	 *
	 * @return bool
	 */
	private function form_has_recaptcha_field() {
		$fields = Sanitizers::decode_json_meta(
			$this->get( 'field_components', '[]' ),
			false,
			512,
			JSON_HEX_QUOT
		);
		if ( ! is_array( $fields ) ) {
			return false;
		}
		foreach ( $fields as $field ) {
			if ( isset( $field->id ) && $field->id === 'grecaptcha' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Require and verify Turnstile / reCAPTCHA response tokens on submission so bots cannot bypass widgets by posting to AJAX directly.
	 *
	 * When both are configured (reCAPTCHA field + Turnstile in settings), behaviour matches the frontend: either challenge is enough.
	 *
	 * @return void
	 */
	private function verify_required_captcha_tokens() {
		if ( apply_filters( $this->slug . '_skip_server_captcha_verification', false, $this->post ) ) {
			return;
		}

		if ( $this->captcha_skipped_for_logged_user() ) {
			return;
		}

		$raw = isset( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : array();
		if ( ! is_array( $raw ) ) {
			return $this->display_error( esc_html__( 'Invalid submission data', 'kali-forms' ) );
		}

		$needs_recaptcha = $this->form_has_recaptcha_field() && ! empty( $this->get( 'google_secret_key', '' ) );
		$needs_turnstile = $this->get( 'turnstile_enabled', '0' ) === '1' && ! empty( $this->get( 'turnstile_secret_key', '' ) );

		if ( ! $needs_recaptcha && ! $needs_turnstile ) {
			return;
		}

		if ( $needs_recaptcha && $needs_turnstile ) {
			$recaptcha_token = $this->get_posted_recaptcha_response_token( $raw );
			$turnstile_token = $this->get_posted_turnstile_response_token( $raw );
			$recaptcha_ok    = $recaptcha_token !== '' && $this->remote_verify_recaptcha_site( $recaptcha_token );
			$turnstile_ok    = $turnstile_token !== '' && $this->remote_verify_turnstile_site( $turnstile_token );
			if ( ! $recaptcha_ok && ! $turnstile_ok ) {
				return $this->display_error( esc_html__( 'Security verification failed. Please complete the challenge and try again.', 'kali-forms' ) );
			}
			return;
		}

		if ( $needs_recaptcha ) {
			$token = $this->get_posted_recaptcha_response_token( $raw );
			if ( $token === '' ) {
				return $this->display_error( esc_html__( 'reCAPTCHA verification is required.', 'kali-forms' ) );
			}
			if ( ! $this->remote_verify_recaptcha_site( $token ) ) {
				return $this->display_error( esc_html__( 'reCAPTCHA verification failed.', 'kali-forms' ) );
			}
			return;
		}

		if ( $needs_turnstile ) {
			$token = $this->get_posted_turnstile_response_token( $raw );
			if ( $token === '' ) {
				return $this->display_error( esc_html__( 'Turnstile verification is required.', 'kali-forms' ) );
			}
			if ( ! $this->remote_verify_turnstile_site( $token ) ) {
				return $this->display_error( esc_html__( 'Turnstile verification failed.', 'kali-forms' ) );
			}
		}
	}

	/**
	 * Normalise captcha response strings (do not use sanitize_text_field — it can alter token characters).
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function normalise_captcha_response_token( $value ) {
		if ( is_string( $value ) || is_numeric( $value ) ) {
			$token = trim( (string) $value );
			if ( strlen( $token ) > 4096 ) {
				$token = substr( $token, 0, 4096 );
			}
			return $token;
		}

		return '';
	}

	/**
	 * @param array $raw Unslashed POST data array.
	 * @return string
	 */
	private function get_posted_recaptcha_response_token( array $raw ) {
		if ( isset( $raw['kaliforms_recaptcha_token'] ) ) {
			$t = $this->normalise_captcha_response_token( $raw['kaliforms_recaptcha_token'] );
			if ( $t !== '' ) {
				return $t;
			}
		}
		if ( isset( $raw['g-recaptcha-response'] ) ) {
			return $this->normalise_captcha_response_token( $raw['g-recaptcha-response'] );
		}

		return '';
	}

	/**
	 * @param array $raw Unslashed POST data array.
	 * @return string
	 */
	private function get_posted_turnstile_response_token( array $raw ) {
		if ( ! isset( $raw['kaliforms_turnstile_token'] ) ) {
			return '';
		}

		return $this->normalise_captcha_response_token( $raw['kaliforms_turnstile_token'] );
	}

	/**
	 * Client IP for provider siteverify (optional; helps providers score requests behind proxies).
	 *
	 * @return string
	 */
	private function get_request_ip_for_captcha() {
		$candidates = array();
		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$candidates[] = $_SERVER['HTTP_CF_CONNECTING_IP'];
		}
		if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			$candidates[] = $_SERVER['HTTP_X_REAL_IP'];
		}
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$candidates[] = explode( ',', wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) )[0];
		}
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidates[] = $_SERVER['REMOTE_ADDR'];
		}
		foreach ( $candidates as $ip_src ) {
			$ip = filter_var( trim( wp_unslash( $ip_src ) ), FILTER_VALIDATE_IP );
			if ( $ip ) {
				return $ip;
			}
		}

		return '';
	}

	/**
	 * Set {ip_address} / {ipAddress} placeholders (hidden field is not in field_components map).
	 *
	 * @param array $data Form submission data.
	 * @return void
	 */
	private function set_submitter_ip_placeholders( array $data ) {
		$ip_placeholder = '';
		if ( isset( $data['ip_address'] ) && ( is_string( $data['ip_address'] ) || is_numeric( $data['ip_address'] ) ) ) {
			$candidate = sanitize_text_field( (string) $data['ip_address'] );
			if ( $candidate !== '' && filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$ip_placeholder = $candidate;
			}
		}
		if ( $ip_placeholder === '' ) {
			$ip_placeholder = $this->get_request_ip_for_captcha();
		}
		if ( $ip_placeholder !== '' ) {
			$this->placeholdered_data['{ip_address}'] = $ip_placeholder;
			$this->placeholdered_data['{ipAddress}']  = $ip_placeholder;
		}
	}

	/**
	 * Ask Google whether the reCAPTCHA token is valid (single-use; must run on each submit).
	 *
	 * @param string $token
	 * @return bool
	 */
	private function remote_verify_recaptcha_site( $token ) {
		$secret = $this->get( 'google_secret_key', '' );
		if ( $secret === '' || $token === '' ) {
			return false;
		}

		$body = array(
			'secret'   => $secret,
			'response' => $token,
		);
		$ip   = $this->get_request_ip_for_captcha();
		if ( $ip !== '' ) {
			$body['remoteip'] = $ip;
		}

		$response = wp_remote_post(
			'https://www.google.com/recaptcha/api/siteverify',
			array(
				'body' => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $data ) && ! empty( $data['success'] );
	}

	/**
	 * Ask Cloudflare whether the Turnstile token is valid.
	 *
	 * @param string $token
	 * @return bool
	 */
	private function remote_verify_turnstile_site( $token ) {
		$secret = $this->get( 'turnstile_secret_key', '' );
		if ( $secret === '' || $token === '' ) {
			return false;
		}

		$body = array(
			'secret'   => $secret,
			'response' => $token,
		);
		$ip   = $this->get_request_ip_for_captcha();
		if ( $ip !== '' ) {
			$body['remoteip'] = $ip;
		}

		$response = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'body' => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $data ) && ! empty( $data['success'] );
	}

	/**
	 * Sets up field map ( field id -> field type )
	 *
	 * @return array[]
	 */
	public function setup_field_map() {
		$map         = array();
		$advancedMap = array();
		$fields      = Sanitizers::decode_json_meta(
			$this->get( 'field_components', '[]' ),
			false,
			512,
			JSON_HEX_QUOT
		);
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}
		foreach ( $fields as $field ) {
			if ( empty( $field->properties->name ) ) {
				continue;
			}
			$map[ $field->properties->name ]         = $field->id;
			$advancedMap[ $field->properties->name ] = $field->properties;
		}

		return array(
			'advanced' => $advancedMap,
			'map'      => $map,
		);
	}

	/**
	 * Prepares post data for processing
	 *
	 * @param [type] $data
	 *
	 * @return void
	 */
	public function prepare_post_data( $data ) {
		if ( is_array( $data ) ) {
			unset( $data['kaliforms_recaptcha_token'], $data['kaliforms_turnstile_token'] );
			$data = $this->strip_inbound_stop_keys( $data );
			unset( $data['kf_hooks'] );
		}

		$prepared_maps            = $this->setup_field_map();
		$this->field_type_map     = $prepared_maps['map'];
		$this->advanced_field_map = $prepared_maps['advanced'];
		$this->placeholdered_data = array_merge( ( new GeneralPlaceholders() )->general_placeholders, ( new UserPlaceholders() )->placeholders, $this->placeholdered_data );

		$data = array_merge( $data, $this->_get_product_fields( $data ) );
		foreach ( $data as $k => $v ) {
			if ( ! array_key_exists( $k, $this->field_type_map ) ) {
				continue;
			}

			if ( $this->is_reserved_placeholder_field( $k ) ) {
				continue;
			}

			$type = 'textbox';
			if ( ! empty( $this->field_type_map[ $k ] ) ) {
				$type = $this->field_type_map[ $k ];
			}

			$this->_run_placeholder_switch( $type, $k, $v );
		}

		$this->set_submitter_ip_placeholders( $data );

		$simplified = array();
		$hooks      = $this->get( 'webhooks', array() );
		foreach ( $hooks as $hook ) {
			$simplified[] = $hook->name;
		}

		$placeholders = $this->get_strings_between( $this->get( 'thank_you_message', '' ), '{', '}' );

		$this->placeholdered_data['{allFields}'] = $this->get_all_field_data( $data );
		$this->placeholdered_data['{formName}']  = $this->post->post_title;
		foreach ( $placeholders as $placeholder ) {
			if ( in_array( $placeholder, array( '{allFields}', '{formName}' ) ) ) {
				continue;
			}

			if ( strpos( $placeholder, ':' ) > -1 ) {
				if ( ! empty( $hooks ) ) {
					$curr_placeholder = str_replace( array( '{', '}' ), '', $placeholder );
					$exploded         = explode( ':', $curr_placeholder );
					if ( in_array( $exploded[0], $simplified ) ) {
						$this->placeholdered_data[ $placeholder ] = '';
					}

					continue;
				}

				$this->placeholdered_data[ $placeholder . '}' ] = $this->get_value_from_nested_placeholder( $placeholder );
			}
		}

		$this->placeholdered_data = apply_filters( $this->slug . '_form_placeholders', $this->placeholdered_data );

		$this->restore_internal_callable_placeholders();

		return $data;
	}

	/**
	 * Field names that collide with reserved internal placeholder callbacks.
	 *
	 * @return string[]
	 */
	private function get_reserved_placeholder_field_names() {
		return array( 'entryCounter', 'thisPermalink', 'submission_link' );
	}

	/**
	 * Whether a submitted field name maps to a reserved internal placeholder.
	 *
	 * @param string $key Field name from POST / field_components.
	 * @return bool
	 */
	private function is_reserved_placeholder_field( $key ) {
		return in_array( $key, $this->get_reserved_placeholder_field_names(), true );
	}

	/**
	 * Ensure built-in placeholder callbacks cannot be replaced by field names that mirror
	 * reserved keys or untrusted POST keys (call_user_func targets in _save_data).
	 *
	 * @return void
	 */
	private function restore_internal_callable_placeholders() {
		$defaults = ( new GeneralPlaceholders() )->general_placeholders;
		foreach ( array( '{entryCounter}', '{thisPermalink}', '{submission_link}' ) as $key ) {
			if ( isset( $defaults[ $key ] ) ) {
				$this->placeholdered_data[ $key ] = $defaults[ $key ];
			}
		}
	}

	/**
	 * Invoke a reserved placeholder callback from trusted defaults only.
	 *
	 * Never call call_user_func() on values that may have been influenced by request data.
	 *
	 * @param string $placeholder_key
	 * @param array  $args
	 * @return mixed
	 */
	private function invoke_trusted_callable( $placeholder_key, array $args = array() ) {
		$defaults = ( new GeneralPlaceholders() )->general_placeholders;
		if ( ! isset( $defaults[ $placeholder_key ] ) ) {
			return '';
		}

		$callable = $defaults[ $placeholder_key ];
		if ( ! is_string( $callable ) || strpos( $callable, '::' ) === false ) {
			return '';
		}

		return call_user_func( $callable, ...$args );
	}

	/**
	 * Get product total
	 *
	 * @param [type] $data
	 *
	 * @return void
	 */
	protected function _get_product_fields( $data ) {
		$new_items = array();
		if ( in_array( 'product', $this->field_type_map ) ) {
			foreach ( $this->field_type_map as $id => $type ) {
				if ( $type !== 'product' || ! isset( $this->advanced_field_map[ $id ] ) ) {
					continue;
				}
				$obj = array(
					'label' => $this->advanced_field_map[ $id ]->caption,
					'price' => $this->advanced_field_map[ $id ]->price,
					'image' => $this->advanced_field_map[ $id ]->picture,
				);

				$new_items[ $id ] = $obj;
			}
		}
		if ( in_array( 'multipleProducts', $this->field_type_map ) ) {
			foreach ( $this->field_type_map as $id => $type ) {
				if ( $type !== 'multipleProducts' || ! isset( $this->advanced_field_map[ $id ] ) ) {
					continue;
				}

				$selected = array(
					'label' => '',
					'price' => '',
					'image' => '',
				);

				foreach ( $this->advanced_field_map[ $id ]->products as $product ) {
					if ( $product->id === $data[ $id ] ) {
						$selected['label'] = $product->label;
						$selected['price'] = $product->price;
						$selected['image'] = $product->image;
					}
				}

				$new_items[ $id ] = $selected;
			}
		}

		return $new_items;
	}

	/**
	 * Return all data as formatted string
	 *
	 * @param array $data
	 *
	 * @return string
	 */
	public function get_all_field_data( $data ) {
		$str = '';
		foreach ( $data as $key => $value ) {
			$label       = $this->get_field_label( $key );
			$fieldStatic = array(
				'formId',
				'nonce',
				'ip_address',
				'grecaptcha',
				'g-recaptcha-response',
				'kaliforms_recaptcha_token',
				'kaliforms_turnstile_token',
				'kf_submitted_user_id',
			);

			$fieldTypes = array(
				'fileUpload',
				'multipleProducts',
				'product',
			);

			if ( in_array( $key, $fieldStatic ) ) {
				continue;
			}

			if ( isset( $this->field_type_map[ $key ] ) && ! in_array( $this->field_type_map[ $key ], $fieldTypes ) ) {
				$value = is_string( $value )
					? $value
					: implode( $this->get( 'multiple_selections_separator', ',' ), $value );
				$str  .= $label . ' : ' . $value . '<br />';
			}
		}

		return $str;
	}

	/**
	 * Get field label
	 *
	 * @param string $key
	 *
	 * @return string
	 */
	public function get_field_label( $key ) {
		$fields = Sanitizers::decode_json_meta(
			$this->get( 'field_components', '[]' ),
			false,
			512,
			JSON_HEX_QUOT
		);
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}
		$label = '';
		foreach ( $fields as $idx => $field ) {
			if ( isset( $field->properties->name ) && $field->properties->name === $key ) {
				$label = ! empty( $field->properties->caption ) ? $field->properties->caption : $field->properties->name;
				break;
			}
		}

		return $label;
	}

	/**
	 * Get value from nested placeholder (in a "special way" lol)
	 */
	public function get_value_from_nested_placeholder( $placeholder ) {
		// We remove first char because it's a '{'
		$trimmed      = substr( $placeholder, 1 );
		$trimmedArray = explode( ':', $trimmed );
		$value        = '';
		$nestedValue  = isset( $this->placeholdered_data[ $trimmedArray[1] ] ) ? $this->placeholdered_data[ $trimmedArray[1] ] : '';

		switch ( $trimmedArray[0] ) {
			case 'imagePreview':
				$value = $this->get_thank_you_image_html( $trimmed, $nestedValue );
				break;
			case 'code':
				$value = '<code>' . wp_kses_post( $nestedValue ) . '</code>';
				break;
			default:
				$value = '';
				break;
		}

		return $value;
	}

	/**
	 * Resolve an imagePreview thank-you token to an img tag when allowed.
	 *
	 * Accepts imagePreview:{field}, imagePreview:{field:id}, or a numeric nested value.
	 * Private / form-upload attachments are only shown when they belong to this submission.
	 *
	 * @param string $trimmed     Placeholder interior after the leading brace.
	 * @param mixed  $nestedValue Legacy lookup value from placeholdered_data.
	 * @return string
	 */
	private function get_thank_you_image_html( $trimmed, $nestedValue ) {
		$attachment_ids = array();
		$field_name     = '';

		if ( preg_match( '/^imagePreview:\{([A-Za-z0-9_-]+)(?::([A-Za-z0-9_-]+))?$/i', (string) $trimmed, $matches ) ) {
			$field_name = $matches[1];
		} elseif ( preg_match( '/^imagePreview:(\d+)$/i', (string) $trimmed, $matches ) ) {
			$attachment_ids[] = (int) $matches[1];
		} elseif ( is_numeric( $nestedValue ) ) {
			$attachment_ids[] = (int) $nestedValue;
		}

		if ( $field_name !== '' ) {
			if ( ! isset( $this->field_type_map[ $field_name ] ) ) {
				return '';
			}
			$type = $this->field_type_map[ $field_name ];
			if ( 'fileUpload' !== $type && 'imageRadio' !== $type && 'digitalSignature' !== $type ) {
				return '';
			}

			$id_key = '{' . $field_name . ':id}';
			if ( isset( $this->placeholdered_data[ $id_key ] ) && is_scalar( $this->placeholdered_data[ $id_key ] ) ) {
				foreach ( explode( ',', (string) $this->placeholdered_data[ $id_key ] ) as $part ) {
					$id = absint( trim( $part ) );
					if ( $id > 0 ) {
						$attachment_ids[] = $id;
					}
				}
			} elseif ( isset( $this->data[ $field_name ] ) ) {
				$raw = $this->data[ $field_name ];
				if ( is_string( $raw ) && strpos( $raw, 'data:' ) === 0 ) {
					return '';
				}
				foreach ( explode( ',', (string) $raw ) as $part ) {
					$id = absint( trim( $part ) );
					if ( $id > 0 ) {
						$attachment_ids[] = $id;
					}
				}
			}
		}

		$images = array();
		foreach ( $attachment_ids as $attachment_id ) {
			$html = $this->get_allowed_attachment_image_html( $attachment_id );
			if ( $html !== '' ) {
				$images[] = $html;
			}
		}

		return implode( "\n", $images );
	}

	/**
	 * Render an attachment image for thank-you output when the allow-check passes.
	 *
	 * @param int $attachment_id
	 * @return string
	 */
	private function get_allowed_attachment_image_html( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return '';
		}

		$post = get_post( $attachment_id );
		if ( ! $post || $post->post_type !== 'attachment' ) {
			return '';
		}

		$has_file_id = metadata_exists( 'post', $attachment_id, 'kaliforms_file_id' );
		$belongs     = isset( $this->spoofer[ $attachment_id ] );

		if ( ! Security_Policy::is_email_image_attachment_allowed( $post->post_status, $has_file_id, $belongs ) ) {
			return '';
		}

		$url = wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return '';
		}

		return '<img src="' . esc_url( $url ) . '" />';
	}

	/**
	 * Remember signature values from the visitor before a callback rewrites them.
	 *
	 * @return void
	 */
	private function capture_posted_signature_values() {
		$this->posted_signature_values = array();
		$this->created_signature_ids   = array();

		if ( ! is_array( $this->data ) ) {
			return;
		}

		foreach ( $this->field_type_map as $field_name => $type ) {
			if ( 'digitalSignature' !== $type ) {
				continue;
			}
			if ( isset( $this->data[ $field_name ] ) ) {
				$this->posted_signature_values[ $field_name ] = $this->data[ $field_name ];
			}
		}
	}

	/**
	 * Record attachment IDs created from a posted signature data URI on this request.
	 *
	 * @return void
	 */
	private function record_created_signature_attachments() {
		if ( ! is_array( $this->data ) ) {
			return;
		}

		foreach ( $this->posted_signature_values as $field_name => $posted ) {
			if ( ! Digital_Signature_Helper::is_valid_data_uri( $posted ) ) {
				continue;
			}
			if ( ! isset( $this->data[ $field_name ] ) ) {
				continue;
			}

			$current = $this->data[ $field_name ];
			if ( Digital_Signature_Helper::is_valid_data_uri( $current ) ) {
				continue;
			}

			$attachment_id = absint( $current );
			if ( $attachment_id > 0 ) {
				$this->created_signature_ids[ $field_name ] = $attachment_id;
			}
		}
	}

	/**
	 * Choice data for an image-radio value when it is one of that field's image ids.
	 *
	 * @param string $field_name Field name.
	 * @param mixed  $value      Submitted value.
	 * @return array|null
	 */
	private function get_allowed_image_radio_choice( $field_name, $value ) {
		$field = isset( $this->advanced_field_map[ $field_name ] ) ? $this->advanced_field_map[ $field_name ] : null;

		return Security_Policy::allowed_image_radio_choice( $field, $value );
	}

	/**
	 * Leave image-radio tokens empty when the submitted value is not a choice.
	 *
	 * @param string $field_name Field name.
	 * @return void
	 */
	private function clear_image_radio_placeholders( $field_name ) {
		foreach ( Security_Policy::empty_image_radio_placeholders( $field_name ) as $token => $empty ) {
			$this->placeholdered_data[ $token ] = $empty;
		}
	}

	/**
	 * Whether a signature value may resolve URL and signature tokens.
	 *
	 * @param string $field_name Field name.
	 * @param mixed  $value      Current field value.
	 * @return bool
	 */
	private function is_allowed_signature_value( $field_name, $value ) {
		if ( Digital_Signature_Helper::is_valid_data_uri( $value ) ) {
			return true;
		}

		$attachment_id = absint( $value );
		if ( $attachment_id <= 0 ) {
			return false;
		}

		return isset( $this->created_signature_ids[ $field_name ] )
			&& $attachment_id === (int) $this->created_signature_ids[ $field_name ];
	}

	/**
	 * Leave signature tokens empty when the value is not allowed.
	 *
	 * @param string $field_name Field name.
	 * @return void
	 */
	private function clear_signature_placeholders( $field_name ) {
		$this->placeholdered_data[ '{' . $field_name . ':signature}' ] = '';
		$this->placeholdered_data[ '{' . $field_name . ':src}' ]       = '';
		$this->placeholdered_data[ '{' . $field_name . ':id}' ]        = '';
	}

	/**
	 * Runs placeholder switch to set the new values
	 *
	 * @param [string]     $type
	 * @param [string]     $k
	 * @param [string]     $v
	 *
	 * @return void
	 */
	protected function _run_placeholder_switch( $type, $k, $v ) {
		if ( $this->is_reserved_placeholder_field( $k ) ) {
			return;
		}

		switch ( $type ) {
			case 'wireTransfer':
				$this->placeholdered_data[ '{' . $k . '}' ] = wp_kses_post( $this->advanced_field_map[ $k ]->afterInfo );
				break;
			case 'product':
			case 'multipleProducts':
				$this->placeholdered_data[ '{' . $k . ':label}' ] = sanitize_text_field( $v['label'] );
				$this->placeholdered_data[ '{' . $k . ':price}' ] = floatval( $v['price'] );
				if ( ! empty( $v['image']->fullUrl ) ) {
					$this->placeholdered_data[ '{' . $k . ':image}' ] = '<img style="width:100%" src="' . esc_url( $v['image']->fullUrl ) . '" />';
				}
				break;
			case 'radio':
			case 'dropdown':
				$this->placeholdered_data[ '{' . $k . '}' ] = sanitize_text_field( $v );

				$choice_labels = array();
				foreach ( $this->advanced_field_map[ $k ]->choices as $choice ) {
					$choice_labels[ $choice->value ] = $choice->label;
				}

				$this->placeholdered_data[ '{' . $k . ':value}' ] = $this->placeholdered_data[ '{' . $k . '}' ];
				$this->placeholdered_data[ '{' . $k . ':label}' ] = isset( $choice_labels[ $v ] ) ? sanitize_text_field( $choice_labels[ $v ] ) : '';
				break;
			case 'checkbox':
			case 'choices':
			case 'donation':
				$this->placeholdered_data[ '{' . $k . '}' ] = is_array( $v ) ? sanitize_text_field( implode( $this->get( 'multiple_selections_separator', ',' ), $v ) ) : sanitize_text_field( $v );

				$choice_labels = array();
				foreach ( $this->advanced_field_map[ $k ]->choices as $choice ) {
					$choice_labels[ $choice->value ] = $choice->label;
				}
				$newVal = array();
				if ( is_array( $v ) ) {
					foreach ( $v as $value ) {
						$newVal[] = $choice_labels[ $value ];
					}
				}

				$this->placeholdered_data[ '{' . $k . ':value}' ] = $this->placeholdered_data[ '{' . $k . '}' ];
				$this->placeholdered_data[ '{' . $k . ':label}' ] = sanitize_text_field( implode( $this->get( 'multiple_selections_separator', ',' ), $newVal ) );
				break;
			case 'fileUpload':
				$title      = array();
				$images     = array();
				$urls       = array();
				$imagePaths = array();
				$anchors    = array();
				$validated  = array();
				$ids        = explode( ',', (string) $v );
				foreach ( $ids as $uId ) {
					$uId = trim( (string) $uId );
					if ( $uId === '' ) {
						continue;
					}
					$spoofKey = get_post_meta( $uId, 'kaliforms_file_id', true );
					if ( ! $spoofKey || ! isset( $this->spoofer[ $uId ] ) || $this->spoofer[ $uId ] !== $spoofKey ) {
						continue;
					}
					$validated[]   = $uId;
					$current_title = get_the_title( $uId );
					$title[]       = $current_title;
					$images[]      = '';
					$imagePaths[]  = wp_get_original_image_path( $uId );
					$urls[]        = '';
					$anchors[]     = $current_title;
				}

				$this->placeholdered_data[ '{' . $k . ':title}' ]     = implode( ',', $title );
				$this->placeholdered_data[ '{' . $k . ':image}' ]     = implode( "\n", $images );
				$this->placeholdered_data[ '{' . $k . ':imagePath}' ] = implode( "\n", $imagePaths );
				$this->placeholdered_data[ '{' . $k . ':id}' ]        = sanitize_text_field( implode( ',', $validated ) );
				$this->placeholdered_data[ '{' . $k . ':url}' ]       = implode( ',', $urls );
				$this->placeholdered_data[ '{' . $k . ':anchor}' ]    = implode( "\n", $anchors );
				break;
			case 'imageRadio':
				$choice = $this->get_allowed_image_radio_choice( $k, $v );
				if ( null === $choice ) {
					$this->clear_image_radio_placeholders( $k );
					break;
				}

				$img   = wp_get_attachment_url( $v );
				$title = get_the_title( $v );

				$this->placeholdered_data[ '{' . $k . ':title}' ]   = $title;
				$this->placeholdered_data[ '{' . $k . ':image}' ]   = '<img style="width:100%" src="' . esc_url( $img ) . '" />';
				$this->placeholdered_data[ '{' . $k . ':id}' ]      = sanitize_text_field( $v );
				$this->placeholdered_data[ '{' . $k . ':url}' ]     = esc_url( $img );
				$this->placeholdered_data[ '{' . $k . ':label}' ]   = sanitize_text_field( $choice['label'] );
				$this->placeholdered_data[ '{' . $k . ':caption}' ] = sanitize_text_field( $choice['caption'] );
				$this->placeholdered_data[ '{' . $k . ':anchor}' ]  = '<a href="' . esc_url( $img ) . '" target="_blank">' . $title . '</a>';

				break;
			case 'digitalSignature':
				if ( ! $this->is_allowed_signature_value( $k, $v ) ) {
					$this->clear_signature_placeholders( $k );
					break;
				}

				$signature_html                                       = Digital_Signature_Helper::render_image_tag( $v, '100%' );
				$this->placeholdered_data[ '{' . $k . ':signature}' ] = $signature_html;
				if ( Digital_Signature_Helper::is_valid_data_uri( $v ) ) {
					$this->placeholdered_data[ '{' . $k . ':src}' ] = esc_attr( $v );
					$this->placeholdered_data[ '{' . $k . ':id}' ]  = '';
					break;
				}
				$img = wp_get_attachment_url( $v );
				$this->placeholdered_data[ '{' . $k . ':src}' ] = esc_url( $img );
				$this->placeholdered_data[ '{' . $k . ':id}' ]  = sanitize_text_field( $v );
				break;
			case 'textarea':
				$this->placeholdered_data[ '{' . $k . '}' ] = wp_kses_post( wpautop( $v ) );
				break;
			default:
				$this->placeholdered_data[ '{' . $k . '}' ] = is_array( $v ) ? implode( $this->get( 'multiple_selections_separator', ',' ), $v ) : sanitize_text_field( $v );
				break;
		}
	}

	/**
	 * Save data in the database
	 */
	protected function _save_data() {
		$save = $this->get( 'save_form_submissions', '0' );
		if ( $save !== '0' ) {
			$arr = array(
				'post'          => $this->post,
				'data'          => $this->filter_submission_data_for_storage( $this->data ),
				'submission_id' => false,
				'extra'         => array(
					'separator' => $this->get( 'multiple_selections_separator', ',' ),
				),
			);

			$arr = apply_filters( $this->slug . '_save_data', $arr );

			$post = wp_insert_post(
				array(
					'post_type'   => 'kaliforms_submitted',
					'post_title'  => $arr['post']->post_title,
					'post_status' => 'publish',
				)
			);

			if ( is_wp_error( $post ) ) {
				return false;
			}

			foreach ( $arr['data'] as $k => $v ) {
				if ( $k === 'kf_hooks' && is_array( $v ) ) {
					continue;
				}

				if ( isset( $v['image'] ) && isset( $v['label'] ) && isset( $v['price'] ) ) {
					$v = $v['label'];
				}
				$value = is_array( $v ) ? sanitize_text_field( implode( $arr['extra']['separator'], $v ) ) : sanitize_text_field( $v );

				update_post_meta( $post, $k, $value );
			}

			update_post_meta( $post, 'kaliforms_created_signature_ids', $this->created_signature_ids );

			$arr['submission_id'] = $post;

			$arr = apply_filters( $this->slug . '_after_save_data', $arr );

			$this->saved = $arr['submission_id'];
		}

		if ( isset( $this->placeholdered_data['{entryCounter}'] ) ) {
			$this->placeholdered_data['{entryCounter}'] = $this->invoke_trusted_callable( '{entryCounter}', array( $this->post->ID ) );
		}
		if ( isset( $this->placeholdered_data['{thisPermalink}'] ) ) {
			$this->placeholdered_data['{thisPermalink}'] = $this->invoke_trusted_callable( '{thisPermalink}' );
		}

		if ( isset( $this->placeholdered_data['{submission_link}'] ) && $this->saved ) {
			$this->placeholdered_data['{submission_link}'] = $this->invoke_trusted_callable(
				'{submission_link}',
				array(
					$this->get( 'submission_view_page', 0 ),
					$this->saved,
					$this->post->ID,
					true,
				)
			);
		}

		return $this->saved;
	}

	/**
	 * Keep only trusted field values when persisting a submission.
	 *
	 * @param array $data Raw submission data.
	 * @return array
	 */
	private function filter_submission_data_for_storage( array $data ) {
		$filtered    = array();
		$static_keys = array();

		if ( $this->get( 'save_ip_address', '0' ) !== '0' ) {
			$static_keys[] = 'ip_address';
		}

		foreach ( $data as $k => $v ) {
			if ( $k === 'kf_hooks' && is_array( $v ) ) {
				continue;
			}
			if ( strpos( (string) $k, 'kaliforms_' ) === 0 ) {
				continue;
			}
			if ( in_array( $k, array( 'formId', 'nonce', 'grecaptcha', 'g-recaptcha-response', 'kf_submitted_user_id' ), true ) ) {
				continue;
			}
			if ( ! array_key_exists( $k, $this->field_type_map ) && ! in_array( $k, $static_keys, true ) ) {
				continue;
			}

			$filtered[ $k ] = $v;
		}

		foreach ( $filtered as $k => $v ) {
			if (
				isset( $this->field_type_map[ $k ] )
				&& $this->field_type_map[ $k ] === 'digitalSignature'
				&& ! $this->is_allowed_signature_value( $k, $v )
			) {
				$filtered[ $k ] = '';
			}
		}

		$filtered['formId'] = $this->post->ID;

		return $filtered;
	}


	/**
	 * Handle file uploads
	 *
	 * Basically we need to check if we have any file upload fields .. and if so we need to add transients for it
	 * so we know that the form was subbmited.
	 *
	 * When an image is uploaded, is going straight to the media manager ( AJAX loading )
	 * which schedules a delete event in 15 minutes
	 *
	 * However, if a user submits the form .. a transient containing the ID of the file is created
	 * e.g. kaliforms_dont_delete_this_image_${id}
	 */
	private function _handle_media_upload_spoofing() {
		try {
			if ( isset( $_POST['data'] ) && is_array( $_POST['data'] ) ) {
				$_POST['data'] = stripslashes_deep( $_POST['data'] );
			}

			$prepared_maps            = $this->setup_field_map();
			$this->field_type_map     = $prepared_maps['map'];
			$this->advanced_field_map = $prepared_maps['advanced'];

			foreach ( $this->field_type_map as $upload_field => $type ) {
				if ( $type !== 'fileUpload' || ! isset( $_POST['data'][ $upload_field ] ) ) {
					continue;
				}

				$id = $_POST['data'][ $upload_field ];
				if ( $id === '' || $id === null || is_wp_error( $id ) ) {
					continue;
				}
				if ( ! is_scalar( $id ) ) {
					$_POST['data'][ $upload_field ] = '';
					continue;
				}

				$unique_ids = explode( ',', (string) $id );
				$actual_ids = array();
				foreach ( $unique_ids as $token ) {
					$token = sanitize_text_field( trim( $token ) );
					if ( $token === '' ) {
						continue;
					}

					$actual_id = $this->_match_id_to_media( $token, $upload_field );
					if ( $actual_id === null ) {
						continue;
					}

					set_transient(
						'kaliforms_dont_delete_this_image_' . absint( $actual_id ),
						'submitted',
						YEAR_IN_SECONDS
					);
					wp_clear_scheduled_hook( $this->slug . '_delete_transient_file', array( absint( $actual_id ) ) );

					$this->spoofer[ $actual_id ] = $token;
					$actual_ids[]                = $actual_id;
				}

				$_POST['data'][ $upload_field ] = implode( ',', $actual_ids );

				if ( ! empty( $actual_ids ) ) {
					$_POST['data'][ $upload_field ] = implode( ',', $actual_ids );
					$this->check_if_placeholders_changed();
				}
			}
		} catch ( \Error $e ) {
			return $this->display_error( esc_html__( 'Trying to spoof images that do not exist', 'kali-forms' ) );
		}
	}

	private function _match_id_to_media( $id, $field_name ) {
		$args = array(
			'post_type'   => 'attachment',
			'post_status' => 'any',
			'meta_query'  => array(
				array(
					'key'   => 'kaliforms_file_id',
					'value' => $id,
				),
			),
		);

		$attachments = get_posts( $args );

		if ( empty( $attachments ) ) {
			return null;
		}

		$attachment_id = $attachments[0]->ID;
		$form_id       = get_post_meta( $attachment_id, 'kaliforms_form_id', true );
		$stored_field  = get_post_meta( $attachment_id, 'kaliforms_field_name', true );
		if ( (string) $form_id !== (string) $this->post->ID || (string) $stored_field !== (string) $field_name ) {
			return null;
		}

		return $attachment_id;
	}

	/**
	 * Generates thank you message
	 *
	 * @return void
	 */
	public function get_thank_you_message() {
		$conditional = $this->get( 'conditional_thank_you', false );

		return $conditional === false || $conditional === '0' ? strtr( $this->get( 'thank_you_message', '' ), $this->placeholdered_data ) : $this->get_conditional_thank_you();
	}

	/**
	 * Undocumented function
	 *
	 * @return void
	 */
	public function get_conditional_thank_you() {
		$messages = Sanitizers::decode_json_meta(
			$this->get( 'conditional_thank_you_message', '[]' ),
			false,
			512,
			JSON_HEX_QUOT
		);
		$cond     = false;

		$msg = '';
		foreach ( $messages as $message ) {
			switch ( $message->condition->operator ) {
				case 'greater':
					// if values are not numeric, there's no point in comparison because a string will always be converted to 0
					// these can create issues when a user input can select negative values
					// ( e.g. 'Something' will always be greater than -1 which is fundamentally wrong)
					$cond = ( is_numeric( $this->data[ $message->condition->if ] ) && is_numeric( $message->condition->value ) ) ? intval( $this->data[ $message->condition->if ] ) > intval( $message->condition->value ) : false;

					if ( $cond ) {
						$msg = strtr( $message->message, $this->placeholdered_data );
					}
					break;
				case 'less':
					// same as the case on top of this one
					$cond = ( is_numeric( $this->data[ $message->condition->if ] ) && is_numeric( $message->condition->value ) ) ? intval( $this->data[ $message->condition->if ] ) < intval( $message->condition->value ) : false;
					if ( $cond ) {
						$msg = strtr( $message->message, $this->placeholdered_data );
					}
					break;
				case 'contains':
					// basic strpos function, if there's a match we get an index ( might be 0 )
					$cond = strpos( $this->data[ $message->condition->if ], $message->condition->value ) !== false;
					if ( $cond ) {
						$msg = strtr( $message->message, $this->placeholdered_data );
					}
					break;
				default:
					// default case "IS" is a basic comparison between strings
					$cond = $this->data[ $message->condition->if ] === $message->condition->value;
					if ( $cond ) {
						$msg = strtr( $message->message, $this->placeholdered_data );
					}
					break;
			}
		}

		if ( $msg === '' ) {
			$msg = strtr( $this->get( 'thank_you_message', '' ), $this->placeholdered_data );
		}

		return $msg;
	}

	/**
	 * Get images and render them as previews.
	 *
	 * Unused; kept empty so a caller cannot disclose private attachment URLs.
	 *
	 * @param string $string Unused.
	 * @return string
	 */
	public function get_image_html( $string ) {
		return '';
	}

	/**
	 * Gets strings between delimiters
	 *
	 * @param [type] $str
	 * @param string  $start
	 * @param string  $end
	 * @param boolean $with_from_to
	 *
	 */
	public function get_strings_between( $str, $start = '[', $end = ']', $with_from_to = true ) {
		$arr      = array();
		$last_pos = 0;
		$last_pos = strpos( $str, $start, $last_pos );
		while ( $last_pos !== false ) {
			$t        = strpos( $str, $end, $last_pos );
			$arr[]    = ( $with_from_to ? $start : '' ) . substr( $str, $last_pos + 1, $t - $last_pos - 1 ) . ( $with_from_to ? $end : '' );
			$last_pos = strpos( $str, $start, $last_pos + 1 );
		}

		return $arr;
	}

	/**
	 * Verify recaptcha function
	 */
	public function verify_recaptcha() {
		if ( empty( $_POST['data'] ) ) {
			return $this->display_error( esc_html__( 'There is no post data', 'kali-forms' ) );
		}
		if ( ! isset( $_POST['data']['nonce'] ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['data']['nonce'] ) ), 'kaliforms_nonce' ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}

		if ( empty( $_POST['data']['formId'] ) ) {
			return $this->display_error( esc_html__( 'Form didn`t send a form id, are we sure it is correct?', 'kali-forms' ) );
		}

		$this->post = get_post( absint( wp_unslash( $_POST['data']['formId'] ) ) );

		if ( $this->post === null ) {
			return $this->display_error( esc_html__( 'There is no form associated with this id. Make sure you copied it correctly', 'kali-forms' ) );
		}

		$recaptcha_secret_key = $this->get( 'google_secret_key', '' );
		if ( empty( $recaptcha_secret_key ) ) {
			return $this->display_error( esc_html__( 'There is no recaptcha key', 'kali-forms' ) );
		}

		$response = wp_remote_post(
			'https://www.google.com/recaptcha/api/siteverify',
			array(
				'body' => array(
					'secret'   => $recaptcha_secret_key,
					'response' => wp_unslash( $_POST['data']['token'] ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->display_error( esc_html__( 'Something went wrong', 'kali-forms' ) );
		}

		$this->send_json_response(
			array(
				'response' => json_decode( $response['body'] ),
			)
		);
	}

	/**
	 * Verify turnstile function
	 */
	public function verify_turnstile() {
		if ( empty( $_POST['data'] ) ) {
			return $this->display_error( esc_html__( 'There is no post data', 'kali-forms' ) );
		}
		if ( ! isset( $_POST['data']['nonce'] ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['data']['nonce'] ) ), 'kaliforms_nonce' ) ) {
			return $this->display_error( esc_html__( 'Sneaky sneaky', 'kali-forms' ) );
		}

		if ( empty( $_POST['data']['formId'] ) ) {
			return $this->display_error( esc_html__( 'Form didn`t send a form id, are we sure it is correct?', 'kali-forms' ) );
		}

		$this->post = get_post( absint( wp_unslash( $_POST['data']['formId'] ) ) );

		if ( $this->post === null ) {
			return $this->display_error( esc_html__( 'There is no form associated with this id. Make sure you copied it correctly', 'kali-forms' ) );
		}

		$turnstile_secret_key = $this->get( 'turnstile_secret_key', '' );
		if ( empty( $turnstile_secret_key ) ) {
			return $this->display_error( esc_html__( 'There is no turnstile key', 'kali-forms' ) );
		}

		$response = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'body' => array(
					'secret'   => $turnstile_secret_key,
					'response' => wp_unslash( $_POST['data']['token'] ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->display_error( esc_html__( 'Something went wrong', 'kali-forms' ) );
		}

		$this->send_json_response(
			array(
				'response' => json_decode( $response['body'] ),
			)
		);
	}

	/**
	 * Request keys that control early termination.
	 *
	 * These are honored only when a process filter adds them after this strip.
	 *
	 * @return string[]
	 */
	private function inbound_stop_keys() {
		return array( 'admin_stop_execution', 'admin_stop_reason', 'error_bag' );
	}

	/**
	 * Remove stop-control keys copied from the request.
	 *
	 * @param array $data Submission array.
	 * @return array
	 */
	private function strip_inbound_stop_keys( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $this->inbound_stop_keys() as $key ) {
			unset( $data[ $key ] );
		}

		return $data;
	}

	/**
	 * Merge server-set webhook placeholders into the placeholder map.
	 *
	 * Inbound POST kf_hooks are stripped in prepare_post_data(). Only values
	 * added by process filters for configured webhook names are copied, and
	 * existing non-empty placeholders are never overwritten.
	 *
	 * @return void
	 */
	private function merge_allowlisted_webhook_placeholders() {
		if ( ! isset( $this->data['kf_hooks'] ) || ! is_array( $this->data['kf_hooks'] ) || empty( $this->data['kf_hooks'] ) ) {
			return;
		}

		$names = array();
		$hooks = $this->get( 'webhooks', array() );
		if ( is_array( $hooks ) ) {
			foreach ( $hooks as $hook ) {
				if ( is_object( $hook ) && isset( $hook->name ) ) {
					$names[] = $hook->name;
				} elseif ( is_array( $hook ) && isset( $hook['name'] ) ) {
					$names[] = $hook['name'];
				}
			}
		}

		$this->placeholdered_data = Hook_Placeholder_Policy::merge_webhook_placeholders(
			$this->placeholdered_data,
			$this->data['kf_hooks'],
			$names
		);

		$this->restore_internal_callable_placeholders();
	}

	/**
	 * Field values returned to the browser.
	 *
	 * Published field names only. The server submission id is included after a save.
	 *
	 * @param bool $include_submission_id Whether to include kali_submission_id.
	 * @return array
	 */
	private function response_form_data( $include_submission_id ) {
		$form_data = array();
		if ( ! is_array( $this->data ) ) {
			return $form_data;
		}

		$field_names = is_array( $this->field_type_map ) ? array_keys( $this->field_type_map ) : array();
		foreach ( $field_names as $name ) {
			if ( array_key_exists( $name, $this->data ) ) {
				$form_data[ $name ] = $this->data[ $name ];
			}
		}

		if ( $include_submission_id && array_key_exists( 'kali_submission_id', $this->data ) ) {
			$form_data['kali_submission_id'] = $this->data['kali_submission_id'];
		}

		return $form_data;
	}

	/**
	 * Flags that keep JSON from being parsed as HTML.
	 *
	 * @return int
	 */
	private function json_response_flags() {
		return JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
	}

	/**
	 * Send a processor payload as application/json and stop.
	 *
	 * @param mixed $payload Response body.
	 * @return void
	 */
	private function send_json_response( $payload ) {
		wp_send_json( $payload, null, $this->json_response_flags() );
	}

	/**
	 * Displays an error in the frontend
	 *
	 * @param string $err Error message.
	 * @return void
	 */
	public function display_error( $err ) {
		$this->send_json_response(
			array(
				'message' => $err,
				'error'   => true,
			)
		);
	}
}
