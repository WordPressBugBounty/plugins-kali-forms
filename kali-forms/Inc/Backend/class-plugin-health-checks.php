<?php

namespace KaliForms\Inc\Backend;

if (!defined('ABSPATH')) {
	exit;
}

use KaliForms\Inc\Backend\Notifications\Notification;
use KaliForms\Inc\Utils\EmailProviders\Default_Mailer;
use KaliForms\Inc\Utils\EmailProviders\Mailgun;
use KaliForms\Inc\Utils\EmailProviders\Postmark;
use KaliForms\Inc\Utils\EmailProviders\Sendinblue;
use KaliForms\Inc\Utils\EmailProviders\SMTP;
use KaliForms\Inc\Utils\EmailProviders\SMTPCom;
use KaliForms\Inc\Utils\EmailProviders\WP_Default;
use KaliForms\Inc\Utils\EmailUtilities\Email_Logger;

class Plugin_Health_Checks
{
	/**
	 * Plugin slug
	 *
	 * @var string
	 */
	public $slug = 'kaliforms';
	/**
	 * Tests array
	 *
	 * @var array
	 */
	public $tests             = [];
	public $selected_provider = '';
	public $providers         = [];
	/**
	 * Class constructor
	 */
	public function __construct()
	{
		$this->selected_provider = get_option($this->slug . '_smtp_provider', 'php');

		$this->providers = [
			'php'        => Default_Mailer::class,
			'sendinblue' => Sendinblue::class,
			'smtp'       => SMTP::class,
			'smtpcom'    => SMTPCom::class,
			'wp'         => WP_Default::class,
			'mailgun'    => Mailgun::class,
			'postmark'   => Postmark::class,
		];

		Email_Logger::get_instance();

		add_filter('site_status_tests', [$this, 'add_tests_to_page']);
		add_filter($this->slug . '_hook_external_notifications', [$this, 'add_smtp_notification']);
		add_filter($this->slug . '_hook_external_notifications', [$this, 'add_email_notification']);

		add_action('init', [$this, 'add_ajax_test']);
	}
	public function add_ajax_test()
	{
		$this->set_tests();

		add_action(
			'wp_ajax_kaliforms_test_email',
			[$this, 'test_email']
		);
		add_action(
			'wp_ajax_nopriv_kaliforms_test_email',
			[$this, 'denied']
		);
	}
	/**
	 * If the user is not authorized, deny action
	 */
	public function denied()
	{
		wp_die(esc_html__('Denied', 'kali-forms'));
	}
	/**
	 * Adds the tests in the site health page
	 *
	 * @param [array] $tests
	 * @return array
	 */
	public function add_tests_to_page($tests)
	{
		foreach ($this->tests as $k => $test) {
			$tests['direct'][$this->slug . '_' . $k] = $test;
		}

		return $tests;
	}
	/**
	 * Set tests
	 *
	 * @return void
	 */
	public function set_tests()
	{
		$tests = [];

		$option = get_option($this->slug . '_email_smtp_settings_dismissed', false);
		if (!$option) {
			$tests['smtp_test'] = [
				'label' => esc_html__('Kali Forms - SMTP Test', 'kali-forms'),
				'test'  => [$this, 'test_smtp'],
			];
		}

		$this->tests = apply_filters($this->slug . '_plugin_health_checks', $tests);
	}

	/**
	 * Test SMTP and show the result
	 *
	 * @return void
	 */
	public function test_smtp()
	{
		$status      = 'good';
		$label       = esc_html__('Kali Forms - Email uses SMTP', 'kali-forms');
		$description = sprintf(
			'<p>%s</p>',
			esc_html__('This improves deliverability of emails.', 'kali-forms')
		);
		$actions = sprintf(
			'<p><a href="#" class="button button-primary" target="_blank" id="kaliforms-system-check-email-send">%s</a></p>',
			esc_html__('Test email sending', 'kali-forms')
		);
		$smtp = $this->is_smtp();

		if (!$smtp['status']) {
			$status = 'recommended';
			$label  = esc_html__('Kali Forms - Emails do not use SMTP', 'kali-forms');

			switch ($smtp['reason']) {
				case 'no-host':
					$description = sprintf(
						'<p>%s</p>',
						esc_html__('Use a dedicated SMTP server to improve deliverability of emails. Please check the Host field on our dedicated Email Settings page.', 'kali-forms')
					);
					break;
				case 'credentials':
					$description = sprintf(
						'<p>%s</p>',
						esc_html__('Use a dedicated SMTP server to improve deliverability of emails. Please check the credentials added on our dedicated Email Settings page.', 'kali-forms')
					);
					break;
				default:
					$description = sprintf(
						'<p>%s</p>',
						esc_html__('Use a dedicated SMTP server to improve deliverability of emails. It might be a misconfiguration on our dedicated Email Settings page.', 'kali-forms')
					);
					break;
			}

			$actions = sprintf(
				'<p><a href="%s" target="_blank">%s</a></p>',
				esc_url(admin_url('edit.php?post_type=kaliforms_forms&page=kaliforms-email-settings')),
				esc_html__('Use SMTP', 'kali-forms')
			);
		}

		return $this->create_result(
			'smtp',
			$label,
			$status,
			$description,
			[
				'label' => esc_html__('Improvement', 'kali-forms'),
				'color' => 'orange',
			],
			$actions
		);
	}
	/**
	 * Is SMTP check
	 *
	 * @return boolean
	 */
	public function is_smtp()
	{
		$auth     = get_option('kaliforms_smtp_auth', 0);
		$host     = get_option('kaliforms_smtp_host', '');
		$port     = get_option('kaliforms_smtp_port', '');
		$ssl      = get_option('kaliforms_smtp_secure', 'None');
		$username = get_option('kaliforms_smtp_username', '');
		$password = get_option('kaliforms_smtp_password', '');

		if (empty($host)) {
			return ['status' => false, 'reason' => 'no-host'];
		}
		if ($auth !== 0 && (empty($username) || empty($password))) {
			return ['status' => false, 'reason' => 'credentials'];
		}

		return ['status' => true];
	}
	/**
	 * Test email functionality
	 *
	 * @return void
	 */
	public function test_email()
	{
		if (!isset($_POST['args'], $_POST['args']['nonce'])) {
			wp_die('Denied');
		}
		if (!wp_verify_nonce(sanitize_key(wp_unslash($_POST['args']['nonce'])), 'kaliforms_nonce')) {
			wp_die('Denied');
		}
		if (!current_user_can('manage_options')) {
			wp_die('Denied');
		}

		$_POST['args'] = stripslashes_deep($_POST['args']);

		if (isset($_POST['args']['to'])) {
			$toEmail = sanitize_email(wp_unslash($_POST['args']['to']));
		} else {
			$user    = wp_get_current_user();
			$toEmail = ($user && isset($user->user_email)) ? sanitize_email($user->user_email) : '';
		}

		$fromEmail = isset($_POST['args']['from'])
			? sanitize_email(wp_unslash($_POST['args']['from']))
			: sanitize_email(get_bloginfo('admin_email'));

		if (!is_email($toEmail) || !is_email($fromEmail)) {
			wp_die('Denied');
		}

		$subject = esc_html__('Kali Forms - Email sending test', 'kali-forms');
		$body    = esc_html__('This is a test. Feel free to delete the message.', 'kali-forms');
		$body .= '<br/> <a href="' . esc_url(admin_url('edit.php?post_type=kaliforms_forms&confirm_email_delivery=true')) . '">' . esc_html__('Confirm email delivery', 'kali-forms') . '</a>';

		$emailer = $this->providers[$this->selected_provider];
		$emailer = $emailer::get_instance();
		$emailer->set_properties([
			'to'       => [$toEmail],
			'subject'  => $subject,
			'body'     => $body,
			'from'     => $fromEmail,
			'fromName' => get_bloginfo('name'),
		]);

		$sent = $emailer->send();

		wp_die(wp_json_encode([
			'success' => true,
			'sent'    => $sent,
			'message' => $sent ? sprintf(
				/* translators: %s: recipient email address */
				esc_html__('A message was sent to the following email address: %s. Please follow the link in the email body to dismiss this notice.', 'kali-forms'),
				esc_html($toEmail)
			) : esc_html__('Something went wrong. Check email log.', 'kali-forms'),
		]));
	}
	/**
	 * Create a result array
	 *
	 * @param string $id
	 * @param string $label
	 * @param string $status
	 * @param string $description
	 * @param array $badge
	 * @param string $actions
	 * @return Array
	 */
	private function create_result($id = '', $label = '', $status = 'good', $description = '', $badge = [], $actions = '')
	{
		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => $badge,
			'description' => $description,
			'actions'     => $actions,
			'test'        => $this->slug . $id . '_test',
		];
	}
	/**
	 * Check if you have smtp enabled, if not - send a notification to the app
	 *
	 * @param [type] $notifications
	 * @return void
	 */
	public function add_smtp_notification($notifications)
	{
		$smtp = $this->is_smtp();
		if ($smtp['status']) {
			return $notifications;
		}

		$option = get_option($this->slug . '_email_smtp_settings_dismissed', false);
		if ($option) {
			return $notifications;
		}
		$notifications[] = new Notification(
			'email_smtp_settings',
			'warning',
			esc_html__('We recommend that you set up SMTP settings to increase the deliverability of email notifications.', 'kali-forms'),
			'redirect',
			admin_url('edit.php?post_type=kaliforms_forms&page=kaliforms-email-settings'),
			true
		);

		return $notifications;
	}
	/**
	 * Adds email notifications
	 *
	 * @param [type] $notifications
	 * @return void
	 */
	public function add_email_notification($notifications)
	{
		$option = get_option($this->slug . '_email_send_test_dismissed', false);
		if ($option) {
			return $notifications;
		}

		$notifications[] = new Notification(
			'email_send_test',
			'info',
			esc_html__('Send a test email to the administrator account.', 'kali-forms'),
			'ajax',
			'test_email',
			true
		);

		return $notifications;
	}
}
