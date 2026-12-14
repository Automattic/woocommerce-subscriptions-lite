<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Email;

defined( 'ABSPATH' ) || exit;

/** Edit the same renewal overrides from Woo's block editor for each supported order email. */
final class OrderEmailEditor {
	public const IDS = [ 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'new_order' ];
	public const SUBJECT = '[{site_title}] Renewal order #{order_number}';
	public const HEADING = 'Renewal order #{order_number}';

	public static function register(): void {
		add_action( 'admin_footer', [ __CLASS__, 'panel' ] );
		add_action( 'wp_ajax_wcsl_save_renewal_wording', [ __CLASS__, 'save' ] );
	}

	private static function type( int $post_id ): string {
		$type = get_post_meta( $post_id, '_wc_email_type', true );
		return 'woo_email' === get_post_type( $post_id ) && in_array( $type, self::IDS, true ) ? $type : '';
	}

	public static function panel(): void {
		$post_id = get_queried_object_id() ?: absint( $_GET['post'] ?? 0 );
		$type = self::type( $post_id );
		if ( ! $type || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_post', $post_id ) ) { return; }
		$options = get_option( 'woocommerce_' . $type . '_settings', [] );
		?>
		<details id="wcsl-renewal-fields" style="position:fixed;bottom:18px;right:28px;z-index:100001;background:white;color:#1e1e1e;border:1px solid #949494;border-radius:3px;padding:10px;box-shadow:0 1px 6px #0002">
			<summary style="cursor:pointer">Renewal email wording</summary>
			<p><label>Renewal subject<br><input class="regular-text" name="renewal_subject" value="<?php echo esc_attr( ( $options['renewal_subject'] ?? '' ) ?: self::SUBJECT ); ?>"></label></p>
			<p><label>Renewal heading<br><input class="regular-text" name="renewal_heading" value="<?php echo esc_attr( ( $options['renewal_heading'] ?? '' ) ?: self::HEADING ); ?>"></label></p>
			<button type="button" class="button button-primary">Save renewal wording</button>
			<span role="status"></span>
		</details>
		<script>
		(function(){
			const panel = document.getElementById('wcsl-renewal-fields');
			const button = panel.querySelector('button');
			button.onclick = async () => {
				button.disabled = true;
				const data = new URLSearchParams({
					action:'wcsl_save_renewal_wording', post:<?php echo (int) $post_id; ?>,
					nonce:<?php echo wp_json_encode( wp_create_nonce( 'wcsl_renewal_' . $post_id ) ); ?>
				});
				panel.querySelectorAll('input').forEach(input => data.set(input.name, input.value));
				try {
					const response = await fetch(ajaxurl, {method:'POST',body:data});
					if (!response.ok || !(await response.json()).success) { throw new Error(); }
					panel.querySelector('[role="status"]').textContent = 'Saved.';
				} catch (error) {
					panel.querySelector('[role="status"]').textContent = 'Could not save. Please try again.';
				} finally { button.disabled = false; }
			};
		})();
		</script>
		<?php
	}

	public static function save(): void {
		$post_id = absint( $_POST['post'] ?? 0 );
		check_ajax_referer( 'wcsl_renewal_' . $post_id, 'nonce' );
		$id = self::type( $post_id );
		if ( ! $id || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_post', $post_id ) ) { wp_send_json_error( null, 403 ); }
		$key = 'woocommerce_' . $id . '_settings';
		$options = get_option( $key, [] );
		foreach ( [ 'renewal_subject', 'renewal_heading' ] as $field ) {
			$options[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ?? '' ) );
		}
		update_option( $key, $options );
		wp_send_json_success();
	}
}
