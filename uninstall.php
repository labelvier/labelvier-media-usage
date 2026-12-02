<?php
/**
 * Removes the plugin tables, options and scheduled actions when the plugin is deleted.
 * On a network this is done for every site.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

$lvmu_uninstall_site = static function () {
	global $wpdb;

	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}lvmu_files");
	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}lvmu_refs");
	$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'lvmu\\_%'");
	$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_lvmu\\_%' OR option_name LIKE '\\_transient\\_timeout\\_lvmu\\_%'");

	// All actions of the plugin (index, delete jobs, lvmu_measure_site_size) are in the group lvmu.
	// Deactivation already unschedules them; this covers Action Scheduler loaded by another plugin.
	if (function_exists('as_unschedule_all_actions')) {
		try {
			as_unschedule_all_actions('', [], 'lvmu');
		} catch (\Throwable $e) {
			// No Action Scheduler tables on this site.
		}
	}
};

if (!is_multisite()) {
	$lvmu_uninstall_site();
	return;
}

$lvmu_offset = 0;
do {
	$lvmu_ids = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $lvmu_offset, 'archived' => null, 'deleted' => null]);
	foreach ($lvmu_ids as $lvmu_id) {
		switch_to_blog((int) $lvmu_id);
		$lvmu_uninstall_site();
		restore_current_blog();
	}
	$lvmu_offset += 100;
} while (count($lvmu_ids) === 100);
