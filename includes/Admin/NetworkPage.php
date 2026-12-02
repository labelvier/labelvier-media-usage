<?php

namespace LabelvierMediaUsage\Admin;

use LabelvierMediaUsage\FileRepository;
use LabelvierMediaUsage\Indexer\Finalizer;
use LabelvierMediaUsage\Network;
use LabelvierMediaUsage\ScanState;
use LabelvierMediaUsage\Schema;
use LabelvierMediaUsage\SiteSize;

/**
 * Network admin > Sites > Media Usage: an overview per site (size, unused media, last
 * index) and the folders of deleted sites. Read only: indexing and deleting happen on
 * the Media Usage page of each site.
 */
class NetworkPage {

	public const SLUG     = 'lvmu-network';
	public const CAP      = 'manage_network_options';
	public const PER_PAGE = 20;

	private static string $hook = '';

	public static function register(): void {
		add_action('network_admin_menu', [self::class, 'menu']);
		add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
	}

	public static function menu(): void {
		self::$hook = (string) add_submenu_page(
			'sites.php',
			__('Media Usage', 'labelvier-media-usage'),
			__('Media Usage', 'labelvier-media-usage'),
			self::CAP,
			self::SLUG,
			[self::class, 'render']
		);
	}

	public static function enqueue(string $hook): void {
		if ($hook !== self::$hook) {
			return;
		}
		$ver = LVMU_VERSION . '.' . (int) filemtime(LVMU_DIR . '/assets/admin.css');
		wp_enqueue_style('lvmu-admin', LVMU_URL . 'assets/admin.css', [], $ver);
	}

	/**
	 * Overview of one site, read on that site.
	 *
	 * @return array{indexed: bool, running: bool, last: int, media: int, unused_count: int, unused_size: int, size: ?array}
	 */
	public static function site_row(): array {
		$row = ['indexed' => false, 'running' => false, 'last' => 0, 'media' => 0, 'unused_count' => 0, 'unused_size' => 0, 'size' => SiteSize::stored()];

		$state          = ScanState::get();
		$row['running'] = $state['status'] === 'running';
		$summary        = get_option(Finalizer::SUMMARY_OPTION);
		// The tables of a site are created on its first request; without a summary there is no index yet.
		if (!is_array($summary) || get_option(Schema::OPTION) === false) {
			return $row;
		}
		$row['indexed'] = true;
		$row['last']    = (int) ($state['finished_at'] ?: ($summary['generated_at'] ?? 0));

		// Same numbers as the Media Usage page of the site: media files only.
		$media               = (new FileRepository())->summary(true);
		$row['media']        = (int) $media['total']['size'];
		$row['unused_count'] = (int) ($media['by_usage']['unused']['count'] ?? 0);
		$row['unused_size']  = (int) ($media['by_usage']['unused']['size'] ?? 0);
		return $row;
	}

	public static function render(): void {
		if (!current_user_can(self::CAP)) {
			wp_die(esc_html__('You are not allowed to access this page.', 'labelvier-media-usage'), 403);
		}

		$paged = max(1, isset($_GET['paged']) ? absint($_GET['paged']) : 1);
		$total = (int) get_sites(['count' => true, 'archived' => null, 'deleted' => null]);
		$ids   = get_sites(['fields' => 'ids', 'number' => self::PER_PAGE, 'offset' => ($paged - 1) * self::PER_PAGE, 'orderby' => 'id', 'archived' => null, 'deleted' => null]);

		echo '<div class="wrap lvmu-wrap">';
		echo '<h1>' . esc_html__('Media Usage', 'labelvier-media-usage') . '</h1>';
		echo '<p>' . esc_html__('Every site indexes its own uploads folder every night. Open a site to see its files and to clean up.', 'labelvier-media-usage') . '</p>';

		echo '<table class="widefat striped lvmu-network-table">';
		echo '<caption class="screen-reader-text">' . esc_html__('Media usage per site', 'labelvier-media-usage') . '</caption>';
		echo '<thead><tr>';
		foreach ([
			__('Site', 'labelvier-media-usage'),
			__('Size of the site', 'labelvier-media-usage'),
			__('Media', 'labelvier-media-usage'),
			__('Unused media', 'labelvier-media-usage'),
			__('Last index', 'labelvier-media-usage'),
		] as $label) {
			echo '<th scope="col">' . esc_html($label) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ($ids as $id) {
			$id = (int) $id;
			switch_to_blog($id);
			try {
				$row  = self::site_row();
				$name = get_bloginfo('name') ?: home_url();
				$url  = admin_url('upload.php?page=' . Page::SLUG);
				$home = home_url('/');
			} finally {
				restore_current_blog();
			}

			echo '<tr>';
			echo '<th scope="row"><a href="' . esc_url($url) . '"><strong>' . esc_html($name) . '</strong></a><br><span class="description">' . esc_html(untrailingslashit(preg_replace('#^https?://#', '', $home))) . '</span></th>';
			echo '<td>' . ($row['size'] ? esc_html(Page::format_size_mb((int) $row['size']['total'])) : '&mdash;') . '</td>';
			if (!$row['indexed']) {
				$status = $row['running'] ? __('Indexing…', 'labelvier-media-usage') : __('Not indexed yet', 'labelvier-media-usage');
				echo '<td>&mdash;</td><td>&mdash;</td><td>' . esc_html($status) . '</td>';
			} else {
				echo '<td>' . esc_html(Page::format_size_mb($row['media'])) . '</td>';
				/* translators: 1: number of files, 2: total size */
				echo '<td>' . esc_html(sprintf(_n('%1$s file (%2$s)', '%1$s files (%2$s)', $row['unused_count'], 'labelvier-media-usage'), number_format_i18n($row['unused_count']), Page::format_size_mb($row['unused_size']))) . '</td>';
				$when = $row['last']
					/* translators: %s: relative time, like "2 hours" */
					? sprintf(__('%s ago', 'labelvier-media-usage'), human_time_diff($row['last']))
					: '—';
				echo '<td>' . esc_html($row['running'] ? __('Indexing…', 'labelvier-media-usage') : $when) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil($total / self::PER_PAGE);
		if ($pages > 1) {
			echo '<nav class="tablenav" aria-label="' . esc_attr__('Pages', 'labelvier-media-usage') . '"><div class="tablenav-pages">';
			echo wp_kses_post((string) paginate_links([
				'base'    => add_query_arg('paged', '%#%'),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			]));
			echo '</div></nav>';
		}

		self::render_orphaned_sites();
		echo '</div>';
	}

	/** Folders in uploads/sites/ of sites that no longer exist, measured with the main site. */
	private static function render_orphaned_sites(): void {
		switch_to_blog(get_main_site_id());
		try {
			$dirs = SiteSize::orphaned_sites();
			// Measured in the background: leave out a folder whose site exists again.
			$dirs = array_values(array_filter($dirs, static fn($d) => !get_site((int) $d['blog_id'])));
		} finally {
			restore_current_blog();
		}
		if (!$dirs) {
			return;
		}

		$size = array_sum(array_map(static fn($d) => (int) $d['size'], $dirs));
		echo '<div class="lvmu-box">';
		echo '<h2>' . esc_html(sprintf(
			/* translators: %s: total size */
			__('Folders of deleted sites: %s', 'labelvier-media-usage'),
			Page::format_size_mb($size)
		)) . '</h2>';
		echo '<p>' . esc_html__('These folders in uploads belong to sites that no longer exist. No site uses them. The plugin does not delete them: check them and remove them through SFTP or the file manager of the hosting.', 'labelvier-media-usage') . '</p>';
		echo '<ul>';
		foreach ($dirs as $dir) {
			echo '<li><code>' . esc_html('uploads/' . $dir['path']) . '</code> &mdash; ' . esc_html(Page::format_size_mb((int) $dir['size'])) . '</li>';
		}
		echo '</ul></div>';
	}
}
