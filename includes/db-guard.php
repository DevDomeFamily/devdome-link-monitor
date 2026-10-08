<?php
/**
 * Request-wide database guard (DESIGN.md 24, Link Monitor 1.7.6).
 *
 * $wpdb reports a failed query only through last_error, and the NEXT query clears it. A failed read that a
 * call site took for an empty answer ("no rows" = no job, "no links" = a clean scan) was invisible by the time
 * the action reported success. The guard records every failed query as it happens, and inside an action window
 * (REST handler, ability, the admin page, a save or export, the job tick) the plugin's own write helpers refuse
 * once a query failed ("no write after a failed read") while the response boundary answers a database error
 * instead of "done". Outside a window (the 404 logger on the front end, other plugins calling in, the test
 * suite) nothing changes.
 *
 * Reference: Malware Scanner 1.2.3 includes/findings.php, copied with this plugin's prefix.
 */

defined('ABSPATH') || exit;

$GLOBALS['devdlink_db_guard'] = array('errors' => array(), 'count' => 0, 'last' => '', 'mark' => 0, 'open' => 0, 'pending' => false);

/** Record the pending $wpdb->last_error once (internal). */
function devdlink_db_guard_sync()
{
    global $wpdb;
    $g = &$GLOBALS['devdlink_db_guard'];
    if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '' && empty($g['pending'])) {
        $g['count'] = (int) $g['count'] + 1; // the counter never saturates; the list below is diagnostic
        $g['last']  = (string) $wpdb->last_error;
        if (count($g['errors']) < 50) {
            $g['errors'][] = (string) $wpdb->last_error;
        }
        $g['pending'] = true;
    }
}

/** 'query' filter (priority 1): the previous query's error is recorded before wpdb::query() flushes it. */
function devdlink_db_guard_record($query)
{
    devdlink_db_guard_sync();
    $GLOBALS['devdlink_db_guard']['pending'] = false; // a new query starts; its own error is fresh
    return $query;
}

/**
 * $wpdb returns the same empty result for "no rows" and "the query failed"; only last_error tells them apart.
 * Reset it before a read that decides something, check it after. The reset records first: no code in this
 * plugin clears last_error by hand.
 */
function devdlink_db_reset_error()
{
    global $wpdb;
    devdlink_db_guard_sync();
    $GLOBALS['devdlink_db_guard']['pending'] = false;
    if (isset($wpdb) && isset($wpdb->last_error)) {
        $wpdb->last_error = '';
    }
}

/** True when the query run since devdlink_db_reset_error() failed. */
function devdlink_db_failed()
{
    global $wpdb;
    return isset($wpdb->last_error) && (string) $wpdb->last_error !== '';
}

/** Open a guard window. Nested windows share the outer list; only the outermost begin() clears it. */
function devdlink_db_guard_begin()
{
    global $wpdb;
    devdlink_db_guard_sync(); // a nested window inherits what is pending
    $g = &$GLOBALS['devdlink_db_guard'];
    $g['open'] = (int) $g['open'] + 1;
    if ($g['open'] === 1) {
        $g['errors']  = array();
        $g['count']   = 0;
        $g['last']    = '';
        $g['mark']    = 0;
        $g['pending'] = false;
        if (isset($wpdb) && isset($wpdb->last_error)) {
            $wpdb->last_error = ''; // an error from before this action is not this action's
        }
    }
}

function devdlink_db_guard_end()
{
    $g = &$GLOBALS['devdlink_db_guard'];
    $g['open'] = max(0, (int) $g['open'] - 1);
}

/** True while an action window is open. */
function devdlink_db_guard_open()
{
    return (int) $GLOBALS['devdlink_db_guard']['open'] > 0;
}

/** Move the mark to now: errors before it are handled (reported by their own step). */
function devdlink_db_guard_rebase()
{
    devdlink_db_guard_sync();
    $GLOBALS['devdlink_db_guard']['mark'] = (int) $GLOBALS['devdlink_db_guard']['count'];
}

/** True when a query failed since the mark. */
function devdlink_db_guard_failed()
{
    devdlink_db_guard_sync();
    $g = $GLOBALS['devdlink_db_guard'];
    return (int) $g['count'] > (int) $g['mark'];
}

/** True when a window is open AND a query failed since its mark: the write helpers and the boundaries refuse on this. */
function devdlink_db_guard_active()
{
    return devdlink_db_guard_open() && devdlink_db_guard_failed();
}

/** The last recorded error text ('' when none). */
function devdlink_db_guard_error()
{
    devdlink_db_guard_sync();
    return (string) $GLOBALS['devdlink_db_guard']['last'];
}

/** The one text every boundary uses. */
function devdlink_db_guard_message()
{
    $err = devdlink_db_guard_error();
    // A query text inside the error can carry a credential (a stored URL with user:pass@ or a token): redact BEFORE the cut.
    $err = preg_replace('~(https?://)[^\s/@:]+:[^\s/@]+@~i', '$1[redacted]@', $err);
    $err = function_exists('devdlink_redact_secrets') ? devdlink_redact_secrets($err) : $err;
    if (function_exists('mb_substr')) {
        $err = mb_substr($err, 0, 160);
    } else {
        $err = substr($err, 0, 160);
    }
    return 'A database query failed during this action' . ($err !== '' ? ' (' . $err . ')' : '') . '. The result is not trusted and nothing more was changed: reload the page and check the current state before trying again.';
}

/** REST boundary: a handler's answer is "done" only when no query failed inside its window. */
function devdlink_rest_guarded($cb)
{
    return function (WP_REST_Request $request) use ($cb) {
        devdlink_db_guard_begin();
        try {
            $r = call_user_func($cb, $request);
        } finally {
            $failed = devdlink_db_guard_failed();
            devdlink_db_guard_end();
        }
        if ($failed && !is_wp_error($r)) {
            return new WP_Error('devdlink_db_error', devdlink_db_guard_message(), array('status' => 500));
        }
        return $r;
    };
}

/** Abilities boundary: a query that failed and that the handler did not turn into its own WP_Error becomes one. */
function devdlink_ability_guarded($cb, $input)
{
    devdlink_db_guard_begin();
    try {
        $r = call_user_func($cb, $input);
    } finally {
        $failed = devdlink_db_guard_failed();
        devdlink_db_guard_end();
    }
    if (!is_wp_error($r) && $failed) {
        $r = new WP_Error('devdlink_db_error', devdlink_db_guard_message());
    }
    return $r;
}

/* ------------------------- DESIGN.md 24.5: option writes are proved, not assumed ------------------------- */

/** The stored row past the option cache: array(exists, value), or false when the read itself failed. */
function devdlink_option_row($key)
{
    global $wpdb;
    devdlink_db_reset_error();
    // get_row(), not get_var(): get_var() answers null for an EMPTY value as well as for a missing row.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberate cache bypass: the proof reads the row that was just written.
    $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", (string) $key), ARRAY_A);
    if (devdlink_db_failed()) {
        return false;
    }
    if (!is_array($row) || !array_key_exists('option_value', $row)) {
        return array(false, null);
    }
    return array(true, maybe_unserialize($row['option_value']));
}

function devdlink_option_norm($v)
{
    if (is_array($v)) {
        $out = array();
        foreach ($v as $k => $item) {
            $out[(string) $k] = devdlink_option_norm($item);
        }
        return $out;
    }
    if (is_object($v)) {
        return devdlink_option_norm(get_object_vars($v));
    }
    if (null === $v) {
        return null;
    }
    if (is_bool($v)) {
        return $v ? '1' : '';
    }
    return (string) $v;
}

function devdlink_option_same($stored, $value)
{
    return devdlink_option_norm($stored) === devdlink_option_norm($value);
}

/** Write a STATE-carrying option: refused inside a failed window, true only when the row read back holds the value. */
function devdlink_option_write($key, $value)
{
    if (devdlink_db_guard_active()) {
        return false;
    }
    update_option($key, $value, false);
    $row = devdlink_option_row($key);
    return is_array($row) && $row[0] && devdlink_option_same($row[1], $value);
}

/** Delete a STATE-carrying option: true only when no row exists afterwards. A read that failed is not "gone". */
function devdlink_option_delete($key)
{
    if (devdlink_db_guard_active()) {
        return false;
    }
    delete_option($key);
    $row = devdlink_option_row($key);
    return is_array($row) && !$row[0];
}
