<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;

defined( 'ABSPATH' ) || exit;

/** Each notification has its own native WooCommerce email settings and template override. */
final class SubscriptionEmail extends \WC_Email {
	public $kind;
	private $merchant;
	private $lines = [];
	private $action_url = '';
	private $action_label = '';
	private $heading_text;

	public function __construct( string $kind, string $heading, bool $merchant ) {
		$this->kind = $kind;
		$this->merchant = $merchant;
		$this->customer_email = ! $merchant;
		$this->id = 'wcsl_' . ( $merchant ? 'merchant_' : '' ) . str_replace( '-', '_', $kind );
		$this->heading_text = $heading;
		$this->title = 'Subscription: ' . $heading . ( $merchant ? ' (store)' : '' );
		$this->description = 'Sent to the ' . ( $merchant ? 'store' : 'subscriber' ) . ' when this subscription event occurs.';
		$this->template_base = Package::get_path() . '/templates/';
		$this->template_html = 'emails/' . $this->id . '.php';
		$this->template_plain = 'emails/plain/' . $this->id . '.php';
		parent::__construct();
	}

	public function init_form_fields() {
		parent::init_form_fields();
		if ( in_array( $this->kind, [ 'public-note', 'promo-first', 'promo-second' ], true ) ) {
			$this->form_fields['enabled']['default'] = 'no';
		}
	}

	public function get_default_subject() {
		return '[{site_title}] ' . $this->heading_text . ' (#{subscription_number})';
	}

	public function get_default_heading() {
		return $this->heading_text;
	}

	public function deliver( $contract, array $payload ): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}
		$this->object = $contract;
		$this->placeholders['{subscription_number}'] = (string) $contract->get_id();
		$addresses = $contract->get_addresses() ?? [];
		$user = $contract->get_customer_id() ? get_userdata( $contract->get_customer_id() ) : null;
		$this->recipient = $this->merchant ? get_option( 'admin_email' ) : ( $addresses['billing']['email'] ?? ( $user->user_email ?? '' ) );
		if ( ! $this->get_recipient() ) {
			return false;
		}
		$this->setup_locale();
		try {
			[ $this->lines, $this->action_url, $this->action_label ] = Messages::body( $this->kind, $contract, $payload, $this->merchant );
			$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			if ( $sent && ! $this->merchant ) {
				History::add_system( $contract->get_id(), 'email-sent', [ 'payload' => [ 'email' => $this->kind, 'subject' => $this->get_subject() ] ] );
			}
			return (bool) $sent;
		} finally {
			$this->restore_locale();
		}
	}

	private function template( bool $plain ): string {
		$template = $plain ? $this->template_plain : $this->template_html;
		// Merchants can override one event or the shared family template.
		if ( ! locate_template( [ WC()->template_path() . $template ] ) ) {
			$template = 'emails/' . ( $plain ? 'plain/' : '' ) . 'wcsl-subscription.php';
		}
		return wc_get_template_html( $template, [
			'email' => $this, 'heading' => $this->get_heading(), 'lines' => $this->lines,
			'url' => $this->action_url, 'label' => $this->action_label,
		], '', $this->template_base );
	}

	public function get_content_html() { return $this->template( false ); }
	public function get_content_plain() { return $this->template( true ); }
}
