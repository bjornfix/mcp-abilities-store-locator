<?php
/** Run with wp eval-file on a test installation. Only the native search cache is cleared. */

if ( ! defined( 'ABSPATH' ) || ! function_exists( 'wpsl_show_all_results' ) ) {
	throw new RuntimeException( 'WP Store Locator with per-template dimensions is required.' );
}
$manager = wpsl_get_service( 'wpsl_settings' );
$cache   = wpsl_get_service( 'system_utils' );
$check   = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS: $label\n";
};
$run = static fn( $name, $input = array() ) => wp_get_ability( 'wpsl/' . $name )->execute( $input );
wp_set_current_user( 0 );
$check( is_wp_error( $run( 'clear-transients' ) ) && is_wp_error( $run( 'get-status' ) ), 'Guests cannot change the cache or inspect settings' );
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0] );

// Keep settings in this request. The native manager verifies unchanged writes by reading the option.
$fixture = array(
	'wpsl_settings' => array( 'search_radius' => '42' ),
	'wpsl_search' => array( 'search_radius' => '3,[4],5', 'search_method' => 'name', 'radius_dropdown' => 1 ),
	'wpsl_appearance' => array( 'template_id' => 'default' ),
	'wpsl_map' => array( 'start_name' => 'Example' ),
	'wpsl_ux' => array( 'direction_redirect' => 0, 'listing_below_no_scroll' => 1 ),
	'wpsl_api' => array( 'active_map_service' => 'osm', 'gmaps_server_key' => 'example-key', 'openrouteservice_key' => 'example-key' ),
	'wpsl_valid_openrouteservice_key' => '1',
);
$reject = false;
$read   = static function ( $default, $name ) use ( &$fixture ) {
	return $fixture[ $name ];
};
$write = static function ( $value, $old, $name ) use ( &$fixture, &$reject ) {
	if ( ! $reject ) {
		$fixture[ $name ] = $value;
	}
	return $old;
};
foreach ( array_keys( $fixture ) as $name ) {
	add_filter( 'pre_option_' . $name, $read, 10, 2 );
	add_filter( 'pre_update_option_' . $name, $write, 10, 3 );
}
$manager->clear_cache();
try {
	$initial = $fixture;
	$key     = $cache->get_cache_key( 'test' );
	$status  = $run( 'get-status' )['settings'];
	$check( '3,[4],5' === $status['search_radius'], 'Status reads the active search group' );
	$check( $status['openrouteservice_key_valid'] && $status['api_server_key_configured'] && ! str_contains( wp_json_encode( $status ), 'example-key' ), 'Native route status without credentials' );
	$fixture['wpsl_valid_openrouteservice_key'] = '0';
	$check( false === $run( 'get-status' )['settings']['openrouteservice_key_valid'], 'Changed key status is read from WordPress' );
	$fixture['wpsl_valid_openrouteservice_key'] = '1';
	$input   = array( 'settings' => array( 'search_radius' => '1,[2],3', 'start_name' => 'Example City', 'unsupported' => 'value' ) );
	$preview = $run( 'update-settings', $input + array( 'dry_run' => true ) );
	$check( $preview['success'] && array( 'unsupported' ) === $preview['skipped'] && $initial === $fixture && $key === $cache->get_cache_key( 'test' ), 'Dry run changes neither settings nor cache' );
	$reject = true;
	$result = $run( 'update-settings', $input );
	$check( false === $result['success'] && $initial === $fixture && $key === $cache->get_cache_key( 'test' ), 'Rejected write cannot report success' );
	$reject = false;
	$result = $run( 'update-settings', $input );
	$check( $result['success'] && '1,[2],3' === wpsl_settings( 'search', 'search_radius' ) && 'Example City' === wpsl_settings( 'map', 'start_name' ), 'Settings saved across two groups' );
	$check( array_replace( $initial['wpsl_search'], array( 'search_radius' => '1,[2],3' ) ) === $fixture['wpsl_search'] && $initial['wpsl_settings'] === $fixture['wpsl_settings'], 'No saved defaults, search overrides or legacy writes' );
	$check( $key !== $cache->get_cache_key( 'test' ), 'A settings change invalidates cached searches' );
	$result = $run( 'set-template', array( 'template_id' => 'horizontal', 'listing_below_no_scroll' => true ) );
	$check( $result['success'] && 'horizontal' === wpsl_get_active_template()['id'] && 'all' === wpsl_settings( 'appearance', 'dimensions.horizontal.results_height_mode' ) && ! wpsl_settings( 'ux', 'listing_below_no_scroll' ), 'Template activation takes over from a migrated checkbox' );
	$result = $run( 'update-settings', array( 'settings' => array( 'listing_below_no_scroll' => false, 'height' => 543, 'template_id' => 'vertical' ) ) );
	$check( $result['success'] && 543 === wpsl_settings( 'appearance', 'dimensions.vertical.sl_height' ) && ! wpsl_show_all_results( wpsl_settings( 'appearance', 'dimensions' ) ), 'Height follows the requested template and scrolling is restored' );
	$key    = $cache->get_cache_key( 'test' );
	$result = $run( 'clear-transients' );
	$check( $result['success'] && 1 === $result['deleted'] && $key !== $cache->get_cache_key( 'test' ), 'Explicit clear changes the native cache key' );
} finally {
	foreach ( array_keys( $fixture ) as $name ) {
		remove_filter( 'pre_option_' . $name, $read );
		remove_filter( 'pre_update_option_' . $name, $write );
	}
	$manager->clear_cache();
}
