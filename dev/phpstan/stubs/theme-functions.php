<?php

/**
 * Symbols owned by the themes FluentCart reads appearance settings from.
 * Every call site is guarded by function_exists()/class_exists(); these
 * declarations only let PHPStan resolve the names outside a real WP install.
 */

/**
 * @param string $option
 * @param mixed  $default
 * @param string $deprecated
 * @return mixed
 */
function astra_get_option($option, $default = '', $deprecated = '') {}

/**
 * @return object
 */
function blocksy_manager() {}

/**
 * @param string $key
 * @param mixed  $default
 * @return mixed
 */
function blocksy_get_theme_mod($key, $default = false) {}

/**
 * @param string $name
 * @param mixed  $default
 * @return mixed
 */
function et_get_option($name, $default = false) {}

/**
 * @return array<string, mixed>
 */
function generate_get_defaults() {}

/**
 * @return array<string, mixed>
 */
function generate_get_color_defaults() {}

/**
 * @return array<int, array<string, mixed>>
 */
function generate_get_global_colors() {}
