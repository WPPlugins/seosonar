<?php
/**
 * AI generator: settings screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The module's screen, shown in the menu while the module is switched
 * on. Saving goes through the core form handler (capability and nonce
 * checked there), then through Setup::sanitize().
 */
final class Admin {

	const SLUG = 'seosonar-ai';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
	}

	/**
	 * Adds the screen to the menu.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( ! is_array( $pages ) || ! Setup::enabled() ) {
			return $pages;
		}
		$pages[ self::SLUG ] = array(
			'title'    => __( 'AI generator', 'seosonar' ),
			'callback' => array( __CLASS__, 'page' ),
			'form'     => true,
			'order'    => 60,
			'group'    => 'integrations',
		);
		return $pages;
	}

	/**
	 * Field name of a module setting.
	 *
	 * @param string $key Setting key.
	 */
	private static function name( string $key ): string {
		return 'seosonar[modules][' . Setup::ID . '][' . $key . ']';
	}

	/**
	 * Prints the screen.
	 */
	public static function page(): void {
		$settings = Setup::settings();
		$all      = Providers::all();

		$refused = \SEOsonar\Store::get_temp( Setup::REFUSED . (int) get_current_user_id() );
		if ( is_string( $refused ) && isset( $all[ $refused ] ) ) {
			\SEOsonar\Store::delete_temp( Setup::REFUSED . (int) get_current_user_id() );
			/* translators: %s: name of the AI service. */
			echo '<div class="notice notice-error inline nx-refused"><p>' . esc_html( sprintf( __( 'The key typed for %s does not look like an API key and was not saved. Copy it again from your account with the service, without spaces.', 'seosonar' ), $all[ $refused ]['name'] ) ) . '</p></div>';
		}

		Settings_Page::card_open( __( 'AI service', 'seosonar' ), __( 'The service that writes the drafts. You use your own key: the service bills you directly for what you use, and SEOsonar takes nothing on top.', 'seosonar' ), 'ai' );
		Settings_Page::field_open( __( 'Service', 'seosonar' ), 'nx-ai-provider' );
		?>
		<select id="nx-ai-provider" name="<?php echo esc_attr( self::name( 'provider' ) ); ?>">
			<?php foreach ( $all as $id => $service ) : ?>
				<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $settings['provider'], $id ); ?>><?php echo esc_html( $service['name'] ); ?><?php echo Setup::has_key( $id ) ? '' : esc_html( ' — ' . __( 'no key yet', 'seosonar' ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
		Settings_Page::field_close( __( 'The one asked when you click "Write with AI". Keys of the other services stay saved.', 'seosonar' ) );

		foreach ( $all as $id => $service ) {
			$has = Setup::has_key( $id );
			Settings_Page::field_open( $service['name'], 'nx-ai-key-' . $id );
			?>
			<span class="nx-ai-line">
				<input type="password" class="regular-text code" id="nx-ai-key-<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( 'key_' . $id ) ); ?>" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( $has ? '••••••••••••••••••••' : __( 'API key', 'seosonar' ) ); ?>" />
				<?php
				// The model: one of the list, or any name the service knows, typed beside it.
				$model  = (string) $settings[ 'model_' . $id ];
				$listed = array_values( array_unique( array_merge( array( $service['model'] ), $service['models'] ) ) );
				?>
				<label class="nx-ai-model">
					<span><?php esc_html_e( 'Model', 'seosonar' ); ?></span>
					<select name="<?php echo esc_attr( self::name( 'model_' . $id ) ); ?>">
						<?php /* translators: %s: name of a model. */ ?>
						<option value="" <?php selected( '' === $model || $model === $service['model'] ); ?>><?php echo esc_html( sprintf( __( '%s (default)', 'seosonar' ), $service['model'] ) ); ?></option>
						<?php foreach ( $listed as $name ) : ?>
							<?php if ( $name !== $service['model'] ) : ?>
								<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $model, $name ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endif; ?>
						<?php endforeach; ?>
						<?php if ( '' !== $model && ! in_array( $model, $listed, true ) ) : ?>
							<?php /* translators: %s: name of a model. */ ?>
							<option value="<?php echo esc_attr( $model ); ?>" selected="selected"><?php echo esc_html( sprintf( __( '%s (typed by you)', 'seosonar' ), $model ) ); ?></option>
						<?php endif; ?>
					</select>
				</label>
			</span>
			<?php // Folded: of use to very few, and shown beside the list it reads as a second thing to fill in. ?>
			<details class="nx-ai-other">
				<summary><?php esc_html_e( 'Use a model that is not in the list', 'seosonar' ); ?></summary>
				<label class="nx-ai-model">
					<span><?php esc_html_e( 'Name of the model', 'seosonar' ); ?></span>
					<input type="text" class="code" name="<?php echo esc_attr( self::name( 'model_other_' . $id ) ); ?>" value="" maxlength="80" spellcheck="false" autocomplete="off" />
				</label>
				<p class="description"><?php esc_html_e( 'Type the name exactly as the service writes it, then save: it takes the place of the model of the list.', 'seosonar' ); ?></p>
			</details>
			<?php if ( $has ) : ?>
				<span class="nx-ai-actions">
					<button type="button" class="button" data-nxp-ai-test data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-action="<?php echo esc_attr( Generator::TEST ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( Generator::NONCE ) ); ?>" data-provider="<?php echo esc_attr( $id ); ?>" data-busy="<?php esc_attr_e( 'Testing…', 'seosonar' ); ?>" data-failed="<?php esc_attr_e( 'The test could not be run.', 'seosonar' ); ?>"><?php esc_html_e( 'Test the key', 'seosonar' ); ?></button>
					<label><input type="checkbox" name="<?php echo esc_attr( self::name( 'forget_' . $id ) ); ?>" value="1" /> <?php esc_html_e( 'Remove the saved key', 'seosonar' ); ?></label>
					<span class="nx-ai-result" data-nxp-ai-result aria-live="polite"></span>
				</span>
			<?php endif; ?>
			<?php
			Settings_Page::field_close( $has ? __( 'A key is saved, sealed, on this site: it is never shown again and never sent to a browser. Type a new one to replace it.', 'seosonar' ) : __( 'Paste the key from your account with this service, then save.', 'seosonar' ) );
		}
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What it writes', 'seosonar' ), __( 'A click on "Write with AI", on an edit screen, proposes these texts. You read them and choose; nothing is saved by itself.', 'seosonar' ), 'ai' );
		Settings_Page::switch_row( self::name( 'write_meta' ), ! empty( $settings['write_meta'] ), __( 'SEO title and meta description', 'seosonar' ), __( 'The two texts search engines show for the page.', 'seosonar' ) );
		Settings_Page::switch_row( self::name( 'write_extra' ), ! empty( $settings['write_extra'] ), __( 'Keyphrase and product short description', 'seosonar' ), __( 'On top of the two above: a focus keyphrase for every page, and a short description for products. Needs the first option.', 'seosonar' ) );
		Settings_Page::switch_row( self::name( 'write_social' ), ! empty( $settings['write_social'] ), __( 'Social title and description', 'seosonar' ), __( 'On top of the two above: the title and the few words shown when the page is shared on Facebook, LinkedIn, X or WhatsApp, written to make a person stop and click. In the same request. Needs the first option.', 'seosonar' ) );
		printf(
			'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'For many pages at once, products or categories for example:', 'seosonar' ),
			esc_url( admin_url( 'admin.php?page=' . Writer::SLUG ) ),
			esc_html__( 'open the AI writer', 'seosonar' )
		);
		Settings_Page::card_close();

		$usage = Setup::usage();
		Settings_Page::card_open( __( 'Usage', 'seosonar' ), __( 'What this site asked the services, counted here. Your account with the service has the amount billed.', 'seosonar' ), 'ai-usage' );
		if ( empty( $usage ) ) {
			echo '<p class="description">' . esc_html__( 'Nothing asked yet.', 'seosonar' ) . '</p>';
		} else {
			echo '<table class="widefat striped nx-ai-usage"><thead><tr><th scope="col">' . esc_html__( 'Month', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Requests', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Tokens sent', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Tokens received', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( $usage as $month => $row ) {
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td></tr>',
					esc_html( $month ),
					esc_html( number_format_i18n( $row['requests'] ) ),
					esc_html( number_format_i18n( $row['input'] ) ),
					esc_html( number_format_i18n( $row['output'] ) )
				);
			}
			echo '</tbody></table>';
		}
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What is sent', 'seosonar' ), __( 'Only on a click on "Write with AI", or for the pages you write for in the AI writer: the name of the page, its text (up to 6,000 characters), its focus keyphrase, and for a product its brand, SKU, category and the attributes shown on its page. Nothing else of the site, and nothing about its visitors or customers.', 'seosonar' ), 'ai-privacy' );
		Settings_Page::card_close();
	}
}
