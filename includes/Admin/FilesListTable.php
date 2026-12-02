<?php

namespace LabelvierMediaUsage\Admin;

use LabelvierMediaUsage\DeleteQueue;
use LabelvierMediaUsage\Deleter;
use LabelvierMediaUsage\FileRepository;
use LabelvierMediaUsage\FileRules;
use LabelvierMediaUsage\Network;

if (!class_exists('WP_List_Table')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table of indexed files.
 */
class FilesListTable extends \WP_List_Table {

	private array $filters;
	private FileRepository $repo;
	private int $matching_size = 0;
	private string $baseurl;

	/** @var array<int, int> Ids of files in pending/running delete jobs, as keys. */
	private array $scheduled = [];

	/** Whether the current user may delete (only super admins on a network). */
	private bool $can_delete;

	public function __construct(array $filters) {
		parent::__construct(['singular' => 'file', 'plural' => 'lvmu-files', 'ajax' => false]);
		$this->filters = $filters;
		$this->repo    = new FileRepository();
		$this->baseurl = untrailingslashit(wp_get_upload_dir()['baseurl']);
		$this->scheduled = array_flip(DeleteQueue::scheduled_ids());
		$this->can_delete = Network::can_delete();
	}

	public function get_columns(): array {
		$columns = [
			'cb'        => '<input type="checkbox">',
			'thumb'     => '<span class="screen-reader-text">' . esc_html__('Preview', 'labelvier-media-usage') . '</span>',
			'file'      => __('File', 'labelvier-media-usage'),
			'file_type' => __('Type', 'labelvier-media-usage'),
			'role'      => __('Role', 'labelvier-media-usage'),
			'size'      => __('Size', 'labelvier-media-usage'),
			'media'     => __('Media item', 'labelvier-media-usage'),
			'usage'     => __('Usage', 'labelvier-media-usage'),
			'mtime'     => __('Modified', 'labelvier-media-usage'),
		];
		if (!$this->can_delete) {
			unset($columns['cb']);
		}
		return $columns;
	}

	protected function get_sortable_columns(): array {
		return [
			'file'  => ['path', false],
			'size'  => ['size', true],
			'mtime' => ['mtime', false],
			'usage' => ['usage_count', false],
		];
	}

	protected function get_bulk_actions(): array {
		if (!$this->can_delete || Deleter::disabled_reason() !== '') {
			return [];
		}
		return ['lvmu_delete' => __('Delete permanently', 'labelvier-media-usage')];
	}

	/** View definitions: key => [label, filter args]. */
	public static function view_defs(): array {
		return [
			'all'             => [__('All', 'labelvier-media-usage'), []],
			'unused'          => [__('Unused', 'labelvier-media-usage'), ['usage_status' => 'unused']],
			'orphaned'        => [__('Orphaned', 'labelvier-media-usage'), ['orphaned' => 1]],
			'copies'          => [__('Backups and copies', 'labelvier-media-usage'), ['category' => 'copy']],
			'originals'       => [__('Originals', 'labelvier-media-usage'), ['file_role' => 'original']],
			'webp'            => [__('WebP copies', 'labelvier-media-usage'), ['file_role' => 'webp']],
		];
	}

	/** "(count)" or "(count, size)" label for a view. */
	protected static function count_label(int $total, int $bytes): string {
		/* translators: %s: number of items */
		$items = sprintf(_n('%s item', '%s items', $total, 'labelvier-media-usage'), number_format_i18n($total));
		if ($total <= 0 && $bytes <= 0) {
			return '(' . $items . ')';
		}
		/* translators: 1: number of items, 2: total size */
		return sprintf(__('(%1$s - %2$s)','labelvier-media-usage'), $items, Page::format_size_mb($bytes));
	}

	protected function get_views(): array {
		$defs    = self::view_defs();
		$current = Page::filter_args($this->filters);
		$views   = [];
		foreach ($defs as $key => [$label, $args]) {
			$q     = $this->repo->query(array_merge($args, ['per_page' => 1, 'media_only' => true]) + ['orphaned' => !empty($args['orphaned'])]);
			if ($key === 'copies' && !(int) $q['total'] && $current != $args) {
				continue; // Only show this view when there is something to check.
			}
			$class = ($current == $args && empty($_GET['s'])) ? ' class="current" aria-current="page"' : '';
			$views[$key] = '<a href="' . esc_url(Page::list_url($args)) . '"' . $class . '>' . esc_html($label)
				. ' <span class="count">' . esc_html(self::count_label((int) $q['total'], (int) $q['total_size'])) . '</span></a>';
		}
		return $views;
	}

	public function prepare_items(): void {
		$per_page = (int) get_user_option('lvmu_per_page');
		if ($per_page < 1) {
			$per_page = 50;
		}
		$orderby = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'size';
		$order   = isset($_GET['order']) && strtolower(sanitize_key(wp_unslash($_GET['order']))) === 'asc' ? 'asc' : 'desc';
		if (!isset($_GET['orderby'])) {
			$order = 'desc';
		}

		$result = $this->repo->query($this->filters + [
			'orderby'  => $orderby,
			'order'    => $order,
			'page'     => $this->get_pagenum(),
			'per_page' => $per_page,
		]);

		$this->items         = $result['items'];
		$this->matching_size = $result['total_size'];
		$this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns(), 'file'];
		$this->set_pagination_args(['total_items' => $result['total'], 'per_page' => $per_page]);
	}

	public function no_items(): void {
		esc_html_e('No files found.', 'labelvier-media-usage');
	}

	/** Gmail-style "select all matching" and the used-files override. */
	protected function extra_tablenav($which): void {
		if ($which !== 'top' || !$this->can_delete || Deleter::disabled_reason() !== '') {
			return;
		}
		echo '<div class="alignleft actions lvmu-bulk-extra">';
		echo '<input type="hidden" name="lvmu_select_all" id="lvmu-select-all" value="0">';
		echo '<label class="lvmu-check"><input type="checkbox" name="lvmu_allow_used" id="lvmu-allow-used" value="1"> ' . esc_html__('Also delete files marked as used', 'labelvier-media-usage') . '</label>';
		echo '</div>';
		echo '<div class="lvmu-allow-warning notice notice-warning inline" id="lvmu-used-warning" hidden><p>' . esc_html__('Warning: files marked as used are referenced in your content. Deleting them will break images and links.', 'labelvier-media-usage') . '</p></div>';
		$sched = DeleteQueue::scheduled_ids();
		$base  = $this->repo->deletable_totals($this->filters, false, $sched);
		$used  = $this->repo->deletable_totals($this->filters, true, $sched);
		echo '<div class="lvmu-select-all-bar" id="lvmu-select-all-bar" hidden role="status" aria-live="polite"'
			. ' data-total="' . esc_attr((string) $base['count']) . '"'
			. ' data-total-h="' . esc_attr(number_format_i18n($base['count'])) . '"'
			. ' data-size="' . esc_attr((string) $base['size']) . '"'
			. ' data-size-h="' . esc_attr(size_format($base['size'])) . '"'
			. ' data-total-used="' . esc_attr((string) $used['count']) . '"'
			. ' data-total-used-h="' . esc_attr(number_format_i18n($used['count'])) . '"'
			. ' data-size-used="' . esc_attr((string) $used['size']) . '"'
			. ' data-size-used-h="' . esc_attr(size_format($used['size'])) . '"'
			. ' data-suspicious="' . esc_attr((string) $base['suspicious']) . '"'
			. ' data-suspicious-used="' . esc_attr((string) $used['suspicious']) . '"'
			. ' data-copies="' . esc_attr((string) $base['copies']) . '"'
			. ' data-copies-used="' . esc_attr((string) $used['copies']) . '"></div>';
	}

	/** Reason key when the file can never be deleted, otherwise null. */
	private function protected_reason(object $item): ?string {
		return FileRules::protected((string) $item->path);
	}

	private function is_protected(object $item): bool {
		return $this->protected_reason($item) !== null;
	}

	private function is_suspicious(object $item): bool {
		return FileRules::suspicious((string) $item->path);
	}

	private function copy_reason(object $item): ?string {
		return $item->file_flag === 'copy' ? ((string) $item->flag_reason ?: 'media_copy') : null;
	}

	/** Extra data attributes for the confirm dialogs. */
	private function warn_attrs(object $item): string {
		return ($this->is_suspicious($item) ? ' data-lvmu-suspicious="1"' : '') . ($this->copy_reason($item) !== null ? ' data-lvmu-copy="1"' : '');
	}

	protected function column_cb($item): void {
		if ($this->is_protected($item)) {
			$hint = __('This file is protected and is never deleted.', 'labelvier-media-usage');
			printf(
				'<label class="screen-reader-text" for="lvmu-cb-%1$d">%2$s <span class="lvmu-protected-hint">(%3$s)</span></label><input type="checkbox" id="lvmu-cb-%1$d" data-lvmu-protected="1" disabled title="%4$s">',
				(int) $item->id,
				esc_html($item->filename),
				esc_html($hint),
				esc_attr($hint)
			);
			return;
		}
		if (isset($this->scheduled[(int) $item->id])) {
			printf(
				'<label class="screen-reader-text" for="lvmu-cb-%1$d">%2$s</label><input type="checkbox" id="lvmu-cb-%1$d" disabled title="%3$s">',
				(int) $item->id,
				esc_html($item->filename),
				esc_attr__('Scheduled for deletion', 'labelvier-media-usage')
			);
			return;
		}
		if ($item->usage_status === 'used') {
			$hint = __("Check 'Also delete files marked as used' to select this file", 'labelvier-media-usage');
			printf(
				'<label class="screen-reader-text" for="lvmu-cb-%1$d">%3$s <span class="lvmu-used-hint">(%4$s)</span></label><input type="checkbox" id="lvmu-cb-%1$d" name="file[]" value="%1$d" data-size="%2$d" data-lvmu-used="1"%6$s disabled title="%5$s">',
				(int) $item->id,
				(int) $item->size,
				esc_html($item->filename),
				esc_html($hint),
				esc_attr($hint),
				$this->warn_attrs($item)
			);
			return;
		}
		printf(
			'<label class="screen-reader-text" for="lvmu-cb-%1$d">%3$s</label><input type="checkbox" id="lvmu-cb-%1$d" name="file[]" value="%1$d" data-size="%2$d"%4$s>',
			(int) $item->id,
			(int) $item->size,
			esc_html($item->filename),
			$this->warn_attrs($item)
		);
	}

	private function file_url(object $item): string {
		$parts = array_map('rawurlencode', explode('/', $item->path));
		return $this->baseurl . '/' . implode('/', $parts);
	}

	protected function column_thumb($item): void {
		$previewable = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico'];
		if ($item->file_type === 'image' && in_array($item->extension, $previewable, true)) {
			echo '<img class="lvmu-thumb" src="' . esc_url($this->file_url($item)) . '" width="40" height="40" loading="lazy" alt="">';
			return;
		}
		$icons = [
			'image' => 'format-image', 'video' => 'video-alt3', 'audio' => 'format-audio', 'document' => 'media-document',
			'archive' => 'archive', 'database' => 'database', 'log' => 'text-page', 'code' => 'editor-code', 'other' => 'media-default',
		];
		echo '<span class="lvmu-thumb lvmu-thumb--icon dashicons dashicons-' . esc_attr($icons[$item->file_type] ?? 'media-default') . '" aria-hidden="true"></span>';
	}

	protected function column_file($item): void {
		$dir = dirname($item->path);
		echo '<strong class="lvmu-filename">' . esc_html($item->filename) . '</strong>';
		$scheduled = isset($this->scheduled[(int) $item->id]);
		if ($scheduled) {
			echo ' <span class="lvmu-badge lvmu-badge--scheduled">' . esc_html__('Scheduled for deletion', 'labelvier-media-usage') . '</span>';
		}
		$reason = $this->protected_reason($item);
		if ($reason !== null) {
			$label = FileRules::reason_label($reason);
			echo ' <span class="lvmu-badge lvmu-badge--protected" title="' . esc_attr($label) . '">' . esc_html__('Protected', 'labelvier-media-usage') . ' <span class="lvmu-badge__reason">(' . esc_html($label) . ')</span></span>';
		}
		$copy = $this->copy_reason($item);
		if ($copy !== null) {
			$tip = FileRules::copy_tip($copy);
			echo ' <span class="lvmu-badge lvmu-badge--copy" title="' . esc_attr($tip) . '">' . esc_html(FileRules::copy_label($copy)) . '<span class="screen-reader-text"> ' . esc_html($tip) . '</span></span>';
		}
		if ($reason === null && $this->is_suspicious($item)) {
			$tip = __('PHP or script file in uploads. This can be a sign of a hacked site. Deleting it can also break something that relies on it.', 'labelvier-media-usage');
			echo ' <span class="lvmu-badge lvmu-badge--suspicious" title="' . esc_attr($tip) . '"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html__('Check this file', 'labelvier-media-usage') . '<span class="screen-reader-text"> ' . esc_html($tip) . '</span></span>';
		}
		echo '<br><span class="lvmu-path">' . esc_html($dir === '.' ? '/' : $dir . '/') . '</span>';

		$actions = [
			'view' => '<a href="' . esc_url($this->file_url($item)) . '" target="_blank" rel="noopener">' . esc_html__('View', 'labelvier-media-usage') . '</a>',
		];
		if ($item->attachment_id) {
			$edit = get_edit_post_link((int) $item->attachment_id);
			if ($edit) {
				$actions['edit'] = '<a href="' . esc_url($edit) . '">' . esc_html__('Edit attachment', 'labelvier-media-usage') . '</a>';
			}
		}
		$del = wp_nonce_url(Page::url(['lvmu_action' => 'delete', 'file' => (int) $item->id]), 'lvmu_delete_' . (int) $item->id);
		if (!$this->can_delete || $scheduled || $this->is_protected($item) || Deleter::disabled_reason() !== '') {
			// No delete action without the right, while scheduled, indexing or without a complete index.
		} elseif ($item->usage_status === 'used') {
			$actions['delete'] = '<a class="submitdelete lvmu-confirm lvmu-delete--locked" href="' . esc_url($del) . '" data-lvmu-used="1"' . $this->warn_attrs($item) . ' aria-disabled="true" title="' . esc_attr__("Check 'Also delete files marked as used' to delete this file", 'labelvier-media-usage') . '">' . esc_html__('Delete', 'labelvier-media-usage') . '</a>';
		} else {
			$actions['delete'] = '<a class="submitdelete lvmu-confirm" href="' . esc_url($del) . '"' . $this->warn_attrs($item) . '>' . esc_html__('Delete', 'labelvier-media-usage') . '</a>';
		}
		echo $this->row_actions($actions); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	protected function column_file_type($item): void {
		$labels = Page::type_labels();
		echo esc_html($labels[$item->file_type] ?? $item->file_type);
		echo '<br><span class="description">.' . esc_html($item->extension) . '</span>';
	}

	protected function column_role($item): void {
		$labels = Page::role_labels();
		echo '<span class="lvmu-badge lvmu-badge--' . esc_attr($item->file_role) . '"' . ($item->file_role === 'original' ? ' title="' . esc_attr(Page::original_tip()) . '"' : '') . '>' . esc_html($labels[$item->file_role] ?? $item->file_role) . '</span>';
	}

	protected function column_size($item): void {
		echo esc_html(size_format((int) $item->size, 1));
	}

	protected function column_media($item): void {
		if (!$item->attachment_id) {
			echo '<span aria-label="' . esc_attr__('Not in Media Library', 'labelvier-media-usage') . '">&mdash;</span>';
			return;
		}
		$title = get_the_title((int) $item->attachment_id);
		$edit  = get_edit_post_link((int) $item->attachment_id);
		/* translators: %d: attachment ID */
		$title = $title !== '' ? $title : sprintf(__('Attachment #%d', 'labelvier-media-usage'), (int) $item->attachment_id);
		if ($edit) {
			echo '<a href="' . esc_url($edit) . '">' . esc_html($title) . '</a>';
		} else {
			echo esc_html($title);
		}
	}

	protected function column_usage($item): void {
		$labels = [
			'used'    => __('Used', 'labelvier-media-usage'),
			'unused'  => __('Unused', 'labelvier-media-usage'),
			'unknown' => __('Unknown', 'labelvier-media-usage'),
		];
		$status = $item->usage_status;
		echo '<span class="lvmu-badge lvmu-badge--' . esc_attr($status) . '">' . esc_html($labels[$status] ?? $status) . '</span>';
		if ($status !== 'used') {
			return;
		}
		echo ' <span class="description">' . esc_html(number_format_i18n((int) $item->usage_count)) . '&times;</span>';

		if (class_exists('\LabelvierMediaUsage\Usage\UsageLookup') && method_exists('\LabelvierMediaUsage\Usage\UsageLookup', 'sources_for')) {
			$sources = \LabelvierMediaUsage\Usage\UsageLookup::sources_for($item);
			if ($sources) {
				echo '<details class="lvmu-details"><summary>' . esc_html__('Where used', 'labelvier-media-usage') . '</summary><ul>';
				foreach ($sources as $src) {
					echo '<li>';
					if (!empty($src['url'])) {
						echo '<a href="' . esc_url($src['url']) . '">' . esc_html($src['label']) . '</a>';
					} else {
						echo esc_html($src['label']);
					}
					echo '</li>';
				}
				echo '</ul></details>';
			}
		}
	}

	protected function column_mtime($item): void {
		$ts = (int) $item->mtime;
		echo '<span title="' . esc_attr(wp_date('Y-m-d H:i:s', $ts)) . '">' . esc_html(wp_date(get_option('date_format'), $ts)) . '</span>';
	}

	protected function column_default($item, $column_name): void {
		echo '';
	}
}
