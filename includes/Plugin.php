<?php

namespace LabelvierMediaUsage;

use LabelvierMediaUsage\Admin\NetworkPage;
use LabelvierMediaUsage\Admin\Page;

/**
 * Wires all parts of the plugin together.
 */
class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		return self::$instance ??= new self();
	}

	public function boot(): void {
		add_action('init', static function () {
			load_plugin_textdomain('labelvier-media-usage', false, dirname(plugin_basename(LVMU_FILE)) . '/languages');
		});
		Updater::register();
		if (!Scheduler::is_supported()) {
			// Switched off on a network through the lvmu_multisite_enabled filter.
			add_action('admin_notices', [self::class, 'multisite_notice']);
			add_action('network_admin_notices', [self::class, 'multisite_notice']);
		} else {
			// Per site: on a network every site gets its own tables on its first request.
			Schema::maybe_install();
			Scheduler::register();
			DeleteQueue::register();
			SiteSize::register();

			if (is_admin()) {
				Page::register();
			}
			if (is_multisite()) {
				add_filter('wpmu_drop_tables', [Network::class, 'drop_tables'], 10, 2);
				if (is_network_admin()) {
					NetworkPage::register();
				}
			}
		}

		if (defined('WP_CLI') && WP_CLI && class_exists(Cli::class)) {
			\WP_CLI::add_command('lvmu', Cli::class);
		}
	}

	public static function multisite_notice(): void {
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if ($screen && !in_array($screen->id, ['plugins', 'plugins-network'], true)) {
			return;
		}
		if (!current_user_can('activate_plugins')) {
			return;
		}
		echo '<div class="notice notice-error"><p>'
			. esc_html__('Label Vier Media Usage is switched off on this network.', 'labelvier-media-usage')
			. '</p></div>';
	}

	/**
	 * On a network activation only sets up the current site. The other sites create their
	 * tables on their next request (Schema::maybe_install) and schedule their nightly index
	 * then (Scheduler::ensure_nightly), so a large network is not set up in one request.
	 */
	public static function activate(): void {
		Schema::install();
		// Action Scheduler may not be initialised yet on activation, the nightly
		// action is (re)scheduled on the next request by Scheduler::ensure_nightly().
		update_option('lvmu_needs_schedule', 1, false);
	}

	/**
	 * @param bool $network_wide True when deactivated for the whole network.
	 */
	public static function deactivate($network_wide = false): void {
		$cleanup = static function () {
			if (function_exists('as_unschedule_all_actions')) {
				try {
					as_unschedule_all_actions('', [], Scheduler::GROUP);
				} catch (\Throwable $e) {
					// A site of the network that never ran the plugin has no Action Scheduler tables.
				}
			}
			delete_option('lvmu_needs_schedule');
		};
		if ($network_wide && is_multisite()) {
			Network::each_site(static fn() => $cleanup());
			return;
		}
		$cleanup();
	}
}
