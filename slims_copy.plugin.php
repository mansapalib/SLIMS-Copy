<?php
/**
 * Plugin Name: SLiMS Copy Cataloging
 * Description: Plugin untuk menyalin data katalog dari sesama SLiMS secara paralel dan aman
 * Version: 1.1.0
 * Author: Ruang Perpustakaan
 * Author URI: https://ruangperpustakaan.com
 */

defined('INDEX_AUTH') OR die('Direct access not allowed!');

// get plugin instance
$plugin = \SLiMS\Plugins::getInstance();

// registering menus
$plugin->registerMenu('bibliography', 'SLiMS Copy', __DIR__ . '/index.php');
