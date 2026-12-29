<?php
/**
 * Plugin Name: noCAPTCHA
 * Description: Self-hosted spam verification for compatible forms.
 * Version: 0.2.1
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * License: GPL-3.0-or-later
 */
declare(strict_types=1);

use NoCaptcha\Guard;
use NoCaptcha\Score;

if (!defined('ABSPATH')) {
    exit;
}

define('TERM13_NOCAPTCHA_VERSION', '0.2.1');

require_once __DIR__ . '/src/Guard.php';
require_once __DIR__ . '/src/Score.php';

function term13_nocaptcha_enabled(): bool
{
    return defined('TERM13_NOCAPTCHA_DB') && is_string(TERM13_NOCAPTCHA_DB) && TERM13_NOCAPTCHA_DB !== '';
}

function term13_nocaptcha_guard(int $maxMessageBytes = 16000): Guard
{
    static $guards = [];
    $site = get_current_blog_id();
    return $guards[$site][$maxMessageBytes] ??= new Guard(
        secret: hash_hmac('sha256', 'noCAPTCHA WordPress site ' . $site, wp_salt('auth')),
        database: TERM13_NOCAPTCHA_DB,
        maxMessageBytes: $maxMessageBytes,
    );
}

/** The scoring rules for this site: the config file, unless a plugin with settings of its own supplies them. */
function term13_nocaptcha_score_config(): array
{
    /** Return any part of config/score.php, such as ['tolerance' => -0.5, 'addresses' => ['.??' => 92]]. */
    return Score::config((array) apply_filters('term13_nocaptcha_score_config', []));
}

function term13_nocaptcha_form_key(string $form): string
{
    return get_current_blog_id() . ':' . $form;
}

function term13_nocaptcha_enqueue(): void
{
    wp_enqueue_script(
        'term13-nocaptcha',
        plugins_url('public/assets/nocaptcha.js', __FILE__),
        [],
        TERM13_NOCAPTCHA_VERSION,
        ['strategy' => 'defer', 'in_footer' => true],
    );
}
