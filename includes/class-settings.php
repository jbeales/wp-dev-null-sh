<?php
/**
 * The Settings → dev-null.sh page.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the site to a dev-null.sh account, picks the post types to
 * syndicate, and turns the import of replies and stars on or off.
 */
class Settings {

	const PAGE = 'wp-dev-null-sh';

	const OPTION_GROUP = 'wp_dev_null_sh';

	const POST_TYPES_OPTION = 'wp_dev_null_sh_post_types';

	const ACCOUNT_OPTION = 'wp_dev_null_sh_account';

	const PENDING_TRANSIENT = 'wp_dev_null_sh_pending_auth';

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_post_wp_dev_null_sh_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_wp_dev_null_sh_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WP_DEV_NULL_SH_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The post types chosen for syndication.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		return self::sanitize_post_types( get_option( self::POST_TYPES_OPTION, array( 'post' ) ) );
	}

	/**
	 * The dev-null.sh account the site is connected to, or an empty array.
	 *
	 * @return array
	 */
	public static function account() {
		$account = get_option( self::ACCOUNT_OPTION );

		return is_array( $account ) ? $account : array();
	}

	/**
	 * The post types that can be chosen: every public one except attachments.
	 *
	 * @return \WP_Post_Type[] Keyed by post type name.
	 */
	public static function available_post_types() {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );

		unset( $post_types['attachment'] );

		return $post_types;
	}

	/**
	 * Registers the post types setting.
	 */
	public static function register_setting() {
		register_setting(
			self::OPTION_GROUP,
			self::POST_TYPES_OPTION,
			array(
				'type'              => 'array',
				'default'           => array( 'post' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_post_types' ),
			)
		);

		register_setting(
			self::OPTION_GROUP,
			Reactions::ENABLED_OPTION,
			array(
				'type'              => 'integer',
				'default'           => 1,
				'sanitize_callback' => static function ( $value ) {
					return $value ? 1 : 0;
				},
			)
		);
	}

	/**
	 * Keeps only names of post types that exist and can be chosen.
	 *
	 * @param mixed $value Submitted value.
	 * @return string[]
	 */
	public static function sanitize_post_types( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$value = array_map( 'sanitize_key', array_filter( $value, 'is_string' ) );

		return array_values( array_intersect( $value, array_keys( self::available_post_types() ) ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function add_page() {
		add_options_page(
			__( 'dev-null.sh', 'wp-dev-null-sh' ),
			__( 'dev-null.sh', 'wp-dev-null-sh' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Adds a Settings link to the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'wp-dev-null-sh' ) . '</a>' );

		return $links;
	}

	/**
	 * The settings page's address.
	 *
	 * @return string
	 */
	private static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * The PKCE verifier and state for an approval in progress, made on first
	 * use and kept for an hour so the link on the page stays the same across
	 * reloads.
	 *
	 * @return array{verifier: string, state: string}
	 */
	private static function pending_authorization() {
		$pending = get_transient( self::PENDING_TRANSIENT );

		if ( ! is_array( $pending ) || empty( $pending['verifier'] ) || empty( $pending['state'] ) ) {
			$pending = array(
				'verifier' => self::base64url( random_bytes( 48 ) ),
				'state'    => self::base64url( random_bytes( 16 ) ),
			);

			set_transient( self::PENDING_TRANSIENT, $pending, HOUR_IN_SECONDS );
		}

		return $pending;
	}

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Finishes connecting: redeems the code from the address the site owner
	 * pasted, which approves this site's key for their account.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wp-dev-null-sh' ), 403 );
		}

		check_admin_referer( 'wp_dev_null_sh_connect' );

		$pasted  = isset( $_POST['redirect_url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['redirect_url'] ) ) ) : '';
		$pending = get_transient( self::PENDING_TRANSIENT );

		if ( ! is_array( $pending ) || empty( $pending['verifier'] ) ) {
			self::redirect_with_notice( 'error', __( 'That approval link has expired. Use the new link below and try again.', 'wp-dev-null-sh' ) );
		}

		// Either the whole address was pasted, or just the code from it.
		$query = array();
		if ( false !== strpos( $pasted, 'code=' ) || false !== strpos( $pasted, 'error=' ) ) {
			wp_parse_str( (string) wp_parse_url( $pasted, PHP_URL_QUERY ), $query );
		}

		$code = isset( $query['code'] ) && is_string( $query['code'] ) ? $query['code'] : $pasted;

		if ( isset( $query['error'] ) ) {
			self::redirect_with_notice( 'error', __( 'The approval was cancelled on dev-null.sh.', 'wp-dev-null-sh' ) );
		}

		if ( isset( $query['state'] ) && ! hash_equals( $pending['state'], (string) $query['state'] ) ) {
			self::redirect_with_notice( 'error', __( 'That address belongs to an older approval link. Use the link below and try again.', 'wp-dev-null-sh' ) );
		}

		if ( ! preg_match( '/^[0-9a-f]{64}$/', $code ) ) {
			self::redirect_with_notice( 'error', __( 'That doesn’t look like the address dev-null.sh sent you to. Copy the whole address from the browser’s address bar, starting with http://127.0.0.1.', 'wp-dev-null-sh' ) );
		}

		$result = API::create_device( $code, $pending['verifier'] );

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice(
				'error',
				/* translators: %s: error message from dev-null.sh. */
				sprintf( __( 'dev-null.sh did not accept the approval: %s', 'wp-dev-null-sh' ), $result->get_error_message() )
			);
		}

		$user = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();

		update_option(
			self::ACCOUNT_OPTION,
			array(
				'handle'       => isset( $user['handle'] ) ? sanitize_text_field( $user['handle'] ) : '',
				'name'         => isset( $user['name'] ) ? sanitize_text_field( $user['name'] ) : '',
				'html_url'     => isset( $user['html_url'] ) ? esc_url_raw( $user['html_url'] ) : '',
				'connected_at' => time(),
			),
			false
		);
		delete_transient( self::PENDING_TRANSIENT );

		self::redirect_with_notice( 'success', __( 'Connected to dev-null.sh.', 'wp-dev-null-sh' ) );
	}

	/**
	 * Disconnects: revokes the key on dev-null.sh and forgets it here.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wp-dev-null-sh' ), 403 );
		}

		check_admin_referer( 'wp_dev_null_sh_disconnect' );

		API::revoke_device();
		Keypair::delete();
		Reactions::reset();
		delete_option( self::ACCOUNT_OPTION );
		delete_transient( self::PENDING_TRANSIENT );

		self::redirect_with_notice( 'success', __( 'Disconnected from dev-null.sh.', 'wp-dev-null-sh' ) );
	}

	/**
	 * Goes back to the settings page, where the notice is shown once.
	 *
	 * @param string $type    "success" or "error".
	 * @param string $message Notice text.
	 * @return never
	 */
	private static function redirect_with_notice( $type, $message ) {
		set_transient(
			'wp_dev_null_sh_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice_key = 'wp_dev_null_sh_notice_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		$account    = self::account();
		$connected  = $account && null !== Keypair::secret_key();
		$selected   = self::post_types();
		$last_error = get_option( Syndicator::LAST_ERROR_OPTION );
		$last_sync  = get_option( Reactions::STATUS_OPTION );

		if ( is_array( $notice ) ) {
			delete_transient( $notice_key );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'dev-null.sh', 'wp-dev-null-sh' ); ?></h1>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo 'success' === $notice['type'] ? 'success' : 'error'; ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Account', 'wp-dev-null-sh' ); ?></h2>

			<?php if ( $connected ) : ?>
				<p>
					<?php
					$handle = '' !== $account['handle'] ? '@' . $account['handle'] : __( 'your account', 'wp-dev-null-sh' );
					$label  = '' !== $account['html_url']
						? '<a href="' . esc_url( $account['html_url'] ) . '">' . esc_html( $handle ) . '</a>'
						: esc_html( $handle );

					/* translators: %s: dev-null.sh handle, linked to the profile. */
					echo wp_kses_post( sprintf( __( 'Connected as %s.', 'wp-dev-null-sh' ), $label ) );
					?>
				</p>

				<?php if ( is_array( $last_error ) && ! empty( $last_error['message'] ) ) : ?>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: post title, 2: date and time, 3: error message. */
								__( 'Most recent failure: “%1$s” on %2$s — %3$s', 'wp-dev-null-sh' ),
								get_post( (int) $last_error['post_id'] ) ? get_the_title( (int) $last_error['post_id'] ) : __( '(deleted post)', 'wp-dev-null-sh' ),
								wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last_error['time'] ),
								$last_error['message']
							)
						);
						?>
					</p>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wp_dev_null_sh_disconnect">
					<?php wp_nonce_field( 'wp_dev_null_sh_disconnect' ); ?>
					<?php submit_button( __( 'Disconnect', 'wp-dev-null-sh' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php else : ?>
				<?php
				$pending       = self::pending_authorization();
				$authorize_url = API::authorize_url(
					Keypair::ensure(),
					self::base64url( hash( 'sha256', $pending['verifier'], true ) ),
					$pending['state']
				);
				?>
				<p><?php esc_html_e( 'dev-null.sh signs posts with a key instead of a password. Approve this site’s key once to connect it:', 'wp-dev-null-sh' ); ?></p>
				<ol>
					<li>
						<a href="<?php echo esc_url( $authorize_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary">
							<?php esc_html_e( 'Approve on dev-null.sh', 'wp-dev-null-sh' ); ?>
						</a>
					</li>
					<li>
						<?php esc_html_e( 'After you approve, your browser is sent to an address starting with http://127.0.0.1 and shows an error page. That is expected. Copy that whole address from the address bar.', 'wp-dev-null-sh' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'Paste it here within five minutes:', 'wp-dev-null-sh' ); ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 0.5em;">
							<input type="hidden" name="action" value="wp_dev_null_sh_connect">
							<?php wp_nonce_field( 'wp_dev_null_sh_connect' ); ?>
							<label class="screen-reader-text" for="wp-dev-null-sh-redirect-url"><?php esc_html_e( 'Address dev-null.sh sent you to', 'wp-dev-null-sh' ); ?></label>
							<input type="text" id="wp-dev-null-sh-redirect-url" name="redirect_url" class="large-text code" placeholder="http://127.0.0.1:47591/wp-dev-null-sh?code=…" autocomplete="off" required>
							<?php submit_button( __( 'Connect', 'wp-dev-null-sh' ), 'secondary', 'submit', true ); ?>
						</form>
					</li>
				</ol>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Syndication', 'wp-dev-null-sh' ); ?></h2>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'wp-dev-null-sh' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Post types', 'wp-dev-null-sh' ); ?></legend>
								<?php // An empty value is always sent, so unticking every box saves "none" instead of nothing. ?>
								<input type="hidden" name="<?php echo esc_attr( self::POST_TYPES_OPTION ); ?>[]" value="">
								<?php foreach ( self::available_post_types() as $post_type ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::POST_TYPES_OPTION ); ?>[]" value="<?php echo esc_attr( $post_type->name ); ?>" <?php checked( in_array( $post_type->name, $selected, true ) ); ?>>
										<?php echo esc_html( $post_type->labels->name ); ?>
										<code><?php echo esc_html( $post_type->name ); ?></code>
									</label>
									<br>
								<?php endforeach; ?>
								<p class="description">
									<?php esc_html_e( 'New posts of these types are sent to dev-null.sh when they are first published. Later edits are not sent, because dev-null.sh posts can’t be edited. Moving a post to the Trash deletes it from dev-null.sh.', 'wp-dev-null-sh' ); ?>
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Replies and stars', 'wp-dev-null-sh' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Reactions::ENABLED_OPTION ); ?>" value="1" <?php checked( Reactions::enabled() ); ?>>
								<?php esc_html_e( 'Show replies, quotes and stars from dev-null.sh on the posts they are about', 'wp-dev-null-sh' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Checked once an hour. Replies and quotes become comments and follow your Discussion settings, so they may wait for your approval. Stars are shown under the post.', 'wp-dev-null-sh' ); ?>
							</p>
							<?php if ( $connected && Reactions::enabled() && is_array( $last_sync ) && ! empty( $last_sync['time'] ) ) : ?>
								<p class="description">
									<?php
									$checked_at = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last_sync['time'] );

									echo esc_html(
										empty( $last_sync['error'] )
											/* translators: %s: date and time. */
											? sprintf( __( 'Last checked on %s.', 'wp-dev-null-sh' ), $checked_at )
											/* translators: 1: date and time, 2: error message. */
											: sprintf( __( 'The last check, on %1$s, failed: %2$s', 'wp-dev-null-sh' ), $checked_at, $last_sync['error'] )
									);
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
