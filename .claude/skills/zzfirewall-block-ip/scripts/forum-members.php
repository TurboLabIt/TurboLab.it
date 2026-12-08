#!/usr/bin/env php
<?php
/**
 * DEV COPIES ONLY, read-only. At which of some addresses a forum member was seen, in this copy's database, as JSON on
 * stdout: an approved post, a registration, a login with "remember me". Banned and deactivated accounts don't count.
 *
 *   php forum-members.php ADDRESS [ADDRESS...]
 *
 * "newest" is the copy's latest post: what happened on production after that, the copy doesn't know.
 */
declare(strict_types=1);

use Doctrine\DBAL\ArrayParameterType;

const FORUM = 'turbolab_it_forum.phpbb_';

// this checkout's kernel and database, once it's certain this is a dev copy: PROJECT_DIR, fail(), $db, $site, $host
require __DIR__ . '/../../tli-logged-in-check/scripts/dev-copy.php';

$addresses = array_slice($argv, 1);
$isAddress = fn(string $text) : bool => filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
if (!$addresses || !array_all($addresses, $isAddress)) {
    fail("usage: php forum-members.php ADDRESS [ADDRESS...] (IPv4)", 2);
}

// 0 is a normal account and 3 a founder: the anonymous user, the bots and the deactivated accounts are neither
$isMember = "u.user_type IN (0, 3) AND NOT EXISTS (
    SELECT 1 FROM " . FORUM . "banlist b
    WHERE b.ban_userid = u.user_id AND b.ban_exclude = 0 AND (b.ban_end = 0 OR b.ban_end > UNIX_TIMESTAMP()))";

$queries = [
    'posts'         => "SELECT p.poster_ip address, COUNT(*) times, MAX(p.post_time) last FROM " . FORUM . "posts p
                        JOIN " . FORUM . "users u ON u.user_id = p.poster_id
                        WHERE p.poster_ip IN (?) AND p.post_visibility = 1 AND $isMember GROUP BY p.poster_ip",
    'registrations' => "SELECT u.user_ip address, COUNT(*) times, MAX(u.user_regdate) last FROM " . FORUM . "users u
                        WHERE u.user_ip IN (?) AND $isMember GROUP BY u.user_ip",
    'logins'        => "SELECT k.last_ip address, COUNT(*) times, MAX(k.last_login) last
                        FROM " . FORUM . "sessions_keys k JOIN " . FORUM . "users u ON u.user_id = k.user_id
                        WHERE k.last_ip IN (?) AND $isMember GROUP BY k.last_ip",
];

$seen = [];
foreach ($queries as $what => $sql) {
    foreach ($db->fetchAllAssociative($sql, [$addresses], [ArrayParameterType::STRING]) as $row) {
        $seen[$row['address']][$what] = ['times' => (int) $row['times'], 'last' => date('Y-m-d', (int) $row['last'])];
    }
}

$newest = date('Y-m-d', (int) $db->fetchOne("SELECT MAX(post_time) FROM " . FORUM . "posts"));
echo json_encode(['newest' => $newest, 'seen' => (object) $seen], JSON_THROW_ON_ERROR), "\n";
