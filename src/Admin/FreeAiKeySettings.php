<?php
namespace MARR\Rebuild\Admin;

use MARR\Rebuild\Writing\ProviderKeyVault as Vault;

defined( 'ABSPATH' ) || exit;

final class FreeAiKeySettings {
	private const ACTION = 'eta_free_provider_key';
	private const PAGE = 'eta-free-provider-keys';
	private const LABELS = array( 'openai'=>'OpenAI', 'gemini'=>'Google Gemini', 'claude'=>'Anthropic Claude' );

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 26 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'options-general.php', __( 'AI provider keys', 'editorial-task-advisor' ), __( 'AI provider keys', 'editorial-task-advisor' ),
			'manage_options', self::PAGE, array( self::class, 'page' ) );
	}

	public static function url(): string {
		return add_query_arg( 'page', self::PAGE, admin_url( 'options-general.php' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) { self::deny( 403 ); }
		nocache_headers();
		$available = is_ssl() && Vault::available();
		?>
		<div class="wrap">
		<h1><?php esc_html_e( 'AI provider keys', 'editorial-task-advisor' ); ?></h1>
		<p><?php esc_html_e( 'Optional. Save a key for the provider you choose. ETA does not display saved keys. Saving checks local storage only; it does not contact or verify the provider, or send an article. Sending requires a separate review and confirmation.', 'editorial-task-advisor' ); ?></p>
		<p><?php esc_html_e( 'If a provider bills for usage, it bills you separately. Removing a key here does not revoke it at the provider.', 'editorial-task-advisor' ); ?></p>
		<?php if ( ! $available ) : ?>
			<p><?php esc_html_e( 'Saving a key requires HTTPS and working site encryption. Local outline and rewrite-plan features are still available.', 'editorial-task-advisor' ); ?></p>
		<?php endif; ?>
		<?php foreach ( self::LABELS as $provider => $label ) : ?>
			<section>
				<h2><?php echo esc_html( $label ); ?></h2>
				<p><?php echo esc_html( self::status_text( $provider ) ); ?></p>
				<?php if ( $available ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
						<?php self::fields( $provider, 'save' ); ?>
						<label for="<?php echo esc_attr( 'eta-provider-key-' . $provider ); ?>"><?php esc_html_e( 'API key', 'editorial-task-advisor' ); ?></label>
						<input id="<?php echo esc_attr( 'eta-provider-key-' . $provider ); ?>" class="regular-text" type="password" name="provider_key" maxlength="300" autocomplete="new-password" required>
						<?php submit_button( __( 'Save key locally', 'editorial-task-advisor' ), 'secondary', 'eta_save_' . $provider, false ); ?>
					</form>
				<?php endif; ?>
				<?php if ( is_ssl() && 'missing' !== Vault::status( $provider ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php self::fields( $provider, 'remove' ); ?>
						<?php submit_button( __( 'Remove saved key', 'editorial-task-advisor' ), 'secondary', 'eta_remove_' . $provider, false ); ?>
					</form>
				<?php endif; ?>
			</section>
		<?php endforeach; ?>
		</div>
		<?php
	}

	public static function status_text( string $provider ): string {
		$s = Vault::status( $provider );
		if ( 'saved_unverified' === $s ) { return __( 'Key saved locally. Not verified with provider.', 'editorial-task-advisor' ); }
		if ( 'unreadable' === $s ) { return __( 'Saved key cannot be read. Remove and re-enter it.', 'editorial-task-advisor' ); }
		return __( 'No key saved.', 'editorial-task-advisor' );
	}

	private static function fields( string $provider, string $method ): void {
		$nonce = wp_create_nonce( self::ACTION . '_' . $provider . '_' . $method );
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="eta_key_nonce" value="<?php echo esc_attr( $nonce ); ?>">
		<input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>">
		<input type="hidden" name="key_method" value="<?php echo esc_attr( $method ); ?>">
		<?php
	}

	public static function handle(): void {
		// Keep submitted credentials out of request arrays even on early denials.
		$submitted_key = $_POST['provider_key'] ?? null;
		unset( $_POST['provider_key'], $_REQUEST['provider_key'] );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_ssl() || ! current_user_can( 'manage_options' ) ) {
			self::deny( 403 );
		}
		$provider = self::field( 'provider', 20 );
		$method = self::field( 'key_method', 12 );
		$nonce = self::field( 'eta_key_nonce', 40 );
		if ( ! Vault::supports( $provider ) || ! in_array( $method, array( 'save','remove' ), true ) ||
			! wp_verify_nonce( $nonce, self::ACTION . '_' . $provider . '_' . $method ) ) { self::deny( 403 ); }
		nocache_headers();
		if ( 'remove' === $method ) {
			$ok = Vault::remove( $provider );
		} else {
			$key = is_string( $submitted_key ) ? wp_unslash( $submitted_key ) : '';
			if ( strlen( $key ) > 300 ) { $key = ''; }
			unset( $submitted_key );
			$ok = Vault::put( $provider, $key );
			unset( $key );
		}
		if ( ! $ok ) { self::deny( 400 ); }
		wp_safe_redirect( self::url(), 303 );
		exit;
	}

	private static function field( string $name, int $max ): string {
		$v = $_POST[ $name ] ?? null;
		if ( ! is_string( $v ) || strlen( $v ) > $max ) { return ''; }
		$v = wp_unslash( $v );
		return strlen( $v ) <= $max ? $v : '';
	}

	private static function deny( int $status ): void {
		wp_die( esc_html__( 'This key operation could not be completed. Check the setting and try again.', 'editorial-task-advisor' ), '', array( 'response'=>(int) $status ) );
		exit;
	}
}
