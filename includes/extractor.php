<?php
/**
 * Link extractor — chunked, resumable walk over published content.
 *
 * Each extract tick pulls one ID-bounded chunk of published posts (public post types),
 * scans post_content for <a href> and <img src> with the shared HTML tokenizer, normalizes every URL against the
 * source post's permalink, skips excluded hosts and non-http(s) schemes, and upserts unique
 * URLs into the links table (INSERT IGNORE on the (scan_id, url_hash) unique key) plus a
 * source mapping row per (link, post). No DOM extension dependency — a small tokenizer over the
 * stored markup, exactly what the editor saved.
 *
 * SCANNED:     post_content of published posts in public post types (attachments excluded) —
 *              <a href> and <img src> in the rendered markup. With their switches on (1.7.8, off by
 *              default): approved comments, the custom fields of those posts (URL values and HTML
 *              values, keys starting with "_" skipped) and the custom links of navigation menus.
 * NOT SCANNED: widgets, theme/customizer options, srcset candidates, oEmbed/iframe targets,
 *              reusable/synced pattern bodies that are not inlined in the post, drafts, private
 *              and scheduled content, comment author websites, menu items that point at posts.
 * Both lists are published in readme.txt — the scanner must never be described as covering
 * the whole site.
 */

defined('ABSPATH') || exit;

/**
 * Extractor/normalizer contract version. Bumped whenever URL normalization, the source
 * coverage or the identity hash changes, so a stored scan can be told apart from one built by
 * a different contract and rebuilt. Recorded on every scans row.
 */
define('DEVDLINK_EXTRACTOR_VERSION', 2);

/** Count of published posts across public post types (for progress/ETA). */
function devdlink_total_posts()
{
    global $wpdb;
    $types = array_values((array) devdlink_public_post_types());
    if (!$types) {
        return 0;
    }
    $placeholders = implode(', ', array_fill(0, count($types), '%s'));
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single count over core posts; placeholders generated, values bound via prepare.
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per post type, generated above.
        $types
    ));
}

/**
 * Extract links from one chunk of published posts.
 *
 * @param int $scan_id
 * @param int $cursor last post ID processed (ascending walk)
 * @param int $chunk  posts this tick
 * @return array{last_id:int, processed:int, done:bool}
 */
function devdlink_extract_chunk($scan_id, $cursor, $chunk)
{
    global $wpdb;
    $scan_id = (int) $scan_id;
    $cursor = (int) $cursor;
    $chunk = max(10, min(500, (int) $chunk));

    $types = array_values((array) devdlink_public_post_types());
    if (!$types) {
        return array('last_id' => $cursor, 'processed' => 0, 'done' => true);
    }
    $placeholders = implode(', ', array_fill(0, count($types), '%s'));
        $params = array_merge($types, array($cursor, $chunk));
    devdlink_db_reset_error();


    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- chunked ID-bounded walk over core posts; placeholders generated, values bound via prepare.
    // phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- one %s per post type is generated above; the sniff cannot count them.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_content FROM {$wpdb->posts}
         WHERE post_status = 'publish' AND post_type IN ($placeholders) AND ID > %d
         ORDER BY ID ASC LIMIT %d",
        $params
    ));
    // phpcs:enable WordPress.DB.PreparedSQLPlaceholders

        if (devdlink_db_failed()) {
        // A failed read is NOT an empty result: the phase stays where it is and the next tick
        // re-reads from the same cursor.
        return array('last_id' => $cursor, 'processed' => 0, 'done' => false, 'error' => 'db_read');
    }
    if (!$rows) {
        return array('last_id' => $cursor, 'processed' => 0, 'done' => true);
    }
    $last_id = $cursor;
    $processed = 0;
    $scan_meta = (bool) devdlink_get_int('scan_custom_fields', 0);
    foreach ($rows as $r) {
        $content = (string) $r->post_content;
        if ($content !== '') {
            foreach (devdlink_extract_from_html($content) as $f) {
                if (devdlink_store_link($scan_id, $f['url'], $f['type'], $f['anchor'], (int) $r->ID) === -1) {
                    // A write for this post failed: resume from the last fully stored post.
                    return array('last_id' => $last_id, 'processed' => $processed, 'done' => false, 'error' => 'db_write');
                }
            }
        }
        if ($scan_meta) {
            // Custom fields of the same post (1.7.8): URL values and HTML values, hidden "_" keys skipped.
            $meta = get_post_meta((int) $r->ID);
            foreach (devdlink_meta_link_candidates(is_array($meta) ? $meta : array()) as $f) {
                if (devdlink_store_link($scan_id, $f['url'], $f['type'], $f['anchor'], (int) $r->ID, 'meta') === -1) {
                    return array('last_id' => $last_id, 'processed' => $processed, 'done' => false, 'error' => 'db_write');
                }
            }
        }
        $last_id = (int) $r->ID;
        $processed++;
    }
    return array('last_id' => $last_id, 'processed' => $processed, 'done' => false);
}

/**
 * Pull raw link candidates out of an HTML fragment with the shared quote-aware scanner
 * (includes/html.php): comments, <script>/<style> and CDATA are skipped, a ">" inside a
 * quoted attribute cannot end a tag, and quoted or bare attribute values are read alike.
 * Edit/Unlink and the post-save verification use the very same scanner.
 *
 * @param string $html
 * @return array[] each array('url' => raw string, 'type' => 'href'|'img', 'anchor' => string)
 */
function devdlink_extract_from_html($html)
{
    $out = array();
    if (!is_string($html) || $html === '') {
        return $out;
    }
    foreach (devdlink_html_tags($html, array('a', 'img')) as $t) {
        if ($t['name'] === 'a') {
            $url = isset($t['attrs']['href']) ? trim((string) $t['attrs']['href']) : '';
            if ($url === '') {
                continue;
            }
            $inner  = ($t['inner_start'] !== null) ? substr($html, $t['inner_start'], $t['inner_end'] - $t['inner_start']) : '';
            $anchor = wp_strip_all_tags((string) $inner);
            $flat = preg_replace('~\s+~u', ' ', $anchor);
            if ($flat === null) {
                $flat = preg_replace('~\s+~', ' ', $anchor); // text that is not valid UTF-8: the /u pattern answers null
            }
            $anchor = trim((string) $flat);
            $anchor = devdlink_truncate($anchor, 191);
            $out[] = array('url' => $url, 'type' => 'href', 'anchor' => $anchor);
        } else {
            $url = isset($t['attrs']['src']) ? trim((string) $t['attrs']['src']) : '';
            if ($url === '') {
                continue;
            }
            $out[] = array('url' => $url, 'type' => 'img', 'anchor' => '');
        }
    }
    return $out;
}


/**
 * Where a link was found, folded into the occurrence row's usage_type (1.7.8), so no schema change was needed:
 * 'href' / 'img' = post content (unchanged), 'c_href' / 'c_img' = a comment, 'm_href' / 'm_img' = a custom field,
 * 'n_href' = a navigation menu custom link. Edit and Unlink rewrite post content only, so they work on the
 * plain kinds; the others are shown with their place and left to the editor of that place.
 */
function devdlink_usage_code($type, $where = 'content')
{
    $type = ($type === 'img') ? 'img' : 'href';
    $pre  = array('comment' => 'c_', 'meta' => 'm_', 'menu' => 'n_');
    return isset($pre[$where]) ? $pre[$where] . $type : $type;
}

/** @return array{type:string, where:string} the inverse of devdlink_usage_code(). */
function devdlink_usage_decode($usage_type)
{
    $u = (string) $usage_type;
    $map = array('c' => 'comment', 'm' => 'meta', 'n' => 'menu');
    if (strlen($u) > 2 && $u[1] === '_' && isset($map[$u[0]])) {
        return array('type' => (substr($u, 2) === 'img') ? 'img' : 'href', 'where' => $map[$u[0]]);
    }
    return array('type' => ($u === 'img') ? 'img' : 'href', 'where' => 'content');
}

/**
 * Link candidates in one post's custom fields (pure, 1.7.8). Keys starting with "_" are internal (ACF field
 * references, edit locks, thumbnails) and skipped. A value that IS a URL (one http(s) URL, no whitespace) becomes
 * an anchor-less link whose anchor text is the field name; a value holding HTML is scanned like post content.
 * Serialized arrays (ACF groups and repeaters) are walked three levels deep.
 *
 * @param array $meta key => array of raw values (get_post_meta($id) shape) or key => value
 * @return array[] each array('url' => string, 'type' => 'href'|'img', 'anchor' => string)
 */
function devdlink_meta_link_candidates($meta)
{
    $out = array();
    foreach ((array) $meta as $key => $values) {
        $key = (string) $key;
        if ($key === '' || $key[0] === '_') {
            continue;
        }
        foreach ((array) $values as $v) {
            devdlink_meta_collect($v, $key, 0, $out);
        }
    }
    return $out;
}

function devdlink_meta_collect($value, $key, $depth, &$out)
{
    if ($depth > 3 || count($out) > 500) {
        return;
    }
    if (is_string($value) && strlen($value) > 2 && preg_match('~^a:\d+:~', $value)) {
        // Arrays only, and no objects inside them: a custom field can hold a serialized object typed in by an
        // author, and building it here would run that class's code.
        $list = @unserialize($value, array('allowed_classes' => false)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- reads a stored array; classes disallowed.
        if (is_array($list)) {
            $value = $list;
        }
    }
    if (is_array($value)) {
        foreach ($value as $v) {
            devdlink_meta_collect($v, $key, $depth + 1, $out);
        }
        return;
    }
    if (!is_string($value)) {
        return;
    }
    $value = trim($value);
    if ($value === '' || strlen($value) > 200000) {
        return;
    }
    if (preg_match('~^https?://\S+$~i', $value) && strlen($value) <= 2000) {
        $out[] = array('url' => $value, 'type' => 'href', 'anchor' => $key);
        return;
    }
    if (stripos($value, '<a') !== false || stripos($value, '<img') !== false) {
        foreach (devdlink_extract_from_html($value) as $f) {
            $out[] = $f;
        }
    }
}

/**
 * The extra sources after the post walk (1.7.8): one step per tick group, each its own ID-bounded walk.
 *
 * @param int    $scan_id
 * @param string $step   'comments' | 'menus'
 * @param int    $cursor last ID processed in this step
 * @param int    $chunk
 * @return array{last_id:int, processed:int, done:bool, error?:string}
 */
function devdlink_extract_extra_chunk($scan_id, $step, $cursor, $chunk)
{
    global $wpdb;
    $scan_id = (int) $scan_id;
    $cursor  = (int) $cursor;
    $chunk   = max(10, min(500, (int) $chunk));
    devdlink_db_reset_error();
    if ($step === 'comments') {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- chunked ID-bounded walk over approved comments; values bound via prepare.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.comment_ID, c.comment_post_ID, c.comment_content FROM {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
             LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent
             WHERE c.comment_approved = '1' AND p.post_password = ''
               AND (p.post_status = 'publish' OR (p.post_type = 'attachment' AND p.post_status = 'inherit' AND pp.post_status = 'publish' AND pp.post_password = ''))
               AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT %d",
            $cursor,
            $chunk
        ));
        if (devdlink_db_failed()) {
            return array('last_id' => $cursor, 'processed' => 0, 'done' => false, 'error' => 'db_read');
        }
        if (!$rows) {
            return array('last_id' => $cursor, 'processed' => 0, 'done' => true);
        }
        $last = $cursor;
        $n = 0;
        foreach ($rows as $c) {
            $content = (string) $c->comment_content;
            if ($content !== '') {
                // Relative URLs in a comment resolve against the post it belongs to.
                foreach (devdlink_extract_from_html($content) as $f) {
                    if (devdlink_store_link($scan_id, $f['url'], $f['type'], $f['anchor'], (int) $c->comment_post_ID, 'comment') === -1) {
                        return array('last_id' => $last, 'processed' => $n, 'done' => false, 'error' => 'db_write');
                    }
                }
            }
            $last = (int) $c->comment_ID;
            $n++;
        }
        return array('last_id' => $last, 'processed' => $n, 'done' => false);
    }
    if ($step === 'menus') {
        // Custom links only: items that point at a post, page or term follow that object and are never "broken" by themselves.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded walk over menu items; values bound via prepare.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, m.meta_value AS url FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_menu_item_url'
             WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND p.ID > %d AND m.meta_value <> ''
             ORDER BY p.ID ASC LIMIT %d",
            $cursor,
            $chunk
        ));
        if (devdlink_db_failed()) {
            return array('last_id' => $cursor, 'processed' => 0, 'done' => false, 'error' => 'db_read');
        }
        if (!$rows) {
            return array('last_id' => $cursor, 'processed' => 0, 'done' => true);
        }
        $last = $cursor;
        $n = 0;
        foreach ($rows as $it) {
            // Menu URLs resolve against the site root, not against the menu item's own address.
            if (devdlink_store_link($scan_id, (string) $it->url, 'href', (string) $it->post_title, (int) $it->ID, 'menu') === -1) {
                return array('last_id' => $last, 'processed' => $n, 'done' => false, 'error' => 'db_write');
            }
            $last = (int) $it->ID;
            $n++;
        }
        return array('last_id' => $last, 'processed' => $n, 'done' => false);
    }
    return array('last_id' => $cursor, 'processed' => 0, 'done' => true);
}

/** The extra extract steps the settings ask for, in order. */
function devdlink_extract_extra_steps()
{
    $steps = array();
    if (devdlink_get_int('scan_comments', 0)) {
        $steps[] = 'comments';
    }
    if (devdlink_get_int('scan_menus', 0)) {
        $steps[] = 'menus';
    }
    return $steps;
}

/**
 * Normalize + upsert one URL for a scan and map its source post.
 *
 * @param int    $scan_id
 * @param string $url     raw URL as found in the markup
 * @param string $type    href | img
 * @param string $anchor  anchor text (href links)
 * @param int    $post_id source post (a comment's post, a menu item's own ID)
 * @param string $where   'content' | 'comment' | 'meta' | 'menu' (1.7.8, see devdlink_usage_code())
 * @return int link row id, or 0 when skipped (empty/non-http(s)/excluded)
 */
function devdlink_store_link($scan_id, $url, $type, $anchor, $post_id, $where = 'content')
{
    global $wpdb;
    $scan_id = (int) $scan_id;
    $post_id = (int) $post_id;

    $normalized = devdlink_normalize_url((string) $url, $where === 'menu' ? 0 : $post_id);
    if ($normalized === '') {
        return 0;
    }

    $host = strtolower((string) devdlink_url_host($normalized));
    if ($host === '') {
        return 0;
    }
    if (devdlink_extract_host_excluded($host)) {
        return 0;
    }
    $host = devdlink_truncate($host, 191);

    // A URL longer than this is not a link anyone can act on and it would only be truncated
    // into a different URL than the one in the content — refuse it instead of storing a lie.
    if (strlen($normalized) > 2000) {
        return 0;
    }

    $hash = devdlink_url_hash($normalized);
    $type = ($type === 'img') ? 'img' : 'href';
    $usage = devdlink_usage_code($type, $where);
    $anchor = devdlink_truncate(trim((string) $anchor), 191);
    $internal = devdlink_is_internal($normalized) ? 1 : 0;

        $links = $wpdb->prefix . 'devdlink_links';
    devdlink_db_reset_error();
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal links table dedupe upsert (INSERT IGNORE on the (scan_id, url_hash) unique key); values bound via prepare.
    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$links}
            (scan_id, url, url_hash, host, is_internal, link_type, anchor_text, status)
         VALUES (%d, %s, %s, %s, %d, %s, %s, 'pending')",
        $scan_id,
        $normalized,
        $hash,
        $host,
        $internal,
        $type,
        $anchor
    ));

        if (devdlink_db_failed()) {
        return -1;
    }
    $link_id = (int) $wpdb->insert_id;
    if (!$link_id) {
        // Duplicate within this scan — fetch the existing row's id for the source mapping.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal links table id lookup; values bound via prepare.
        $link_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$links} WHERE scan_id = %d AND url_hash = %s",
            $scan_id,
            $hash
        ));
        if (devdlink_db_failed()) {
            return -1;
        }
    }
    if (!$link_id) {
        return 0;
    }

    // Occurrence row per (link, post, usage). A repeat of the same usage in the same post
    // bumps the counter; the first non-empty anchor text is kept.
    $sources = $wpdb->prefix . 'devdlink_link_sources';
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal link_sources occurrence upsert on the (link_id, post_id, usage_type) unique key; values bound via prepare.
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$sources} (link_id, post_id, usage_type, anchor_text, occurrences)
         VALUES (%d, %d, %s, %s, 1)
         ON DUPLICATE KEY UPDATE
             occurrences = LEAST(occurrences + 1, 65535),
             anchor_text = IF(anchor_text IS NULL OR anchor_text = '', VALUES(anchor_text), anchor_text)",
        $link_id,
        $post_id,
        $usage,
        $anchor
    ));

        if (devdlink_db_failed()) {
        return -1;
    }
    // The URL row describes the URL, not its first sighting: an anchor usage anywhere makes
    // it editable/unlinkable, and the first non-empty anchor text is kept for display.
    if ($type === 'href') {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal links row promotion; values bound via prepare.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$links} SET link_type = 'href', anchor_text = IF(anchor_text = '', %s, anchor_text) WHERE id = %d AND (link_type <> 'href' OR anchor_text = '')",
            $anchor,
            $link_id
        ));
    }

        return devdlink_db_failed() ? -1 : $link_id;
}
/** Excluded hosts from settings, lowercased and cleaned (accepts bare hosts or pasted URLs). */
function devdlink_excluded_hosts()
{
    $raw = devdlink_get_array('excluded_domains');
    $out = array();
    foreach ((array) $raw as $entry) {
        $entry = strtolower(trim((string) $entry));
        if ($entry === '') {
            continue;
        }
        if (strpos($entry, '//') !== false) {
            $parsed = wp_parse_url($entry, PHP_URL_HOST);
            if ($parsed) {
                $entry = strtolower($parsed);
            }
        }
        $entry = rtrim($entry, '/.');
        $entry = preg_replace('~^www\.~', '', $entry);
        if ($entry !== '') {
            $out[] = $entry;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Does a host match the excluded list (www-insensitive, subdomains included)?
 *
 * @param string $host lowercased host
 * @return bool
 */
function devdlink_extract_host_excluded($host)
{
    $host = preg_replace('~^www\.~', '', strtolower((string) $host));
    if ($host === '') {
        return false;
    }
    foreach (devdlink_excluded_hosts() as $excluded) {
        if ($host === $excluded) {
            return true;
        }
        $suffix = '.' . $excluded;
        if (strlen($host) > strlen($suffix) && substr($host, -strlen($suffix)) === $suffix) {
            return true;
        }
    }
    return false;
}
