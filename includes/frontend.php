<?php
/**
 * Broken links on the public site (1.7.8): while a link is broken in the latest completed scan, the page can
 * carry rel="nofollow" on it and/or mark it (a devdlink-broken class with a line-through style). Both are off by
 * default, both work from a cached set of the broken URLs (at most 500, refreshed every 10 minutes and the moment
 * a scan finishes), and nothing is written to the content: the attributes are added on output only.
 */

defined('ABSPATH') || exit;

/** The broken URLs of the latest completed scan as a set (url => true), cached 10 minutes. */
function devdlink_broken_url_set()
{
    $cached = get_transient('devdlink_broken_set');
    if (is_array($cached)) {
        return $cached;
    }
    global $wpdb;
    $scan_id = (int) devdlink_get_int('last_scan_id', 0);
    $set = array();
    if ($scan_id > 0) {
        $links = $wpdb->prefix . 'devdlink_links';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal links read, bounded, cached in a transient below.
        $urls = $wpdb->get_col($wpdb->prepare("SELECT url FROM {$links} WHERE scan_id = %d AND status = 'broken' ORDER BY id ASC LIMIT 500", $scan_id));
        foreach ((array) $urls as $u) {
            $set[(string) $u] = true;
        }
    }
    set_transient('devdlink_broken_set', $set, 10 * MINUTE_IN_SECONDS);
    return $set;
}

/** Forget the cached set (a scan finished, a link was edited or unlinked). */
function devdlink_broken_set_forget()
{
    delete_transient('devdlink_broken_set');
}

/**
 * Add rel="nofollow" and/or class="devdlink-broken" to every <a href> the matcher calls broken. Pure: the
 * matcher decides (it resolves the href the way the scanner does), the tokenizer finds the tags, and only the
 * tag's own attributes change. An existing rel or class is extended, never replaced.
 *
 * @param string   $html
 * @param callable $is_broken function (string $href): bool
 * @param bool     $nofollow
 * @param bool     $highlight
 * @return array{html:string, count:int}
 */
function devdlink_front_mark_html($html, $is_broken, $nofollow, $highlight)
{
    $html = (string) $html;
    if ($html === '' || (!$nofollow && !$highlight) || stripos($html, '<a') === false) {
        return array('html' => $html, 'count' => 0);
    }
    $edits = array();
    $count = 0;
    foreach (devdlink_html_tags($html, array('a')) as $t) {
        $href = isset($t['attrs']['href']) ? trim((string) $t['attrs']['href']) : '';
        if ($href === '' || !call_user_func($is_broken, $href)) {
            continue;
        }
        $count++;
        $tag_end = $t['end']; // just past '>'
        $insert  = '';
        foreach (array('rel' => 'nofollow', 'class' => 'devdlink-broken') as $attr => $word) {
            if (($attr === 'rel' && !$nofollow) || ($attr === 'class' && !$highlight)) {
                continue;
            }
            if (isset($t['raw'][$attr]) && $t['raw'][$attr]['end'] > $t['raw'][$attr]['start']) {
                $r   = $t['raw'][$attr];
                $cur = (string) $t['attrs'][$attr];
                if (in_array($word, preg_split('~\s+~', trim($cur)), true)) {
                    continue; // already there
                }
                $edits[] = array($r['end'], $r['end'], ' ' . $word);
            } elseif (isset($t['raw'][$attr])) {
                // the attribute is present with an empty or bare value: replace it whole is risky, so add a quoted one after it
                $insert .= ' ' . $attr . '="' . $word . '"';
            } else {
                $insert .= ' ' . $attr . '="' . $word . '"';
            }
        }
        if ($insert !== '') {
            // before the closing '>' (or the '/>' of a self-closed tag)
            $close = $tag_end - 1;
            $at    = ($close > $t['start'] && $html[$close - 1] === '/') ? $close - 1 : $close;
            $edits[] = array($at, $at, $insert);
        }
    }
    return array('html' => $edits ? devdlink_html_apply_edits($html, $edits) : $html, 'count' => $count);
}

/** the_content / comment_text filter: mark broken links on output when either switch is on. */
function devdlink_front_filter($html)
{
    if (is_admin() || is_feed() || !is_string($html) || $html === '') {
        return $html;
    }
    $nofollow  = (bool) devdlink_get_int('front_nofollow_broken', 0);
    $highlight = (bool) devdlink_get_int('front_highlight_broken', 0);
    if (!$nofollow && !$highlight) {
        return $html;
    }
    $set = devdlink_broken_url_set();
    if (!$set) {
        return $html;
    }
    $post_id = (int) get_the_ID();
    $matcher = function ($href) use ($set, $post_id) {
        $n = devdlink_normalize_url((string) $href, $post_id);
        return $n !== '' && isset($set[$n]);
    };
    $out = devdlink_front_mark_html($html, $matcher, $nofollow, $highlight);
    return $out['html'];
}
add_filter('the_content', 'devdlink_front_filter', 50);
add_filter('comment_text', 'devdlink_front_filter', 50);

/** The one style rule the highlight needs, printed only when the switch is on and something is broken. */
function devdlink_front_style()
{
    if (!devdlink_get_int('front_highlight_broken', 0) || !devdlink_broken_url_set()) {
        return;
    }
    echo '<style id="devdlink-broken-style">.devdlink-broken{text-decoration:line-through;text-decoration-color:#dc2626;}</style>' . "\n";
}
add_action('wp_head', 'devdlink_front_style', 99);
