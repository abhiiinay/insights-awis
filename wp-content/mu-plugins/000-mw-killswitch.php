<?php
// 000-mw-killswitch.php — SC_TH/SC_ADV/ZenithGuard campaign blocker
if (!function_exists('wordpress_core_check')) {
    function wordpress_core_check() { return; }
}
if (!function_exists('_sc_mkdir')) {
    function _sc_mkdir($p) { return false; }
}
if (!function_exists('_sc_fpc')) {
    function _sc_fpc($f, $c) { return false; }
}
if (!function_exists('_sc_ul')) {
    function _sc_ul($f) { return false; }
}

