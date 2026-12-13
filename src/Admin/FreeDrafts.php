<?php
namespace MARR\Rebuild\Admin;

defined( 'ABSPATH' ) || exit;

/** Single-item, local-only draft workspace for the directory edition. */
final class FreeDrafts {
	public const PAGE = 'eta-free-draft';
	public const ACTION = 'eta_free_save_outline';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 25 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'submit' ) );
		add_filter( 'post_row_actions', array( self::class, 'post_actions' ), 10, 2 );
		FreeAiPreview::register();
		FreeAiKeySettings::register();
	}

	public static function menu(): void {
		add_submenu_page( 'edit.php', __( 'Draft workspace', 'editorial-task-advisor' ),
			__( 'Draft workspace', 'editorial-task-advisor' ), 'edit_posts', self::PAGE, array( self::class, 'page' ) );
	}

	public static function post_actions( array $actions, \WP_Post $post ): array {
		if ( self::allowed() && 'post' === $post->post_type && 'trash' !== $post->post_status
			&& current_user_can( 'edit_post', $post->ID ) ) {
			$url = add_query_arg( array( 'page' => self::PAGE, 'source' => $post->ID ), admin_url( 'edit.php' ) );
			$actions['eta_rewrite_plan'] = '<a href="' . esc_url( $url ) . '#eta-free-rewrite">' . esc_html__( 'Plan rewrite', 'editorial-task-advisor' ) . '</a>';
		}
		return $actions;
	}

	public static function page(): void {
		if ( ! self::allowed() ) {
			self::fail( 'denied', 403 );
		}
		$source = self::field( $_GET, 'source', 18 );
		$source = null !== $source && ctype_digit( $source ) && current_user_can( 'edit_post', (int) $source ) ? $source : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Draft workspace', 'editorial-task-advisor' ); ?></h1>
			<p><?php esc_html_e( 'Create a local outline or rewrite plan without a key. Administrators can also review and send one article using their own provider key.', 'editorial-task-advisor' ); ?></p>
			<h2><?php esc_html_e( 'Outline a new article', 'editorial-task-advisor' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::fields( 'outline' ); ?>
				<p><label for="eta-free-topic"><?php esc_html_e( 'Article topic', 'editorial-task-advisor' ); ?></label><br>
				<input id="eta-free-topic" class="regular-text" name="topic" type="text" maxlength="180" required></p>
				<p><label for="eta-free-reader"><?php esc_html_e( 'Reader or question (optional)', 'editorial-task-advisor' ); ?></label><br>
				<input id="eta-free-reader" class="regular-text" name="reader" type="text" maxlength="180"></p>
				<?php submit_button( __( 'Create outline draft', 'editorial-task-advisor' ) ); ?>
			</form>
			<h2 id="eta-free-rewrite"><?php esc_html_e( 'Plan a rewrite', 'editorial-task-advisor' ); ?></h2>
			<p><?php esc_html_e( 'Open Plan rewrite from the Posts list, or enter a post ID below. This saves a new improvement-plan draft; it never edits the original post.', 'editorial-task-advisor' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::fields( 'rewrite_plan' ); ?>
				<p><label for="eta-free-post"><?php esc_html_e( 'Original post ID', 'editorial-task-advisor' ); ?></label><br>
				<input id="eta-free-post" name="source" type="number" min="1" value="<?php echo esc_attr( $source ); ?>" required></p>
				<?php submit_button( __( 'Create rewrite-plan draft', 'editorial-task-advisor' ) ); ?>
			</form>
			<?php if ( current_user_can( 'manage_options' ) ) { FreeAiPreview::form( $source ); } ?>
		</div>
		<?php
	}

	private static function fields( string $mode ): void {
		wp_nonce_field( self::ACTION . '_' . $mode, 'eta_free_nonce' );
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
		<?php
	}

	private static function allowed(): bool {
		return current_user_can( 'edit_posts' );
	}

	private static function field( array $fields, string $name, int $limit ): ?string {
		$value = $fields[ $name ] ?? '';
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = wp_unslash( $value );
		if ( strlen( $value ) > $limit * 4 || preg_match( '/\\A.{0,' . $limit . '}\\z/usD', $value ) !== 1 ) {
			return null;
		}
		return sanitize_text_field( $value );
	}

	public static function submit(): void {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( 'POST' !== $request_method || ! self::allowed() ) {
			self::fail( 'denied', 403 );
		}
		$mode = self::field( $_POST, 'mode', 24 );
		$nonce = self::field( $_POST, 'eta_free_nonce', 40 );
		if ( ! in_array( $mode, array( 'outline', 'rewrite_plan' ), true ) || null === $nonce ||
			! wp_verify_nonce( $nonce, self::ACTION . '_' . $mode ) ) {
			self::fail( 'denied', 403 );
		}
		$draft = self::build( $mode, $_POST );
		if ( null === $draft ) {
			self::fail( 'invalid', 400 );
		}
		$id = wp_insert_post( wp_slash( array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_author'  => get_current_user_id(),
			'post_title'   => $draft['title'],
			'post_content' => $draft['content'],
		) ), true );
		$saved = is_int( $id ) && $id > 0 ? get_post( $id ) : null;
		if ( ! $saved || 'post' !== $saved->post_type || 'draft' !== $saved->post_status ||
			get_current_user_id() !== (int) $saved->post_author || ! current_user_can( 'edit_post', $id ) ) {
			self::fail( 'save', 500 );
		}
		wp_safe_redirect( admin_url( 'post.php?post=' . $id . '&action=edit' ), 303 );
		exit;
	}

	private static function build( string $mode, array $fields ): ?array {
		if ( 'outline' === $mode ) {
			$topic = self::field( $fields, 'topic', 180 );
			$reader = self::field( $fields, 'reader', 180 );
			if ( null === $topic || '' === $topic || null === $reader ) {
				return null;
			}
			return array(
				'title' => $topic,
				'content' => self::section( __( 'Reader and main question', 'editorial-task-advisor' ),
					'' !== $reader ? $reader : __( 'Who is this for, and what should they be able to do after reading?', 'editorial-task-advisor' ) )
					. self::section( __( 'Main answer', 'editorial-task-advisor' ), __( 'State the answer first. Outline the steps or ideas that support it.', 'editorial-task-advisor' ) )
					. self::section( __( 'Examples and facts to verify', 'editorial-task-advisor' ), __( 'Add an example and verify any claims against primary sources.', 'editorial-task-advisor' ) )
					. self::section( __( 'Next step for the reader', 'editorial-task-advisor' ), __( 'End with one practical action.', 'editorial-task-advisor' ) ),
			);
		}
		$input = self::field( $fields, 'source', 18 );
		if ( null === $input || ! ctype_digit( $input ) || (int) $input < 1 ) {
			return null;
		}
		$id = (int) $input;
		// Check object-level permissions before reading the source through this route.
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$source = get_post( $id );
		if ( ! $source || 'post' !== $source->post_type || 'trash' === $source->post_status || 'auto-draft' === $source->post_status ) {
			return null;
		}
		$title = sanitize_text_field( $source->post_title );
		if ( '' === $title ) {
			$title = __( 'Untitled post', 'editorial-task-advisor' );
		}
		return array(
			/* translators: %s: title of the original post. */
			'title' => sprintf( __( 'Rewrite plan: %s', 'editorial-task-advisor' ), $title ),
			'content' => self::section( __( 'Original post', 'editorial-task-advisor' ), $title )
				. self::section( __( 'Update the opening', 'editorial-task-advisor' ), __( 'Make the answer clear in the opening and remove unrelated setup.', 'editorial-task-advisor' ) )
				. self::section( __( 'Check what is out of date', 'editorial-task-advisor' ), __( 'Verify dates, facts and links. Add evidence or examples where the reader needs them.', 'editorial-task-advisor' ) )
				. self::section( __( 'Review before replacing anything', 'editorial-task-advisor' ), __( 'Compare this plan with the original and decide which changes to apply.', 'editorial-task-advisor' ) ),
		);
	}

	private static function section( string $heading, string $body ): string {
		$text = strtr( esc_html( $body ), array( '['=>'&#91;', ']'=>'&#93;' ) );
		return '<h2>' . esc_html( $heading ) . "</h2>\n<p>" . $text . "</p>\n";
	}

	private static function fail( string $reason, int $status ): void {
		$messages = array(
			'denied' => __( 'This request could not be authorized. Open the draft workspace and try again.', 'editorial-task-advisor' ),
			'invalid' => __( 'Check the topic or enter the ID of a post you can edit.', 'editorial-task-advisor' ),
			'save' => __( 'The draft could not be confirmed. Check your WordPress drafts before retrying.', 'editorial-task-advisor' ),
		);
		wp_die( esc_html( $messages[ $reason ] ), '', array( 'response' => (int) $status ) );
		exit;
	}
}
