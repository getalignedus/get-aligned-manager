<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings → Get Aligned Manager: switches, keys and the action log. Administrators only.
 */
class GAM_Admin {

	const SLUG = 'get-aligned-manager';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_gam_create_key', array( __CLASS__, 'handle_create_key' ) );
		add_action( 'admin_post_gam_revoke_key', array( __CLASS__, 'handle_revoke_key' ) );
		add_action( 'admin_post_gam_delete_key', array( __CLASS__, 'handle_delete_key' ) );
		add_action( 'admin_post_gam_undo', array( __CLASS__, 'handle_undo' ) );
		add_action( 'admin_post_gam_check_updates', array( __CLASS__, 'handle_check_updates' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GAM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'get-aligned-manager' ) . '</a>' );
		return $links;
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'options-general.php' ) );
	}

	public static function menu() {
		add_options_page(
			__( 'Get Aligned Manager', 'get-aligned-manager' ),
			__( 'Get Aligned Manager', 'get-aligned-manager' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting( 'gam_settings_group', GAM_Settings::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( 'GAM_Settings', 'sanitize' ),
		) );
	}

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'get-aligned-manager' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	public static function handle_create_key() {
		self::guard( 'gam_create_key' );
		$label  = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$level  = isset( $_POST['level'] ) && in_array( $_POST['level'], array( GAM_Keys::LEVEL_FULL, GAM_Keys::LEVEL_ADMIN ), true ) ? $_POST['level'] : GAM_Keys::LEVEL_BLOG;
		if ( GAM_Keys::LEVEL_BLOG !== $level && empty( $_POST[ 'confirm_' . $level ] ) ) {
			$result = new WP_Error( 'gam_not_confirmed', __( 'No key was created. To create a full or administrator access key, tick the box that says you understand what it can do.', 'get-aligned-manager' ) );
		} else {
			$result = GAM_Keys::create( $label, $level );
		}
		if ( is_wp_error( $result ) ) {
			set_transient( 'gam_notice_' . get_current_user_id(), array( 'error', $result->get_error_message() ), 120 );
		} else {
			// Shown once on the next page load, to this admin only, then deleted.
			set_transient( 'gam_newkey_' . get_current_user_id(), $result['key'], 120 );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_revoke_key() {
		self::guard( 'gam_revoke_key' );
		$id = isset( $_POST['key_id'] ) ? sanitize_key( wp_unslash( $_POST['key_id'] ) ) : '';
		GAM_Keys::revoke( $id );
		set_transient( 'gam_notice_' . get_current_user_id(), array( 'success', __( 'Key revoked. It stops working immediately.', 'get-aligned-manager' ) ), 120 );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_delete_key() {
		self::guard( 'gam_delete_key' );
		$id = isset( $_POST['key_id'] ) ? sanitize_key( wp_unslash( $_POST['key_id'] ) ) : '';
		GAM_Keys::delete( $id );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_undo() {
		$id = isset( $_POST['change_id'] ) ? absint( $_POST['change_id'] ) : 0;
		self::guard( 'gam_undo_' . $id );
		if ( ! GAM_Keys::can_manage_full() ) {
			wp_die( esc_html__( 'Not allowed.', 'get-aligned-manager' ), 403 );
		}
		$result = GAM_Changes::undo( $id, ! empty( $_POST['force'] ) );
		if ( is_wp_error( $result ) ) {
			$msg = array( 'error', $result->get_error_message() );
			if ( 'gam_changed_since' === $result->get_error_code() ) {
				$msg = array( 'error', __( 'This has been changed again since, so undoing would also lose the later change. To do that anyway, tick "even if changed since" next to Undo.', 'get-aligned-manager' ) );
			}
		} else {
			/* translators: %d: number of the change */
			$msg = array( 'success', sprintf( __( 'Change %d was undone.', 'get-aligned-manager' ), $id ) );
			if ( ! empty( $result['health'] ) && 'unverified' === $result['health']['status'] ) {
				$msg = array( 'warning', $msg[1] . ' ' . implode( ' ', $result['health']['problems'] ) );
			}
		}
		set_transient( 'gam_notice_' . get_current_user_id(), $msg, 120 );
		wp_safe_redirect( self::url() . '#gam-changes' );
		exit;
	}

	public static function handle_check_updates() {
		self::guard( 'gam_check_updates' );
		$latest = GAM_Updater::check_now();
		if ( $latest && version_compare( $latest['version'], GAM_VERSION, '>' ) ) {
			$msg = array( 'warning', sprintf( /* translators: %s: version */ __( 'Version %s is available. It installs automatically within about 12 hours, or update now under Plugins.', 'get-aligned-manager' ), $latest['version'] ) );
		} elseif ( $latest ) {
			$msg = array( 'success', __( 'You have the latest version.', 'get-aligned-manager' ) );
		} else {
			$status = get_option( 'gam_update_status' );
			$msg    = array( 'error', __( 'Could not check for updates: ', 'get-aligned-manager' ) . ( is_array( $status ) ? $status['error'] : '' ) );
		}
		set_transient( 'gam_notice_' . get_current_user_id(), $msg, 120 );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function fmt_time( $gmt ) {
		if ( ! $gmt ) {
			return '—';
		}
		return esc_html( get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = GAM_Settings::all();
		$uid     = get_current_user_id();
		$new_key = get_transient( 'gam_newkey_' . $uid );
		$notice  = get_transient( 'gam_notice_' . $uid );
		delete_transient( 'gam_newkey_' . $uid );
		delete_transient( 'gam_notice_' . $uid );
		$keys    = GAM_Keys::all();
		$full    = GAM_Keys::can_manage_full();
		$changes = GAM_Changes::recent( 30 );
		$log     = GAM_Log::recent( 50 );
		$today   = GAM_Log::posts_created_today();
		$base    = rest_url( GAM_NS );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Get Aligned Manager', 'get-aligned-manager' ); ?></h1>
			<p><?php esc_html_e( 'Lets your agency\'s automated tools work on this site with an API key. A blog key can only publish posts and upload images. A full access key can also change pages, menus, plugins, themes and some settings, but only while "Full site access" is on below. An administrator access key can also manage users, delete things for good and change every setting, but only while "Full administrator access" is on too. No key can sign in to wp-admin, read passwords, or change keys and the switches on this page.', 'get-aligned-manager' ); ?></p>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?>"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $new_key ) : ?>
				<div class="notice notice-warning" style="padding:12px 16px">
					<p><strong><?php esc_html_e( 'New key. Copy it now: it will not be shown again.', 'get-aligned-manager' ); ?></strong></p>
					<p><input type="text" readonly value="<?php echo esc_attr( $new_key ); ?>" style="width:100%;max-width:640px;font-family:monospace" onclick="this.select()"></p>
					<p><?php esc_html_e( 'Store it in your automation tool\'s secret settings. Do not email it or paste it into a chat.', 'get-aligned-manager' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! $s['enabled'] ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Automation is switched OFF. Every API call is refused.', 'get-aligned-manager' ); ?></p></div>
			<?php elseif ( $s['allow_full'] && $s['allow_admin'] ) : ?>
				<div class="notice notice-warning"><p><strong><?php esc_html_e( 'Full administrator access is ON.', 'get-aligned-manager' ); ?></strong> <?php esc_html_e( 'Administrator access keys can do almost everything you can, including managing users and deleting things for good. Switch it off when the work is done.', 'get-aligned-manager' ); ?></p></div>
			<?php elseif ( $s['allow_full'] ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Full site access is ON. Full access keys can change this site. Switch it off when the work is done.', 'get-aligned-manager' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'get-aligned-manager' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'gam_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automation', 'get-aligned-manager' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'On (untick to refuse every API call immediately)', 'get-aligned-manager' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'New posts', 'get-aligned-manager' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[publish_mode]" value="publish" <?php checked( $s['publish_mode'], 'publish' ); ?>> <?php esc_html_e( 'Publish live', 'get-aligned-manager' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[publish_mode]" value="draft" <?php checked( $s['publish_mode'], 'draft' ); ?>> <?php esc_html_e( 'Save as drafts only (someone publishes them by hand)', 'get-aligned-manager' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gam_limit"><?php esc_html_e( 'Daily post limit', 'get-aligned-manager' ); ?></label></th>
						<td><input id="gam_limit" type="number" min="0" max="50" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[daily_post_limit]" value="<?php echo esc_attr( $s['daily_post_limit'] ); ?>" class="small-text">
							<p class="description"><?php echo esc_html( sprintf( /* translators: %d: posts today */ __( 'Posts created through the API today: %d', 'get-aligned-manager' ), $today ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gam_author"><?php esc_html_e( 'Post author', 'get-aligned-manager' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users( array(
								'name'              => GAM_Settings::OPTION . '[author_id]',
								'id'                => 'gam_author',
								'selected'          => (int) $s['author_id'],
								'capability'        => array( 'publish_posts' ),
								'show_option_none'  => __( 'Automation (default)', 'get-aligned-manager' ),
								'option_none_value' => 0,
							) );
							?>
							<p class="description"><?php esc_html_e( 'The byline shown on posts created through the API.', 'get-aligned-manager' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Corrections', 'get-aligned-manager' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allow_own_edits]" value="1" <?php checked( $s['allow_own_edits'] ); ?>> <?php esc_html_e( 'Allow the API to update posts and images that it created itself (never anything else)', 'get-aligned-manager' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="gam_hosts"><?php esc_html_e( 'Image download hosts', 'get-aligned-manager' ); ?></label></th>
						<td><textarea id="gam_hosts" rows="3" cols="40" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allowed_hosts]" placeholder="*.fbcdn.net&#10;*.cdninstagram.com"><?php echo esc_textarea( $s['allowed_hosts'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional. One host per line; *.example.com matches subdomains. Leave empty to allow any public https host.', 'get-aligned-manager' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gam_mb"><?php esc_html_e( 'Max image size (MB)', 'get-aligned-manager' ); ?></label></th>
						<td><input id="gam_mb" type="number" min="1" max="50" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[max_image_mb]" value="<?php echo esc_attr( $s['max_image_mb'] ); ?>" class="small-text"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Full site access', 'get-aligned-manager' ); ?></th>
						<td><fieldset <?php disabled( ! $full ); ?>>
							<label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allow_full]" value="1" <?php checked( $s['allow_full'] ); ?>> <strong><?php esc_html_e( 'Allow full site access', 'get-aligned-manager' ); ?></strong></label>
							<p class="description"><?php esc_html_e( 'Lets full access keys edit pages, menus, design and settings, and install, update and switch plugins and themes. While this is off, a full access key can only do what a blog key can. Blog keys are not affected.', 'get-aligned-manager' ); ?></p>
							<br>
							<label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allow_scripts]" value="1" <?php checked( $s['allow_scripts'] ); ?>> <?php esc_html_e( 'Allow scripts and embeds', 'get-aligned-manager' ); ?></label>
							<p class="description"><?php esc_html_e( 'Lets full access keys add scripts, iframes (such as maps), forms and other raw code to pages. While this is off, what is already there can stay but nothing new can be added.', 'get-aligned-manager' ); ?></p>
							<br>
							<label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allow_theme_php]" value="1" <?php checked( $s['allow_theme_php'] ); ?>> <?php esc_html_e( 'Allow PHP code', 'get-aligned-manager' ); ?></label>
							<p class="description"><?php esc_html_e( 'The most powerful option: PHP code can do anything on the site, including things keys are otherwise never allowed to do. Lets full access keys edit PHP files in the child theme, and administrator access keys install plugins and themes from a zip file. Turn it on only while a change needs it.', 'get-aligned-manager' ); ?></p>
							<br>
							<label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[allow_admin]" value="1" <?php checked( $s['allow_admin'] ); ?>> <strong style="color:#b32d2e"><?php esc_html_e( 'Allow full administrator access', 'get-aligned-manager' ); ?></strong></label>
							<p class="description"><?php esc_html_e( 'Only for administrator access keys, and only while "Allow full site access" is on too. Lets them create, change and delete users and send password links, delete content, plugins and themes for good, change every setting including the site address and admin email, install major WordPress updates, moderate comments, and use other plugins\' own settings. Someone with such a key could make themselves an administrator. Dangerous actions need a second, confirming request, and administrators get an email when an administrator account is added or changed.', 'get-aligned-manager' ); ?></p>
							<?php if ( ! $s['allow_admin'] ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( GAM_Settings::OPTION ); ?>[confirm_admin]" value="1"> <?php esc_html_e( 'I understand, and I want to switch on full administrator access for this site.', 'get-aligned-manager' ); ?></label>
							<?php endif; ?>
						</fieldset></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'API keys', 'get-aligned-manager' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px">
				<input type="hidden" name="action" value="gam_create_key">
				<?php wp_nonce_field( 'gam_create_key' ); ?>
				<input type="text" name="label" placeholder="<?php esc_attr_e( 'Label, e.g. Claude daily blog', 'get-aligned-manager' ); ?>" class="regular-text" required>
				<p>
					<label><input type="radio" name="level" value="blog" checked> <strong><?php esc_html_e( 'Blog key', 'get-aligned-manager' ); ?></strong> <?php esc_html_e( '(recommended): publish posts and upload images, nothing else.', 'get-aligned-manager' ); ?></label>
				</p>
				<?php if ( $full ) : ?>
					<p>
						<label><input type="radio" name="level" value="full"> <strong><?php esc_html_e( 'Full access key', 'get-aligned-manager' ); ?></strong> <?php esc_html_e( '(powerful): manage the whole site.', 'get-aligned-manager' ); ?></label>
					</p>
					<div style="border-left:4px solid #b32d2e;background:#fff;padding:8px 14px;margin:0 0 12px 24px;max-width:680px">
						<p><strong><?php esc_html_e( 'Warning: a full access key is almost as powerful as an administrator password.', 'get-aligned-manager' ); ?></strong>
						<?php esc_html_e( 'Whoever has it can change or hide any page, change the design, and install, update or switch off plugins and themes. Give it only to people and tools you trust with the whole site, and revoke it when it is no longer needed.', 'get-aligned-manager' ); ?></p>
						<p><label><input type="checkbox" name="confirm_full" value="1"> <?php esc_html_e( 'I understand, and I want to create a key that can change this whole site.', 'get-aligned-manager' ); ?></label></p>
						<?php if ( ! $s['allow_full'] ) : ?>
							<p class="description"><?php esc_html_e( 'The key will only work as a blog key until you also tick "Allow full site access" above.', 'get-aligned-manager' ); ?></p>
						<?php endif; ?>
					</div>
					<p>
						<label><input type="radio" name="level" value="admin"> <strong><?php esc_html_e( 'Administrator access key', 'get-aligned-manager' ); ?></strong> <?php esc_html_e( '(most powerful): everything above, plus users, deleting for good and every setting.', 'get-aligned-manager' ); ?></label>
					</p>
					<div style="border-left:4px solid #b32d2e;background:#fff;padding:8px 14px;margin:0 0 12px 24px;max-width:680px">
						<p><strong><?php esc_html_e( 'Warning: treat this key like your own administrator password.', 'get-aligned-manager' ); ?></strong>
						<?php esc_html_e( 'Whoever has it can add an administrator, delete content for good and take over the site. Choose a full access key unless the work really needs this.', 'get-aligned-manager' ); ?></p>
						<p><label><input type="checkbox" name="confirm_admin" value="1"> <?php esc_html_e( 'I understand, and I want to create a key that can do almost everything I can.', 'get-aligned-manager' ); ?></label></p>
						<?php if ( ! $s['allow_admin'] || ! $s['allow_full'] ) : ?>
							<p class="description"><?php esc_html_e( 'The extra powers only work while "Allow full site access" and "Allow full administrator access" are both ticked above.', 'get-aligned-manager' ); ?></p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php submit_button( __( 'Create key', 'get-aligned-manager' ), 'secondary', 'submit', false ); ?>
			</form>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Label', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Level', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Key ID', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Created', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Last used', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Status', 'get-aligned-manager' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $keys ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No keys yet.', 'get-aligned-manager' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( array_reverse( $keys ) as $k ) : ?>
					<tr>
						<td><?php echo esc_html( $k['label'] ); ?></td>
						<td><?php echo GAM_Keys::LEVEL_BLOG === GAM_Keys::level( $k ) ? esc_html__( 'Blog', 'get-aligned-manager' ) : '<strong style="color:#b32d2e">' . ( GAM_Keys::LEVEL_ADMIN === GAM_Keys::level( $k ) ? esc_html__( 'Administrator access', 'get-aligned-manager' ) : esc_html__( 'Full access', 'get-aligned-manager' ) ) . '</strong>'; ?></td>
						<td><code>gam_<?php echo esc_html( $k['id'] ); ?>.…</code></td>
						<td><?php echo self::fmt_time( $k['created_gmt'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><?php echo self::fmt_time( $k['last_used_gmt'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $k['last_ip'] ? ' <span class="description">(' . esc_html( $k['last_ip'] ) . ')</span>' : ''; ?></td>
						<td><?php echo $k['revoked'] ? esc_html__( 'Revoked', 'get-aligned-manager' ) : '<strong>' . esc_html__( 'Active', 'get-aligned-manager' ) . '</strong>'; ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="key_id" value="<?php echo esc_attr( $k['id'] ); ?>">
								<?php if ( ! $k['revoked'] ) : ?>
									<input type="hidden" name="action" value="gam_revoke_key">
									<?php wp_nonce_field( 'gam_revoke_key' ); ?>
									<button class="button button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Revoke this key? Anything using it stops working immediately.', 'get-aligned-manager' ) ); ?>')"><?php esc_html_e( 'Revoke', 'get-aligned-manager' ); ?></button>
								<?php else : ?>
									<input type="hidden" name="action" value="gam_delete_key">
									<?php wp_nonce_field( 'gam_delete_key' ); ?>
									<button class="button-link"><?php esc_html_e( 'Remove from list', 'get-aligned-manager' ); ?></button>
								<?php endif; ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %s: API base URL */ __( 'API base URL: %s', 'get-aligned-manager' ), $base ) ); ?></p>

			<h2><?php esc_html_e( 'Updates', 'get-aligned-manager' ); ?></h2>
			<?php $us = get_option( 'gam_update_status' ); ?>
			<p>
				<?php echo esc_html( sprintf( /* translators: %s: version */ __( 'Installed version: %s.', 'get-aligned-manager' ), GAM_VERSION ) ); ?>
				<?php if ( is_array( $us ) && ! empty( $us['version'] ) ) : ?>
					<?php echo esc_html( sprintf( /* translators: %s: version */ __( 'Latest release: %s.', 'get-aligned-manager' ), $us['version'] ) ); ?>
				<?php endif; ?>
				<?php if ( is_array( $us ) && ! empty( $us['checked_gmt'] ) ) : ?>
					<?php echo esc_html__( 'Last checked:', 'get-aligned-manager' ) . ' ' . self::fmt_time( $us['checked_gmt'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<?php endif; ?>
				<?php if ( is_array( $us ) && ! empty( $us['error'] ) ) : ?>
					<br><span style="color:#b32d2e"><?php echo esc_html( $us['error'] ); ?></span>
				<?php endif; ?>
			</p>
			<p class="description">
				<?php
				echo ( defined( 'GAM_DISABLE_AUTO_UPDATE' ) && GAM_DISABLE_AUTO_UPDATE )
					? esc_html__( 'Automatic updates are off on this site (GAM_DISABLE_AUTO_UPDATE). New versions still appear under Plugins.', 'get-aligned-manager' )
					: esc_html__( 'New versions install automatically, usually within 12 hours of release.', 'get-aligned-manager' );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gam_check_updates">
				<?php wp_nonce_field( 'gam_check_updates' ); ?>
				<?php submit_button( __( 'Check for updates now', 'get-aligned-manager' ), 'secondary', 'submit', false ); ?>
			</form>

			<h2 id="gam-changes"><?php esc_html_e( 'Changes by full access keys', 'get-aligned-manager' ); ?></h2>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Undo puts back what was there just before a change. Kept for %d days.', 'get-aligned-manager' ), GAM_Changes::KEEP_DAYS ) ); ?></p>
			<table class="widefat striped">
				<thead><tr>
					<th>#</th>
					<th><?php esc_html_e( 'When', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Change', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'By', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Status', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Undo', 'get-aligned-manager' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $changes ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'Nothing yet.', 'get-aligned-manager' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $changes as $c ) : ?>
					<tr>
						<td><?php echo (int) $c['id']; ?></td>
						<td><?php echo self::fmt_time( str_replace( 'T', ' ', rtrim( $c['date'], 'Z' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><code><?php echo esc_html( $c['action'] ); ?></code> <?php echo esc_html( $c['summary'] ); ?></td>
						<td><code><?php echo esc_html( $c['by'] ); ?></code></td>
						<td><?php echo esc_html( $c['status'] ); ?></td>
						<td>
							<?php if ( $c['can_undo'] && $full ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="gam_undo">
									<input type="hidden" name="change_id" value="<?php echo (int) $c['id']; ?>">
									<?php wp_nonce_field( 'gam_undo_' . $c['id'] ); ?>
									<button class="button"><?php esc_html_e( 'Undo', 'get-aligned-manager' ); ?></button>
									<label class="description" style="white-space:nowrap"><input type="checkbox" name="force" value="1"> <?php esc_html_e( 'even if changed since', 'get-aligned-manager' ); ?></label>
								</form>
							<?php else : ?>
								<span class="description"><?php echo esc_html( $c['note'] ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Recent activity', 'get-aligned-manager' ); ?></h2>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'When', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Action', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Result', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Item', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Details', 'get-aligned-manager' ); ?></th>
					<th><?php esc_html_e( 'Key', 'get-aligned-manager' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $log ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'Nothing yet.', 'get-aligned-manager' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $log as $row ) : ?>
					<tr>
						<td><?php echo self::fmt_time( $row['created_gmt'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><code><?php echo esc_html( $row['action'] ); ?></code></td>
						<td><?php echo esc_html( $row['result'] ); ?></td>
						<td>
							<?php
							$oid = (int) $row['object_id'];
							if ( $oid && get_post( $oid ) ) {
								echo '<a href="' . esc_url( get_edit_post_link( $oid ) ) . '">' . esc_html( get_the_title( $oid ) ? get_the_title( $oid ) : '#' . $oid ) . '</a>';
							} elseif ( $oid ) {
								echo '#' . esc_html( $oid );
							}
							?>
						</td>
						<td><?php echo esc_html( $row['message'] ); ?></td>
						<td><code><?php echo esc_html( $row['key_id'] ); ?></code></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
