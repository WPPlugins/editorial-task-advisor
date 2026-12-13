<?php
namespace MARR\Rebuild\Admin;
use MARR\Rebuild\Writing\FreeProviderBoundary;

defined( 'ABSPATH' ) || exit;

/** Prepare a local review before the administrator authorizes one provider request. */
final class FreeAiPreview {
	private const ACTION = 'eta_free_ai_preview';
	private const DECIDE = 'eta_free_ai_decide';
	private const LABELS = array( 'openai'=>'OpenAI', 'gemini'=>'Google Gemini', 'claude'=>'Anthropic Claude' );

	private const POLICIES = array(
		'openai'=>array( 'https://openai.com/policies/services-agreement/', 'https://openai.com/policies/privacy-policy/', 'https://developers.openai.com/api/docs/pricing' ),
		'gemini'=>array( 'https://ai.google.dev/gemini-api/terms', 'https://policies.google.com/privacy', 'https://ai.google.dev/gemini-api/docs/pricing' ),
		'claude'=>array( 'https://www.anthropic.com/legal/commercial-terms', 'https://www.anthropic.com/legal/privacy', 'https://platform.claude.com/docs/en/about-claude/pricing' ),
	);

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_' . self::DECIDE, array( self::class, 'decide' ) );
	}

	public static function form( string $source = '' ): void {
		?>
		<h2><?php esc_html_e( 'Review a request for an AI provider', 'editorial-task-advisor' ); ?></h2>
		<p><a href="<?php echo esc_url( FreeAiKeySettings::url() ); ?>"><?php esc_html_e( 'Manage provider keys', 'editorial-task-advisor' ); ?></a></p>
		<p><?php esc_html_e( 'Nothing is sent from this preview. Each provider requires your own API key and may bill you separately.', 'editorial-task-advisor' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, 'eta_ai_nonce' ); ?>
			<p><label for="eta-ai-provider"><?php esc_html_e( 'AI provider', 'editorial-task-advisor' ); ?></label><br>
			<select id="eta-ai-provider" name="provider" required>
				<option value=""><?php esc_html_e( 'Choose a provider', 'editorial-task-advisor' ); ?></option>
				<?php foreach ( self::LABELS as $id => $name ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select></p>
			<p><label for="eta-ai-task"><?php esc_html_e( 'Writing task', 'editorial-task-advisor' ); ?></label><br>
			<select id="eta-ai-task" name="mode">
				<option value="new" <?php selected( '', $source ); ?>><?php esc_html_e( 'New article', 'editorial-task-advisor' ); ?></option>
				<option value="rewrite" <?php selected( '' !== $source ); ?>><?php esc_html_e( 'Rewrite selected text', 'editorial-task-advisor' ); ?></option>
			</select></p>
			<p><label for="eta-ai-source"><?php esc_html_e( 'Original post ID (for a rewrite of a saved post)', 'editorial-task-advisor' ); ?></label><br>
			<input id="eta-ai-source" type="number" min="1" name="source" value="<?php echo esc_attr( $source ); ?>"></p>
			<p><?php esc_html_e( 'For a saved post, the preview uses its title and plain text. Leave the two fields below empty.', 'editorial-task-advisor' ); ?></p>
			<p><label for="eta-ai-title"><?php esc_html_e( 'Article title or topic (for a new article or pasted text)', 'editorial-task-advisor' ); ?></label><br>
			<input id="eta-ai-title" class="regular-text" name="title" maxlength="180"></p>
			<p><label for="eta-ai-context"><?php esc_html_e( 'Optional context, or paste the text you want to rewrite', 'editorial-task-advisor' ); ?></label><br>
			<textarea id="eta-ai-context" class="large-text" rows="6" maxlength="12000" name="context"></textarea></p>
			<?php submit_button( __( 'Review selected content', 'editorial-task-advisor' ) ); ?>
		</form>
		<?php
	}

	public static function handle(): void {
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		if ( 'POST' !== $method || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_posts' ) ||
			! wp_verify_nonce( self::field( 'eta_ai_nonce', 40 ) ?? '', self::ACTION ) ) {
			self::deny( __( 'Open the draft workspace and try again.', 'editorial-task-advisor' ), 403 );
		}
		$input = self::input();
		if ( null === $input ) {
			self::deny( __( 'Check the article details or select a saved post you can edit. Use either a post ID or pasted text for a rewrite.', 'editorial-task-advisor' ), 400 );
		}
		list( $provider, $mode, $title, $context, $source, $revision ) = $input;
		$transfer = FreeProviderBoundary::describe( $provider, $mode, $title, $context, $source );
		if ( null === $transfer ) {
			self::deny( __( 'This selection could not be prepared.', 'editorial-task-advisor' ), 400 );
		}
		$review = is_ssl() ? FreeAiConsent::stage( $transfer['selection_sha256'], $revision ) : null;
		if ( ! $transfer['key_ready'] ) {
			$review = null;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		wp_enqueue_style( 'eta-free-ai-preview', MARR_URL . 'assets/eta-free-ai-preview.css', array(), MARR_VERSION );
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php esc_html_e( 'Review AI request', 'editorial-task-advisor' ); ?></title>
		<?php wp_print_styles( 'eta-free-ai-preview' ); ?></head>
		<body><main>
			<h1><?php esc_html_e( 'Review AI request', 'editorial-task-advisor' ); ?></h1>
			<p><?php esc_html_e( 'Nothing has been sent. This local preview shows your selection and its intended recipient.', 'editorial-task-advisor' ); ?></p>
			<h2><?php esc_html_e( 'Selected provider and destination', 'editorial-task-advisor' ); ?></h2>
			<p><?php echo esc_html( self::LABELS[ $provider ] . ' — ' . $transfer['recipient'] ); ?></p>
			<p><?php esc_html_e( 'The preview stays on your site. Saving a key does not share these details with the provider.', 'editorial-task-advisor' ); ?></p>
			<ul>
				<li><a href="<?php echo esc_url( self::POLICIES[ $provider ][0] ); ?>"><?php esc_html_e( 'Provider terms', 'editorial-task-advisor' ); ?></a></li>
				<li><a href="<?php echo esc_url( self::POLICIES[ $provider ][1] ); ?>"><?php esc_html_e( 'Provider privacy policy', 'editorial-task-advisor' ); ?></a></li>
				<li><a href="<?php echo esc_url( self::POLICIES[ $provider ][2] ); ?>"><?php esc_html_e( 'Provider API pricing', 'editorial-task-advisor' ); ?></a></li>
			</ul>
			<p><?php echo esc_html( FreeAiKeySettings::status_text( $provider ) ); ?></p>
			<p><?php esc_html_e( 'Previewing these details incurs no provider charge.', 'editorial-task-advisor' ); ?></p>
			<h2><?php esc_html_e( 'Article details selected for sharing', 'editorial-task-advisor' ); ?></h2>
			<p><?php echo esc_html( 'rewrite' === $mode ? __( 'Rewrite', 'editorial-task-advisor' ) : __( 'New article', 'editorial-task-advisor' ) ); ?></p>
			<p><?php echo esc_html( $title ); ?></p>
			<pre><?php echo esc_html( $context ); ?></pre>
			<h2><?php esc_html_e( 'Exact provider request', 'editorial-task-advisor' ); ?></h2>
			<p><?php esc_html_e( 'Your server sends the following request to the selected destination. The authentication header contains your saved key. Standard connection details, including your server IP, are visible to the provider.', 'editorial-task-advisor' ); ?></p>
			<p><?php echo esc_html( $transfer['model'] ); ?></p>
			<pre><?php echo esc_html( wp_json_encode( array_merge( $transfer['headers'], array( 'User-Agent' => $transfer['user_agent'] ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
			<pre><?php echo esc_html( $transfer['body'] ); ?></pre>
			<?php if ( null !== $review ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::DECIDE ); ?>">
					<input type="hidden" name="review" value="<?php echo esc_attr( $review ); ?>">
					<input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>">
					<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
					<input type="hidden" name="source" value="<?php echo esc_attr( $source ? (string) $source : '' ); ?>">
					<?php if ( ! $source ) : ?>
						<input type="hidden" name="title" value="<?php echo esc_attr( $title ); ?>">
						<textarea hidden name="context"><?php echo esc_textarea( $context ); ?></textarea>
					<?php endif; ?>
					<?php wp_nonce_field( self::DECIDE . '_' . $review, 'eta_ai_nonce', false ); ?>
					<p><?php esc_html_e( 'Free does not enforce an ETA spending cap. Check your provider pricing and usage before sending.', 'editorial-task-advisor' ); ?></p>
					<p><label><input type="checkbox" name="agree" value="1" required>
					<?php
					/* translators: %s: selected AI provider. */
					echo esc_html( sprintf( __( 'I agree to send the request shown above to %s using my key and accept any charges from that provider.', 'editorial-task-advisor' ), self::LABELS[ $provider ] ) );
					?></label></p>
					<button type="submit" name="decision" value="send"><?php esc_html_e( 'Send once and create a separate draft', 'editorial-task-advisor' ); ?></button>
					<button type="submit" name="decision" value="cancel" formnovalidate><?php esc_html_e( 'Cancel this request', 'editorial-task-advisor' ); ?></button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'To send, use HTTPS and save your own key for this provider, then review the request again.', 'editorial-task-advisor' ); ?></p>
			<?php endif; ?>
			<p><a href="<?php echo esc_url( add_query_arg( 'page', FreeDrafts::PAGE, admin_url( 'edit.php' ) ) ); ?>">
				<?php esc_html_e( 'Return to draft workspace', 'editorial-task-advisor' ); ?></a></p>
		</main></body></html>
		<?php
		exit;
	}

	/** Source-bound rewrites always re-read the post, never trust a browser copy. */
	private static function input(): ?array {
		$provider = self::field( 'provider', 12 );
		$mode = self::field( 'mode', 12 );
		$title = self::field( 'title', 180 );
		$context = self::field( 'context', 12000, true );
		$id = self::field( 'source', 18 );
		if ( ! isset( self::LABELS[ $provider ] ) || ! in_array( $mode, array( 'new','rewrite' ), true ) || null === $title || null === $context || null === $id ) {
			return null;
		}
		$revision = '';
		if ( '' !== $id ) {
			if ( 'rewrite' !== $mode || ! ctype_digit( $id ) || (string) (int) $id !== $id || (int) $id < 1 || '' !== $title || '' !== $context || ! current_user_can( 'edit_post', (int) $id ) ) {
				return null;
			}
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_type, post_status, post_title, post_content, post_author, post_modified_gmt FROM %i WHERE ID = %d", $wpdb->posts, (int) $id ), ARRAY_A );
			if ( ! is_array( $row ) || 'post' !== $row['post_type'] || in_array( $row['post_status'], array( 'trash', 'auto-draft' ), true ) ) {
				return null;
			}
			$revision = hash( 'sha256', wp_json_encode( $row ) );
			$title = sanitize_text_field( $row['post_title'] );
			$context = trim( wp_strip_all_tags( $row['post_content'] ) );
		}
		return '' !== trim( $title ) && ( 'rewrite' !== $mode || '' !== trim( $context ) ) ?
			array( $provider, $mode, $title, $context, (int) $id, $revision ) : null;
	}

	public static function decide(): void {
		$review = self::field( 'review', 64 );
		$decision = self::field( 'decision', 8 );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_ssl() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_posts' ) ||
			! is_string( $review ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $review ) ||
			! wp_verify_nonce( self::field( 'eta_ai_nonce', 40 ) ?? '', self::DECIDE . '_' . $review ) ) {
			self::deny( __( 'Open a new review from the draft workspace.', 'editorial-task-advisor' ), 403 );
		}
		nocache_headers();
		if ( 'cancel' === $decision ) {
			FreeAiConsent::consume( $review, '', '' );
			wp_safe_redirect( add_query_arg( 'page', FreeDrafts::PAGE, admin_url( 'edit.php' ) ), 303 );
			exit;
		}
		$input = self::input();
		if ( 'send' !== $decision || '1' !== self::field( 'agree', 1 ) || null === $input ) {
			self::deny( __( 'Review the current article and explicitly approve the provider request.', 'editorial-task-advisor' ), 403 );
		}
		list( $provider, $mode, $title, $context, $source, $revision ) = $input;
		$transfer = FreeProviderBoundary::describe( $provider, $mode, $title, $context, $source );
		if ( null === $transfer || ! $transfer['key_ready'] || ! FreeAiConsent::consume( $review, $transfer['selection_sha256'], $revision ) ) {
			self::deny( __( 'This review expired, changed or has already been used. Check your drafts and provider usage before starting another request.', 'editorial-task-advisor' ), 409 );
		}
		try {
			$text = FreeProviderBoundary::send( $provider, $mode, $title, $context, $source, $transfer['selection_sha256'] );
			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				self::deny( __( 'No usable response was confirmed. Check your drafts and provider usage. This request will not be sent again.', 'editorial-task-advisor' ), 502 );
			}
			$content = '<p>' . nl2br( strtr( esc_html( $text ), array( '[' => '&#91;', ']' => '&#93;' ) ), false ) . '</p>';
			// A database error can otherwise log the SQL containing the article.
			global $wpdb;
			$previous = $wpdb->suppress_errors( true );
			try {
				$id = wp_insert_post( wp_slash( array(
					'post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
					'post_title' => $title, 'post_content' => $content,
				) ), true );
			} finally {
				$wpdb->suppress_errors( $previous );
			}
		} catch ( \Throwable $e ) {
			self::deny( __( 'The result could not be confirmed. Check your drafts and provider usage before taking further action.', 'editorial-task-advisor' ), 502 );
		}
		$post = is_int( $id ) && $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'draft' !== $post->post_status || 'post' !== $post->post_type || (int) $post->post_author !== get_current_user_id() ) {
			self::deny( __( 'WordPress could not confirm the new draft. Check your drafts and provider usage.', 'editorial-task-advisor' ), 500 );
		}
		wp_safe_redirect( admin_url( 'post.php?post=' . $id . '&action=edit' ), 303 );
		exit;
	}

	private static function field( string $name, int $limit, bool $multiline = false ): ?string {
		$value = $_POST[ $name ] ?? '';
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = wp_unslash( $value );
		if ( strlen( $value ) > 4 * $limit || 1 !== preg_match( '/\\A.{0,' . $limit . '}\\z/usD', $value ) ) {
			return null;
		}
		return $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
	}

	private static function deny( string $message, int $status ): void {
		wp_die( esc_html( $message ), '', array( 'response'=>(int) $status ) );
		exit;
	}
}
