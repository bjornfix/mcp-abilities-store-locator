<?php
/**
 * Single-field writes through WP Store Locator.
 *
 * @package MCP_Abilities_WPSL
 */

declare( strict_types=1 );

use WPSL\Admin\API\Geocode;
use WPSL\Admin\Core\Notices;
use WPSL\Admin\Utils\Location_Status;
use WPSL\Core\API\Service;
use WPSL\Core\Hours\Service as Hours_Service;
use WPSL\Core\Store\Fields_Manager;

defined( 'ABSPATH' ) || exit;

const MCP_WPSL_PATCH_FIELDS = array( 'city', 'country_iso', 'hours' );

/**
 * Apply explicit WordPress field policies in addition to native store editing.
 *
 * WPSL protects every wpsl_ key from generic metadata writes. The native store
 * editor authorizes the store object and restricts writes to its own fields.
 * Use the same model here without changing generic metadata authorization.
 *
 * @param int    $store_id Store post ID.
 * @param string $key      Known WPSL metadata key.
 * @param string $cap      Requested field operation.
 */
function mcp_wpsl_can_patch_store_field( int $store_id, string $key, string $cap ): bool {
	if ( current_user_can( $cap, $store_id, $key ) ) {
		return true;
	}
	if ( has_filter( "auth_post_meta_{$key}_for_wpsl_stores" )
		|| has_filter( "auth_post_meta_{$key}" )
		|| has_filter( "auth_post_wpsl_stores_meta_{$key}" ) ) {
		return false;
	}

	// With no field policy the additional primitive is the generic metadata gate.
	$required = map_meta_cap( $cap, get_current_user_id(), $store_id, $key );
	foreach ( array_diff( $required, array( $cap ) ) as $permission ) {
		if ( ! current_user_can( $permission ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Save one store field using WPSL's sanitizer and cache service.
 *
 * @param int   $store_id Store post ID.
 * @param array $patch    Validated field patch with an expected old value.
 * @return array
 */
function mcp_wpsl_patch_store_field( int $store_id, array $patch ): array {
	$store = get_post( $store_id );
	if ( ! $store || 'wpsl_stores' !== $store->post_type || ! current_user_can( 'edit_post', $store_id ) ) {
		return array( 'success' => false, 'message' => 'You cannot edit the requested store.' );
	}
	$field = $patch['field'];
	if ( ! in_array( $field, MCP_WPSL_PATCH_FIELDS, true ) ) {
		return array( 'success' => false, 'message' => 'Unsupported store field.' );
	}
	$value = $patch['value'];
	$clear = 'hours' === $field;
	if ( $clear ? null !== $value : ( ! is_string( $value ) || '' === sanitize_text_field( $value ) ) ) {
		return array( 'success' => false, 'message' => 'Supply a non-empty field value, or null to remove saved hours.' );
	}
	if ( 'country_iso' === $field && ! preg_match( '/^[A-Za-z]{2}$/D', $value ) ) {
		return array( 'success' => false, 'message' => 'Supply a two-letter country code.' );
	}

	$key = 'wpsl_' . $field;
	$cap = $clear ? 'delete_post_meta' : 'edit_post_meta';
	if ( ! mcp_wpsl_can_patch_store_field( $store_id, $key, $cap ) ) {
		return array( 'success' => false, 'message' => 'You cannot change this store field.' );
	}

	// A Copy preference can write the same metadata into another language.
	if ( defined( 'WPML_COPY_CUSTOM_FIELD' ) ) {
		$wpml = $GLOBALS['sitepress'] ?? null;
		$copies = ! is_callable( array( $wpml, 'get_custom_fields_translation_settings' ) )
			|| in_array( $key, $wpml->get_custom_fields_translation_settings( WPML_COPY_CUSTOM_FIELD ), true );
		if ( function_exists( 'wpml_resolve_custom_field_preferences' ) ) {
			$preferences = wpml_resolve_custom_field_preferences( array( $key ) );
			$copies = $copies || WPML_COPY_CUSTOM_FIELD === ( $preferences[ $key ] ?? null );
		}
		if ( $copies ) {
			return array( 'success' => false, 'message' => 'WPML does not allow this field to be changed independently.' );
		}
	}

	if ( ! function_exists( 'wpsl_get_service' ) || ! class_exists( Service::class )
		|| ! method_exists( Service::class, 'set_metadata' ) ) {
		return array( 'success' => false, 'message' => 'This version of WP Store Locator has no supported field writer.' );
	}

	$values = get_post_meta( $store_id, $key, false );
	$previous = $values[0] ?? null;
	$value = $clear ? null : sanitize_text_field( $value );
	if ( count( $values ) > 1 || ( $previous !== $patch['expected'] && $previous !== $value ) ) {
		return array( 'success' => false, 'message' => 'Store field no longer matches the expected value. Read the store again.' );
	}

	$cache = wpsl_get_service( 'system_utils' );
	if ( ! is_callable( array( $cache, 'flush_autoload_transients' ) ) ) {
		return array( 'success' => false, 'message' => 'Native store cache invalidation is unavailable.' );
	}
	if ( $previous !== $value ) {
		$settings = wpsl_get_service( 'wpsl_settings' );
		$fields = new class( $settings, $field ) extends Fields_Manager {
			private string $field;

			public function __construct( $settings, string $field ) {
				parent::__construct( $settings );
				$this->field = $field;
			}

			public function get_fields( $args = array( 'only_defaults' => false, 'only_custom' => false ) ) {
				return array_filter(
					array_map( fn( $group ) => array_intersect_key( $group, array( $this->field => true ) ), parent::get_fields( $args ) )
				);
			}
		};
		if ( ! $fields->get_fields() ) {
			return array( 'success' => false, 'message' => 'The field is unavailable in WP Store Locator.' );
		}

		// For explicit removal, leave hours absent so the native writer deletes
		// the field. The normal hours service would inject the editor defaults.
		$hours = $clear ? new class() extends Hours_Service {
			public function __construct() {}

			public function maybe_validate_hours( $args, $post_id = 0 ) {
				return $args;
			}
		} : wpsl_get_service( 'hours' );
		$writer = new Service(
			new Location_Status(),
			new Geocode( new Notices(), $settings ),
			wpsl_get_service( 'location_utils' ),
			$fields,
			$hours,
			wpsl_get_service( 'store_data' )
		);
		$writer->set_metadata( $store_id, $clear ? array() : array( $field => wp_slash( $value ) ) );
		if ( get_post_meta( $store_id, $key, false ) !== ( $clear ? array() : array( $value ) ) ) {
			return array( 'success' => false, 'message' => 'WP Store Locator did not save the requested field value.' );
		}
	}

	$cleared = $cache->flush_autoload_transients();
	return array(
		'success'       => $cleared,
		'store'         => mcp_wpsl_store_response( $store ),
		'cache_cleared' => $cleared,
		'message'       => $cleared ? 'Store field verified and locator cache cleared.' : 'Field verified, but locator cache invalidation failed.',
	);
}
