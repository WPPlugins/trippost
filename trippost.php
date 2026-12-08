<?php
/**
 * Plugin Name:       Trippost
 * Description:       Turn your travel blog into a live route. Give every post a location, show your trips on a map, and let followers get a notification in the Trippost app when you publish a new step. Keep posts for followers only if you like. Your travel data stays on your own site. Free to use.
 * Plugin URI:        https://trippost.app/wordpress-plugin/
 * Version:           0.11.11
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Trippost
 * Author URI:        https://trippost.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trippost
 */

defined( 'ABSPATH' ) || exit;

define( 'TRIPPOST_VERSION', '0.11.11' );
define( 'TRIPPOST_RELAY_URL', 'https://www.pamoja.earth/trippost-relay/' );
define( 'TRIPPOST_PRIVACY_URL', 'https://trippost.app/privacy/' );
define( 'TRIPPOST_FILE', __FILE__ );
define( 'TRIPPOST_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRIPPOST_URL', plugin_dir_url( __FILE__ ) );

require_once TRIPPOST_DIR . 'includes/class-data.php';
require_once TRIPPOST_DIR . 'includes/class-kses.php';
require_once TRIPPOST_DIR . 'includes/class-steps.php';
require_once TRIPPOST_DIR . 'includes/class-visibility.php';
require_once TRIPPOST_DIR . 'includes/class-followers.php';
require_once TRIPPOST_DIR . 'includes/class-follow-app.php';
require_once TRIPPOST_DIR . 'includes/class-owner-app.php';
require_once TRIPPOST_DIR . 'includes/class-admin-app.php';
require_once TRIPPOST_DIR . 'includes/class-admin-posts.php';
require_once TRIPPOST_DIR . 'includes/class-followers-front.php';
require_once TRIPPOST_DIR . 'includes/class-followers-admin.php';
require_once TRIPPOST_DIR . 'includes/class-rest.php';
require_once TRIPPOST_DIR . 'includes/class-editor.php';
require_once TRIPPOST_DIR . 'includes/class-blocks.php';
require_once TRIPPOST_DIR . 'includes/class-globe.php';
require_once TRIPPOST_DIR . 'includes/class-gallery.php';
require_once TRIPPOST_DIR . 'includes/class-notify.php';
require_once TRIPPOST_DIR . 'includes/class-field.php';
require_once TRIPPOST_DIR . 'includes/class-content-fields.php';
require_once TRIPPOST_DIR . 'includes/class-trips.php';
require_once TRIPPOST_DIR . 'includes/class-import.php';
require_once TRIPPOST_DIR . 'includes/class-settings.php';
require_once TRIPPOST_DIR . 'includes/class-activate.php';
require_once TRIPPOST_DIR . 'includes/polarsteps/class-source.php';
require_once TRIPPOST_DIR . 'includes/polarsteps/class-grouper.php';
require_once TRIPPOST_DIR . 'includes/polarsteps/class-job.php';
require_once TRIPPOST_DIR . 'includes/polarsteps/class-admin.php';
require_once TRIPPOST_DIR . 'includes/polarsteps/class-dates.php';

Trippost\Data::init();
Trippost\Rest::init();
Trippost\Visibility::init();
Trippost\Followers::init();
Trippost\Follow_App::init();
Trippost\Owner_App::init();
Trippost\Admin_App::init();
Trippost\Admin_Posts::init();
Trippost\Followers_Front::init();
Trippost\Followers_Admin::init();
Trippost\Editor::init();
Trippost\Blocks::init();
Trippost\Globe::init();
Trippost\Gallery::init();
Trippost\Notify::init();
Trippost\Field::init();
Trippost\Content_Fields::init();
Trippost\Trips::init();
Trippost\Settings::init();
Trippost\Activate::init();
Trippost\Polarsteps\Admin::init();
Trippost\Polarsteps\Dates::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'trippost', 'Trippost\\Import_Command' );
	require_once TRIPPOST_DIR . 'includes/polarsteps/class-command.php';
	WP_CLI::add_command( 'trippost polarsteps', 'Trippost\\Polarsteps\\Command' );
	WP_CLI::add_command( 'trippost polarsteps-undo', array( 'Trippost\\Polarsteps\\Command', 'undo' ) );
}
