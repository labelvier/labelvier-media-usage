<?php

namespace LabelvierMediaUsage;

/**
 * Multisite support. Every site of a network indexes its own uploads folder and its own
 * tables: the main site skips `uploads/sites/` (the folders of the other sites) and the
 * global network tables, a subsite only sees `uploads/sites/{id}` and `{prefix}{id}_*`.
 */
class Network {

	/** Global tables of a network (base prefix) that never hold site content. */
	public const NETWORK_TABLES = ['blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions', 'sitecategories'];

	/** Tables (without prefix) the plugin creates per site. */
	public const PLUGIN_TABLES = ['lvmu_files', 'lvmu_refs'];

	/** Spread the nightly runs of a network over this many minutes after 03:00. */
	public const NIGHTLY_SPREAD = 180;

	public static function is_multisite(): bool {
		return function_exists('is_multisite') && is_multisite();
	}

	/** True on the main site of a network (which has the other sites' folders in its uploads). */
	public static function is_main_site(): bool {
		return self::is_multisite() && is_main_site();
	}

	/**
	 * Uploads-relative directories that belong to other sites and are never indexed.
	 *
	 * @return string[]
	 */
	public static function excluded_dirs(): array {
		$dirs = self::is_main_site() ? ['sites'] : [];
		/**
		 * Filters the uploads-relative directories that are skipped while indexing.
		 *
		 * @param string[] $dirs Default `['sites']` on the main site of a network, otherwise empty.
		 */
		return array_values(array_filter(array_map(
			static fn($d) => trim(wp_normalize_path((string) $d), '/'),
			(array) apply_filters('lvmu_excluded_upload_dirs', $dirs)
		)));
	}

	/** True when an uploads-relative path is inside an excluded directory. */
	public static function is_excluded(string $relative): bool {
		$relative = ltrim(wp_normalize_path($relative), '/');
		foreach (self::excluded_dirs() as $dir) {
			if ($relative === $dir || str_starts_with($relative, $dir . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Full names of the global network tables. Empty on a single site.
	 *
	 * @return string[]
	 */
	public static function network_tables(): array {
		if (!self::is_multisite()) {
			return [];
		}
		global $wpdb;
		return array_map(static fn($t) => $wpdb->base_prefix . $t, self::NETWORK_TABLES);
	}

	/**
	 * Capability needed to delete files, schedule bulk deletes and manage delete jobs.
	 * On a network only super admins can delete; site admins see the overview only.
	 */
	public static function delete_capability(): string {
		/**
		 * Filters the capability needed to delete files.
		 *
		 * @param string $cap Default `manage_network_options` on multisite, `manage_options` on a single site.
		 */
		return (string) apply_filters('lvmu_delete_capability', self::is_multisite() ? 'manage_network_options' : 'manage_options');
	}

	public static function can_delete(?int $user_id = null): bool {
		$cap = self::delete_capability();
		return $user_id === null ? current_user_can($cap) : user_can($user_id, $cap);
	}

	/**
	 * Minutes after 03:00 at which the nightly run of this site starts. Spread over the
	 * sites of a network so they do not all index at the same time.
	 */
	public static function nightly_offset(): int {
		$offset = self::is_multisite() ? (get_current_blog_id() * 7) % self::NIGHTLY_SPREAD : 0;
		/**
		 * Filters the number of minutes after 03:00 (site time) the nightly index starts.
		 *
		 * @param int $offset Minutes.
		 * @param int $blog_id Current site.
		 */
		return max(0, (int) apply_filters('lvmu_nightly_offset', $offset, get_current_blog_id()));
	}

	/**
	 * Run a callback on every site of the network (or once on a single site).
	 *
	 * @param callable(int): void $callback Receives the blog id.
	 */
	public static function each_site(callable $callback): void {
		if (!self::is_multisite()) {
			$callback(get_current_blog_id());
			return;
		}
		$page = 0;
		do {
			$ids = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $page * 100, 'archived' => null, 'deleted' => null]);
			foreach ($ids as $id) {
				switch_to_blog((int) $id);
				try {
					$callback((int) $id);
				} finally {
					restore_current_blog();
				}
			}
			$page++;
		} while (count($ids) === 100);
	}

	/**
	 * Drop the plugin tables when a site is deleted (filter wpmu_drop_tables).
	 *
	 * @param string[] $tables
	 * @param int      $blog_id
	 * @return string[]
	 */
	public static function drop_tables(array $tables, int $blog_id): array {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix($blog_id);
		foreach (self::PLUGIN_TABLES as $table) {
			$tables[] = $prefix . $table;
		}
		// Action Scheduler (bundled) keeps its tables per site; WordPress drops them with "IF EXISTS".
		foreach (['actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs'] as $table) {
			$tables[] = $prefix . $table;
		}
		return array_values(array_unique($tables));
	}

	/**
	 * Folders in `uploads/sites/` whose site no longer exists. Only on the main site.
	 *
	 * Measuring the size walks the folders: only do that in the background (SiteSize).
	 *
	 * @return array<int, array{blog_id: int, path: string, size: int}>
	 */
	public static function orphaned_site_dirs(bool $with_size = false): array {
		if (!self::is_main_site()) {
			return [];
		}
		$base = FileRepository::uploads_basedir() . '/sites';
		if (!is_dir($base)) {
			return [];
		}
		$found = [];
		foreach ((array) @scandir($base) as $entry) {
			if (!is_string($entry) || !ctype_digit($entry) || is_link($base . '/' . $entry) || !is_dir($base . '/' . $entry)) {
				continue;
			}
			if (get_site((int) $entry)) {
				continue;
			}
			$found[] = ['blog_id' => (int) $entry, 'path' => 'sites/' . $entry, 'size' => $with_size ? SiteSize::directory_size($base . '/' . $entry) : 0];
		}
		return $found;
	}
}
