<?php

namespace KaliForms\Inc\Utils;

use KaliForms\Inc\Backend\Sanitizers;
use KaliForms\Inc\Utils\EmailProviders\Default_Mailer;
use KaliForms\Inc\Utils\EmailProviders\Mailgun;
use KaliForms\Inc\Utils\EmailProviders\Postmark;
use KaliForms\Inc\Utils\EmailProviders\Sendinblue;
use KaliForms\Inc\Utils\EmailProviders\SMTP;
use KaliForms\Inc\Utils\EmailProviders\SMTPCom;
use KaliForms\Inc\Utils\EmailProviders\WP_Default;
use KaliForms\Inc\Utils\EmailUtilities\Email_Logger;
use KaliForms\Inc\Utils\Hook_Placeholder_Policy;

class Emailer {

	/**
	 * Plugin slug
	 *
	 * @var string
	 */
	public $slug = 'kaliforms';
	/**
	 * Current form id
	 *
	 * @var [Number]
	 */
	public $form = null;
	/**
	 * Submission id
	 *
	 * @var [type]
	 */
	public $submission = null;
	/**
	 * Placeholders
	 *
	 * @var array
	 */
	public $placeholders = array();
	/**
	 * Field type map
	 *
	 * @var array
	 */
	public $field_type_map = array();
	/**
	 * Data
	 *
	 * @var [type]
	 */
	public $data = array();
	/**
	 * Email providers
	 *
	 * @var array
	 */
	public $providers = array();
	/**
	 * @var array|mixed
	 */
	private $advanced_field_map;
	public $selected_provider;
	/**
	 * Attachment IDs that resolved through a per-upload token on this request.
	 * Null leaves resend behaviour unchanged.
	 *
	 * @var int[]|null
	 */
	public $validated_upload_ids = null;
	/**
	 * Signature attachment IDs created during this submission, keyed by field name.
	 * Null leaves resend behaviour unchanged.
	 *
	 * @var array|null
	 */
	public $created_signature_ids = null;
	/**
	 * Class constructor
	 *
	 * @param [type] $form_id
	 */
	public function __construct( $form_id = null, $rawData = null, $placeholders = null ) {
		$this->form = $form_id;
		if ( $this->form === null ) {
			return new \WP_Error( 500, esc_html__( 'Something went wrong', 'kali-forms' ) );
		}
		$this->data              = $rawData;
		$this->placeholders      = $placeholders;
		$this->selected_provider = get_option( $this->slug . '_smtp_provider', 'wp' );

		$this->providers = array(
			'wp'         => WP_Default::class,
			'php'        => Default_Mailer::class,
			'sendinblue' => Sendinblue::class,
			'smtp'       => SMTP::class,
			'smtpcom'    => SMTPCom::class,
			'mailgun'    => Mailgun::class,
			'postmark'   => Postmark::class,
		);

		Email_Logger::get_instance();
	}

	/**
	 * Attaches a submission id and popuplates 'data' and 'placeholders' with its values
	 *
	 * @param [type] $id
	 * @return void
	 */
	public function attach_submission( $id ) {
		$this->submission = $id;
		if ( $this->submission === null ) {
			return new \WP_Error( 500, esc_html__( 'Something went wrong', 'kali-forms' ) );
		}

		$this->prepare_data();
		$created = get_post_meta( $this->submission, 'kaliforms_created_signature_ids', true );
		$this->created_signature_ids = is_array( $created ) ? $created : array();
		$this->prepare_placeholders();
	}

	/**
	 * Prepares data to be used in the email
	 *
	 * @return void
	 */
	public function prepare_data() {
		$components = $this->get( 'form', true, 'field_components', '[]' );
		if ( $components === null || $components === '' && $components !== null ) {
			return;
		}

		$components = Sanitizers::decode_json_meta( $components, false );
		$arr        = array();

		foreach ( $components as $component ) {
			$name = $this->pluck_value_from_properties( 'name', $component );
			if ( $name !== null ) {
				$arr[ $name ] = esc_html( $this->get( 'submission', false, $name, '' ) );
			}
		}

		$this->data = $arr;
	}

	/**
	 * Prepares placeholders
	 *
	 * @return void
	 */
	public function prepare_placeholders() {
		$prepared_maps            = $this->setup_field_map();
		$this->field_type_map     = $prepared_maps['map'];
		$this->advanced_field_map = $prepared_maps['advanced'];
		$this->data               = array_merge( $this->data, $this->_get_product_fields( $this->data ) );
		// @todo just like on thankyou message
		foreach ( $this->data as $k => $v ) {
			$type = 'textbox';
			if ( isset( $this->field_type_map[ $k ] ) && ! empty( $this->field_type_map[ $k ] ) ) {
				$type = $this->field_type_map[ $k ];
			}

			switch ( $type ) {
				case 'wireTransfer':
					$this->placeholders[ '{' . $k . '}' ] = wp_kses_post( $this->advanced_field_map[ $k ]->afterInfo );
					break;
				case 'product':
				case 'multipleProducts':
					$this->placeholders[ '{' . $k . ':label}' ] = sanitize_text_field( $v['label'] );
					$this->placeholders[ '{' . $k . ':price}' ] = floatval( $v['price'] );
					if ( ! empty( $v['image']->fullUrl ) ) {
						$this->placeholders[ '{' . $k . ':image}' ] = '<img style="width:100%" src="' . esc_url( $v['image']->fullUrl ) . '" />';
					}
					break;
				case 'radio':
					$this->placeholders[ '{' . $k . '}' ] = sanitize_text_field( $v );

					$choice_labels = array();
					foreach ( $this->advanced_field_map[ $k ]->choices as $choice ) {
						$choice_labels[ $choice->value ] = $choice->label;
					}

					$this->placeholders[ '{' . $k . ':value}' ] = $this->placeholders[ '{' . $k . '}' ];
					$this->placeholders[ '{' . $k . ':label}' ] = sanitize_text_field( $choice_labels[ $v ] );
					break;
				case 'checkbox':
				case 'dropdown':
				case 'choices':
				case 'donation':
					$this->placeholders[ '{' . $k . '}' ] = is_array( $v )
						? sanitize_text_field( implode( $this->get( 'form', true, 'multiple_selections_separator', ',' ), $v ) )
						: sanitize_text_field( $v );

					$choice_labels = array();
					foreach ( $this->advanced_field_map[ $k ]->choices as $choice ) {
						$choice_labels[ $choice->value ] = $choice->label;
					}

					$label = '';
					if ( strpos( $v, $this->get( 'form', true, 'multiple_selections_separator', ',' ) ) ) {
						$v = explode( $this->get( 'form', true, 'multiple_selections_separator', ',' ), $v );
					}

					if ( is_array( $v ) ) {
						$newVal = array();
						foreach ( $v as $value ) {
							$newVal[] = $choice_labels[ $value ];
						}
						$label = implode( $this->get( 'form', true, 'multiple_selections_separator', ',' ), $newVal );
					} else {
						$label = isset( $choice_labels[ $v ] ) ? $choice_labels[ $v ] : $v;
					}

					$this->placeholders[ '{' . $k . ':value}' ] = $this->placeholders[ '{' . $k . '}' ];
					$this->placeholders[ '{' . $k . ':label}' ] = sanitize_text_field( $label );
					break;

				case 'fileUpload':
					$title     = array();
					$images    = array();
					$urls      = array();
					$validated = array();

					$ids = explode( ',', (string) $v );
					foreach ( $ids as $upload_id ) {
						$upload_id = trim( (string) $upload_id );
						if ( '' === $upload_id || ! $this->is_allowed_email_upload_id( $upload_id ) ) {
							continue;
						}

						$validated[] = $upload_id;
						$title[]     = get_the_title( $upload_id );
						$images[]    = '';
						$urls[]      = '';
					}
					$this->placeholders[ '{' . $k . ':title}' ] = implode( ',', $title );
					$this->placeholders[ '{' . $k . ':image}' ] = implode( "\n", $images );
					$this->placeholders[ '{' . $k . ':id}' ]    = sanitize_text_field( implode( ',', $validated ) );
					$this->placeholders[ '{' . $k . ':url}' ]   = implode( ',', $urls );
					break;

				case 'imageRadio':
					$choice = $this->get_allowed_image_radio_choice( $k, $v );
					if ( null === $choice ) {
						foreach ( Security_Policy::empty_image_radio_placeholders( $k ) as $token => $empty ) {
							$this->placeholders[ $token ] = $empty;
						}
						break;
					}

					$img   = wp_get_attachment_url( $v );
					$title = get_the_title( $v );

					$this->placeholders[ '{' . $k . ':title}' ]   = $title;
					$this->placeholders[ '{' . $k . ':image}' ]   = '<img style="width:100%" src="' . esc_url( $img ) . '" />';
					$this->placeholders[ '{' . $k . ':id}' ]      = sanitize_text_field( $v );
					$this->placeholders[ '{' . $k . ':url}' ]     = esc_url( $img );
					$this->placeholders[ '{' . $k . ':label}' ]   = sanitize_text_field( $choice['label'] );
					$this->placeholders[ '{' . $k . ':caption}' ] = sanitize_text_field( $choice['caption'] );
					$this->placeholders[ '{' . $k . ':anchor}' ]  = '<a href="' . esc_url( $img ) . '" target="_blank">' . $title . '</a>';

					break;
				case 'digitalSignature':
					if ( ! $this->is_allowed_signature_value( $k, $v ) ) {
						$this->placeholders[ '{' . $k . ':signature}' ] = '';
						$this->placeholders[ '{' . $k . ':src}' ]       = '';
						$this->placeholders[ '{' . $k . ':id}' ]        = '';
						break;
					}

					$signature_html                                 = Digital_Signature_Helper::render_image_tag( $v, '100%' );
					$this->placeholders[ '{' . $k . ':signature}' ] = $signature_html;
					if ( Digital_Signature_Helper::is_valid_data_uri( $v ) ) {
						$this->placeholders[ '{' . $k . ':src}' ] = esc_attr( $v );
						$this->placeholders[ '{' . $k . ':id}' ]  = '';
						break;
					}
					$img                                      = wp_get_attachment_url( $v );
					$this->placeholders[ '{' . $k . ':src}' ] = esc_url( $img );
					$this->placeholders[ '{' . $k . ':id}' ]  = sanitize_text_field( $v );
					break;
				default:
					$this->placeholders[ '{' . $k . '}' ] = is_array( $v )
						? implode( $this->get( 'form', true, 'multiple_selections_separator', ',' ), $v )
						: $v;
					break;
			}
		}

		$this->placeholders = array_merge( ( new GeneralPlaceholders() )->general_placeholders, $this->placeholders );
		$this->restore_internal_callable_placeholders();

		if ( isset( $this->placeholders['{entryCounter}'] ) ) {
			$this->placeholders['{entryCounter}'] = $this->invoke_trusted_callable( '{entryCounter}', array( $this->form ) );
		}
		if ( isset( $this->placeholders['{thisPermalink}'] ) ) {
			$this->placeholders['{thisPermalink}'] = $this->invoke_trusted_callable( '{thisPermalink}' );
		}

		if ( isset( $this->placeholders['{submission_link}'] ) ) {
			$this->placeholders['{submission_link}'] = $this->invoke_trusted_callable(
				'{submission_link}',
				array(
					$this->get( 'form', true, 'submission_view_page', 0 ),
					$this->submission,
					$this->form,
					true,
				)
			);
		}
	}

	/**
	 * Ensure built-in placeholder callbacks cannot be replaced by field data.
	 *
	 * @return void
	 */
	private function restore_internal_callable_placeholders() {
		$defaults = ( new GeneralPlaceholders() )->general_placeholders;
		foreach ( array( '{entryCounter}', '{thisPermalink}', '{submission_link}' ) as $key ) {
			if ( isset( $defaults[ $key ] ) ) {
				$this->placeholders[ $key ] = $defaults[ $key ];
			}
		}
	}

	/**
	 * Invoke a reserved placeholder callback from trusted defaults only.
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
	 * Sets up field map ( field id -> field type )
	 *
	 * @return void
	 */
	public function setup_field_map() {
		$map         = array();
		$advancedMap = array();
		$fields      = Sanitizers::decode_json_meta(
			$this->get( 'form', true, 'field_components', '[]' ),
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
	 * Return all data as formatted string
	 *
	 * @param array $data
	 * @return string
	 */
	public function get_all_field_data( $data ) {
		$str = '';
		foreach ( $data as $key => $value ) {
			$label = $this->get_field_label( $key );
			if ( ! in_array( $key, array( 'formId', 'nonce', 'ip_address' ) ) ) {
				$str .= $label . ' : ' . $value . '<br />';
			}
		}
		return $str;
	}
	/**
	 * Get field label
	 *
	 * @param string $key
	 * @return string
	 */
	public function get_field_label( $key ) {
		$fields = Sanitizers::decode_json_meta(
			$this->get( 'form', true, 'field_components', '[]' ),
			false,
			512,
			JSON_HEX_QUOT
		);
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}
		$label = '';
		foreach ( $fields as $idx => $field ) {
			if ( $field->properties->name === $key ) {
				$label = ! empty( $field->properties->caption ) ? $field->properties->caption : $field->properties->name;
				break;
			}
		}
		return $label;
	}
	/**
	 * Plucks values from the properties array
	 *
	 * @param [String] $key
	 * @param [stdClass] $obj
	 * @return String
	 */
	public function pluck_value_from_properties( $key, $obj ) {
		if ( isset( $obj->properties->{$key} ) ) {
			return $obj->properties->{$key};
		}
	}
	/**
	 * Get selected provider
	 *
	 */
	public function get_selected_provider() {
		$emailer = isset( $this->providers[ $this->selected_provider ] )
			? $this->providers[ $this->selected_provider ]
			: $this->providers[ $this->try_and_determine_provider() ];

		return new $emailer();
	}
	/**
	 * Try and determine latest settings
	 *
	 * @return string
	 */
	public function try_and_determine_provider() {
		$prov = 'wp';
		if ( in_array( $this->selected_provider, array( 'gmail', 'mandrill', 'sendgrid' ) ) ) {
			$prov = 'smtp';
		}

		return $prov;
	}
	/**
	 * Return email props
	 *
	 * @param [type] $email
	 * @return void
	 */
	private function _get_email_props( $email ) {
		$props = array();
		// Body and addresses may use braced placeholders. Attachment routing must not.
		$substitutable = array(
			'emailSubject',
			'emailBody',
			'fromName',
			'fromEmail',
			'toEmail',
			'ccEmail',
			'bccEmail',
			'replyTo',
		);
		$frozen        = array(
			'emailAttachment',
			'emailAttachmentFilePaths',
			'emailAttachmentMediaIds',
			'emailContentType',
			'saveAsHtml',
		);

		$content_type = 'html';
		if ( is_object( $email ) && isset( $email->emailContentType ) && $email->emailContentType === 'plain' ) {
			$content_type = 'plain';
		} elseif ( is_array( $email ) && isset( $email['emailContentType'] ) && $email['emailContentType'] === 'plain' ) {
			$content_type = 'plain';
		}

		foreach ( $email as $prop => $value ) {
			if ( in_array( $prop, $frozen, true ) || ! in_array( $prop, $substitutable, true ) ) {
				if ( $prop === 'emailAttachmentMediaIds' && is_array( $value ) ) {
					$props[ $prop ] = implode( ',', Hook_Placeholder_Policy::parse_media_attachment_ids( $value ) );
					continue;
				}
				$props[ $prop ] = $value;
				continue;
			}

			if ( ! is_string( $value ) ) {
				$props[ $prop ] = $value;
				continue;
			}

			// Resolve admin-authored image tokens before visitor values are inserted.
			$value = $this->resolve_admin_image_tokens( $value );

			$is_html_body   = ( $prop === 'emailBody' && $content_type === 'html' );
			$placeholders   = $this->placeholders_for_substitution( $is_html_body );
			$props[ $prop ] = strtr( $value, $placeholders );
		}

		if ( ! isset( $props['emailAttachmentFilePaths'] ) ) {
			$props['emailAttachmentFilePaths'] = '';
		}
		if ( ! isset( $props['emailAttachmentMediaIds'] ) ) {
			$props['emailAttachmentMediaIds'] = '';
		}
		if ( ! isset( $props['emailAttachment'] ) ) {
			$props['emailAttachment'] = '';
		}

		$props = $this->constrain_from_address_props( $props );

		return $props;
	}

	/**
	 * Copy placeholder values with braces neutralized so visitor text cannot
	 * introduce image-preview tokens after substitution.
	 *
	 * @param bool $as_html When true, encode braces as HTML entities; otherwise strip them.
	 * @return array
	 */
	private function placeholders_for_substitution( $as_html ) {
		$map = array();
		if ( ! is_array( $this->placeholders ) ) {
			return $map;
		}

		foreach ( $this->placeholders as $key => $value ) {
			if ( ! is_string( $value ) ) {
				$map[ $key ] = $value;
				continue;
			}

			if ( $as_html ) {
				$map[ $key ] = str_replace( array( '{', '}' ), array( '&#123;', '&#125;' ), $value );
			} else {
				$map[ $key ] = str_replace( array( '{', '}' ), '', $value );
			}
		}

		return $map;
	}

	/**
	 * Replace admin-authored image-preview tokens in a notification template.
	 *
	 * Only tokens that appear in the admin string are resolved. Visitor-typed
	 * braces are never scanned after substitution.
	 *
	 * @param string $template Admin-authored subject/body/address string.
	 * @return string
	 */
	private function resolve_admin_image_tokens( $template ) {
		if ( ! is_string( $template ) || $template === '' ) {
			return $template;
		}

		// {imagepreview:{field}} or {imagepreview:{field:modifier}} (any case).
		$template = preg_replace_callback(
			'/\{imagepreview:\{([A-Za-z0-9_-]+)(?::([A-Za-z0-9_-]+))?\}\}/i',
			function ( $matches ) {
				$field    = $matches[1];
				$modifier = isset( $matches[2] ) ? $matches[2] : '';
				return $this->image_html_for_field( $field, $modifier );
			},
			$template
		);

		// {imagepreview:123} written literally in the admin template.
		$template = preg_replace_callback(
			'/\{imagepreview:(\d+)\}/i',
			function ( $matches ) {
				return $this->get_image_html_for_id( (int) $matches[1] );
			},
			$template
		);

		// Bare {123} written literally in the admin template.
		$template = preg_replace_callback(
			'/\{(\d+)\}/',
			function ( $matches ) {
				return $this->get_image_html_for_id( (int) $matches[1] );
			},
			$template
		);

		return $template;
	}

	/**
	 * Build image HTML for an attachment field referenced from the admin template.
	 *
	 * @param string $field    Field name.
	 * @param string $modifier Optional modifier (e.g. id); unused for lookup order.
	 * @return string
	 */
	private function image_html_for_field( $field, $modifier = '' ) {
		$map = is_array( $this->field_type_map ) ? $this->field_type_map : array();
		if ( ! isset( $map[ $field ] ) ) {
			return '';
		}

		$type = $map[ $field ];
		if ( 'fileUpload' !== $type && 'imageRadio' !== $type && 'digitalSignature' !== $type ) {
			return '';
		}

		$ids = $this->attachment_ids_for_field( $field );
		if ( empty( $ids ) ) {
			return '';
		}

		$images = array();
		foreach ( $ids as $id ) {
			$html = $this->get_image_html_for_id( $id );
			if ( $html !== '' ) {
				$images[] = $html;
			}
		}

		return implode( "\n", $images );
	}

	/**
	 * Attachment IDs for a form field from this submission's placeholders or data.
	 *
	 * @param string $field Field name.
	 * @return int[]
	 */
	private function attachment_ids_for_field( $field ) {
		$ids = array();

		$id_key = '{' . $field . ':id}';
		if ( is_array( $this->placeholders ) && isset( $this->placeholders[ $id_key ] ) && is_scalar( $this->placeholders[ $id_key ] ) ) {
			$ids = $this->parse_attachment_id_list( (string) $this->placeholders[ $id_key ] );
		}

		if ( empty( $ids ) && is_array( $this->data ) && isset( $this->data[ $field ] ) ) {
			$raw = $this->data[ $field ];
			if ( is_string( $raw ) && strpos( $raw, 'data:' ) === 0 ) {
				return array();
			}
			$ids = $this->parse_attachment_id_list( (string) $raw );
		}

		return $ids;
	}

	/**
	 * @param string $raw Comma-separated attachment IDs.
	 * @return int[]
	 */
	private function parse_attachment_id_list( $raw ) {
		$ids = array();
		foreach ( explode( ',', (string) $raw ) as $part ) {
			$id = (int) trim( $part );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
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
	 * Whether a file-upload id may resolve email placeholders.
	 *
	 * @param mixed $upload_id Attachment id from submission data.
	 * @return bool
	 */
	private function is_allowed_email_upload_id( $upload_id ) {
		$attachment_id = absint( $upload_id );
		if ( $attachment_id <= 0 ) {
			return false;
		}

		$spoof_key = get_post_meta( $attachment_id, 'kaliforms_file_id', true );
		if ( ! $spoof_key ) {
			return false;
		}

		if ( is_array( $this->validated_upload_ids ) ) {
			$validated = array_map( 'absint', $this->validated_upload_ids );
			return in_array( $attachment_id, $validated, true );
		}

		return true;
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

		if ( ! is_array( $this->created_signature_ids ) ) {
			return false;
		}

		return isset( $this->created_signature_ids[ $field_name ] )
			&& $attachment_id === (int) $this->created_signature_ids[ $field_name ];
	}

	/**
	 * Whether an attachment ID belongs to this submission's uploads.
	 *
	 * @param int $attachment_id
	 * @return bool
	 */
	private function attachment_belongs_to_submission( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return false;
		}

		if ( is_array( $this->validated_upload_ids ) ) {
			$validated = array_map( 'absint', $this->validated_upload_ids );
			return in_array( $attachment_id, $validated, true );
		}

		// Admin resend: validated_upload_ids is null; trust stored field values.
		$map  = is_array( $this->field_type_map ) ? $this->field_type_map : array();
		$data = is_array( $this->data ) ? $this->data : array();

		foreach ( $map as $field_name => $type ) {
			if ( 'fileUpload' !== $type && 'digitalSignature' !== $type ) {
				continue;
			}
			if ( ! isset( $data[ $field_name ] ) || $data[ $field_name ] === '' ) {
				continue;
			}

			$raw = $data[ $field_name ];
			if ( is_string( $raw ) && strpos( $raw, 'data:' ) === 0 ) {
				continue;
			}

			foreach ( $this->parse_attachment_id_list( (string) $raw ) as $id ) {
				if ( $id === $attachment_id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Render an attachment as an image tag when the allow-check passes.
	 *
	 * @param int $attachment_id
	 * @return string
	 */
	private function get_image_html_for_id( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return '';
		}

		$post = get_post( $attachment_id );
		if ( ! $post || $post->post_type !== 'attachment' ) {
			return '';
		}

		$has_file_id = metadata_exists( 'post', $attachment_id, 'kaliforms_file_id' );
		$belongs     = $this->attachment_belongs_to_submission( $attachment_id );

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
	 * Keep From site-controlled; move visitor addresses into Reply-To.
	 *
	 * @param array $props Substituted email properties.
	 * @return array
	 */
	private function constrain_from_address_props( array $props ) {
		$admin_email = get_bloginfo( 'admin_email' );
		$allowed     = array_filter(
			array(
				$admin_email,
				get_option( $this->slug . '_smtp_username', '' ),
				get_option( $this->slug . '_return_path', '' ),
			)
		);
		$domains     = array_filter(
			array(
				Security_Policy::extract_domain( get_bloginfo( 'url' ) ),
				Security_Policy::extract_domain( get_bloginfo( 'wpurl' ) ),
				Security_Policy::extract_domain( $admin_email ),
			)
		);

		$constrained = Security_Policy::constrain_from_email(
			isset( $props['fromEmail'] ) ? $props['fromEmail'] : '',
			isset( $props['replyTo'] ) ? $props['replyTo'] : '',
			$allowed,
			$domains,
			$admin_email
		);

		$props['fromEmail'] = isset( $constrained['fromEmail'] )
			? sanitize_email( $constrained['fromEmail'] )
			: '';
		$props['replyTo']   = isset( $constrained['replyTo'] ) ? $constrained['replyTo'] : '';

		if ( $props['replyTo'] !== '' ) {
			$reply_parts = array();
			foreach ( explode( ',', $props['replyTo'] ) as $part ) {
				$clean = sanitize_email( trim( $part ) );
				if ( $clean !== '' ) {
					$reply_parts[] = $clean;
				}
			}
			$props['replyTo'] = implode( ',', $reply_parts );
		}

		return $props;
	}
	/**
	 * Send emails
	 *
	 * @return void
	 */
	public function send() {
		$emails = Sanitizers::decode_json_meta( $this->get( 'form', true, 'emails', '[]' ), false );
		if ( ! is_array( $emails ) ) {
			$emails = array();
		}

		$sent = array();
		foreach ( $emails as $idx => $email ) {
			$sent[] = $this->_send( $email, $idx );
		}

		if ( count( $sent ) === count( $emails ) ) {
			return 'ok';
		}

		return new \WP_Error();
	}
	/**
	 * Send emails one by one
	 */
	private function _send( $email, $idx ) {
		$props   = $this->_get_email_props( $email );
		$headers = $this->_get_headers( $props );
		$emailer = $this->get_selected_provider();

		$attachments = array();
		$uploads     = wp_upload_dir();
		$uploads_dir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';

		$field_ids = Hook_Placeholder_Policy::resolve_field_attachment_ids(
			isset( $props['emailAttachment'] ) ? $props['emailAttachment'] : '',
			is_array( $this->data ) ? $this->data : array(),
			is_array( $this->field_type_map ) ? $this->field_type_map : array(),
			$this->validated_upload_ids
		);
		foreach ( $field_ids as $attachment_id ) {
			$file = get_attached_file( $attachment_id );
			if ( Form_Upload_Visibility::is_form_upload( $attachment_id ) ) {
				$file = Form_Upload_Visibility::decoded_attachment_path( $attachment_id );
				if ( $file ) {
					$attachments[] = $file;
				}
				continue;
			}
			if ( $file && Security_Policy::is_path_inside_uploads( $file, $uploads_dir ) ) {
				$attachments[] = $file;
			}
		}

		$form_author = 0;
		$form_post   = get_post( (int) $this->form );
		if ( $form_post ) {
			$form_author = (int) $form_post->post_author;
		}

		$media_ids = Hook_Placeholder_Policy::resolve_media_attachment_ids(
			Hook_Placeholder_Policy::parse_media_attachment_ids(
				isset( $props['emailAttachmentMediaIds'] ) ? $props['emailAttachmentMediaIds'] : ''
			),
			(int) $this->form,
			is_array( $this->field_type_map ) ? $this->field_type_map : array(),
			$form_author
		);
		foreach ( $media_ids as $media_id ) {
			$file = get_attached_file( $media_id );
			if ( $file && Security_Policy::is_path_inside_uploads( $file, $uploads_dir ) ) {
				$attachments[] = $file;
			}
		}

		$attachments = array_filter( $attachments );

		$content_type = 'html';
		if ( isset( $props['emailContentType'] ) && $props['emailContentType'] === 'plain' ) {
			$content_type = 'plain';
		}

		$emailer_props = apply_filters(
			$this->slug . '_email_properties_create_' . $this->form . '_' . $idx,
			array(
				'to'          => explode( ',', $props['toEmail'] ),
				'subject'     => $props['emailSubject'],
				'body'        => $props['emailBody'],
				'contentType' => $content_type,
				'from'        => $props['fromEmail'],
				'fromName'    => $props['fromName'],
				'attachments' => $attachments,
				'cc'          => explode( ',', $props['ccEmail'] ),
				'bcc'         => explode( ',', $props['bccEmail'] ),
				'replyTo'     => explode( ',', $props['replyTo'] ),
				'filter'      => $this->slug . '_email_properties_create_' . $this->form . '_' . $idx,
			)
		);
		unset( $emailer_props['filter'] );
		$emailer->set_properties( $emailer_props );

		try {
			return $emailer->send();
		} finally {
			Form_Upload_Visibility::cleanup_decoded_attachment_paths();
		}
	}

	/**
	 * Get email headers
	 *
	 * @param [type] $props
	 * @return void
	 */
	protected function _get_headers( $props ) {
		$headers = array();
		if ( ! empty( $props['ccEmail'] ) ) {
			$arr = explode( ',', $props['ccEmail'] );
			foreach ( $arr as $email ) {
				$headers[] = 'CC: <' . $email . '>;';
			}
		}
		if ( ! empty( $props['bccEmail'] ) ) {
			$arr = explode( ',', $props['bccEmail'] );
			foreach ( $arr as $email ) {
				$headers[] = 'BCC: <' . $email . '>;';
			}
		}
		if ( ! empty( $props['replyTo'] ) ) {
			$arr = explode( ',', $props['replyTo'] );
			foreach ( $arr as $email ) {
				$headers[] = 'Reply-to: <' . $email . '>;';
			}
		}
		return $headers;
	}
	/**
	 * Shortcut for get_post_meta
	 *
	 * @param string $key
	 * @param mixed  $default
	 *
	 * @return mixed
	 */
	public function get( $entity = 'form', $prefix = true, $key = '', $default = null ) {
		$string = $prefix ? $this->slug . '_' . $key : $key;
		$value  = get_post_meta( $this->{$entity}, $string, true );

		if ( $value === null || $value === '' && $default !== null ) {
			return $default;
		}

		return $value;
	}

	/**
	 * Get images and render them as previews.
	 *
	 * Only numeric attachment IDs that pass the email-image allow-check are rendered.
	 * Prefer resolve_admin_image_tokens() for admin templates so visitor text is never scanned.
	 *
	 * @param string $string Token such as {123} or {label:123}.
	 * @return string|false
	 */
	public function get_image_html( $string ) {
		if ( ! is_string( $string ) || $string === '' ) {
			return false;
		}

		$trimmed      = substr( $string, 1, -1 );
		$trimmedArray = explode( ':', $trimmed );
		$id           = end( $trimmedArray );
		if ( ! is_numeric( $id ) ) {
			return false;
		}

		$html = $this->get_image_html_for_id( (int) $id );
		return $html !== '' ? $html : false;
	}
}
