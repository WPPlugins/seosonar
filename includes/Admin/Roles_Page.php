<?php
/**
 * The role manager screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Roles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One line per role, two switches: the SEO box, the SEOsonar screens.
 */
final class Roles_Page {

	const SLUG = 'seosonar-roles';

	/**
	 * Prints the screen. Administrators only (see Settings_Page::admin_only()).
	 */
	public static function render(): void {
		if ( ! Roles::admin() ) {
			return;
		}
		$stored = Roles::stored();
		// One form for the whole screen (1.0.20): the cards other parts add under the table are saved by the same button.
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-nx-roles-form>
			<input type="hidden" name="action" value="<?php echo esc_attr( Roles::ACTION ); ?>" />
			<?php wp_nonce_field( Roles::ACTION ); ?>
			<?php Settings_Page::card_open( __( 'Who uses SEOsonar', 'seosonar' ), __( 'The SEO box is the SEOsonar box of the edit screens, with its Quick Edit fields and the score columns of the lists: a role only sees it on what it may already edit. The SEOsonar screens are the settings of this menu. Risky tools — redirects, the file editor, sitemaps and the bulk editor — are the few that can change what search engines see, and need their own right on top.', 'seosonar' ), 'roles' ); ?>
			<div class="nx-table-wrap">
				<table class="nx-table nx-roles">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Role', 'seosonar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'SEO box', 'seosonar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'SEOsonar screens', 'seosonar' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Risky tools', 'seosonar' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( Roles::roles() as $name => $label ) : ?>
							<?php
							$admin    = 'administrator' === $name;
							$box      = $admin || ! in_array( $name, $stored['box_off'], true );
							$settings = $admin || in_array( $name, $stored['settings_on'], true );
							$tools    = $admin || in_array( $name, $stored['tools_on'], true );
							?>
							<tr>
								<th scope="row">
									<?php echo esc_html( $label ); ?>
									<?php if ( $admin ) : ?>
										<br /><span class="nx-muted"><?php esc_html_e( 'Always both: nobody can lock the site out.', 'seosonar' ); ?></span>
									<?php elseif ( ! Roles::can_edit( $name ) ) : ?>
										<br /><span class="nx-muted"><?php esc_html_e( 'Edits nothing: the SEO box never shows for this role.', 'seosonar' ); ?></span>
									<?php endif; ?>
								</th>
								<td>
									<?php if ( ! $admin ) : ?>
										<input type="hidden" name="seosonar_roles_box[<?php echo esc_attr( $name ); ?>]" value="0" />
									<?php endif; ?>
									<label>
										<input type="checkbox" name="seosonar_roles_box[<?php echo esc_attr( $name ); ?>]" value="1" <?php checked( $box ); ?> <?php disabled( $admin ); ?> />
										<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: role name. */ __( 'SEO box for %s', 'seosonar' ), $label ) ); ?></span>
									</label>
								</td>
								<td>
									<label>
										<input type="checkbox" name="seosonar_roles_settings[<?php echo esc_attr( $name ); ?>]" value="1" <?php checked( $settings ); ?> <?php disabled( $admin ); ?> />
										<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: role name. */ __( 'SEOsonar screens for %s', 'seosonar' ), $label ) ); ?></span>
									</label>
								</td>
								<td>
									<label>
										<input type="checkbox" name="seosonar_roles_tools[<?php echo esc_attr( $name ); ?>]" value="1" <?php checked( $tools ); ?> <?php disabled( $admin || ! $settings ); ?> />
										<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: role name. */ __( 'Risky tools for %s', 'seosonar' ), $label ) ); ?></span>
									</label>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p class="nx-muted nx-after-table"><?php esc_html_e( 'Some screens stay with administrators whatever is set here: integrations and their keys, import, headless, advanced settings, this screen, the setup, and switching modules on or off.', 'seosonar' ); ?></p>
			<?php
			Settings_Page::card_close();

			/**
			 * Fires under the table of the roles, inside the form of the screen:
			 * other rights by role are set here. What is printed is sent with the
			 * roles by the one button of the screen, and saved on
			 * "seosonar_roles_saved". No form, nonce or button of its own.
			 */
			do_action( 'seosonar_roles_after' );
			?>
			<div class="nx-savebar"><?php submit_button( __( 'Save changes', 'seosonar' ), 'primary', 'submit', false ); ?></div>
		</form>
		<?php
	}
}
