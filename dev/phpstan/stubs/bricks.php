<?php

namespace Bricks;

/**
 * Bricks ships this class with the theme; BricksSettingsReader guards every
 * use with class_exists().
 */
class Theme_Styles
{
    /** @var array<string, mixed> */
    public static $settings_by_id = [];

    /**
     * @param int|string $id
     * @return void
     */
    public static function set_active_style($id) {}
}
