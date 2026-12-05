<?php
/**
 * Run with wp eval-file in an isolated WordPress instance with WPSL and WPML.
 * Fixtures and preferences are confined to the disposable installation.
 */

use WPML\Core\Component\CustomFieldPreferences\Domain\ElementType;
use WPML\TM\Settings\PreferenceWriter;

if ( 'https://example.test' !== get_option( 'siteurl' ) || ! defined( 'ICL_SITEPRESS_VERSION' ) || '3.1.2' !== WPSL_VERSION_NUM ) {
	throw new RuntimeException( 'The isolated WP Store Locator and WPML fixture is required.' );
}

function require_fixture_result( bool $ok, string $description ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $description );
	}
	echo "PASS: $description\n";
}

$administrator = (int) get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0];
wp_set_current_user( $administrator );
$wpml = $GLOBALS['sitepress'];
$languages = array( 'no', 'en' );
( new WPML_Installation( $GLOBALS['wpdb'], $wpml ) )->set_active_languages( $languages );
$wpml->set_default_language( $languages[0] );
$post_type = 'wpsl_stores';
$element_type = apply_filters( 'wpml_element_type', $post_type );
$wpml->set_setting( 'custom_posts_sync_option', array( $post_type => 1 ), true );
$wpml->set_setting( 'setup_complete', 1, true );
wpml_delete_custom_field_preferences( array( 'wpsl_city', 'wpsl_country_iso', 'wpsl_hours' ) );

$fixture = static function ( string $title, string $body ) use ( $post_type ): int {
	$id = wp_insert_post(
		array(
			'post_type'    => $post_type,
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $body,
			'post_excerpt' => $title,
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	// Seed the fixture as imported records, including unrelated plugin metadata.
	foreach ( array( 'address' => '6 Example Street', 'city' => 'Old Town', 'zip' => '0001', 'lat' => '51.501', 'lng' => '-0.124', 'country_iso' => 'NO', 'featured' => '1' ) as $field => $value ) {
		update_post_meta( $id, 'wpsl_' . $field, $value );
	}
	update_post_meta( $id, 'fixture_other_plugin_field', 'independent value' );
	return $id;
};
$source = $fixture( 'Source-language store', '<p>Independent source content.</p>' );
$translation = $fixture( 'English store', '<p>Independent English content.</p>' );

$wpml->set_element_language_details( $source, $element_type, false, $languages[0] );
$trid = apply_filters( 'wpml_element_trid', null, $source, $element_type );
$wpml->set_element_language_details( $translation, $element_type, $trid, $languages[1], $languages[0] );
$get_pair = static fn() => apply_filters( 'wpml_get_element_translations', array(), $trid, $element_type );
$pair = $get_pair();
require_fixture_result( (int) ( $pair['no']->element_id ?? 0 ) === $source && (int) ( $pair['en']->element_id ?? 0 ) === $translation, 'Native WPML group connects distinct Norwegian and English stores' );

$hours = array( 'monday' => array( '9:00 AM,5:00 PM' ), 'tuesday' => array() );
update_post_meta( $source, 'wpsl_country_iso', 'no' );
update_post_meta( $source, 'wpsl_hours', $hours );
$category = wp_insert_term( wp_generate_uuid4(), 'wpsl_store_category' );
wp_set_object_terms( $source, array( $category['term_id'] ), 'wpsl_store_category' );

$store = static fn( int $id ) => wp_get_ability( 'wpsl/get-store' )->execute( array( 'id' => $id ) )['store'];
$update = static fn( array $input ) => wp_get_ability( 'wpsl/update-store' )->execute( $input );
$patch = static fn( int $id, string $field, $expected, $value ) => $update(
	json_decode( wp_json_encode( array( 'id' => $id, 'field_patch' => compact( 'field', 'expected', 'value' ) ) ), true )
);
$passed = static fn( $result ): bool => is_array( $result ) && ! empty( $result['success'] );
$snapshot = static function ( int $id ): array {
	$meta = get_post_meta( $id );
	ksort( $meta );
	return array(
		'post'  => get_post( $id )->to_array(),
		'link'  => get_permalink( $id ),
		'terms' => wp_get_object_terms( $id, 'wpsl_store_category', array( 'fields' => 'ids' ) ),
		'meta'  => $meta,
	);
};

$source_before = $snapshot( $source );
$translation_before = $snapshot( $translation );
$tertiary = $fixture( 'Store without hours', '<p>Another store.</p>' );
$events = array();
add_action( 'save_post_wpsl_stores', static function () use ( &$events ): void { $events[] = 'store save'; } );
add_filter( 'pre_http_request', static function ( $result ) use ( &$events ) {
	$events[] = 'HTTP request';
	return new WP_Error( 'fixture_offline' );
} );

$cache_service = wpsl_get_service( 'system_utils' );
$cache_key = $cache_service->get_cache_key( 'fixture' );
set_transient( $cache_key, array( 'city' => 'Old Town' ), HOUR_IN_SECONDS );
set_transient( 'wpsl_autoload_99_mcpfixture', 'old', HOUR_IN_SECONDS );
$version = $cache_service->get_cache_version();
require_fixture_result( is_protected_meta( 'wpsl_city', 'post' ) && ! current_user_can( 'edit_post_meta', $source, 'wpsl_city' ), 'Core metadata path remains protected even for the administrator' );

$result = $patch( $source, 'city', 'Old Town', '<b>New Town</b>' );
require_fixture_result( $passed( $result ) && 'New Town' === $store( $source )['meta']['city'], 'Existing ability saves a sanitized city via field_patch' );
$expected_source = $source_before;
$expected_source['meta']['wpsl_city'] = array( 'New Town' );
require_fixture_result( $expected_source === $snapshot( $source ) && $translation_before === $snapshot( $translation ), 'City patch changes only the Norwegian field and preserves the English record' );
wp_cache_flush_runtime();
require_fixture_result( $cache_service->get_cache_version() === $version + 1 && false === get_transient( $cache_key ) && false === get_transient( 'wpsl_autoload_99_mcpfixture' ), 'WPSL refreshes current and legacy locator caches' );

require_fixture_result( ! $passed( $patch( $source, 'city', 'Old Town', 'Wrong Town' ) ), 'Stale expected value is rejected' );
require_fixture_result( $passed( $patch( $source, 'city', 'Old Town', 'New Town' ) ), 'An identical retry verifies the already-saved field' );
require_fixture_result( ! $passed( $update( array( 'id' => $source, 'title' => 'Wrong title', 'field_patch' => array( 'field' => 'city', 'expected' => 'New Town', 'value' => 'Wrong Town' ) ) ) ), 'Mixed field and full-post update is rejected' );
require_fixture_result( ! $passed( $patch( $source, 'country_iso', 'no', 'INVALID' ) ), 'Malformed country code is rejected' );
require_fixture_result( ! $passed( $patch( $source, 'hours', $hours, 'Sunday' ) ), 'New schedules are outside the field patch interface' );

$field_policy = static fn() => false;
add_filter( 'auth_post_meta_wpsl_city_for_wpsl_stores', $field_policy );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ), 'Explicit field policy is respected' );
remove_filter( 'auth_post_meta_wpsl_city_for_wpsl_stores', $field_policy );
$deny = static function ( $caps, $cap, $user_id, $args ) use ( $source ) {
	return 'edit_post_meta' === $cap && $source === ( $args[0] ?? 0 ) ? array( 'do_not_allow' ) : $caps;
};
add_filter( 'map_meta_cap', $deny, 99, 4 );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ), 'Mapped field denial is respected' );
remove_filter( 'map_meta_cap', $deny, 99 );

$subscriber = wp_create_user( 'fixture-' . wp_generate_uuid4(), wp_generate_password() );
( new WP_User( $subscriber ) )->set_role( 'subscriber' );
wp_set_current_user( $subscriber );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ), 'Subscriber has no store write access' );
$editor = new WP_User( $subscriber );
$editor->add_cap( get_post_type_object( $post_type )->cap->edit_posts );
wp_set_current_user( 0 );
wp_set_current_user( $subscriber );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ), 'Store role cannot edit a published store it does not own' );
wp_set_current_user( $administrator );
$block_write = static fn( $check, $id, $key ) => ( $source === $id && 'wpsl_city' === $key ) ? false : $check;
add_filter( 'update_post_metadata', $block_write, 10, 3 );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ), 'A rejected native write is reported' );
remove_filter( 'update_post_metadata', $block_write );

require_fixture_result( $passed( $patch( $source, 'country_iso', 'no', 'NO' ) ), 'Country code is restored with its original case' );
require_fixture_result( $passed( $patch( $source, 'hours', $hours, null ) ) && ! metadata_exists( 'post', $source, 'wpsl_hours' ), 'Native deletion restores actual absence of opening hours' );
$expected_source['meta']['wpsl_country_iso'] = array( 'NO' );
unset( $expected_source['meta']['wpsl_hours'] );
require_fixture_result( $expected_source === $snapshot( $source ) && $translation_before === $snapshot( $translation ), 'Restoration preserves all other fields, post bytes and terms' );

require_fixture_result( $passed( $patch( $translation, 'city', 'Old Town', 'New Town' ) ), 'English store accepts an independent patch' );
$expected_translation = $translation_before;
$expected_translation['meta']['wpsl_city'] = array( 'New Town' );
require_fixture_result( $snapshot( $translation ) === $expected_translation && $snapshot( $source ) === $expected_source && $get_pair() == $pair, 'Both language records keep their own posts and translation links' );
require_fixture_result( $passed( $patch( $tertiary, 'city', 'Old Town', 'New Town' ) ) && ! metadata_exists( 'post', $tertiary, 'wpsl_hours' ), 'City update does not create default hours on a store that had none' );

PreferenceWriter::setModes( ElementType::POST, array( 'wpsl_city' => WPML_COPY_CUSTOM_FIELD ) );
require_fixture_result( in_array( 'wpsl_city', $wpml->get_custom_fields_translation_settings( WPML_COPY_CUSTOM_FIELD ), true ), 'Native WPML Copy preference is active' );
require_fixture_result( ! $passed( $patch( $source, 'city', 'New Town', 'Wrong Town' ) ) && $snapshot( $translation ) === $expected_translation && $snapshot( $source ) === $expected_source, 'Copied WPML fields are rejected before writing either store' );
require_fixture_result( array() === $events, 'Field patches call neither post save hooks nor geocoding or other HTTP requests' );
wpml_delete_custom_field_preferences( array( 'wpsl_city' ) );

// Confirm the existing interface still works with the same explicit field grant.
add_filter( 'auth_post_meta_wpsl_address2_for_wpsl_stores', '__return_true' );
$result = $update( array( 'id' => $tertiary, 'title' => 'Updated store', 'meta' => array( 'address2' => 'Shelf C:\\branch' ) ) );
require_fixture_result( $passed( $result ) && 'Updated store' === get_post( $tertiary )->post_title && 'Shelf C:\\branch' === get_post_meta( $tertiary, 'wpsl_address2', true ), 'Existing post-and-metadata call preserves literal backslashes' );
require_fixture_result( 'store save' === $events[0], 'Existing post update still fires the normal save hook' );
$created = wp_get_ability( 'wpsl/create-store' )->execute( array( 'title' => 'New draft' ) );
require_fixture_result( $passed( $created ) && 'draft' === $created['store']['status'], 'Existing create call still creates a draft' );
