<?php
defined( 'ABSPATH' ) || exit;

final class M7DR_Admin {
	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'widget' ) );
		add_action( 'admin_post_m7dr_action', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_m7dr_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'wp_ajax_m7dr_scan', array( __CLASS__, 'scan' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( M7DR_FILE ), array( __CLASS__, 'plugin_links' ) );
	}

	public static function menu() {
		self::$hook = add_management_page(
			__( 'M7tawa Draft Rescue', 'm7tawa-draft-rescue' ),
			__( 'Draft Rescue', 'm7tawa-draft-rescue' ),
			'edit_posts', 'm7dr-drafts', array( __CLASS__, 'render' )
		);
	}

	public static function assets( $hook ) {
		if ( self::$hook !== $hook ) {
			return;
		}
		wp_enqueue_style( 'm7dr-admin', plugins_url( 'assets/admin.css', M7DR_FILE ), array(), M7DR_VERSION );
		wp_enqueue_script( 'm7dr-admin', plugins_url( 'assets/admin.js', M7DR_FILE ), array(), M7DR_VERSION, true );
		wp_localize_script( 'm7dr-admin', 'm7drScan', array(
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'm7dr_scan' ),
			'working' => __( 'Scanning drafts…', 'm7tawa-draft-rescue' ),
			'finished' => __( 'Scan complete. Reloading results…', 'm7tawa-draft-rescue' ),
			'failed' => __( 'Scan stopped due to an error. You can retry safely.', 'm7tawa-draft-rescue' ),
			'cancelled' => __( 'Scan stopped. Completed batches were saved.', 'm7tawa-draft-rescue' ),
			'partial' => __( 'Batch saved. You can scan the next batch. Total scanned:', 'm7tawa-draft-rescue' ),
			
		) );
	}

	public static function plugin_links( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'm7tawa-draft-rescue' ) . '</a>' );
		}
		return $links;
	}

	private static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'm7dr-drafts' ), $args ), admin_url( 'tools.php' ) );
	}

	private static function get( $key, $default = '' ) {
		// These are read-only query filters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
	}

	private static function posted( $key, $default = '' ) {
		// Each caller verifies its own action nonce before accessing request data.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
	}

	private static function require_access() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'm7tawa-draft-rescue' ) );
		}
	}

	private static function count( $args = array() ) {
		$q = new WP_Query( M7DR_Core::scope( array_merge( $args, array( 'fields' => 'ids', 'posts_per_page' => 1, 'paged' => 1, 'update_post_meta_cache' => false, 'update_post_term_cache' => false ) ) ) );
		return (int) $q->found_posts;
	}

	private static function freshness_label( $age ) {
		$s = M7DR_Core::settings();
		if ( $age >= $s['critical'] ) {
			return __( 'Review priority', 'm7tawa-draft-rescue' );
		}
		if ( $age >= $s['old'] ) {
			return __( 'Long neglected', 'm7tawa-draft-rescue' );
		}
		if ( $age >= $s['stale'] ) {
			return __( 'Forgotten', 'm7tawa-draft-rescue' );
		}
		if ( $age >= $s['recent'] ) {
			return __( 'Needs follow-up', 'm7tawa-draft-rescue' );
		}
		return __( 'Recent', 'm7tawa-draft-rescue' );
	}

	private static function freshness_class( $age ) {
		return $age >= M7DR_Core::settings()['stale'] ? 'm7dr-warn' : 'm7dr-neutral';
	}

	private static function stat( $label, $count, $url, $class = '' ) {
		echo '<a class="m7dr-stat ' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( number_format_i18n( $count ) ) . '</strong></a>';
	}

	private static function options( $options, $current ) {
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	private static function author_options() {
		static $rendered = false;
		if ( $rendered || ! M7DR_Core::manager() ) {
			return;
		}
		$rendered = true;
		// A small list of suggestions; arbitrary IDs are still accepted and validated server-side.
		$users = get_users( array( 'number' => 100, 'orderby' => 'display_name', 'order' => 'ASC', 'fields' => array( 'ID', 'display_name' ), 'capability' => 'edit_posts' ) );
		echo '<datalist id="m7dr-authors">';
		foreach ( $users as $user ) {
			echo '<option value="' . esc_attr( $user->ID ) . '">' . esc_html( $user->display_name ) . '</option>';
		}
		echo '</datalist>';
	}

	private static function footer() {
		echo '<p class="m7dr-footer">' . esc_html__( 'Developed by Ayman Abdullah — M7tawa', 'm7tawa-draft-rescue' ) . '</p>';
	}

	public static function render() {
		self::require_access();
		$tab = self::get( 'tab', 'drafts' );
		if ( ! in_array( $tab, array( 'drafts', 'reports', 'settings', 'similar' ), true ) ) {
			$tab = 'drafts';
		}
		if ( 'settings' === $tab && ! M7DR_Core::manager() ) {
			$tab = 'drafts';
		}
		?>
		<div class="wrap m7dr-wrap">
			<div class="m7dr-header">
				<div class="m7dr-logo"><span class="dashicons dashicons-backup" aria-hidden="true"></span></div>
				<div><h1><?php esc_html_e( 'M7tawa Draft Rescue', 'm7tawa-draft-rescue' ); ?></h1><p><?php esc_html_e( 'Recover forgotten content and decide what deserves another look.', 'm7tawa-draft-rescue' ); ?></p></div>
				<span class="m7dr-version"><?php echo esc_html( M7DR_VERSION ); ?></span>
			</div>
			<?php
			$notice = self::get( 'm7dr_notice' );
			if ( in_array( $notice, array( 'saved', 'trashed', 'settings', 'invalid', 'locked', 'failed' ), true ) ) {
				$messages = array(
					'saved' => __( 'Draft details saved.', 'm7tawa-draft-rescue' ),
					'trashed' => __( 'Draft moved to the Trash.', 'm7tawa-draft-rescue' ),
					'settings' => __( 'Settings saved. Scan drafts again if you changed the word target.', 'm7tawa-draft-rescue' ),
					'invalid' => __( 'The requested action is not available for this draft.', 'm7tawa-draft-rescue' ),
					'locked' => __( 'Another user is editing this draft. Please try again later.', 'm7tawa-draft-rescue' ),
					'failed' => __( 'The action could not be completed. Please check the draft before retrying.', 'm7tawa-draft-rescue' ),
				);
				$class = in_array( $notice, array( 'invalid', 'locked', 'failed' ), true ) ? 'notice-error' : 'notice-success';
				echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
			}
			$tabs = array( 'drafts' => __( 'Drafts', 'm7tawa-draft-rescue' ), 'reports' => __( 'Recovery report', 'm7tawa-draft-rescue' ) );
			if ( M7DR_Core::manager() ) {
				$tabs['settings'] = __( 'Settings', 'm7tawa-draft-rescue' );
			}
			?>
			<nav class="m7dr-tabs" aria-label="<?php esc_attr_e( 'Draft Rescue navigation', 'm7tawa-draft-rescue' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a class="<?php echo $key === $tab || ( 'drafts' === $key && 'similar' === $tab ) ? 'm7dr-selected' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => $key ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'settings' === $tab ) {
				self::settings_page();
			} elseif ( 'reports' === $tab ) {
				self::reports();
			} elseif ( 'similar' === $tab ) {
				self::similar_page();
			} else {
				self::drafts();
			}
			self::footer();
			?>
		</div>
		<?php
	}

	private static function overview() {
		$s = M7DR_Core::settings();
		$id = get_current_user_id();
		$key = 'm7dr_overview_' . $id;
		$scope = md5( wp_json_encode( array( M7DR_Core::allowed_types(), M7DR_Core::manager(), $s['stale'], $s['critical'], M7DR_Core::fingerprint(), wp_date( 'Y-m-d' ) ) ) );
		$cache = get_transient( $key );
		if ( is_array( $cache ) && $scope === ( $cache['scope'] ?? '' ) ) {
			return $cache;
		}
		$active = M7DR_Core::active_meta();
		$index = array( 'key' => '_m7dr_index', 'value' => M7DR_Core::fingerprint() );
		$age = array( M7DR_Core::age_query( $s['stale'] ) );
		$cache = array(
			'scope' => $scope,
			'total' => self::count(),
			// Exact counts require native post metadata. Cache per user/scope and display only aggregates.
			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'forgotten' => self::count( array( 'date_query' => $age, 'meta_query' => $active ) ),
			'ready' => self::count( array( 'date_query' => $age, 'meta_query' => array( $active, $index, array( 'key' => '_m7dr_score', 'value' => 80, 'type' => 'NUMERIC', 'compare' => '>=' ) ) ) ),
			'critical' => self::count( array( 'date_query' => array( M7DR_Core::age_query( $s['critical'] ) ), 'meta_query' => $active ) ),
			'indexed' => self::count( array( 'meta_query' => array( $index ) ) ),
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);
		set_transient( $key, $cache, 45 );
		return $cache;
	}

	private static function drafts() {
		$s = M7DR_Core::settings();
		$active = M7DR_Core::active_meta();
		$index = array( 'key' => '_m7dr_index', 'value' => M7DR_Core::fingerprint() );
		$overview = self::overview();
		$total = $overview['total'];
		$indexed = $overview['indexed'];
		?>
		<div class="m7dr-stats">
			<?php
			self::stat( __( 'All drafts', 'm7tawa-draft-rescue' ), $total, self::url() );
			self::stat( __( 'Forgotten drafts', 'm7tawa-draft-rescue' ), $overview['forgotten'], self::url( array( 'age' => 'forgotten' ) ), 'm7dr-amber' );
			self::stat( __( 'High-scoring forgotten drafts', 'm7tawa-draft-rescue' ), $overview['ready'], self::url( array( 'age' => 'forgotten', 'score' => 'ready' ) ), 'm7dr-green' );
			self::stat( __( 'Forgotten for the longest period', 'm7tawa-draft-rescue' ), $overview['critical'], self::url( array( 'age' => 'critical' ) ), 'm7dr-amber' );
			?>
		</div>
		<section class="m7dr-panel m7dr-scan">
			<div><h2><?php esc_html_e( 'Draft index', 'm7tawa-draft-rescue' ); ?></h2>
			<p><?php
				/* translators: 1: indexed drafts, 2: total drafts. */
				echo esc_html( sprintf( __( '%1$d of %2$d drafts indexed for score, word and image filters.', 'm7tawa-draft-rescue' ), $indexed, $total ) );
			?></p>
			<p><?php
				/* translators: %d: configured draft limit per scan batch. */
				echo esc_html( sprintf( __( 'Drafts per scan batch: %d', 'm7tawa-draft-rescue' ), M7DR_Core::scan_size( $s['scan_size'] ) ) );
			?></p>
			<p class="description"><?php esc_html_e( 'Scan in small batches to refresh the index. This does not change draft content or dates.', 'm7tawa-draft-rescue' ); ?></p></div>
			<div class="m7dr-scan-actions">
				<button type="button" class="button" id="m7dr-scan-one"><?php esc_html_e( 'Scan one batch', 'm7tawa-draft-rescue' ); ?></button>
				<button type="button" class="button button-primary" id="m7dr-scan"><?php esc_html_e( 'Scan all accessible drafts', 'm7tawa-draft-rescue' ); ?></button>
				<button type="button" class="button" id="m7dr-stop" hidden><?php esc_html_e( 'Stop scan', 'm7tawa-draft-rescue' ); ?></button>
				<span id="m7dr-scan-result" role="status"></span>
			</div>
		</section>
		<?php
		$age = self::get( 'age', 'all' );
		$score = self::get( 'score', 'all' );
		$image = self::get( 'image', 'all' );
		$state = self::get( 'state', 'all' );
		$type = self::get( 'type', '' );
		$author = absint( self::get( 'author', '0' ) );
		$cat = absint( self::get( 'category', '0' ) );
		$minwords = max( 0, absint( self::get( 'minwords', '0' ) ) );
		$search = self::get( 'q' );
		$order = self::get( 'sort', 'oldest' );
		$page = max( 1, absint( self::get( 'paged', '1' ) ) );
		$meta = array( 'relation' => 'AND' );
		$args = array( 'posts_per_page' => (int) $s['per_page'], 'paged' => $page );
		if ( in_array( $type, M7DR_Core::allowed_types(), true ) ) {
			$args['post_type'] = $type;
		}
		if ( $author && M7DR_Core::manager() ) {
			$args['author'] = $author;
		}
		if ( $cat ) {
			$args['cat'] = $cat;
		}
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( 'forgotten' === $age || 'critical' === $age || 'old' === $age || 'followup' === $age ) {
			$map = array( 'forgotten' => 'stale', 'critical' => 'critical', 'old' => 'old', 'followup' => 'recent' );
			$args['date_query'] = array( M7DR_Core::age_query( $s[ $map[ $age ] ] ) );
			$meta['active_queue'] = $active;
		}
		if ( 'recent' === $age ) {
			$args['date_query'] = array( M7DR_Core::age_query( $s['recent'], false ) );
		}
		if ( 'active' === $state ) {
			$meta['active_queue'] = $active;
		} elseif ( 'priority' === $state ) {
			$meta[] = array( 'key' => '_m7dr_priority', 'value' => '1' );
			$meta['active_queue'] = $active;
		} elseif ( 'deferred' === $state ) {
			$meta[] = array( 'key' => '_m7dr_defer', 'value' => wp_date( 'Y-m-d' ), 'compare' => '>' );
		} elseif ( 'excluded' === $state ) {
			$meta[] = array( 'key' => '_m7dr_excluded', 'value' => '1' );
		} elseif ( 'rescued' === $state ) {
			$meta[] = array( 'key' => '_m7dr_rescued_at', 'compare' => 'EXISTS' );
		}
		if ( in_array( $score, array( 'ready', 'partial', 'low' ), true ) ) {
			$meta['fresh_index'] = $index;
			$ranges = array( 'ready' => array( 80, 100 ), 'partial' => array( 50, 79 ), 'low' => array( 0, 49 ) );
			$meta['score_order'] = array( 'key' => '_m7dr_score', 'value' => $ranges[ $score ], 'compare' => 'BETWEEN', 'type' => 'NUMERIC' );
		}
		if ( in_array( $image, array( 'yes', 'no' ), true ) ) {
			$meta['fresh_index'] = $index;
			$meta[] = array( 'key' => '_m7dr_image', 'value' => 'yes' === $image ? '1' : '0' );
		}
		if ( $minwords ) {
			$meta['fresh_index'] = $index;
			$meta['words_order'] = array( 'key' => '_m7dr_words', 'value' => $minwords, 'compare' => '>=', 'type' => 'NUMERIC' );
		}
		if ( 'newest' === $order ) {
			$args['orderby'] = array( 'modified' => 'DESC', 'ID' => 'DESC' );
		} elseif ( 'score' === $order || 'words' === $order ) {
			$meta['fresh_index'] = $index;
			$clause = 'score' === $order ? 'score_order' : 'words_order';
			if ( ! isset( $meta[ $clause ] ) ) {
				$meta[ $clause ] = array( 'key' => 'score' === $order ? '_m7dr_score' : '_m7dr_words', 'compare' => 'EXISTS', 'type' => 'NUMERIC' );
			}
			$args['orderby'] = array( $clause => 'DESC', 'ID' => 'ASC' );
		}
		if ( count( $meta ) > 1 ) {
			// Joined criteria are optional, de-duplicated, and only run on this paginated admin view.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = $meta;
		}
		$query = new WP_Query( M7DR_Core::scope( $args ) );
		$type_options = array( '' => __( 'All content types', 'm7tawa-draft-rescue' ) );
		foreach ( M7DR_Core::allowed_types() as $t ) {
			$type_options[ $t ] = get_post_type_object( $t )->labels->singular_name;
		}
		?>
		<section class="m7dr-panel">
			<h2><?php esc_html_e( 'Find drafts', 'm7tawa-draft-rescue' ); ?></h2>
			<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="m7dr-filters">
				<input type="hidden" name="page" value="m7dr-drafts">
				<label><?php esc_html_e( 'Search', 'm7tawa-draft-rescue' ); ?><input type="search" name="q" value="<?php echo esc_attr( $search ); ?>"></label>
				<label><?php esc_html_e( 'Content type', 'm7tawa-draft-rescue' ); ?><select name="type"><?php self::options( $type_options, $type ); ?></select></label>
				<label><?php esc_html_e( 'Age', 'm7tawa-draft-rescue' ); ?><select name="age"><?php self::options( array( 'all' => __( 'Any age', 'm7tawa-draft-rescue' ), 'recent' => __( 'Recent', 'm7tawa-draft-rescue' ), 'followup' => __( 'Needs follow-up or older', 'm7tawa-draft-rescue' ), 'forgotten' => __( 'Forgotten or older', 'm7tawa-draft-rescue' ), 'old' => __( 'Long neglected or older', 'm7tawa-draft-rescue' ), 'critical' => __( 'Review priority', 'm7tawa-draft-rescue' ) ), $age ); ?></select></label>
				<label><?php esc_html_e( 'Completeness', 'm7tawa-draft-rescue' ); ?><select name="score"><?php self::options( array( 'all' => __( 'Any score', 'm7tawa-draft-rescue' ), 'ready' => '80–100%', 'partial' => '50–79%', 'low' => '0–49%' ), $score ); ?></select></label>
				<label><?php esc_html_e( 'Featured image', 'm7tawa-draft-rescue' ); ?><select name="image"><?php self::options( array( 'all' => __( 'Any', 'm7tawa-draft-rescue' ), 'yes' => __( 'Present', 'm7tawa-draft-rescue' ), 'no' => __( 'Missing', 'm7tawa-draft-rescue' ) ), $image ); ?></select></label>
				<label><?php esc_html_e( 'Queue status', 'm7tawa-draft-rescue' ); ?><select name="state"><?php self::options( array( 'all' => __( 'All drafts', 'm7tawa-draft-rescue' ), 'active' => __( 'Active queue', 'm7tawa-draft-rescue' ), 'priority' => __( 'High priority', 'm7tawa-draft-rescue' ), 'deferred' => __( 'Deferred', 'm7tawa-draft-rescue' ), 'excluded' => __( 'Excluded', 'm7tawa-draft-rescue' ), 'rescued' => __( 'Recovery started', 'm7tawa-draft-rescue' ) ), $state ); ?></select></label>
				<label><?php esc_html_e( 'Minimum words', 'm7tawa-draft-rescue' ); ?><input type="number" name="minwords" min="0" value="<?php echo esc_attr( $minwords ); ?>"></label>
				<label><?php esc_html_e( 'Category', 'm7tawa-draft-rescue' ); ?>
					<?php wp_dropdown_categories( array( 'name' => 'category', 'show_option_all' => __( 'All categories', 'm7tawa-draft-rescue' ), 'hide_empty' => false, 'selected' => $cat, 'value_field' => 'term_id' ) ); ?>
				</label>
				<?php if ( M7DR_Core::manager() ) : ?>
					<label><?php esc_html_e( 'Author ID (0 = all)', 'm7tawa-draft-rescue' ); ?><input type="number" name="author" min="0" list="m7dr-authors" value="<?php echo esc_attr( $author ); ?>"></label><?php self::author_options(); ?>
				<?php endif; ?>
				<label><?php esc_html_e( 'Sort by', 'm7tawa-draft-rescue' ); ?><select name="sort"><?php self::options( array( 'oldest' => __( 'Oldest modification', 'm7tawa-draft-rescue' ), 'newest' => __( 'Newest modification', 'm7tawa-draft-rescue' ), 'score' => __( 'Highest completeness', 'm7tawa-draft-rescue' ), 'words' => __( 'Most words', 'm7tawa-draft-rescue' ) ), $order ); ?></select></label>
				<div class="m7dr-filter-actions"><button type="submit" class="button button-primary"><?php esc_html_e( 'Apply filters', 'm7tawa-draft-rescue' ); ?></button><a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Reset', 'm7tawa-draft-rescue' ); ?></a></div>
			</form>
			<p class="description"><?php esc_html_e( 'Scores estimate structural completeness, not accuracy or editorial readiness. Score, word and image filters use indexed results only.', 'm7tawa-draft-rescue' ); ?></p>
		</section>
		<section class="m7dr-results">
			<h2><?php
				/* translators: %d: number of matching drafts. */
				echo esc_html( sprintf( __( 'Matching drafts: %d', 'm7tawa-draft-rescue' ), (int) $query->found_posts ) );
			?></h2>
			<?php
			$shown = 0;
			foreach ( $query->posts as $post ) {
				if ( M7DR_Core::can_edit( $post ) ) {
					self::draft_card( $post );
					++$shown;
				}
			}
			if ( ! $shown ) {
				echo '<div class="m7dr-panel">' . esc_html__( 'No accessible drafts match these filters.', 'm7tawa-draft-rescue' ) . '</div>';
			}
			self::pagination( $query, $page, array( 'q' => $search, 'type' => $type, 'age' => $age, 'score' => $score, 'image' => $image, 'state' => $state, 'minwords' => $minwords, 'category' => $cat, 'author' => $author, 'sort' => $order ) );
			?>
		</section>
		<?php
	}

	private static function pagination( $query, $page, $args ) {
		if ( $query->max_num_pages > 1 ) {
			$links = paginate_links( array(
				'base' => str_replace( '999999999', '%#%', self::url( array_merge( $args, array( 'paged' => 999999999 ) ) ) ),
				'format' => '', 'current' => $page, 'total' => (int) $query->max_num_pages,
				'prev_text' => __( 'Previous', 'm7tawa-draft-rescue' ), 'next_text' => __( 'Next', 'm7tawa-draft-rescue' ),
			) );
			echo '<nav class="m7dr-pagination" aria-label="' . esc_attr__( 'Pagination', 'm7tawa-draft-rescue' ) . '">' . wp_kses_post( $links ) . '</nav>';
		}
	}

	private static function action_fields( $id, $action ) {
		echo '<input type="hidden" name="action" value="m7dr_action"><input type="hidden" name="draft_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="operation" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( 'm7dr_' . $action . '_' . $id, 'm7dr_nonce' );
	}

	private static function draft_card( $post ) {
		$id = $post->ID;
		$d = M7DR_Core::criteria( $post );
		$age = M7DR_Core::age( $post );
		$user = get_userdata( $post->post_author );
		$defer = (string) get_post_meta( $id, '_m7dr_defer', true );
		$excluded = (bool) get_post_meta( $id, '_m7dr_excluded', true );
		$priority = (bool) get_post_meta( $id, '_m7dr_priority', true );
		$note = (string) get_post_meta( $id, '_m7dr_note', true );
		$labels = array( 'title' => __( 'Title', 'm7tawa-draft-rescue' ), 'words' => __( 'Word target', 'm7tawa-draft-rescue' ), 'image' => __( 'Featured image', 'm7tawa-draft-rescue' ), 'heading' => __( 'Subheadings', 'm7tawa-draft-rescue' ), 'category' => __( 'Category', 'm7tawa-draft-rescue' ), 'excerpt' => __( 'Excerpt', 'm7tawa-draft-rescue' ) );
		?>
		<article class="m7dr-draft">
			<div class="m7dr-draft-top">
				<div class="m7dr-draft-info">
					<h3><a href="<?php echo esc_url( get_edit_post_link( $id, 'raw' ) ); ?>"><?php echo esc_html( $post->post_title ?: __( '(Untitled draft)', 'm7tawa-draft-rescue' ) ); ?></a></h3>
					<div class="m7dr-meta">
						<span><?php echo esc_html( $user ? $user->display_name : __( 'Unknown author', 'm7tawa-draft-rescue' ) ); ?> (#<?php echo esc_html( $post->post_author ); ?>)</span>
						<span><?php echo esc_html( get_post_type_object( $post->post_type )->labels->singular_name ); ?></span>
						<span><?php
							/* translators: %d: number of days. */
							echo esc_html( sprintf( __( '%d days since last modification', 'm7tawa-draft-rescue' ), $age ) );
						?></span>
						<span><?php
							/* translators: %s: formatted word count. */
							echo esc_html( sprintf( __( '%s words', 'm7tawa-draft-rescue' ), number_format_i18n( $d['words'] ) ) );
						?></span>
						<span><?php echo esc_html( get_post_modified_time( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false, $post, true ) ); ?></span>
					</div>
					<div class="m7dr-tags">
						<span class="m7dr-tag <?php echo esc_attr( self::freshness_class( $age ) ); ?>"><?php echo esc_html( self::freshness_label( $age ) ); ?></span>
						<?php if ( $priority ) : ?><span class="m7dr-tag m7dr-green"><?php esc_html_e( 'High priority', 'm7tawa-draft-rescue' ); ?></span><?php endif; ?>
						<?php if ( $excluded ) : ?><span class="m7dr-tag"><?php esc_html_e( 'Excluded', 'm7tawa-draft-rescue' ); ?></span><?php endif; ?>
						<?php if ( $defer > wp_date( 'Y-m-d' ) ) : ?><span class="m7dr-tag"><?php echo esc_html( $defer ); ?></span><?php endif; ?>
						<?php if ( get_post_meta( $id, '_m7dr_rescued_at', true ) ) : ?><span class="m7dr-tag m7dr-green"><?php esc_html_e( 'Recovery started', 'm7tawa-draft-rescue' ); ?></span><?php endif; ?>
					</div>
				</div>
				<div class="m7dr-score">
					<strong><?php echo esc_html( $d['score'] ); ?>%</strong>
					<progress max="100" value="<?php echo esc_attr( $d['score'] ); ?>" aria-label="<?php esc_attr_e( 'Completeness', 'm7tawa-draft-rescue' ); ?>"></progress>
					<small><?php esc_html_e( 'Completeness', 'm7tawa-draft-rescue' ); ?></small>
				</div>
			</div>
			<div class="m7dr-checks">
			<?php foreach ( $d['checks'] as $key => $check ) : ?>
				<span class="<?php echo null === $check[0] ? 'm7dr-na' : ( $check[0] ? 'm7dr-pass' : 'm7dr-missing' ); ?>">
					<span aria-hidden="true"><?php echo null === $check[0] ? '—' : ( $check[0] ? '✓' : '×' ); ?></span>
					<?php echo esc_html( $labels[ $key ] ); ?>
					<span class="screen-reader-text"><?php echo esc_html( null === $check[0] ? __( 'Not applicable', 'm7tawa-draft-rescue' ) : ( $check[0] ? __( 'Present', 'm7tawa-draft-rescue' ) : __( 'Missing or incomplete', 'm7tawa-draft-rescue' ) ) ); ?></span>
				</span>
			<?php endforeach; ?>
			</div>
			<div class="m7dr-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $id, 'resume' ); ?><button class="button button-primary"><?php esc_html_e( 'Resume draft', 'm7tawa-draft-rescue' ); ?></button></form>
				<a class="button" href="<?php echo esc_url( get_preview_post_link( $post ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Preview', 'm7tawa-draft-rescue' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::url( array( 'tab' => 'similar', 'draft_id' => $id ) ) ); ?>"><?php esc_html_e( 'Find similar drafts', 'm7tawa-draft-rescue' ); ?></a>
				<?php if ( current_user_can( 'delete_post', $id ) && defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS ) : ?>
				<form method="post" class="m7dr-trash" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $id, 'trash' ); ?><label class="m7dr-confirm"><input type="checkbox" name="confirm_trash" value="1" required> <?php esc_html_e( 'Confirm Trash', 'm7tawa-draft-rescue' ); ?></label><button class="button m7dr-danger"><?php esc_html_e( 'Move to Trash', 'm7tawa-draft-rescue' ); ?></button></form>
				<?php endif; ?>
			</div>
			<details class="m7dr-details">
				<summary><?php esc_html_e( 'Manage draft details', 'm7tawa-draft-rescue' ); ?></summary>
				<form method="post" class="m7dr-detail-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::action_fields( $id, 'details' ); ?>
					<label><input type="checkbox" name="priority" value="1" <?php checked( $priority ); ?>> <?php esc_html_e( 'High priority', 'm7tawa-draft-rescue' ); ?></label>
					<label><input type="checkbox" name="excluded" value="1" <?php checked( $excluded ); ?>> <?php esc_html_e( 'Exclude from forgotten-draft reminders', 'm7tawa-draft-rescue' ); ?></label>
					<label><?php esc_html_e( 'Defer until (optional)', 'm7tawa-draft-rescue' ); ?><input type="date" name="defer" value="<?php echo esc_attr( $defer ); ?>"></label>
					<?php if ( M7DR_Core::manager() ) : ?>
						<label><?php esc_html_e( 'Reassign to user ID', 'm7tawa-draft-rescue' ); ?><input type="number" name="new_author" min="1" list="m7dr-authors" value="<?php echo esc_attr( $post->post_author ); ?>"></label>
					<?php endif; ?>
					<label class="m7dr-note"><?php esc_html_e( 'Internal editorial note', 'm7tawa-draft-rescue' ); ?><textarea name="note" rows="3" maxlength="2000"><?php echo esc_textarea( $note ); ?></textarea></label>
					<button class="button button-primary"><?php esc_html_e( 'Save details', 'm7tawa-draft-rescue' ); ?></button>
				</form>
			</details>
		</article>
		<?php
	}

	public static function scan() {
		self::require_access();
		check_ajax_referer( 'm7dr_scan', 'nonce' );
		$after = absint( self::posted( 'after', '0' ) );
		$batch = M7DR_Core::scan_batch( $after, M7DR_Core::scan_size( M7DR_Core::settings()['scan_size'] ) );
		delete_transient( 'm7dr_overview_' . get_current_user_id() );
		wp_send_json_success( $batch );
	}

	private static function redirect( $notice ) {
		wp_safe_redirect( self::url( array( 'm7dr_notice' => $notice ) ) );
		exit;
	}

	public static function action() {
		self::require_access();
		$id = absint( self::posted( 'draft_id' ) );
		$action = self::posted( 'operation' );
		if ( ! in_array( $action, array( 'resume', 'trash', 'details' ), true ) ) {
			self::redirect( 'invalid' );
		}
		check_admin_referer( 'm7dr_' . $action . '_' . $id, 'm7dr_nonce' );
		$post = $id ? get_post( $id ) : null;
		if ( ! M7DR_Core::can_edit( $post ) ) {
			self::redirect( 'invalid' );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( wp_check_post_lock( $id ) ) {
			self::redirect( 'locked' );
		}
		if ( 'resume' === $action ) {
			M7DR_Core::mark_rescue( $id, M7DR_Core::age( $post ) );
			wp_safe_redirect( get_edit_post_link( $id, 'raw' ) ?: self::url() );
			exit;
		}
		if ( 'trash' === $action ) {
			// Never use wp_trash_post when the site's trash is disabled: it would delete permanently.
			if ( '1' !== self::posted( 'confirm_trash' ) || ! current_user_can( 'delete_post', $id ) || ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS ) {
				self::redirect( 'invalid' );
			}
			self::redirect( wp_trash_post( $id ) ? 'trashed' : 'failed' );
		}
		$defer = self::posted( 'defer' );
		if ( '' !== $defer && ! M7DR_Core::valid_date( $defer ) ) {
			self::redirect( 'invalid' );
		}
		$new_author = absint( self::posted( 'new_author', (string) $post->post_author ) );
		if ( $new_author !== (int) $post->post_author ) {
			$type = get_post_type_object( $post->post_type );
			if ( ! M7DR_Core::manager() || ! $new_author || ! get_userdata( $new_author ) || ! user_can( $new_author, $type->cap->edit_posts ) || ( is_multisite() && ! is_user_member_of_blog( $new_author ) ) ) {
				self::redirect( 'invalid' );
			}
			// An explicit reassignment is a native WordPress post update, not a scan.
			$result = wp_update_post( array( 'ID' => $id, 'post_author' => $new_author ), true );
			if ( is_wp_error( $result ) || ! $result ) {
				self::redirect( 'failed' );
			}
		}
		update_post_meta( $id, '_m7dr_priority', '1' === self::posted( 'priority' ) ? 1 : 0 );
		update_post_meta( $id, '_m7dr_excluded', '1' === self::posted( 'excluded' ) ? 1 : 0 );
		if ( $defer ) {
			update_post_meta( $id, '_m7dr_defer', $defer );
		} else {
			delete_post_meta( $id, '_m7dr_defer' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- action nonce verified above.
		$note = isset( $_POST['note'] ) && is_scalar( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		update_post_meta( $id, '_m7dr_note', wp_slash( wp_html_excerpt( $note, 2000, '' ) ) );
		delete_transient( 'm7dr_overview_' . get_current_user_id() );
		self::redirect( 'saved' );
	}

	private static function similar_page() {
		$id = absint( self::get( 'draft_id' ) );
		$post = $id ? get_post( $id ) : null;
		echo '<p><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to drafts', 'm7tawa-draft-rescue' ) . '</a></p>';
		if ( ! M7DR_Core::can_edit( $post ) ) {
			echo '<div class="m7dr-panel">' . esc_html__( 'The requested action is not available for this draft.', 'm7tawa-draft-rescue' ) . '</div>';
			return;
		}
		$matches = M7DR_Core::similar( $post );
		?>
		<section class="m7dr-panel">
			<h2><?php esc_html_e( 'Potentially similar drafts', 'm7tawa-draft-rescue' ); ?></h2>
			<p><strong><?php echo esc_html( $post->post_title ?: __( '(Untitled draft)', 'm7tawa-draft-rescue' ) ); ?></strong></p>
			<p class="description"><?php esc_html_e( 'Local keyword and text overlap scan. Up to 80 candidates are considered per request, so results are suggestions rather than an exhaustive duplicate check.', 'm7tawa-draft-rescue' ); ?></p>
			<?php if ( ! $matches ) : ?>
				<p><?php esc_html_e( 'No similar drafts were found among the candidates.', 'm7tawa-draft-rescue' ); ?></p>
			<?php else : ?>
				<ul class="m7dr-similar-list">
					<?php foreach ( $matches as $match ) : ?>
						<li><a href="<?php echo esc_url( get_edit_post_link( $match['post']->ID, 'raw' ) ); ?>"><?php echo esc_html( $match['post']->post_title ?: __( '(Untitled draft)', 'm7tawa-draft-rescue' ) ); ?></a><strong><?php echo esc_html( $match['score'] ); ?>%</strong></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function settings_page() {
		$s = M7DR_Core::settings();
		$fields = array(
			'recent' => __( 'Follow-up age (days)', 'm7tawa-draft-rescue' ),
			'stale' => __( 'Forgotten age (days)', 'm7tawa-draft-rescue' ),
			'old' => __( 'Long neglected age (days)', 'm7tawa-draft-rescue' ),
			'critical' => __( 'Review priority age (days)', 'm7tawa-draft-rescue' ),
			'words' => __( 'Target number of words', 'm7tawa-draft-rescue' ),
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="m7dr-settings">
			<input type="hidden" name="action" value="m7dr_settings">
			<?php wp_nonce_field( 'm7dr_settings', 'm7dr_nonce' ); ?>
			<section class="m7dr-panel">
				<h2><?php esc_html_e( 'Age and scoring', 'm7tawa-draft-rescue' ); ?></h2>
				<div class="m7dr-settings-grid">
					<?php foreach ( $fields as $key => $label ) : ?>
					<label><?php echo esc_html( $label ); ?><input type="number" name="m7dr_settings[<?php echo esc_attr( $key ); ?>]" min="1" max="<?php echo 'words' === $key ? '10000' : '365'; ?>" value="<?php echo esc_attr( $s[ $key ] ); ?>" required></label>
					<?php endforeach; ?>
					<label><?php esc_html_e( 'Drafts per scan batch', 'm7tawa-draft-rescue' ); ?><input type="number" name="m7dr_settings[scan_size]" min="1" max="100" value="<?php echo esc_attr( $s['scan_size'] ); ?>" required></label>
					<label><?php esc_html_e( 'Results per page', 'm7tawa-draft-rescue' ); ?><select name="m7dr_settings[per_page]"><?php self::options( array( 10 => '10', 20 => '20', 50 => '50' ), $s['per_page'] ); ?></select></label>
				</div>
				<p class="description"><?php esc_html_e( 'Age limits are kept in ascending order. Score weights: title 10, words up to 40, image 20, headings 15, category 10, excerpt 5. Unsupported criteria are excluded from the total.', 'm7tawa-draft-rescue' ); ?></p>
			</section>
			<section class="m7dr-panel">
				<h2><?php esc_html_e( 'Content types', 'm7tawa-draft-rescue' ); ?></h2>
				<?php foreach ( M7DR_Core::available_types() as $type => $obj ) : ?>
					<label class="m7dr-block"><input type="checkbox" name="m7dr_settings[types][]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $s['types'], true ) ); ?>> <?php echo esc_html( $obj->labels->name ); ?></label>
				<?php endforeach; ?>
			</section>
			<section class="m7dr-panel">
				<h2><?php esc_html_e( 'Reminders and weekly report', 'm7tawa-draft-rescue' ); ?></h2>
				<label class="m7dr-block"><input type="checkbox" name="m7dr_settings[widget]" value="1" <?php checked( $s['widget'] ); ?>> <?php esc_html_e( 'Show the dashboard widget', 'm7tawa-draft-rescue' ); ?></label>
				<label class="m7dr-block"><input type="checkbox" name="m7dr_settings[daily]" value="1" <?php checked( $s['daily'] ); ?>> <?php esc_html_e( 'Daily email reminder when forgotten drafts exist', 'm7tawa-draft-rescue' ); ?></label>
				<label class="m7dr-block"><input type="checkbox" name="m7dr_settings[weekly]" value="1" <?php checked( $s['weekly'] ); ?>> <?php esc_html_e( 'Weekly email report every Monday', 'm7tawa-draft-rescue' ); ?></label>
				<p class="description"><?php esc_html_e( 'Emails are disabled by default. When enabled, aggregate counts are sent to the WordPress site administrator email at approximately 9 AM in the site timezone. Delivery depends on WP-Cron and your mail configuration.', 'm7tawa-draft-rescue' ); ?></p>
			</section>
			<p><button class="button button-primary"><?php esc_html_e( 'Save settings', 'm7tawa-draft-rescue' ); ?></button></p>
		</form>
		<?php
	}

	public static function save_settings() {
		if ( ! M7DR_Core::manager() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'm7tawa-draft-rescue' ) );
		}
		check_admin_referer( 'm7dr_settings', 'm7dr_nonce' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- individual settings are validated in sanitize_settings.
		$raw = isset( $_POST['m7dr_settings'] ) && is_array( $_POST['m7dr_settings'] ) ? wp_unslash( $_POST['m7dr_settings'] ) : array();
		update_option( M7DR_Core::OPTION, M7DR_Core::sanitize_settings( $raw ), false );
		delete_transient( 'm7dr_overview_' . get_current_user_id() );
		M7DR_Core::schedule();
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'm7dr_notice' => 'settings' ) ) );
		exit;
	}

	private static function reports() {
		$statuses = array( 'draft', 'pending', 'future', 'publish', 'private' );
		$days = absint( self::get( 'days', '0' ) );
		if ( ! in_array( $days, array( 0, 7, 30, 90 ), true ) ) {
			$days = 0;
		}
		$threshold = $days ? time() - $days * DAY_IN_SECONDS : 0;
		$tracked = array( 'key' => '_m7dr_rescued_at', 'value' => $threshold, 'compare' => '>=', 'type' => 'NUMERIC' );
		$published = array( 'key' => '_m7dr_published_at', 'compare' => 'EXISTS' );
		// Exact recovery history uses private metadata; this admin-only report is requested explicitly and rows are paginated.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$started_count = self::count( array( 'post_status' => $statuses, 'meta_query' => array( $tracked ) ) );
		$published_count = self::count( array( 'post_status' => $statuses, 'meta_query' => array( $tracked, $published ) ) );
		$rate = $started_count ? round( $published_count / $started_count * 100 ) : 0;
		$page = max( 1, absint( self::get( 'paged', '1' ) ) );
		$query = new WP_Query( M7DR_Core::scope( array(
			'post_status' => $statuses, 'meta_query' => array( 'recovery_date' => $tracked ),
			'orderby' => array( 'recovery_date' => 'DESC', 'ID' => 'DESC' ),
			'posts_per_page' => M7DR_Core::settings()['per_page'], 'paged' => $page,
		) ) );
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		?>
		<section class="m7dr-panel">
			<h2><?php esc_html_e( 'Recovery report', 'm7tawa-draft-rescue' ); ?></h2>
			<form class="m7dr-report-filter" method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
				<input type="hidden" name="page" value="m7dr-drafts"><input type="hidden" name="tab" value="reports">
				<label><?php esc_html_e( 'Recovery start period', 'm7tawa-draft-rescue' ); ?> <select name="days"><?php self::options( array( 0 => __( 'All time', 'm7tawa-draft-rescue' ), 7 => __( 'Last 7 days', 'm7tawa-draft-rescue' ), 30 => __( 'Last 30 days', 'm7tawa-draft-rescue' ), 90 => __( 'Last 90 days', 'm7tawa-draft-rescue' ) ), $days ); ?></select></label> <button class="button"><?php esc_html_e( 'Apply filters', 'm7tawa-draft-rescue' ); ?></button>
			</form>
			<div class="m7dr-stats">
				<div class="m7dr-stat"><span><?php esc_html_e( 'Recovery started', 'm7tawa-draft-rescue' ); ?></span><strong><?php echo esc_html( $started_count ); ?></strong></div>
				<div class="m7dr-stat m7dr-green"><span><?php esc_html_e( 'Reached publication', 'm7tawa-draft-rescue' ); ?></span><strong><?php echo esc_html( $published_count ); ?></strong></div>
				<div class="m7dr-stat"><span><?php esc_html_e( 'Not yet published', 'm7tawa-draft-rescue' ); ?></span><strong><?php echo esc_html( max( 0, $started_count - $published_count ) ); ?></strong></div>
				<div class="m7dr-stat m7dr-green"><span><?php esc_html_e( 'Recovery success rate', 'm7tawa-draft-rescue' ); ?></span><strong><?php echo esc_html( $rate ); ?>%</strong></div>
			</div>
			<p class="description"><?php esc_html_e( 'A recovery is recorded when Resume draft is used, or an active forgotten draft advances to review, scheduling or publication. Each post is counted once; trashed and deleted items are excluded. The rate means reached publication at least once, not currently public.', 'm7tawa-draft-rescue' ); ?></p>
			<div class="m7dr-table-scroll">
				<table class="widefat striped"><thead><tr>
					<th><?php esc_html_e( 'Draft title', 'm7tawa-draft-rescue' ); ?></th>
					<th><?php esc_html_e( 'Recovery started', 'm7tawa-draft-rescue' ); ?></th>
					<th><?php esc_html_e( 'Days inactive at recovery', 'm7tawa-draft-rescue' ); ?></th>
					<th><?php esc_html_e( 'First publication after recovery', 'm7tawa-draft-rescue' ); ?></th>
					<th><?php esc_html_e( 'Current status', 'm7tawa-draft-rescue' ); ?></th>
				</tr></thead><tbody>
					<?php
					$shown = 0;
					foreach ( $query->posts as $post ) :
						if ( ! M7DR_Core::can_edit( $post, $statuses ) ) {
							continue;
						}
						++$shown;
						$started = (int) get_post_meta( $post->ID, '_m7dr_rescued_at', true );
						$pub = (int) get_post_meta( $post->ID, '_m7dr_published_at', true );
						$status = get_post_status_object( $post->post_status );
						?>
						<tr>
							<td><a href="<?php echo esc_url( get_edit_post_link( $post->ID, 'raw' ) ); ?>"><?php echo esc_html( $post->post_title ?: __( '(Untitled draft)', 'm7tawa-draft-rescue' ) ); ?></a></td>
							<td><?php echo esc_html( $started ? wp_date( get_option( 'date_format' ), $started ) : '—' ); ?></td>
							<td><?php echo esc_html( get_post_meta( $post->ID, '_m7dr_rescued_age', true ) ); ?></td>
							<td><?php echo esc_html( $pub ? wp_date( get_option( 'date_format' ), $pub ) : '—' ); ?></td>
							<td><?php echo esc_html( $status ? $status->label : $post->post_status ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if ( ! $shown ) : ?><tr><td colspan="5"><?php esc_html_e( 'No recovery activity recorded yet.', 'm7tawa-draft-rescue' ); ?></td></tr><?php endif; ?>
				</tbody></table>
			</div>
			<?php self::pagination( $query, $page, array( 'tab' => 'reports', 'days' => $days ) ); ?>
		</section>
		<?php
	}

	public static function widget() {
		if ( current_user_can( 'edit_posts' ) && M7DR_Core::settings()['widget'] ) {
			wp_add_dashboard_widget( 'm7dr_dashboard', __( 'M7tawa Draft Rescue', 'm7tawa-draft-rescue' ), array( __CLASS__, 'widget_content' ) );
		}
	}

	public static function widget_content() {
		$key = 'm7dr_widget_' . get_current_user_id();
		$scope = md5( wp_json_encode( array( M7DR_Core::allowed_types(), M7DR_Core::manager(), M7DR_Core::settings()['stale'], wp_date( 'Y-m-d' ) ) ) );
		$summary = get_transient( $key );
		if ( ! is_array( $summary ) || $scope !== ( $summary['scope'] ?? '' ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only the cached, capability-scoped forgotten count is needed by the widget.
			$count = self::count( array( 'date_query' => array( M7DR_Core::age_query( M7DR_Core::settings()['stale'] ) ), 'meta_query' => M7DR_Core::active_meta() ) );
			set_transient( $key, array( 'scope' => $scope, 'count' => $count ), 45 );
		} else {
			$count = (int) $summary['count'];
		}
		echo '<p><strong>';
		/* translators: %d: number of forgotten drafts. */
		echo esc_html( sprintf( __( 'You have %d active forgotten drafts to review.', 'm7tawa-draft-rescue' ), $count ) );
		echo '</strong></p><p><a class="button" href="' . esc_url( self::url( array( 'age' => 'forgotten' ) ) ) . '">' . esc_html__( 'View forgotten drafts', 'm7tawa-draft-rescue' ) . '</a></p>';
	}
}
