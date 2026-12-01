<?php
/**
 * Plugin Name: Duplicate Killer
 * Version: 1.8.0
 * Description: Block duplicate form submissions by validating unique email, phone and text fields — without CAPTCHA.
 * Author: NIA
 * Author URI: https://profiles.wordpress.org/wpnia/
 * Text Domain: duplicate-killer
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

	defined('ABSPATH') or die('You shall not pass!');
	
	define('DUPLICATEKILLER_PLUGIN',__FILE__);
	define('DUPLICATEKILLER_VERSION','1.8.0');
	define('DUPLICATEKILLER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
	define('DUPLICATEKILLER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
	
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/helpers.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/modern-popup-mode.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/dk-cookie-loader.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/render.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/sanitize.php';
	
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_cf7.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_forminator.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_wpforms.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_breakdance.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_elementor.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_formidable.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_ninjaforms.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_fluentforms.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_metform.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/functions_sureforms.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/functions_kadence.php';
	
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/database.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/pro.php';
	
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/class-duplicateKiller-woocommerce.php';
	duplicateKiller_WooCommerce::init();
	
	//debug/diagnostics
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicateKiller-diagnostics.php';
	duplicateKiller_Diagnostics::init();
	
	//uninstall/feedback
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/uninstall/class-duplicatekiller-deactivation-feedback.php';
	duplicateKiller_Deactivation_Feedback::init();
	
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicatekiller-form-normalizer.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicatekiller-form-config-resolver.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicatekiller-ip-limit-checker.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicatekiller-fieldduplicate-checker.php';
	require_once DUPLICATEKILLER_PLUGIN_DIR . '/includes/class-duplicatekiller-submission-storage.php';
	
	require_once DUPLICATEKILLER_PLUGIN_DIR.'/includes/class-duplicateKiller-cross-form.php';

	/**
	 * Expose only one configured form per integration in the Free plugin.
	 *
	 * This is a read-time guard for options left by PRO or external edits.
	 * It never writes an option merely because a page was viewed.
	 *
	 * @param mixed $value Stored option value.
	 * @return mixed
	 */
	function duplicateKiller_free_one_form_option( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$limited  = array();
		$has_form = false;

		foreach ( $value as $key => $entry ) {
			if ( is_array( $entry ) ) {
				if ( $has_form ) {
					continue;
				}

				$has_form = true;

				// Cross-Form protection is not available in Free.
				$entry['cross_form_option'] = '0';
			}

			$limited[ $key ] = $entry;
		}

		return $limited;
	}

	foreach (
		array(
			'CF7_page',
			'Forminator_page',
			'WPForms_page',
			'Breakdance_page',
			'Elementor_page',
			'Formidable_page',
			'NinjaForms_page',
			'FluentForms_page',
			'MetForm_page',
			'SureForms_page',
			'Kadence_page',
		) as $free_option_name
	) {
		add_filter( 'option_' . $free_option_name, 'duplicateKiller_free_one_form_option' );
	}

	// A stale PRO setting must not group several Elementor forms in Free.
	add_filter( 'option_duplicateKiller_elementor_group_mode', '__return_zero' );
	
	//location helpers.php
	add_action('admin_init', 'duplicateKiller_handle_delete_records_request');
	add_action('admin_init', 'duplicateKiller_handle_dismiss_milestone_notice');
	add_action('admin_notices', 'duplicateKiller_admin_review_milestone_notice');
/**
 * Create a new table in db
 */
function duplicateKiller_create_table(){
    global $wpdb;
    $table_name = $wpdb->prefix.'dk_forms_duplicate';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            form_id bigint(20) NOT NULL AUTO_INCREMENT,
			form_plugin varchar(50) NOT NULL,
			form_name varchar(128) NOT NULL,
            form_value longtext NOT NULL,
			form_cookie longtext NOT NULL,
			form_ip varchar(50) NOT NULL,
			form_date datetime NOT NULL,
            PRIMARY KEY  (form_id)
        ) $charset_collate;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
}

/**
 * Activation function hook
 */
function duplicateKiller_on_activate(){
	duplicateKiller_create_table();
	duplicateKiller_ensure_forms_duplicate_index();
	
	$settings = get_option('DuplicateKillerSettings', []);
    if (!is_array($settings)) {
		$settings = array();
	}

	if (empty($settings['installed_at'])) {
		$settings['installed_at'] = current_time('mysql');
	}

	$settings['plugin_version'] = DUPLICATEKILLER_VERSION;

	update_option('DuplicateKillerSettings', $settings, false);
}
register_activation_hook( __FILE__, 'duplicateKiller_on_activate' );

function duplicateKiller_maybe_run_upgrade_tasks() {
	if ( is_admin() ) {
		$settings = get_option( 'DuplicateKillerSettings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$stored_version = isset( $settings['plugin_version'] ) ? (string) $settings['plugin_version'] : '';

		if ( $stored_version !== DUPLICATEKILLER_VERSION ) {
			duplicateKiller_create_table();
			duplicateKiller_ensure_forms_duplicate_index();

			$settings['plugin_version'] = DUPLICATEKILLER_VERSION;
			update_option( 'DuplicateKillerSettings', $settings, false );
		}
	}
}
add_action( 'admin_init', 'duplicateKiller_maybe_run_upgrade_tasks', 5 );

/**
 * Ensure the main duplicate lookup index exists and has the expected structure.
 *
 * Safe to call multiple times.
 *
 * @return void
 */
function duplicateKiller_ensure_forms_duplicate_index() {
	global $wpdb;

	$table_name = $wpdb->prefix . 'dk_forms_duplicate';
	$index_name = 'dk_plugin_form_name_id';

	// Check whether the plugin table exists before inspecting indexes.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema inspection required for installation/upgrade routine.
	$table_exists = $wpdb->get_var(
		$wpdb->prepare(
			'SHOW TABLES LIKE %s',
			$table_name
		)
	);

	if ( $table_exists !== $table_name ) {
		return;
	}

	// Read the current index structure.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema inspection required for installation/upgrade routine.
	$indexes = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT COLUMN_NAME
			 FROM INFORMATION_SCHEMA.STATISTICS
			 WHERE TABLE_SCHEMA = DATABASE()
			   AND TABLE_NAME = %s
			   AND INDEX_NAME = %s
			 ORDER BY SEQ_IN_INDEX ASC",
			$table_name,
			$index_name
		),
		ARRAY_A
	);

	$expected_columns = array( 'form_plugin', 'form_name', 'form_id' );
	$needs_rebuild    = false;

	if ( empty( $indexes ) ) {
		$needs_rebuild = true;
	} else {
		$current_columns = array_column( $indexes, 'COLUMN_NAME' );

		if ( $current_columns !== $expected_columns ) {
			$needs_rebuild = true;
		}
	}

	if ( ! $needs_rebuild ) {
		return;
	}

	// Drop the existing index if it exists but has the wrong structure.
	if ( ! empty( $indexes ) ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- DDL query required for installation/upgrade routine; table and index names are plugin-controlled.
		$wpdb->query(
			"ALTER TABLE `{$table_name}` DROP INDEX `{$index_name}`"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	// Create the expected composite index.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- DDL query required for installation/upgrade routine; table and index names are plugin-controlled.
	$wpdb->query(
		"ALTER TABLE `{$table_name}`
		 ADD INDEX `{$index_name}` (`form_plugin`, `form_name`, `form_id`)"
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
}

//Fires when the upgrader process is complete
function duplicateKiller_upgrade_function( $upgrader_object, $options ) {
	duplicateKiller_check_folder_and_database();
}
add_action( 'upgrader_process_complete', 'duplicateKiller_upgrade_function',10, 2);


/**
 * Delete custom tables
 */
register_uninstall_hook(
	DUPLICATEKILLER_PLUGIN,
	array('duplicateKiller_Deactivation_Feedback', 'uninstall')
);


/**
 * Show settings link in wordpress installed plugins page
 */
function duplicateKiller_settings_link($links) {
    $forms_link = '<a href="'.admin_url('admin.php?page=duplicateKiller').'">'.esc_html__('Settings', 'duplicate-killer').'</a>';
    array_unshift($links, $forms_link);
    return $links;
}
$plugin = plugin_basename(__FILE__);
add_filter("plugin_action_links_$plugin", 'duplicateKiller_settings_link' );

/**
 * Include plugin style
 */
add_action( 'admin_enqueue_scripts', 'duplicateKiller_callback_for_setting_up_scripts' );

function duplicateKiller_callback_for_setting_up_scripts() {

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing param.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

	// Only load assets on Duplicate Killer admin pages.
	// Handles both: page=duplicateKiller and any subpages like page=duplicateKiller_something
	if ( $page === '' || stripos( $page, 'duplicateKiller' ) !== 0 ) {
		return;
	}

	wp_enqueue_style(
		'duplicateKillerStyle',
		plugins_url( 'assets/style.css', DUPLICATEKILLER_PLUGIN ),
		array(),
		DUPLICATEKILLER_VERSION
	);
	
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab selection.
	$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] )
		? sanitize_key( wp_unslash( $_GET['tab'] ) )
		: '';

	if ( 'duplicateKiller' === $page && 'woocommerce' === $tab ) {
		wp_enqueue_style(
			'duplicateKiller-woocommerce-admin',
			plugins_url( 'assets/dk-woocommerce-admin.css', DUPLICATEKILLER_PLUGIN ),
			array( 'duplicateKillerStyle' ),
			DUPLICATEKILLER_VERSION
		);
	}

	wp_enqueue_script( 'quicktags' );

	wp_enqueue_script(
		'duplicateKiller-admin',
		plugins_url( 'assets/admin-settings.js', DUPLICATEKILLER_PLUGIN ),
		array( 'quicktags' ),
		DUPLICATEKILLER_VERSION,
		true
	);
}


/* Base Menu */
add_action('admin_menu', 'duplicateKiller_admin');
function duplicateKiller_admin(){
	add_menu_page(
		'DuplicateKiller', // the page title
		'DuplicateKiller', // menu title
		'manage_options', // capability
		'duplicateKiller', // //menu slug/handle
		'duplicateKiller_display_page', // callback function
		'dashicons-images-alt2');
	add_submenu_page(
        'duplicateKiller',
        'Submissions', //page title
        'Submissions', //menu title
        'manage_options', //capability,
        'duplicateKiller_database',//menu slug
        'duplicateKiller_database_display_page' //callback function
    );
}
//add or update plugin settings
function duplicateKiller_update_settings($string,$value){
	$options = get_option('DuplicateKillerSettings');
	if($options){
		$options[$string] = $value;
		update_option("DuplicateKillerSettings",$options);
	}else{
		$options = [
			$string => $value
		];
		add_option("DuplicateKillerSettings",$options);
	}
}
function duplicateKiller_get_setting($page,$string = ""){
	if($page == "settings"){
		$options = get_option('DuplicateKillerSettings');
		if($options){
			if(empty($string)){
					return $options;
			}else{
				if(isset($options[$string])){
					return $options[$string];
				}
				
			}
		}
	}elseif($page == "Forminator_page"){
		$options = get_option('Forminator_page');
		if($options){
			if(empty($string)){
					return $options;
			}else{
				if(isset($options[$string])){
					return $options[$string];
				}
				
			}
		}
	}elseif($page == "CF7_page"){
		$options = get_option('CF7_page');
		if($options){
			if(empty($string)){
					return $options;
			}else{
				if(isset($options[$string])){
					return $options[$string];
				}
				
			}
		}
	}elseif($page == "WPForms_page"){
		$options = get_option('WPForms_page');
		if($options){
			if(empty($string)){
					return $options;
			}else{
				if(isset($options[$string])){
					return $options[$string];
				}
				
			}
		}
	}
	
	return false;
}
function duplicateKiller_createUploadFolder() {
	$upload_dir = wp_upload_dir();

	// NEW (WP.org compliant): write only inside /uploads/duplicate-killer/
	$dk_folder = trailingslashit( $upload_dir['basedir'] ) . 'duplicate-killer';

	if ( ! file_exists( $dk_folder ) ) {
		wp_mkdir_p( $dk_folder );
	}

	$index_file = trailingslashit( $dk_folder ) . 'index.php';

	if ( ! file_exists( $index_file ) ) {
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( $wp_filesystem ) {
			$wp_filesystem->put_contents(
				$index_file,
				"<?php\n// Silence is golden.\n",
				FS_CHMOD_FILE
			);
		}
	}

	// Backward compat:
	// Older versions stored files in /uploads/dkcf7_uploads/.
	// We do not write there anymore, but we keep it untouched so older files remain accessible.
}

function duplicateKiller_check_folder_and_database(){
	 $plugin_version = duplicateKiller_get_setting("settings","plugin_version");
	 if($plugin_version != DUPLICATEKILLER_VERSION){
		 duplicateKiller_update_settings("plugin_version",DUPLICATEKILLER_VERSION);
		 duplicateKiller_create_table();
		 duplicateKiller_createUploadFolder();
	 }
}
add_action('admin_init', 'duplicateKiller_options');
function duplicateKiller_options() {
	duplicateKiller_check_folder_and_database();
	
	$settings = array(
		'CF7_page' => array(
			'title' => 'Contact Form 7',
			'description_cb' => 'duplicateKiller_CF7_description',
			'validate_cb' => 'duplicateKiller_cf7_validate_input',
			'fields' => array(
				array('id' => 'CF7_forms', 'title' => '', 'callback' => 'duplicateKiller_cf7_select_form_tag_callback'),
				array('id' => 'CF7_error_message', 'title' => '', 'callback' => 'duplicateKiller_cf7_settings_callback'),
			),
		),
		'Forminator_page' => array(
			'title' => 'Forminator',
			'description_cb' => 'duplicateKiller_forminator_description',
			'validate_cb' => 'duplicateKiller_forminator_validate_input',
			'fields' => array(
				array('id' => 'Forminator_forms', 'title' => '', 'callback' => 'duplicateKiller_forminator_select_form_tag_callback'),
				array('id' => 'Forminator_error_message', 'title' => '', 'callback' => 'duplicateKiller_forminator_settings_callback'),
			),
		),
		'WPForms_page' => array(
			'title' => 'WPForms',
			'description_cb' => 'duplicateKiller_WPForms_description',
			'validate_cb' => 'duplicateKiller_wpforms_validate_input',
			'fields' => array(
				array('id' => 'WPForms_forms', 'title' => '', 'callback' => 'duplicateKiller_wpforms_select_form_tag_callback'),
				array('id' => 'WPForms_error_message', 'title' => '', 'callback' => 'duplicateKiller_wpforms_settings_callback'),
			),
		),
		'Breakdance_page' => array(
			'title' => 'Breakdance',
			'description_cb' => 'duplicateKiller_breakdance_description',
			'validate_cb' => 'duplicateKiller_breakdance_validate_input',
			'fields' => array(
				array('id' => 'Breakdance_forms', 'title' => '', 'callback' => 'duplicateKiller_breakdance_select_form_tag_callback'),
				array('id' => 'Breakdance_error_message', 'title' => '', 'callback' => 'duplicateKiller_breakdance_settings_callback'),
			),
		),
		'Elementor_page' => array(
			'title' => 'Elementor',
			'description_cb' => 'duplicateKiller_elementor_description',
			'validate_cb' => 'duplicateKiller_elementor_validate_input',
			'fields' => array(
				array('id' => 'Elementor_forms', 'title' => '', 'callback' => 'duplicateKiller_elementor_select_form_tag_callback'),
				array('id' => 'Elementor_error_message', 'title' => '', 'callback' => 'duplicateKiller_elementor_settings_callback'),
			),
		),
		'Formidable_page' => array(
			'title' => 'Formidable',
			'description_cb' => 'duplicateKiller_formidable_description',
			'validate_cb' => 'duplicateKiller_formidable_validate_input',
			'fields' => array(
				array('id' => 'Formidable_forms', 'title' => '', 'callback' => 'duplicateKiller_formidable_select_form_tag_callback'),
				array('id' => 'Formidable_error_message', 'title' => '', 'callback' => 'duplicateKiller_formidable_settings_callback'),
			),
		),
		'NinjaForms_page' => array(
			'title' => 'Formidable',
			'description_cb' => 'duplicateKiller_ninjaforms_description',
			'validate_cb' => 'duplicateKiller_ninjaforms_validate_input',
			'fields' => array(
				array('id' => 'NinjaForms_forms', 'title' => '', 'callback' => 'duplicateKiller_ninjaforms_select_form_tag_callback'),
				array('id' => 'NinjaForms_error_message', 'title' => '', 'callback' => 'duplicateKiller_ninjaforms_settings_callback'),
			),
		),
		'FluentForms_page' => array(
			'title'          => 'Fluent Forms',
			'description_cb' => 'duplicateKiller_fluentforms_description',
			'validate_cb'    => 'duplicateKiller_fluentforms_validate_input',
			'fields'         => array(
				array( 'id' => 'FluentForms_forms', 'title' => '', 'callback' => 'duplicateKiller_fluentforms_select_form_tag_callback' ),
				array( 'id' => 'FluentForms_error_message', 'title' => '', 'callback' => 'duplicateKiller_fluentforms_settings_callback' ),
			),
		),
		'MetForm_page' => array(
			'title'          => 'MetForm',
			'description_cb' => 'duplicateKiller_metform_description',
			'validate_cb'    => 'duplicateKiller_metform_validate_input',
			'fields'         => array(
				array( 'id' => 'MetForm_forms', 'title' => '', 'callback' => 'duplicateKiller_metform_select_form_tag_callback' ),
				array( 'id' => 'MetForm_error_message', 'title' => '', 'callback' => 'duplicateKiller_metform_settings_callback' ),
			),
		),
		'SureForms_page' => array(
			'title'          => 'SureForms',
			'description_cb' => 'duplicateKiller_sureforms_description',
			'validate_cb'    => 'duplicateKiller_sureforms_validate_input',
			'fields'         => array(
				array(
					'id'       => 'SureForms_forms',
					'title'    => '',
					'callback' => 'duplicateKiller_sureforms_select_form_tag_callback',
				),
			),
		),
		'Kadence_page' => array(
			'title'          => 'Kadence Forms',
			'description_cb' => 'duplicateKiller_kadence_description',
			'validate_cb'    => 'duplicateKiller_kadence_validate_input',
			'fields'         => array(
				array(
					'id'       => 'Kadence_forms',
					'title'    => '',
					'callback' => 'duplicateKiller_kadence_select_form_tag_callback',
				),
			),
		),
		'WooCommerce_page' => array(
			'title' => 'WooCommerce',
			'description_cb' => array( 'duplicateKiller_WooCommerce', 'render_section' ),
			'validate_cb'    => '', // settings already registered by class; keep empty here
			'fields' => array(
				array('id' => 'dk_wc_settings', 'title' => '', 'callback' => array( 'duplicateKiller_WooCommerce', 'render_settings_field' )),
			),
		),
		'Pro_page' => array(
			'title' => 'Pro',
			'description_cb' => 'duplicateKiller_pro_plugin',
			'fields' => array(),
		),
	);

	foreach ($settings as $page => $data) {
		add_settings_section(
			$page . '_section',
			'',
			$data['description_cb'],
			$page
		);

		foreach ($data['fields'] as $field) {
			add_settings_field(
				$field['id'],
				$field['title'],
				$field['callback'],
				$page,
				$page . '_section',
				array($page, $field['title'])
			);
		}

		// Înregistrăm doar dacă există funcție de validare
		if (!empty($data['validate_cb'])) {
			register_setting($page, $page, $data['validate_cb']);
		}
	}    
}
/**
 * Frontend footprint.
 *
 * Displays a small HTML comment in page source so developers
 * can identify that Duplicate Killer is active.
 */
add_action( 'wp_footer', 'duplicateKiller_frontend_powered_by_comment', 999 );

function duplicateKiller_frontend_powered_by_comment() {

	if ( is_admin() ) {
		return;
	}

	echo "\n<!-- Duplicate protection powered by Duplicate Killer by VerseLabWP -->\n";
}
/**
 * Display Page
*/

function duplicateKiller_do_settings_sections( $page ) {
	global $wp_settings_sections, $wp_settings_fields;

	if ( ! isset( $wp_settings_sections[ $page ] ) ) {
		return;
	}

	foreach ( (array) $wp_settings_sections[ $page ] as $section ) {
		if ( ! empty( $section['title'] ) && 'WooCommerce_page' !== $page ) {
			echo '<h3>' . esc_html( $section['title'] ) . "</h3>\n";
		}

		if ( $section['callback'] ) {
			call_user_func( $section['callback'], $section );
		}

		if ( ! isset( $wp_settings_fields )         ||
			! isset( $wp_settings_fields[ $page ] ) ||
			! isset( $wp_settings_fields[ $page ][ $section['id'] ] )
		) {
			continue;
		}
		echo '<div class="settings-form-wrapper">';
		duplicateKiller_do_settings_fields( $page, $section['id'] );
		echo '</div>';
	}
}

function duplicateKiller_do_settings_fields( $page, $section ) {
	global $wp_settings_fields;

	if ( ! isset( $wp_settings_fields[ $page ][ $section ] ) ) {
		return;
	}

	foreach ( (array) $wp_settings_fields[ $page ][ $section ] as $field ) {
		if ( 'WooCommerce_page' === $page && 'dk_wc_settings' === ( $field['id'] ?? '' ) ) {
			call_user_func( $field['callback'], $field['args'] );
			continue;
		}

		echo '<div class="dk-settings-form-row flex-tab">';

		echo '<p>';
		if ( ! empty( $field['args']['label_for'] ) ) {
			echo '<label for="' . esc_attr( $field['args']['label_for'] ) . '">' . esc_attr($field['title']) . '</label>';
		} else {
			echo esc_attr($field['title']);
		}

		call_user_func( $field['callback'], $field['args'] );
		echo '</p>';

		echo '</div>';
	}
}
function duplicateKiller_display_page() {
?>
    <div class="wrap">
        <h2><?php esc_html_e('DuplicateKiller','duplicate-killer');?></h2>  
        <?php settings_errors();   
            $allowed_tabs = array(
				'first',
				'second',
				'third',
				'fourth',
				'fifth',
				'sixth',
				'seventh',
				'fluentforms',
				'metform',
				'sureforms',
				'kadence',
				'woocommerce',
				'pro',
				'support',
			);

			$active_tab = 'first';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a UI navigation param (non-destructive).
			if ( isset( $_GET['tab'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a UI navigation param (non-destructive).
				$tab = sanitize_key( wp_unslash( $_GET['tab'] ) );

				if ( in_array( $tab, $allowed_tabs, true ) ) {
					$active_tab = $tab;
				}
			}
			?>
        <h2 class="nav-tab-wrapper">  
            <a href="?page=duplicateKiller&tab=first" class="nav-tab <?php echo esc_attr($active_tab == 'first' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Contact Form 7','duplicate-killer');?>
			</a>  
			<a href="?page=duplicateKiller&tab=second" class="nav-tab <?php echo esc_attr($active_tab == 'second' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Forminator','duplicate-killer');?>
			</a>
			<a href="?page=duplicateKiller&tab=third" class="nav-tab <?php echo esc_attr($active_tab == 'third' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('WPForms Free','duplicate-killer');?></a>
			<a href="?page=duplicateKiller&tab=fourth" class="nav-tab <?php echo esc_attr($active_tab == 'fourth' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Breakdance','duplicate-killer');?></a>
			<a href="?page=duplicateKiller&tab=fifth" class="nav-tab <?php echo esc_attr($active_tab == 'fifth' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Elementor','duplicate-killer');?></a>
			
			<a href="?page=duplicateKiller&tab=sixth" class="nav-tab <?php echo esc_attr($active_tab == 'sixth' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Formidable','duplicate-killer');?></a>
			
			<a href="?page=duplicateKiller&tab=seventh" class="nav-tab <?php echo esc_attr($active_tab == 'seventh' ? 'nav-tab-active' : ''); ?>"><?php esc_html_e('Ninja Forms','duplicate-killer');?></a>
			
			<a href="?page=duplicateKiller&tab=fluentforms" class="nav-tab <?php echo esc_attr( $active_tab === 'fluentforms' ? 'nav-tab-active' : '' ); ?>">
				<?php esc_html_e( 'Fluent Forms', 'duplicate-killer' ); ?>	
			</a>
			
			<a href="?page=duplicateKiller&tab=metform" class="nav-tab <?php echo esc_attr( $active_tab === 'metform' ? 'nav-tab-active' : '' ); ?>">
				<?php esc_html_e( 'MetForm', 'duplicate-killer' ); ?>
			</a>
			
			<a href="?page=duplicateKiller&tab=sureforms" class="nav-tab <?php echo esc_attr( $active_tab === 'sureforms' ? 'nav-tab-active' : '' ); ?>">
				<?php esc_html_e( 'SureForms', 'duplicate-killer' ); ?>
			</a>
			
			<a
				href="?page=duplicateKiller&tab=kadence"
				class="nav-tab dk-nav-tab-new <?php echo esc_attr( $active_tab === 'kadence' ? 'nav-tab-active' : '' ); ?>"
			>
				<?php esc_html_e( 'Kadence Forms', 'duplicate-killer' ); ?>
				<span class="dk-new-badge"><?php esc_html_e( 'New', 'duplicate-killer' ); ?></span>
			</a>
			
			<a href="?page=duplicateKiller&tab=woocommerce" class="nav-tab <?php echo esc_attr($active_tab == 'woocommerce' ? 'nav-tab-active' : ''); ?>">
				<?php esc_html_e('WooCommerce','duplicate-killer'); ?>
			</a>
			<a href="?page=duplicateKiller&tab=pro"
			   class="nav-tab dk-pro-tab <?php echo esc_attr($active_tab == 'pro' ? 'nav-tab-active' : ''); ?>">
			   <?php esc_html_e('PRO','duplicate-killer');?>
			</a>
			<a href="<?php echo esc_url( admin_url('admin.php?page=duplicateKiller_diagnostics') ); ?>" class="nav-tab dk-nav-tab-diagnostics">
				<?php esc_html_e('Diagnostics','duplicate-killer'); ?>
			</a>
        </h2>  
        <form method="post" action="options.php">  
            <?php
			wp_nonce_field('dk_delete_logs', 'dk_nonce' );
            if($active_tab == 'first') {  
                settings_fields('CF7_page');
				duplicateKiller_do_settings_sections('CF7_page');
				submit_button();
            }elseif($active_tab == 'second') {
                settings_fields('Forminator_page');
				duplicateKiller_do_settings_sections('Forminator_page');
				submit_button();
            }elseif($active_tab == 'third') {
                settings_fields('WPForms_page');
				duplicateKiller_do_settings_sections('WPForms_page');
				submit_button();
            }elseif($active_tab == 'fourth') {
                settings_fields('Breakdance_page');
				duplicateKiller_do_settings_sections('Breakdance_page');
				submit_button();	
            }elseif($active_tab == 'fifth') {
                settings_fields('Elementor_page');
				duplicateKiller_do_settings_sections('Elementor_page');
				submit_button();
			}elseif($active_tab == 'sixth') {
                settings_fields('Formidable_page');
				duplicateKiller_do_settings_sections('Formidable_page');
				submit_button();
			}elseif($active_tab == 'seventh') {
                settings_fields('NinjaForms_page');
				duplicateKiller_do_settings_sections('NinjaForms_page');
				submit_button();
			}elseif ( $active_tab === 'fluentforms' ) {
				settings_fields( 'FluentForms_page' );
				duplicateKiller_do_settings_sections( 'FluentForms_page' );
				submit_button();
			} elseif ( $active_tab === 'metform' ) {
				settings_fields( 'MetForm_page' );
				duplicateKiller_do_settings_sections( 'MetForm_page' );
				submit_button();
			} elseif ( $active_tab === 'kadence' ) {
				settings_fields( 'Kadence_page' );
				duplicateKiller_do_settings_sections( 'Kadence_page' );
				submit_button();
			} elseif ( $active_tab === 'sureforms' ) {
				settings_fields( 'SureForms_page' );
				duplicateKiller_do_settings_sections( 'SureForms_page' );
				submit_button();
			} elseif ( $active_tab === 'woocommerce' ) {
				settings_fields( 'WooCommerce_page' );

				echo '<div class="dk-wc-settings">';
				duplicateKiller_do_settings_sections( 'WooCommerce_page' );
				submit_button();
				echo '</div>';
            }elseif($active_tab == 'pro') {
                settings_fields('Pro_page');
				duplicateKiller_do_settings_sections('Pro_page');
            }
            ?>
        </form> 
    </div> 
<?php
}