<?php
/**
 * Plugin Name:       Chick Service CRM
 * Description:       Internal CRM and website production platform for Chick Service.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Chick Service
 * Author URI:        https://chickservice.com
 * License:           Proprietary
 * Text Domain:       chick-crm
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('CCRM_VERSION', '0.1.0');
define('CCRM_FILE', __FILE__);
define('CCRM_DIR', plugin_dir_path(__FILE__));
define('CCRM_URL', plugin_dir_url(__FILE__));

$ccrm_autoload = CCRM_DIR . 'vendor/autoload.php';
if (is_readable($ccrm_autoload)) {
    require_once $ccrm_autoload;
} else {
    // Fallback PSR-4 autoloader so the plugin runs without Composer on the server.
    spl_autoload_register(static function (string $class): void {
        $prefix = 'ChickCRM\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $path = CCRM_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_readable($path)) {
            require_once $path;
        }
    });
}

register_activation_hook(__FILE__, [\ChickCRM\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\ChickCRM\Plugin::class, 'deactivate']);

add_action('plugins_loaded', static function (): void {
    \ChickCRM\Plugin::instance()->boot();
});
