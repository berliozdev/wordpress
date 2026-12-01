<?php
/**
 * Berlioz Dev — désinstallation : options, méta utilisateur, transients,
 * tâche planifiée et répertoire de données (sauvegardes, exports) supprimés.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-berlioz-util.php';
require_once __DIR__ . '/includes/class-berlioz-settings.php';

foreach (Berlioz_Settings::ALL_OPTIONS as $option) {
    delete_option($option);
    if (is_multisite()) {
        delete_site_option($option);
    }
}

delete_metadata('user', 0, 'berlioz_dev_last_login', '', true);
delete_metadata('user', 0, 'berlioz_dev_password_changed', '', true);
delete_metadata('user', 0, 'berlioz_dev_locked_roles', '', true);

foreach (array('debuglog', 'userenum') as $probe) {
    delete_site_transient('berlioz_dev_probe_' . $probe);
}

wp_clear_scheduled_hook('berlioz_dev_heartbeat');

Berlioz_Util::rrmdir(Berlioz_Util::uploads_base() . '/' . Berlioz_Util::DATA_DIR_NAME);
