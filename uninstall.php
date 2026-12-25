<?php
/**
 * Remove only Draft Rescue's settings and private metadata.
 * Drafts, attachments, users, and published content are never deleted.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function m7dr_uninstall_site() {
	wp_clear_scheduled_hook( 'm7dr_digest_event' );
	delete_option( 'm7dr_settings' );
	$m7dr_keys = array( '_m7dr_score', '_m7dr_words', '_m7dr_image', '_m7dr_index', '_m7dr_priority', '_m7dr_excluded', '_m7dr_defer', '_m7dr_note', '_m7dr_rescued_at', '_m7dr_rescued_age', '_m7dr_published_at' );
	foreach ( $m7dr_keys as $m7dr_key ) {
		delete_post_meta_by_key( $m7dr_key );
	}
}

if ( is_multisite() ) {
	$m7dr_offset = 0;
	do {
		$m7dr_sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $m7dr_offset ) );
		foreach ( $m7dr_sites as $m7dr_site_id ) {
			switch_to_blog( (int) $m7dr_site_id );
			m7dr_uninstall_site();
			restore_current_blog();
		}
		$m7dr_offset += count( $m7dr_sites );
	} while ( count( $m7dr_sites ) === 100 );
} else {
	m7dr_uninstall_site();
}
