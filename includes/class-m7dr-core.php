<?php
defined( 'ABSPATH' ) || exit;

final class M7DR_Core {
	const OPTION = 'm7dr_settings';
	const CRON = 'm7dr_digest_event';
	const META_PREFIX = '_m7dr_';
	private static $previous = array();

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 30, 3 );
		add_action( 'pre_post_update', array( __CLASS__, 'before_update' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_media_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_media_change' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_media_change' ), 10, 4 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms_change' ), 10, 4 );
		add_action( self::CRON, array( __CLASS__, 'send_digest' ) );
	}

	public static function defaults() {
		return array(
			'recent' => 7, 'stale' => 30, 'old' => 60, 'critical' => 90,
			'words' => 600, 'types' => array( 'post' ), 'widget' => 1,
			'weekly' => 0, 'daily' => 0, 'per_page' => 20, 'scan_size' => 25,
		);
	}

	public static function available_types() {
		$types = get_post_types( array( 'show_ui' => true, 'public' => true ), 'objects' );
		foreach ( $types as $name => $obj ) {
			if ( 'attachment' === $name || ! post_type_supports( $name, 'editor' ) ) {
				unset( $types[ $name ] );
			}
		}
		return $types;
	}

	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	public static function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$d = self::defaults();
		$d['recent'] = max( 1, min( 362, absint( $input['recent'] ?? 7 ) ) );
		$d['stale'] = max( $d['recent'] + 1, min( 363, absint( $input['stale'] ?? 30 ) ) );
		$d['old'] = max( $d['stale'] + 1, min( 364, absint( $input['old'] ?? 60 ) ) );
		$d['critical'] = max( $d['old'] + 1, min( 365, absint( $input['critical'] ?? 90 ) ) );
		$d['words'] = max( 1, min( 10000, absint( $input['words'] ?? 600 ) ) );
		$d['per_page'] = in_array( absint( $input['per_page'] ?? 20 ), array( 10, 20, 50 ), true ) ? absint( $input['per_page'] ?? 20 ) : 20;
		$d['scan_size'] = self::scan_size( $input['scan_size'] ?? $d['scan_size'] );
		$d['types'] = array_values( array_intersect( array_keys( self::available_types() ), array_map( 'sanitize_key', (array) ( $input['types'] ?? array() ) ) ) );
		if ( ! $d['types'] ) {
			$d['types'] = array( 'post' );
		}
		foreach ( array( 'widget', 'weekly', 'daily' ) as $key ) {
			$d[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}
		return $d;
	}

	/**
	 * Only site managers see the shared queue. Other users see their own
	 * editable content, including counts, reports, and similarity candidates.
	 */
	public static function manager() {
		return current_user_can( 'manage_options' );
	}

	public static function allowed_types() {
		$allowed = array();
		foreach ( self::settings()['types'] as $type ) {
			$obj = get_post_type_object( $type );
			if ( $obj && isset( self::available_types()[ $type ] ) && current_user_can( $obj->cap->edit_posts ) ) {
				if ( ! self::manager() || current_user_can( $obj->cap->edit_others_posts ) ) {
					$allowed[] = $type;
				}
			}
		}
		return $allowed;
	}

	public static function can_edit( $post, $statuses = array( 'draft' ) ) {
		return $post instanceof WP_Post && in_array( $post->post_type, self::allowed_types(), true )
			&& ( ! $statuses || in_array( $post->post_status, $statuses, true ) )
			&& ( self::manager() || (int) $post->post_author === get_current_user_id() )
			&& current_user_can( 'edit_post', $post->ID );
	}

	public static function scope( $args = array() ) {
		$types = self::allowed_types();
		$base = array(
			'post_type' => $types ?: array( 'm7dr_no_type' ),
			'post_status' => 'draft', 'posts_per_page' => 20,
			'ignore_sticky_posts' => true, 'orderby' => array( 'modified' => 'ASC', 'ID' => 'ASC' ),
			'perm' => 'editable',
		);
		if ( ! self::manager() ) {
			$base['author'] = get_current_user_id();
		}
		$args = array_merge( $base, $args );
		// Callers cannot accidentally widen the shared query.
		$args['post_type'] = array_values( array_intersect( $types, (array) $args['post_type'] ) ) ?: array( 'm7dr_no_type' );
		if ( ! self::manager() ) {
			$args['author'] = get_current_user_id();
		}
		return $args;
	}

	public static function scan_size( $size ) {
		return max( 1, min( 100, absint( $size ) ) );
	}

	/**
	 * Bound each query and walk IDs in order, avoiding large OFFSET values.
	 * The private query object guard prevents changing any other WP_Query.
	 */
	public static function scan_batch( $after, $size ) {
		$query = new WP_Query();
		$where_filter = static function ( $where, $running ) use ( $query, $after ) {
			if ( $running !== $query || ! $after ) {
				return $where;
			}
			global $wpdb;
			return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
		};

		add_filter( 'posts_where', $where_filter, 10, 2 );
		try {
			$query->query( self::scope( array(
				'posts_per_page' => $size + 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			) ) );
		} finally {
			remove_filter( 'posts_where', $where_filter, 10 );
		}

		$next = $after;
		$processed = 0;
		foreach ( array_slice( $query->posts, 0, $size ) as $post ) {
			$next = (int) $post->ID;
			if ( self::can_edit( $post ) ) {
				self::index_post( $post );
				++$processed;
			}
		}
		return array( 'processed' => $processed, 'done' => count( $query->posts ) <= $size, 'next' => $next );
	}

	public static function age( $post ) {
		$modified = get_post_datetime( $post, 'modified', 'gmt' );
		if ( ! $modified ) {
			$modified = get_post_datetime( $post, 'modified' );
		}
		return $modified ? max( 0, (int) floor( ( time() - $modified->getTimestamp() ) / DAY_IN_SECONDS ) ) : 0;
	}

	public static function age_query( $days, $before = true ) {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - absint( $days ) * DAY_IN_SECONDS );
		return array( 'column' => 'post_modified_gmt', ($before ? 'before' : 'after') => $cutoff, 'inclusive' => $before );
	}

	public static function active_meta() {
		return array(
			'relation' => 'AND',
			array( 'relation' => 'OR', array( 'key' => '_m7dr_excluded', 'compare' => 'NOT EXISTS' ), array( 'key' => '_m7dr_excluded', 'value' => '1', 'compare' => '!=' ) ),
			array( 'relation' => 'OR', array( 'key' => '_m7dr_defer', 'compare' => 'NOT EXISTS' ), array( 'key' => '_m7dr_defer', 'value' => wp_date( 'Y-m-d' ), 'compare' => '<=' ) ),
		);
	}

	public static function is_active( $id ) {
		$defer = (string) get_post_meta( $id, '_m7dr_defer', true );
		return '1' !== get_post_meta( $id, '_m7dr_excluded', true ) && ( '' === $defer || $defer <= wp_date( 'Y-m-d' ) );
	}

	public static function plain_text( $text ) {
		$text = strip_shortcodes( (string) $text );
		$text = preg_replace( '/<\/(?:p|div|h[1-6]|li|td|blockquote)>|<br\s*\/?\s*>/iu', ' ', $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	public static function word_count( $text ) {
		$result = preg_match_all( '/[\p{L}\p{N}]+(?:[\p{M}\x{200C}\x{200D}\p{L}\p{N}\x{2019}\x{27}-]*[\p{L}\p{N}\p{M}])?/u', self::plain_text( $text ), $matches );
		return false === $result ? 0 : (int) $result;
	}

	public static function criteria( $post ) {
		$words = self::word_count( $post->post_content );
		$target = (int) self::settings()['words'];
		$categories = array();
		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$categories = wp_get_object_terms( $post->ID, 'category', array( 'fields' => 'ids' ) );
			$categories = is_wp_error( $categories ) ? array() : array_diff( $categories, array( (int) get_option( 'default_category' ) ) );
		}
		$category_supported = is_object_in_taxonomy( $post->post_type, 'category' );
		$thumbnail_id = get_post_thumbnail_id( $post );
		$image = $thumbnail_id && wp_attachment_is_image( $thumbnail_id );
		$has_heading = false;
		preg_match_all( '/<h[2-6]\b[^>]*>(.*?)<\/h[2-6]>/isu', $post->post_content, $headings );
		foreach ( $headings[1] ?? array() as $heading ) {
			if ( '' !== self::plain_text( $heading ) ) {
				$has_heading = true;
				break;
			}
		}
		$checks = array(
			'title' => array( self::plain_text( $post->post_title ) !== '', 10 ),
			'words' => array( $words >= $target, 40 ),
			'image' => array( $image, 20 ),
			'heading' => array( $has_heading, 15 ),
			'category' => array( $category_supported ? ! empty( $categories ) : null, 10 ),
			'excerpt' => array( post_type_supports( $post->post_type, 'excerpt' ) ? self::plain_text( $post->post_excerpt ) !== '' : null, 5 ),
		);
		if ( ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			$checks['image'][0] = null;
		}
		$possible = 0;
		$points = 0;
		foreach ( $checks as $key => $check ) {
			if ( null === $check[0] ) {
				continue;
			}
			$possible += $check[1];
			$points += 'words' === $key ? min( $check[1], (int) floor( $words / max( 1, $target ) * $check[1] ) ) : ( $check[0] ? $check[1] : 0 );
		}
		return array( 'score' => $possible ? (int) round( 100 * $points / $possible ) : 0, 'words' => $words, 'image' => $image ? 1 : 0, 'checks' => $checks );
	}

	public static function fingerprint() {
		return '1-' . (int) self::settings()['words'];
	}

	public static function index_post( $post ) {
		if ( ! $post instanceof WP_Post || 'draft' !== $post->post_status || ! in_array( $post->post_type, self::settings()['types'], true ) ) {
			return;
		}
		$data = self::criteria( $post );
		foreach ( array( 'score', 'words', 'image' ) as $key ) {
			update_post_meta( $post->ID, '_m7dr_' . $key, $data[ $key ] );
		}
		update_post_meta( $post->ID, '_m7dr_index', self::fingerprint() );
	}

	public static function on_save( $id, $post, $update ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		self::index_post( $post );
		$user = get_current_user_id();
		if ( $user && in_array( $post->post_type, self::settings()['types'], true ) ) {
			delete_transient( 'm7dr_overview_' . $user );
			delete_transient( 'm7dr_widget_' . $user );
		}
	}

	public static function on_media_change( $meta_id, $id, $key, $value ) {
		if ( '_thumbnail_id' === $key ) {
			self::index_post( get_post( $id ) );
		}
	}

	public static function on_terms_change( $id, $terms, $tt_ids, $taxonomy ) {
		if ( 'category' === $taxonomy ) {
			self::index_post( get_post( $id ) );
		}
	}

	public static function before_update( $id, $data ) {
		$post = get_post( $id );
		if ( $post && 'draft' === $post->post_status && in_array( $post->post_type, self::settings()['types'], true ) ) {
			self::$previous[ $id ] = self::age( $post );
		}
	}

	public static function mark_rescue( $id, $age ) {
		if ( ! get_post_meta( $id, '_m7dr_rescued_at', true ) ) {
			update_post_meta( $id, '_m7dr_rescued_at', time() );
			update_post_meta( $id, '_m7dr_rescued_age', max( 0, (int) $age ) );
		}
	}

	public static function transition( $new, $old, $post ) {
		if ( $new === $old || ! in_array( $post->post_type, self::settings()['types'], true ) ) {
			return;
		}
		$id = $post->ID;
		$age = self::$previous[ $id ] ?? 0;
		if ( 'draft' === $old && in_array( $new, array( 'pending', 'future', 'publish' ), true ) && $age >= self::settings()['stale'] && self::is_active( $id ) ) {
			self::mark_rescue( $id, $age );
		}
		if ( 'publish' === $new && get_post_meta( $id, '_m7dr_rescued_at', true ) && ! get_post_meta( $id, '_m7dr_published_at', true ) ) {
			update_post_meta( $id, '_m7dr_published_at', time() );
		}
	}

	public static function tokens( $text ) {
		$text = self::plain_text( $text );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$text = preg_replace( '/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $text );
		$text = str_replace( array( 'أ', 'إ', 'آ', 'ى' ), array( 'ا', 'ا', 'ا', 'ي' ), $text );
		preg_match_all( '/[\p{L}\p{N}]{3,}/u', (string) $text, $matches );
		$stop = array( 'the', 'and', 'for', 'with', 'this', 'that', 'how', 'what', 'your', 'from', 'are', 'في', 'على', 'الى', 'من', 'عن', 'كيف', 'هذا', 'هذه', 'التي', 'الذي', 'افضل', 'شرح' );
		return array_values( array_diff( array_unique( $matches[0] ?? array() ), $stop ) );
	}

	public static function similarity( $a, $b ) {
		$a = array_unique( $a );
		$b = array_unique( $b );
		$union = array_unique( array_merge( $a, $b ) );
		return $union ? count( array_intersect( $a, $b ) ) / count( $union ) : 0;
	}

	public static function similar( $post ) {
		$title_tokens = self::tokens( $post->post_title );
		$body_tokens = array_slice( self::tokens( wp_html_excerpt( self::plain_text( $post->post_content ), 8000, '' ) ), 0, 180 );
		$search_tokens = array_slice( $title_tokens ?: $body_tokens, 0, 4 );
		$candidates = array();
		foreach ( $search_tokens as $token ) {
			$query = new WP_Query( self::scope( array(
				's' => $token, 'posts_per_page' => 21,
				'no_found_rows' => true, 'orderby' => 'relevance',
			) ) );
			$accepted = 0;
			foreach ( $query->posts as $candidate ) {
				if ( (int) $candidate->ID === (int) $post->ID ) {
					continue;
				}
				$candidates[ $candidate->ID ] = $candidate;
				if ( ++$accepted >= 20 ) {
					break;
				}
			}
		}
		$matches = array();
		foreach ( $candidates as $candidate ) {
			if ( ! self::can_edit( $candidate ) ) {
				continue;
			}
			$other_title = self::tokens( $candidate->post_title );
			$other_body = array_slice( self::tokens( wp_html_excerpt( self::plain_text( $candidate->post_content ), 8000, '' ) ), 0, 180 );
			$title = self::similarity( $title_tokens, $other_title );
			$body = self::similarity( $body_tokens, $other_body );
			$exact = '' !== trim( $post->post_title ) && self::plain_text( $post->post_title ) === self::plain_text( $candidate->post_title );
			$score = $exact ? 100 : (int) round( 100 * max( $title * .85, $body * .8, $title * .65 + $body * .35 ) );
			if ( $score >= 35 ) {
				$matches[] = array( 'post' => $candidate, 'score' => $score );
			}
		}
		usort( $matches, static function ( $a, $b ) { return $b['score'] <=> $a['score']; } );
		return array_slice( $matches, 0, 15 );
	}

	public static function valid_date( $date ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}
		$parts = explode( '-', $date );
		return checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
	}

	public static function schedule() {
		wp_clear_scheduled_hook( self::CRON );
		$s = self::settings();
		if ( $s['weekly'] || $s['daily'] ) {
			$next = current_datetime()->setTime( 9, 0 );
			if ( $next->getTimestamp() <= time() ) {
				$next = $next->modify( '+1 day' );
			}
			wp_schedule_single_event( $next->getTimestamp(), self::CRON );
		}
	}

	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$offset = 0;
			do {
				$sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
				foreach ( $sites as $site ) {
					switch_to_blog( (int) $site );
					self::schedule();
					restore_current_blog();
				}
				$offset += count( $sites );
			} while ( count( $sites ) === 100 );
		} else {
			self::schedule();
		}
	}

	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$offset = 0;
			do {
				$sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
				foreach ( $sites as $site ) {
					switch_to_blog( (int) $site );
					wp_clear_scheduled_hook( self::CRON );
					restore_current_blog();
				}
				$offset += count( $sites );
			} while ( count( $sites ) === 100 );
		} else {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	public static function send_digest() {
		$s = self::settings();
		$weekly = $s['weekly'] && '1' === wp_date( 'N' );
		$daily = $s['daily'];
		if ( $weekly || $daily ) {
			// Cron has no logged-in user. Send only aggregate counts to the site's configured administrator address.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One exact aggregate for the opt-in digest; never executed on a frontend request.
			$args = array( 'post_type' => array_values( array_intersect( $s['types'], array_keys( self::available_types() ) ) ) ?: array( 'm7dr_no_type' ), 'post_status' => 'draft', 'posts_per_page' => 1, 'fields' => 'ids', 'date_query' => array( self::age_query( $s['stale'] ) ), 'meta_query' => self::active_meta() );
			$query = new WP_Query( $args );
			if ( $query->found_posts || $weekly ) {
				$subject = $weekly ? __( 'Draft Rescue: weekly summary', 'm7tawa-draft-rescue' ) : __( 'Draft Rescue: forgotten drafts reminder', 'm7tawa-draft-rescue' );
				/* translators: %d: number of forgotten drafts. */
				$body = sprintf( __( 'You have %d active forgotten drafts to review.', 'm7tawa-draft-rescue' ), (int) $query->found_posts );
				if ( $weekly ) {
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Weekly opt-in aggregate for recovery metadata; only one ID is returned.
					$report = new WP_Query( array( 'post_type' => $args['post_type'], 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => array( array( 'key' => '_m7dr_published_at', 'value' => time() - 7 * DAY_IN_SECONDS, 'compare' => '>=', 'type' => 'NUMERIC' ) ) ) );
					/* translators: %d: number of rescued drafts published in the last seven days. */
					$body .= "\n" . sprintf( __( 'Rescued drafts published in the last seven days: %d.', 'm7tawa-draft-rescue' ), (int) $report->found_posts );
				}
				$body .= "\n\n" . admin_url( 'tools.php?page=m7dr-drafts' );
				$recipient = get_option( 'admin_email' );
				if ( is_email( $recipient ) ) {
					wp_mail( $recipient, $subject, $body );
				}
			}
		}
		self::schedule();
	}
}
