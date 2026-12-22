<?php
/**
 * TW Smart Collections: REST API for the TWeb sync.
 *
 * Namespace: wc-tw-smart-collections/v1
 * The "wc-" prefix is deliberate: WooCommerce accepts its REST API keys
 * (consumer key + secret) on routes that start with "wc/" or "wc-", so TWeb can
 * use one WooCommerce key for products and for these endpoints.
 *
 * See API-SPEC.md for the contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TWSC_REST_NS', 'wc-tw-smart-collections/v1' );
define( 'TWSC_EXTERNAL_META', '_twsc_external_id' );   // term meta: TWeb's id for the collection
define( 'TWSC_IMAGE_SRC_META', '_twsc_image_source' ); // term meta: last image URL we downloaded
define( 'TWSC_ASYNC_HOOK', 'twsc_apply_rule_async' );
define( 'TWSC_APPLY_SYNC_LIMIT', 500 );                // max products re-checked inline
define( 'TWSC_APPLY_CHUNK', 200 );                     // products per background run
define( 'TWSC_BULK_LIMIT', 50 );

/* -------------------------------------------------------------------------
 * is_model term meta (owned by the plugin so the API does not depend on the
 * active theme). The theme registers the same key; register only if missing.
 * ---------------------------------------------------------------------- */
add_action( 'init', function () {
	if ( function_exists( 'registered_meta_key_exists' ) && registered_meta_key_exists( 'term', 'is_model', 'product_cat' ) ) {
		return;
	}
	register_term_meta( 'product_cat', 'is_model', array(
		'single'            => true,
		'type'              => 'boolean',
		'show_in_rest'      => true,
		'sanitize_callback' => 'rest_sanitize_boolean',
		'auth_callback'     => static function () {
			return current_user_can( 'manage_product_terms' );
		},
	) );
}, 20 );

/* -------------------------------------------------------------------------
 * Routes
 * ---------------------------------------------------------------------- */
add_action( 'rest_api_init', function () {
	$perm = 'twsc_rest_permission';
	$id   = '(?P<external_id>[A-Za-z0-9_.:\-]{1,100})';

	// Registered before the item route so "bulk" is never read as an external id.
	register_rest_route( TWSC_REST_NS, '/collections/bulk', array(
		'methods'             => 'POST',
		'callback'            => 'twsc_rest_bulk',
		'permission_callback' => $perm,
	) );

	register_rest_route( TWSC_REST_NS, '/collections', array(
		'methods'             => 'GET',
		'callback'            => 'twsc_rest_list',
		'permission_callback' => $perm,
		'args'                => array(
			'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			'per_page' => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 100 ),
			'is_model' => array( 'type' => 'boolean' ),
		),
	) );

	register_rest_route( TWSC_REST_NS, '/collections/' . $id, array(
		array(
			'methods'             => 'PUT,PATCH',
			'callback'            => 'twsc_rest_upsert',
			'permission_callback' => $perm,
		),
		array(
			'methods'             => 'GET',
			'callback'            => 'twsc_rest_get',
			'permission_callback' => $perm,
		),
		array(
			'methods'             => 'DELETE',
			'callback'            => 'twsc_rest_delete',
			'permission_callback' => $perm,
			'args'                => array(
				'delete_category' => array( 'type' => 'boolean', 'default' => false ),
			),
		),
	) );

	register_rest_route( TWSC_REST_NS, '/sync', array(
		'methods'             => 'POST',
		'callback'            => 'twsc_rest_sync',
		'permission_callback' => $perm,
	) );

	register_rest_route( TWSC_REST_NS, '/units/link', array(
		'methods'             => 'POST',
		'callback'            => 'twsc_rest_units_link',
		'permission_callback' => $perm,
	) );
} );

function twsc_rest_permission() {
	if ( current_user_can( 'manage_woocommerce' ) ) {
		return true;
	}
	return new WP_Error(
		'twsc_forbidden',
		__( 'You need the manage_woocommerce capability to use this endpoint.', 'tw-smart-collections' ),
		array( 'status' => rest_authorization_required_code() )
	);
}

function twsc_error( $code, $message, $status = 400, $extra = array() ) {
	return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
}

function twsc_request_body( WP_REST_Request $request ) {
	$body = $request->get_json_params();
	if ( ! is_array( $body ) ) {
		$body = $request->get_body_params();
	}
	return is_array( $body ) ? $body : array();
}

/* -------------------------------------------------------------------------
 * Lookup helpers
 * ---------------------------------------------------------------------- */
function twsc_find_term_by_external_id( $external_id ) {
	$terms = get_terms( array(
		'taxonomy'   => 'product_cat',
		'hide_empty' => false,
		'number'     => 1,
		'meta_query' => array( array( 'key' => TWSC_EXTERNAL_META, 'value' => $external_id ) ),
	) );
	if ( is_wp_error( $terms ) || empty( $terms ) ) {
		return null;
	}
	return $terms[0];
}

function twsc_find_set_by_term( $term_id ) {
	foreach ( twsc_get_rulesets() as $set ) {
		if ( (int) ( $set['term_id'] ?? 0 ) === (int) $term_id ) {
			return $set;
		}
	}
	return null;
}

/** Find a term by name, then by slug (both case-insensitive in practice). */
function twsc_find_term_loose( $value, $taxonomy ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return null;
	}
	$term = get_term_by( 'name', $value, $taxonomy );
	if ( ! $term ) {
		$term = get_term_by( 'slug', sanitize_title( $value ), $taxonomy );
	}
	return ( $term && ! is_wp_error( $term ) ) ? $term : null;
}

function twsc_ensure_tag( $name ) {
	$term = twsc_find_term_loose( $name, 'product_tag' );
	if ( $term ) {
		return $term;
	}
	$inserted = wp_insert_term( $name, 'product_tag' );
	if ( is_wp_error( $inserted ) ) {
		$existing_id = $inserted->get_error_data( 'term_exists' );
		if ( $existing_id ) {
			$term = get_term( (int) $existing_id, 'product_tag' );
			return ( $term && ! is_wp_error( $term ) ) ? $term : null;
		}
		return null;
	}
	$term = get_term( (int) $inserted['term_id'], 'product_tag' );
	return ( $term && ! is_wp_error( $term ) ) ? $term : null;
}

/** The tag a rule is built around: the first "tag equals X" condition. */
function twsc_rule_tag_condition( $conditions ) {
	foreach ( (array) $conditions as $c ) {
		if ( 'tag' === ( $c['attribute'] ?? '' ) && 'eq' === ( $c['operator'] ?? '' ) && '' !== trim( (string) ( $c['value'] ?? '' ) ) ) {
			return $c;
		}
	}
	return null;
}

/* -------------------------------------------------------------------------
 * Rule parsing and validation
 * ---------------------------------------------------------------------- */

/**
 * @return array|WP_Error|null null when the payload carries no rule.
 */
function twsc_parse_rule( array $data ) {
	$has_tag  = array_key_exists( 'model_tag', $data );
	$has_cond = array_key_exists( 'conditions', $data );

	if ( $has_tag && $has_cond ) {
		return twsc_error( 'twsc_ambiguous_rule', 'Send either model_tag or conditions, not both.' );
	}

	if ( $has_tag ) {
		$tag = is_string( $data['model_tag'] ) ? trim( sanitize_text_field( $data['model_tag'] ) ) : '';
		if ( '' === $tag ) {
			return twsc_error( 'twsc_invalid_rule', 'model_tag must be a non-empty string.' );
		}
		return array( array( 'attribute' => 'tag', 'operator' => 'eq', 'value' => $tag ) );
	}

	if ( ! $has_cond ) {
		return null;
	}

	if ( ! is_array( $data['conditions'] ) || empty( $data['conditions'] ) || count( $data['conditions'] ) > 20 ) {
		return twsc_error( 'twsc_invalid_rule', 'conditions must be an array of 1 to 20 items.' );
	}

	$attrs      = twsc_attributes();
	$conditions = array();
	foreach ( array_values( $data['conditions'] ) as $i => $c ) {
		if ( ! is_array( $c ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i] must be an object." );
		}
		$attr = sanitize_key( $c['attribute'] ?? '' );
		if ( ! isset( $attrs[ $attr ] ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].attribute '" . esc_html( (string) ( $c['attribute'] ?? '' ) ) . "' is not supported.", 400, array( 'allowed' => array_keys( $attrs ) ) );
		}
		$type = $attrs[ $attr ]['type'];
		$op   = sanitize_key( $c['operator'] ?? '' );
		$ops  = twsc_operators_for( $type );
		if ( ! isset( $ops[ $op ] ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].operator '$op' is not valid for $attr.", 400, array( 'allowed' => array_keys( $ops ) ) );
		}
		if ( ! isset( $c['value'] ) || ! is_scalar( $c['value'] ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].value is required." );
		}
		$value = trim( sanitize_text_field( (string) $c['value'] ) );
		if ( '' === $value ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].value must not be empty." );
		}
		if ( 'number' === $type && ! is_numeric( $value ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].value must be a number for $attr." );
		}
		if ( 'select' === $type && isset( $attrs[ $attr ]['options'] ) && ! isset( $attrs[ $attr ]['options'][ $value ] ) ) {
			return twsc_error( 'twsc_invalid_rule', "conditions[$i].value '$value' is not valid for $attr.", 400, array( 'allowed' => array_keys( $attrs[ $attr ]['options'] ) ) );
		}
		$conditions[] = array( 'attribute' => $attr, 'operator' => $op, 'value' => $value );
	}
	return $conditions;
}

function twsc_save_set_for_term( $term_id, $title, $match, $conditions ) {
	$sets  = twsc_get_rulesets();
	$found = false;
	foreach ( $sets as $i => $set ) {
		if ( (int) ( $set['term_id'] ?? 0 ) === (int) $term_id ) {
			$sets[ $i ] = array(
				'id'         => $set['id'],
				'title'      => $title,
				'term_id'    => (int) $term_id,
				'match'      => $match,
				'conditions' => $conditions,
			);
			$found = true;
			break;
		}
	}
	if ( ! $found ) {
		$sets[] = array(
			'id'         => 'set_' . wp_generate_uuid4(),
			'title'      => $title,
			'term_id'    => (int) $term_id,
			'match'      => $match,
			'conditions' => $conditions,
		);
	}
	twsc_save_rulesets( $sets );
}

/* -------------------------------------------------------------------------
 * Applying a rule (only the products it can affect, never the whole catalog
 * unless the rule cannot be narrowed)
 * ---------------------------------------------------------------------- */
function twsc_rule_candidate_ids( $set ) {
	$ids        = array();
	$conditions = (array) ( $set['conditions'] ?? array() );
	$narrowable = ( 'any' !== ( $set['match'] ?? 'all' ) ) || 1 === count( $conditions );
	$tag_cond   = $narrowable ? twsc_rule_tag_condition( $conditions ) : null;
	$statuses   = array( 'publish', 'draft', 'pending', 'private' );

	if ( $tag_cond ) {
		$tag = twsc_find_term_loose( $tag_cond['value'], 'product_tag' );
		if ( $tag ) {
			$ids = array_merge( $ids, get_posts( array(
				'post_type'      => 'product',
				'post_status'    => $statuses,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'tax_query'      => array( array( 'taxonomy' => 'product_tag', 'field' => 'term_id', 'terms' => array( (int) $tag->term_id ) ) ),
			) ) );
		}
	} else {
		$ids = array_merge( $ids, get_posts( array(
			'post_type'      => 'product',
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) ) );
	}

	// Products already in the category must be re-checked too (they may need to leave).
	if ( ! empty( $set['term_id'] ) ) {
		$ids = array_merge( $ids, get_posts( array(
			'post_type'      => 'product',
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'tax_query'      => array( array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array( (int) $set['term_id'] ), 'include_children' => false ) ),
		) ) );
	}

	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}

/**
 * @return string 'sync' (done now) or 'async' (queued).
 */
function twsc_apply_rule( $set, $mode = 'async' ) {
	$ids = twsc_rule_candidate_ids( $set );
	if ( empty( $ids ) ) {
		return 'sync';
	}

	if ( 'sync' === $mode && count( $ids ) <= TWSC_APPLY_SYNC_LIMIT ) {
		foreach ( $ids as $pid ) {
			twsc_sync_product( $pid );
		}
		return 'sync';
	}

	$token = wp_generate_password( 12, false );
	set_transient( 'twsc_job_' . $token, $ids, HOUR_IN_SECONDS );
	wp_schedule_single_event( time() + 2, TWSC_ASYNC_HOOK, array( $token, 0 ) );
	if ( function_exists( 'spawn_cron' ) ) {
		spawn_cron();
	}
	return 'async';
}

add_action( TWSC_ASYNC_HOOK, function ( $token, $offset ) {
	$ids = get_transient( 'twsc_job_' . $token );
	if ( ! is_array( $ids ) ) {
		return;
	}
	$offset = (int) $offset;
	foreach ( array_slice( $ids, $offset, TWSC_APPLY_CHUNK ) as $pid ) {
		twsc_sync_product( $pid );
	}
	$next = $offset + TWSC_APPLY_CHUNK;
	if ( $next < count( $ids ) ) {
		wp_schedule_single_event( time() + 2, TWSC_ASYNC_HOOK, array( $token, $next ) );
	} else {
		delete_transient( 'twsc_job_' . $token );
	}
}, 10, 2 );

/* -------------------------------------------------------------------------
 * Category image (downloaded once per URL)
 * ---------------------------------------------------------------------- */
function twsc_set_term_image( $term_id, $url, &$warnings ) {
	if ( null === $url ) {
		delete_term_meta( $term_id, 'thumbnail_id' );
		delete_term_meta( $term_id, TWSC_IMAGE_SRC_META );
		return;
	}
	if ( ! is_string( $url ) || '' === trim( $url ) ) {
		return;
	}

	$url = esc_url_raw( trim( $url ) );
	if ( ! $url || ! wp_http_validate_url( $url ) ) {
		$warnings[] = 'image_url was ignored: it is not a valid, reachable http(s) URL.';
		return;
	}

	$thumb = (int) get_term_meta( $term_id, 'thumbnail_id', true );
	if ( $thumb && get_post( $thumb ) && get_term_meta( $term_id, TWSC_IMAGE_SRC_META, true ) === $url ) {
		return; // already downloaded
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$tmp = download_url( $url, 30 );
	if ( is_wp_error( $tmp ) ) {
		$warnings[] = 'image_url could not be downloaded: ' . $tmp->get_error_message();
		return;
	}

	$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : false;
	$exts = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' );
	if ( ! $mime || ! isset( $exts[ $mime ] ) ) {
		@unlink( $tmp );
		$warnings[] = 'image_url was ignored: it is not a JPEG, PNG, GIF or WebP image.';
		return;
	}

	$name = sanitize_file_name( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
	$name = ( '' !== $name ? $name : 'collection' ) . '.' . $exts[ $mime ];

	$attachment_id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0 );
	if ( is_wp_error( $attachment_id ) ) {
		@unlink( $tmp );
		$warnings[] = 'image_url could not be saved: ' . $attachment_id->get_error_message();
		return;
	}

	update_term_meta( $term_id, 'thumbnail_id', (int) $attachment_id );
	update_term_meta( $term_id, TWSC_IMAGE_SRC_META, $url );
}

/* -------------------------------------------------------------------------
 * Response shape
 * ---------------------------------------------------------------------- */
function twsc_collection_payload( $term, $set ) {
	$term  = get_term( (int) $term->term_id, 'product_cat' ); // fresh counts
	$link  = get_term_link( $term );
	$thumb = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
	$tag   = null;
	if ( $set ) {
		$cond = twsc_rule_tag_condition( $set['conditions'] );
		$t    = $cond ? twsc_find_term_loose( $cond['value'], 'product_tag' ) : null;
		if ( $t ) {
			$tag = array( 'id' => (int) $t->term_id, 'name' => $t->name, 'slug' => $t->slug );
		}
	}

	return array(
		'external_id'   => (string) get_term_meta( $term->term_id, TWSC_EXTERNAL_META, true ),
		'term_id'       => (int) $term->term_id,
		'slug'          => $term->slug,
		'url'           => is_wp_error( $link ) ? '' : $link,
		'title'         => $term->name,
		'description'   => $term->description,
		'is_model'      => (bool) get_term_meta( $term->term_id, 'is_model', true ),
		'image_url'     => $thumb ? ( wp_get_attachment_url( $thumb ) ?: null ) : null,
		'match'         => $set ? $set['match'] : null,
		'conditions'    => $set ? array_values( $set['conditions'] ) : array(),
		'tag'           => $tag,
		'product_count' => (int) $term->count,
	);
}

/* -------------------------------------------------------------------------
 * Upsert (shared by the single and bulk endpoints)
 * ---------------------------------------------------------------------- */

/** @return array|WP_Error payload + created/adopted/apply/status/warnings */
function twsc_upsert_collection( $external_id, array $data ) {
	if ( 'bulk' === $external_id ) {
		return twsc_error( 'twsc_invalid_external_id', "'bulk' is reserved and cannot be used as an external id." );
	}

	$warnings = array();
	$term     = twsc_find_term_by_external_id( $external_id );
	$set      = $term ? twsc_find_set_by_term( $term->term_id ) : null;
	$title    = array_key_exists( 'title', $data ) && is_string( $data['title'] ) ? trim( sanitize_text_field( $data['title'] ) ) : '';
	$new_cond = twsc_parse_rule( $data );
	if ( is_wp_error( $new_cond ) ) {
		return $new_cond;
	}

	$match = $set ? $set['match'] : 'all';
	if ( array_key_exists( 'match', $data ) ) {
		if ( ! in_array( $data['match'], array( 'all', 'any' ), true ) ) {
			return twsc_error( 'twsc_invalid_rule', "match must be 'all' or 'any'." );
		}
		$match = $data['match'];
	}
	$conditions = null !== $new_cond ? $new_cond : ( $set ? $set['conditions'] : null );

	if ( ! $term && '' === $title ) {
		return twsc_error( 'twsc_missing_title', 'title is required when creating a collection.' );
	}
	if ( null === $conditions ) {
		return twsc_error( 'twsc_missing_rule', 'Send model_tag or conditions: this collection has no rule yet.' );
	}

	$created = ! $set; // new to the plugin (even if the category already existed)
	$adopted = false;

	if ( ! $term ) {
		$slug     = ! empty( $data['slug'] ) && is_string( $data['slug'] ) ? sanitize_title( $data['slug'] ) : sanitize_title( $title );
		$existing = get_term_by( 'slug', $slug, 'product_cat' );
		if ( ! $existing ) {
			$existing = get_term_by( 'name', $title, 'product_cat' );
		}

		if ( $existing && ! is_wp_error( $existing ) ) {
			$owner = (string) get_term_meta( $existing->term_id, TWSC_EXTERNAL_META, true );
			if ( '' !== $owner && $owner !== $external_id ) {
				return twsc_error( 'twsc_external_id_conflict', "Category '{$existing->name}' already belongs to external_id '$owner'.", 409 );
			}
			if ( empty( $data['adopt_existing'] ) ) {
				return twsc_error( 'category_exists', "A category named '{$existing->name}' already exists. Send adopt_existing: true to attach this collection to it.", 409, array( 'term_id' => (int) $existing->term_id ) );
			}
			$term    = $existing;
			$adopted = true;
		} else {
			$args     = array( 'slug' => $slug );
			$inserted = wp_insert_term( $title, 'product_cat', $args );
			if ( is_wp_error( $inserted ) ) {
				$status = 'term_exists' === $inserted->get_error_code() ? 409 : 500;
				return twsc_error( 'term_exists' === $inserted->get_error_code() ? 'category_exists' : 'twsc_category_failed', $inserted->get_error_message(), $status );
			}
			$term = get_term( (int) $inserted['term_id'], 'product_cat' );
		}
		update_term_meta( $term->term_id, TWSC_EXTERNAL_META, $external_id );
	}

	// Update name / slug / description when sent.
	$update = array();
	if ( '' !== $title && $title !== $term->name ) {
		$update['name'] = $title;
	}
	if ( ! empty( $data['slug'] ) && is_string( $data['slug'] ) && sanitize_title( $data['slug'] ) !== $term->slug ) {
		$update['slug'] = sanitize_title( $data['slug'] );
	}
	if ( array_key_exists( 'description', $data ) && is_string( $data['description'] ) && $data['description'] !== $term->description ) {
		$update['description'] = wp_kses_post( $data['description'] );
	}
	if ( $update ) {
		$updated = wp_update_term( $term->term_id, 'product_cat', $update );
		if ( is_wp_error( $updated ) ) {
			$status = 'duplicate_term_slug' === $updated->get_error_code() || 'term_exists' === $updated->get_error_code() ? 409 : 500;
			return twsc_error( 'twsc_category_failed', $updated->get_error_message(), $status );
		}
		$term = get_term( (int) $term->term_id, 'product_cat' );
	}

	// is_model flag (stored like the theme's category form: '1' / '0').
	if ( array_key_exists( 'is_model', $data ) ) {
		update_term_meta( $term->term_id, 'is_model', rest_sanitize_boolean( $data['is_model'] ) ? '1' : '0' );
	} elseif ( $created && '' === (string) get_term_meta( $term->term_id, 'is_model', true ) ) {
		update_term_meta( $term->term_id, 'is_model', '0' );
	}

	// Image: omitted = unchanged, null = remove, string = download once per URL.
	if ( array_key_exists( 'image_url', $data ) ) {
		twsc_set_term_image( $term->term_id, $data['image_url'], $warnings );
	}

	// Rule.
	$rule_changed = ! $set || $set['match'] !== $match || wp_json_encode( array_values( $set['conditions'] ) ) !== wp_json_encode( array_values( $conditions ) );
	$tag_cond     = twsc_rule_tag_condition( $conditions );
	if ( $tag_cond ) {
		twsc_ensure_tag( $tag_cond['value'] );
	}
	twsc_save_set_for_term( $term->term_id, $term->name, $match, $conditions );
	$set = twsc_find_set_by_term( $term->term_id );

	$apply = 'none';
	if ( $rule_changed ) {
		$mode  = ( isset( $data['apply'] ) && 'sync' === $data['apply'] ) ? 'sync' : 'async';
		$apply = twsc_apply_rule( $set, $mode );
	}

	return array(
		'collection' => array_merge(
			twsc_collection_payload( $term, $set ),
			array( 'created' => $created, 'adopted' => $adopted, 'apply' => $apply )
		),
		'status'     => $created ? 201 : 200,
		'warnings'   => $warnings,
	);
}

function twsc_rest_upsert( WP_REST_Request $request ) {
	$result = twsc_upsert_collection( (string) $request['external_id'], twsc_request_body( $request ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$body = $result['collection'];
	if ( $result['warnings'] ) {
		$body['warnings'] = $result['warnings'];
	}
	return new WP_REST_Response( $body, $result['status'] );
}

function twsc_rest_bulk( WP_REST_Request $request ) {
	$body  = twsc_request_body( $request );
	$items = $body['collections'] ?? null;
	if ( ! is_array( $items ) || empty( $items ) ) {
		return twsc_error( 'twsc_invalid_bulk', 'collections must be a non-empty array.' );
	}
	if ( count( $items ) > TWSC_BULK_LIMIT ) {
		return twsc_error( 'twsc_bulk_too_large', 'A bulk request can contain at most ' . TWSC_BULK_LIMIT . ' collections.' );
	}

	$results = array();
	$failed  = false;
	foreach ( array_values( $items ) as $i => $item ) {
		$ext = is_array( $item ) && isset( $item['external_id'] ) && is_string( $item['external_id'] ) ? $item['external_id'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9_.:\-]{1,100}$/', $ext ) ) {
			$results[] = array( 'index' => $i, 'external_id' => $ext, 'status' => 400, 'code' => 'twsc_invalid_external_id', 'message' => 'external_id is required (letters, numbers, _ . : -, max 100).' );
			$failed    = true;
			continue;
		}
		$result = twsc_upsert_collection( $ext, $item );
		if ( is_wp_error( $result ) ) {
			$data      = $result->get_error_data();
			$results[] = array( 'index' => $i, 'external_id' => $ext, 'status' => (int) ( $data['status'] ?? 400 ), 'code' => $result->get_error_code(), 'message' => $result->get_error_message() );
			$failed    = true;
			continue;
		}
		$c         = $result['collection'];
		$row       = array( 'index' => $i, 'external_id' => $ext, 'status' => $result['status'], 'term_id' => $c['term_id'], 'slug' => $c['slug'], 'apply' => $c['apply'] );
		if ( $result['warnings'] ) {
			$row['warnings'] = $result['warnings'];
		}
		$results[] = $row;
	}

	return new WP_REST_Response( array( 'results' => $results ), $failed ? 207 : 200 );
}

/* -------------------------------------------------------------------------
 * Read / list / delete
 * ---------------------------------------------------------------------- */
function twsc_rest_get( WP_REST_Request $request ) {
	$term = twsc_find_term_by_external_id( (string) $request['external_id'] );
	$set  = $term ? twsc_find_set_by_term( $term->term_id ) : null;
	if ( ! $term || ! $set ) {
		return twsc_error( 'twsc_not_found', 'No smart collection with this external_id.', 404 );
	}
	return new WP_REST_Response( twsc_collection_payload( $term, $set ), 200 );
}

function twsc_rest_list( WP_REST_Request $request ) {
	$page     = max( 1, (int) $request['page'] );
	$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
	$filter   = $request->has_param( 'is_model' ) ? rest_sanitize_boolean( $request['is_model'] ) : null;

	$rows = array();
	foreach ( twsc_get_rulesets() as $set ) {
		$term = get_term( (int) ( $set['term_id'] ?? 0 ), 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			continue;
		}
		if ( null !== $filter && (bool) get_term_meta( $term->term_id, 'is_model', true ) !== $filter ) {
			continue;
		}
		$rows[] = array( $term, $set );
	}

	$total = count( $rows );
	$slice = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
	$items = array();
	foreach ( $slice as $row ) {
		$items[] = twsc_collection_payload( $row[0], $row[1] );
	}

	$response = new WP_REST_Response( $items, 200 );
	$response->header( 'X-WP-Total', $total );
	$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );
	return $response;
}

function twsc_rest_delete( WP_REST_Request $request ) {
	$term = twsc_find_term_by_external_id( (string) $request['external_id'] );
	$set  = $term ? twsc_find_set_by_term( $term->term_id ) : null;
	if ( ! $term || ! $set ) {
		return twsc_error( 'twsc_not_found', 'No smart collection with this external_id.', 404 );
	}

	$remaining = array_filter( twsc_get_rulesets(), function ( $s ) use ( $term ) {
		return (int) ( $s['term_id'] ?? 0 ) !== (int) $term->term_id;
	} );
	twsc_save_rulesets( $remaining );

	$category_deleted = false;
	if ( rest_sanitize_boolean( $request['delete_category'] ) ) {
		$deleted          = wp_delete_term( (int) $term->term_id, 'product_cat' );
		$category_deleted = ( true === $deleted );
	}

	return new WP_REST_Response( array(
		'external_id'      => (string) $request['external_id'],
		'rule_deleted'     => true,
		'category_deleted' => $category_deleted,
		'term_id'          => (int) $term->term_id,
	), 200 );
}

/* -------------------------------------------------------------------------
 * Re-evaluate
 * ---------------------------------------------------------------------- */
function twsc_rest_sync( WP_REST_Request $request ) {
	$body = twsc_request_body( $request );
	$ids  = $body['external_ids'] ?? array();

	if ( empty( $ids ) ) {
		wp_schedule_single_event( time() + 2, TWSC_CRON_HOOK );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		return new WP_REST_Response( array( 'queued' => 'all', 'not_found' => array() ), 202 );
	}
	if ( ! is_array( $ids ) ) {
		return twsc_error( 'twsc_invalid_sync', 'external_ids must be an array of strings.' );
	}

	$queued    = array();
	$not_found = array();
	foreach ( $ids as $ext ) {
		$ext  = is_string( $ext ) ? $ext : '';
		$term = $ext ? twsc_find_term_by_external_id( $ext ) : null;
		$set  = $term ? twsc_find_set_by_term( $term->term_id ) : null;
		if ( ! $set ) {
			$not_found[] = $ext;
			continue;
		}
		twsc_apply_rule( $set, 'async' );
		$queued[] = $ext;
	}

	return new WP_REST_Response( array( 'queued' => $queued, 'not_found' => $not_found ), 202 );
}

/* -------------------------------------------------------------------------
 * Link units to a parent by SKU
 * ---------------------------------------------------------------------- */
function twsc_sku_to_product_id( $sku ) {
	$sku = trim( (string) $sku );
	if ( '' === $sku ) {
		return 0;
	}
	$id = (int) wc_get_product_id_by_sku( $sku );
	if ( ! $id ) {
		return 0;
	}
	$product = wc_get_product( $id );
	// Variations share the SKU lookup; only real products can be parents or units.
	return ( $product && ! $product->is_type( 'variation' ) ) ? $id : 0;
}

function twsc_rest_units_link( WP_REST_Request $request ) {
	$body       = twsc_request_body( $request );
	$parent_sku = isset( $body['parent_sku'] ) && is_string( $body['parent_sku'] ) ? trim( $body['parent_sku'] ) : '';
	$unit_skus  = $body['unit_skus'] ?? array();
	$mode       = isset( $body['mode'] ) ? $body['mode'] : 'replace';

	if ( '' === $parent_sku ) {
		return twsc_error( 'twsc_invalid_units', 'parent_sku is required.' );
	}
	if ( ! is_array( $unit_skus ) ) {
		return twsc_error( 'twsc_invalid_units', 'unit_skus must be an array of SKUs.' );
	}
	if ( ! in_array( $mode, array( 'replace', 'add', 'remove' ), true ) ) {
		return twsc_error( 'twsc_invalid_units', "mode must be 'replace', 'add' or 'remove'." );
	}

	$parent_id = twsc_sku_to_product_id( $parent_sku );
	if ( ! $parent_id ) {
		return twsc_error( 'twsc_parent_not_found', "No product with SKU '" . esc_html( $parent_sku ) . "'.", 404 );
	}

	$requested = array();
	$missing   = array();
	foreach ( $unit_skus as $sku ) {
		$sku = is_scalar( $sku ) ? trim( (string) $sku ) : '';
		if ( '' === $sku ) {
			continue;
		}
		$pid = twsc_sku_to_product_id( $sku );
		if ( ! $pid || $pid === $parent_id ) {
			$missing[] = $sku;
			continue;
		}
		$requested[] = $pid;
	}
	$requested = array_values( array_unique( $requested ) );

	$current = get_post_meta( $parent_id, 'child_product_ids', true );
	$current = is_array( $current ) ? array_values( array_unique( array_filter( array_map( 'absint', $current ) ) ) ) : array();

	switch ( $mode ) {
		case 'add':
			$final = array_values( array_unique( array_merge( $current, $requested ) ) );
			break;
		case 'remove':
			$final = array_values( array_diff( $current, $requested ) );
			break;
		default:
			$final = $requested;
	}

	update_post_meta( $parent_id, 'child_product_ids', $final );
	clean_post_cache( $parent_id );

	return new WP_REST_Response( array(
		'parent_id'    => $parent_id,
		'unit_ids'     => $final,
		'missing_skus' => $missing,
	), $missing ? 207 : 200 );
}
